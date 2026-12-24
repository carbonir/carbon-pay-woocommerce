<?php

namespace Carbon\Pay\Admin;

use Carbon\Pay\Migration\LegacyMigration;
use Carbon\Pay\View\Template;
use Carbon\Pay\Support\Format;

/**
 * Settings-page panel to move the store's GSMPay orders to Carbon, or back. Shown only when there are any.
 */
final class LegacyOrders
{
    public const ACTION = 'carbon_pay_legacy_orders';

    public function register(): void
    {
        add_action('admin_post_' . self::ACTION, [$this, 'handle']);
    }

    public function handle(): void
    {
        check_admin_referer(self::ACTION);
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Sorry, you are not allowed to access this page.'), 403);
        }

        $job = isset($_GET['job']) ? sanitize_key(wp_unslash($_GET['job'])) : '';
        if (in_array($job, [LegacyMigration::MIGRATE, LegacyMigration::ROLLBACK], true) && LegacyMigration::runningJob() === '') {
            LegacyMigration::start($job);
        }

        wp_safe_redirect(SettingsPage::url());
        exit;
    }

    public static function render(): string
    {
        $legacy = LegacyMigration::count(LegacyMigration::MIGRATE);
        $migrated = LegacyMigration::count(LegacyMigration::ROLLBACK);
        $running = LegacyMigration::runningJob();
        if ($legacy === 0 && $migrated === 0 && $running === '') {
            return '';
        }

        return Template::render('admin/legacy-orders', [
            'legacy' => $legacy,
            'legacy_label' => Format::number($legacy),
            'migrated' => $migrated,
            'migrated_label' => Format::number($migrated),
            'running' => $running !== '',
            'migrate_url' => self::jobUrl(LegacyMigration::MIGRATE),
            'rollback_url' => self::jobUrl(LegacyMigration::ROLLBACK),
        ]);
    }

    private static function jobUrl(string $job): string
    {
        return wp_nonce_url(add_query_arg(['action' => self::ACTION, 'job' => $job], admin_url('admin-post.php')), self::ACTION);
    }
}
