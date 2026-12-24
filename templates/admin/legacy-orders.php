<?php
/**
 * Moving GSMPay orders to Carbon and back (settings page). Links, not a form: this sits inside
 * WooCommerce's settings form.
 *
 * @var int    $legacy
 * @var string $legacy_label
 * @var int    $migrated
 * @var string $migrated_label
 * @var bool   $running
 * @var string $migrate_url
 * @var string $rollback_url
 */
defined('ABSPATH') || exit;
?>
<div class="carbon-pay cp-settings">
    <section class="cp-panel" aria-labelledby="cp-legacy-h">
        <h3 class="cp-section-title" id="cp-legacy-h">سفارش‌های قدیمی جی‌اس‌ام پی</h3>
        <?php if ($running) : ?>
            <p class="cp-row__sub">تغییر سفارش‌ها در پس‌زمینه در حال انجام است. برای دیدن نتیجه، کمی بعد این صفحه را دوباره باز کنید.</p>
        <?php else : ?>
            <?php if ($legacy > 0) : ?>
                <p class="cp-row__sub"><?php echo esc_html($legacy_label); ?> سفارش با روش پرداخت جی‌اس‌ام پی ثبت شده است. انتقال اختیاری است: روش و عنوان پرداخت این سفارش‌ها به کربن تغییر می‌کند و بعداً می‌توانید آن را برگردانید. پیش از انتقال از پایگاه داده نسخه پشتیبان بگیرید.</p>
                <p><a class="cp-btn cp-btn--outline cp-btn--sm" href="<?php echo esc_url($migrate_url); ?>">انتقال <?php echo esc_html($legacy_label); ?> سفارش به کربن</a></p>
            <?php endif; ?>
            <?php if ($migrated > 0) : ?>
                <p class="cp-row__sub"><?php echo esc_html($migrated_label); ?> سفارش از جی‌اس‌ام پی به کربن منتقل شده است.</p>
                <p><a class="cp-btn cp-btn--outline cp-btn--sm" href="<?php echo esc_url($rollback_url); ?>">بازگرداندن <?php echo esc_html($migrated_label); ?> سفارش به جی‌اس‌ام پی</a></p>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>
