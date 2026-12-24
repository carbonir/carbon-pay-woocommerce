# Migration from GSMPay

Carbon Pay replaces `gsmpay-woocommerce` 1.x. Activate Carbon Pay, then deactivate GSMPay. `LegacyMigration` copies the **settings** on the first request after activation. **Orders** are changed only when the merchant starts it from the panel under the gateway settings (1.0.0 did it automatically). Nothing depends on migrating them: callbacks, the order screen, reports and the background check read GSMPay orders as they are.

| GSMPay 1.x | Carbon Pay |
|---|---|
| option `woocommerce_WC_GSMPay_settings` | `woocommerce_WC_Carbon_Pay_settings`: enabled + merchant code copied |
| order payment method `WC_GSMPay` | on request: `WC_Carbon_Pay`, in batches of 50 via Action Scheduler; the previous title is kept in `carbon_migrated_from_title` |
| order meta `gsmpay_token` | on request: `carbon_token` (+ `carbon_tokens`) |
| callback `?wc-api=WC_GSMPay` | still answered (while the old plugin is inactive), so in-flight payments complete |
| block fields `gsmpay/mobile`, `gsmpay/national_code` | fields inside the Carbon payment option (1.0.0's `carbon/mobile` and `carbon/national_code` are still read from older orders) |

Upgrading from a pre-1.0 Carbon Pay build drops the `title`, `description` and `environment` keys from `woocommerce_WC_Carbon_Pay_settings`: the title is fixed and the plugin always uses `api.carbon.ir`.

The panel shows how many orders will change and offers a rollback, which restores the payment method and title. Orders 1.0.0 migrated have no recorded title and are not part of a rollback. Legacy options and meta are never deleted. Take a database backup first. While both plugins are active, an admin notice asks you to deactivate the old one.

## Checking a migration

- **ووکامرس › وضعیت › کارهای زمان‌بندی‌شده**: the `carbon_pay_migrate_orders` actions should all be complete. One queued by 1.0.0 does nothing.
- Migrated orders show «کربن» as the payment method and keep their token in the «پرداخت کربن» metabox.
- The integration smoke test (`tests/integration/run.sh`) starts from a GSMPay installation and checks all of the above.
