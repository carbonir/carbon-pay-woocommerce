<?php

namespace Carbon\Pay\Payment;

use Carbon\Pay\GatewayId;
use Carbon\Pay\Order\OrderMeta;
use Carbon\Pay\Plugin;
use WC_Order;

/**
 * Hourly «بررسی با کربن» of recent unpaid Carbon orders, so a payment whose callback was lost is
 * completed without the merchant noticing. Turn off with `add_filter('carbon_pay_auto_reconcile', '__return_false')`.
 */
final class AutoReconcile
{
    public const HOOK = 'carbon_pay_reconcile';

    /** Orders older than this are left alone. */
    public const MAX_AGE = 3 * DAY_IN_SECONDS;

    /** A token younger than this may still be on Carbon's page; its callback will come. */
    public const MIN_TOKEN_AGE = 10 * MINUTE_IN_SECONDS;

    public const BATCH = 20;

    public function register(): void
    {
        add_action(self::HOOK, [$this, 'run']);
        add_action('init', [$this, 'schedule']);
    }

    public function schedule(): void
    {
        $enabled = (bool) apply_filters('carbon_pay_auto_reconcile', true);
        $next = wp_next_scheduled(self::HOOK);
        if ($enabled && !$next) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::HOOK);
        } elseif (!$enabled && $next) {
            wp_clear_scheduled_hook(self::HOOK);
        }
    }

    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::HOOK);
    }

    public function run(): void
    {
        $reconciler = Plugin::instance()->reconciler();
        if ($reconciler === null) {
            return;
        }

        $now = time();
        foreach ($this->candidates($now, Plugin::instance()->tokenTtl()) as $order) {
            $reconciler->reconcile($order, $now);
        }
    }

    /**
     * @return WC_Order[]
     */
    public function candidates(int $now, int $tokenTtl): array
    {
        $orders = wc_get_orders([
            'type' => 'shop_order',
            'payment_method' => [GatewayId::ID, GatewayId::LEGACY_ID],
            'status' => ['pending', 'failed', 'on-hold'],
            'date_created' => '>' . ($now - self::MAX_AGE),
            'limit' => self::BATCH * 3,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);

        return array_slice(array_values(array_filter((array) $orders, static function ($order) use ($now, $tokenTtl) {
            return $order instanceof WC_Order && self::isCandidate($order, $now, $tokenTtl);
        })), 0, self::BATCH);
    }

    /**
     * Checked at most hourly, and no more once a check has run after the token's lifetime ended
     * (Carbon no longer accepts payment for it; its own webhook retries cover the rest).
     */
    public static function isCandidate(WC_Order $order, int $now, int $tokenTtl): bool
    {
        if (!GatewayId::owns($order) || $order->is_paid() || OrderMeta::tokens($order) === []) {
            return false;
        }
        $tokenCreatedAt = (int) $order->get_meta(OrderMeta::TOKEN_CREATED_AT);
        $reconciledAt = (int) $order->get_meta(OrderMeta::RECONCILED_AT);

        if ($now - $tokenCreatedAt < self::MIN_TOKEN_AGE) {
            return false;
        }
        if ($reconciledAt > $tokenCreatedAt + $tokenTtl) {
            return false;
        }

        return $now - $reconciledAt >= HOUR_IN_SECONDS - MINUTE_IN_SECONDS;
    }
}
