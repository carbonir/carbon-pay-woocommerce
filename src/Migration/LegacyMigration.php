<?php

namespace Carbon\Pay\Migration;

use Carbon\Pay\GatewayId;
use Carbon\Pay\Order\OrderMeta;
use Carbon\Pay\Settings;
use WC_Order;

/**
 * Moves a GSMPay (1.x) installation to Carbon Pay:
 *  - settings: woocommerce_WC_GSMPay_settings → woocommerce_WC_Carbon_Pay_settings
 *    (enabled + merchant code), automatically;
 *  - orders: payment method WC_GSMPay → WC_Carbon_Pay and gsmpay_token → carbon_token, in batches, only
 *    when the merchant starts it (Admin\LegacyOrders). Nothing depends on it: GatewayId::owns() and
 *    OrderMeta::token() read GSMPay orders as they are. It can be rolled back.
 * The legacy option and meta are left in place.
 *
 * Also drops settings keys that pre-1.0 builds let merchants edit and 1.0.0 fixed (title, description,
 * environment), so nothing stale is left behind.
 */
final class LegacyMigration
{
    public const VERSION_OPTION = 'carbon_pay_version';
    /** MIGRATE or ROLLBACK while batches are running; '' otherwise. */
    public const ORDERS_JOB_OPTION = 'carbon_pay_orders_job';
    public const MIGRATE = 'migrate';
    public const ROLLBACK = 'rollback';
    /** Order meta with the payment method title before migration; its presence allows a rollback. */
    public const PREVIOUS_TITLE = 'carbon_migrated_from_title';
    public const BATCH_HOOK = 'carbon_pay_migrate_orders';
    public const BATCH_SIZE = 50;

    public function register(): void
    {
        add_action(self::BATCH_HOOK, [$this, 'runOrderBatch']);
        add_action('init', [$this, 'maybeRun']);
    }

    public function maybeRun(): void
    {
        if (get_option(self::VERSION_OPTION) === CARBON_PAY_VERSION) {
            return;
        }

        $this->migrateSettings();
        $this->removeObsoleteSettings();

        update_option(self::VERSION_OPTION, CARBON_PAY_VERSION);
    }

    /**
     * @return bool True when legacy settings were copied.
     */
    public function migrateSettings(): bool
    {
        if (get_option(Settings::OPTION) !== false) {
            return false;
        }

        $legacy = get_option(Settings::LEGACY_OPTION);
        if (!is_array($legacy)) {
            return false;
        }

        update_option(Settings::OPTION, [
            'enabled' => ($legacy['enabled'] ?? 'no') === 'yes' ? 'yes' : 'no',
            'merchant_code' => trim((string) ($legacy['merchant_code'] ?? '')),
        ]);

        return true;
    }

    /**
     * @return bool True when the saved settings changed.
     */
    public function removeObsoleteSettings(): bool
    {
        $settings = get_option(Settings::OPTION);
        if (!is_array($settings)) {
            return false;
        }

        $cleaned = array_diff_key($settings, array_flip(Settings::OBSOLETE_KEYS));
        if ($cleaned === $settings) {
            return false;
        }

        update_option(Settings::OPTION, $cleaned);

        return true;
    }

    /**
     * @return int Orders changed in this batch. 0 when no job was started, e.g. for a batch 1.0.0 left queued.
     */
    public function runOrderBatch(): int
    {
        $job = self::runningJob();
        if ($job !== self::MIGRATE && $job !== self::ROLLBACK) {
            return 0;
        }

        $orders = wc_get_orders(['limit' => self::BATCH_SIZE, 'orderby' => 'ID', 'order' => 'ASC'] + self::query($job));
        foreach ($orders as $order) {
            if ($order instanceof WC_Order) {
                $job === self::ROLLBACK ? self::rollbackOrder($order) : self::migrateOrder($order);
            }
        }

        if (count($orders) >= self::BATCH_SIZE) {
            self::scheduleOrderBatch();
        } else {
            update_option(self::ORDERS_JOB_OPTION, '');
        }

        return count($orders);
    }

    public static function migrateOrder(WC_Order $order): void
    {
        $legacyToken = (string) $order->get_meta(OrderMeta::LEGACY_TOKEN);
        if ($legacyToken !== '' && (string) $order->get_meta(OrderMeta::TOKEN) === '') {
            $order->update_meta_data(OrderMeta::TOKEN, $legacyToken);
            $order->update_meta_data(OrderMeta::TOKENS, [$legacyToken]);
        }

        if ($order->is_paid() && (string) $order->get_meta(OrderMeta::STATUS) === '') {
            $order->update_meta_data(OrderMeta::STATUS, OrderMeta::STATUS_PAID);
        }

        $order->update_meta_data(self::PREVIOUS_TITLE, (string) $order->get_payment_method_title());
        $order->set_payment_method(GatewayId::ID);
        $order->set_payment_method_title(Settings::TITLE);
        $order->save();
    }

    public static function rollbackOrder(WC_Order $order): void
    {
        $order->set_payment_method(GatewayId::LEGACY_ID);
        $order->set_payment_method_title((string) $order->get_meta(self::PREVIOUS_TITLE));
        $order->delete_meta_data(self::PREVIOUS_TITLE);
        $order->save();
    }

    public static function start(string $job): void
    {
        update_option(self::ORDERS_JOB_OPTION, $job);
        self::scheduleOrderBatch();
    }

    public static function runningJob(): string
    {
        return (string) get_option(self::ORDERS_JOB_OPTION, '');
    }

    /**
     * How many orders a job would change.
     */
    public static function count(string $job): int
    {
        $result = wc_get_orders(['limit' => 1, 'return' => 'ids', 'paginate' => true] + self::query($job));

        return (int) $result->total;
    }

    private static function query(string $job): array
    {
        return ['type' => 'shop_order', 'status' => array_keys(wc_get_order_statuses())]
            + ($job === self::ROLLBACK
                ? ['payment_method' => GatewayId::ID, 'meta_key' => self::PREVIOUS_TITLE, 'meta_compare' => 'EXISTS'] // phpcs:ignore WordPress.DB.SlowDBQuery -- background job.
                : ['payment_method' => GatewayId::LEGACY_ID]);
    }

    private static function scheduleOrderBatch(): void
    {
        if (function_exists('as_enqueue_async_action')) {
            as_enqueue_async_action(self::BATCH_HOOK, [], 'carbon-pay');
        } elseif (!wp_next_scheduled(self::BATCH_HOOK)) {
            wp_schedule_single_event(time() + 30, self::BATCH_HOOK);
        }
    }
}
