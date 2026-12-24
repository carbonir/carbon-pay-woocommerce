# Architecture

## Payment flow

```
checkout ──process_payment()──► POST /v1/cpg/payments ──► order-pay handoff ──► hosted Carbon page
   ▲  validation / Carbon errors shown inline                                         │
   │                                                                                   ▼
   └──── pay again ◄── status block ◄── verify ◄── GET /wc-api/wc_carbon_pay/?wc_order&key&status&token
                                         ▲
                     carbon-service orders:webhook (same URL, server to server → JSON)
```

- **Create** (`Gateway::process_payment` → `PaymentStarter`): validates mobile, national code and Persian billing names the same way carbon-service does, then creates the Carbon payment. Errors come back to the checkout. A fresh token is reused when the handoff page is reloaded.
- **Return** (`ReturnHandler` + `ReturnResolver`): the outcome comes **from verify only**. `?status=` is used to tell "still verifying" from "cancelled", never to decide paid vs. not paid (backend issue #8 sends `failed` for bank-paid orders).
- **Failures** set the order to **failed**, never cancelled, so a late webhook or "pay again" can still complete it (backend issue #9).
- **Webhook**: requests without `Accept: text/html` get a JSON response instead of a redirect, and no session notices.
- **Screens** (design «Carbon WooCommerce Gateway»): checkout option 2a (label `checkout/label.php`, chips `partials/power-sources.php`, mirrored in `checkout-blocks.js`), hand-off 1d (`checkout/handoff.php`, 3-second countdown), result cards 1f–1l (`order/status.php`, copy in `StatusView::variant()`). Browser returns add no WooCommerce notice, because the card already says it; only a callback for an unknown order adds one (on the checkout page).
- **Pay again** goes to the order-pay receipt step, which starts a fresh Carbon payment (`Handoff::prepare`); «روش پرداخت دیگر» goes to WooCommerce's pay-for-order form.
- **No refunds**: the gateway supports `products` only, so WooCommerce offers just «بازپرداخت دستی» and never calls Carbon. The plugin does not use `POST /v1/cpg/payments/reverse`. Orders refunded through Carbon by pre-1.0 builds keep `carbon_status = refund` and show as refunded in the metabox.
- **Amounts** are sent to Carbon in Rial; `Support\Money` converts from the store currency and rounds: IRR ×1, IRT ×10, IRHR («هزار ریال») ×1 000, IRHT («هزار تومان») ×10 000. 1.0.0 used ×100 and ×1 000 for the last two; see Amounts and permissions.

### API error kinds

`Api\ApiException` maps every Carbon response to a kind, and `Payment\ErrorPresenter` decides who sees it:

On payment creation, only `validation` errors reach the payer, as specific messages: Shahkar mismatch and inquiry outage (on `national_code`), minimum amount (`invoice_amount`), non-Persian names (`payer_first_name` / `payer_last_name`). Every other kind (`network`, `merchant`, `ip`, `gateway_inactive`, `not_allowed`, `rate_limited`, `server`, `malformed`, …) shows the generic «ارتباط با کربن برقرار نشد.». Every create-payment failure, validation included, is logged with source `carbon-pay`.

## Amounts and permissions

- **Amount sent**: `carbon_token_amounts` keeps the Rial amount each token was created with. Verify is asked with that amount, and its answer must name the same token and amount. If it is paid but the order now costs something else, the order goes **on hold** for a person (`carbon_payment_status = review`). Tokens from 1.0.0 have no recorded amount; `Money::toRialAs10()` recomputes what 1.0.0 sent, a tenth of the price for IRHR and IRHT.
- **Order key**: a callback with a known token but no key (GSMPay's) is still verified, but the browser is sent to the shop page with a neutral notice. The order page needs the key or the logged-in owner. A wrong key is refused.
- **Server callbacks** get 200 for a final result, 503 while there is none (so the sender retries) and 404 for an unknown order.
- **Concurrency**: callback, manual check and background check take one MySQL lock per order (`OrderLock`) and reload the order before deciding.

## Reports and reconciliation

The merchant-code API has no reporting endpoint (only create, verify, reverse; carbon-service's `/v1/merchant/orders/stats` needs a merchant user's Passport token). So reports are built from WooCommerce orders and the Carbon meta the plugin writes, and Carbon itself is asked only through verify.

```
WcOrderSource (wc_get_orders, all gateways, paged) ─► ReportRow[] ─► CarbonReport::build() (pure) ─► Reports (transient per range,
                                                                                                        flushed on any order status change)
CarbonApi::call ─ do_action('carbon_pay_api_request', path, error kind|null, ms, token) ─► ApiHealth (option, per day)
ReportsPage (WooCommerce › گزارش کربن)  ── window.carbonPayReport ─► assets/js/reports.js (SVG charts)
     └─ admin-ajax carbon_pay_reconcile ─► Reconciler ─► verify every token, newest first ─► ReturnHandler::apply(PAID)
AutoReconcile (WP-Cron, 5 min) ─────────────────────────┘
```

- **Revenue** counts paid Carbon orders (processing / completed), bucketed by creation day in the site time zone, like WooCommerce Analytics. Refunded orders are excluded and shown separately.
- **Success rate** = paid ÷ orders that reached Carbon (a token was issued). **Time to pay** = `carbon_verified_at − carbon_token_created_at` of the paying attempt.
- **Needs attention**: Carbon orders, pending or failed, with at least one token. **Reconciler** never marks anything failed; only a definite "not paid" stores `carbon_reconciled_at`, so after an API error the next run asks again. **AutoReconcile** runs every 5 minutes, because Carbon returns the money of a payment nobody verifies (designed for a 60-minute limit; confirm `CARBON_GATEWAY_OFFLINE_TIMEOUT` in production). It checks an order once its token is 5 minutes old (the payer may still be on Carbon's page) and stops after one definite answer given an hour or more after the token was created.
- **API health** ignores «بررسی اتصال» probes (`ConnectionCheck::PROBE_TOKEN`). Kept for 400 days in `carbon_pay_api_health` (not autoloaded).
- The submenu hook suffix comes from `add_submenu_page()`; never hard-code `woocommerce_page_…`: WordPress builds it from the translated menu title.

## Code layout

```
carbon-pay-woocommerce.php   bootstrap + autoloader
src/
  Plugin.php    hook wiring, callback URL, server IP, logging
  Settings.php  GatewayId.php  Assets.php
  Api/          CarbonApi (create / verify), WpHttpClient, Response, ApiException (error kinds)
  Payment/      PaymentRequestBuilder, PaymentStarter, ReturnResolver/Handler/Outcome/Response,
                ErrorPresenter, PayerError, Reconciler, AutoReconcile (WP-Cron), TokenVerifier (verify + amount check), OrderLock
  Checkout/     PayerDetails (normalise + validate payer identity)
  Gateway/      Gateway (WC_Payment_Gateway)
  Blocks/       BlocksSupport (block checkout)
  Frontend/     Handoff (order-pay), StatusView (thank-you / view-order)
  Admin/        SettingsPage, OrderScreen (payer details, «پرداخت کربن» metabox), ConnectionCheck,
                LegacyOrders (GSMPay order migration panel),
                ReportsPage («گزارش کربن», reconcile AJAX, CSV export), DashboardWidget
  Report/       ReportRow, Period, CarbonReport (pure aggregation), ReportFormat, ApiHealth, WcOrderSource, Reports (cache)
  Currency/     Currencies (IRHR / IRHT registration)
  Order/        OrderMeta (meta keys)
  Migration/    LegacyMigration (GSMPay → Carbon)
  Support/      PersianText, Validation, Money, Format
  View/         Template (theme-overridable renderer)
templates/      markup from the «Carbon WooCommerce Gateway» design (override under {theme}/carbon-pay/)
assets/         carbon-pay.css (only shipped stylesheet), fonts, logos, Phosphor subset, js/
tests/          Unit/ (PHPUnit), js/ (node:test), Stubs/ (WooCommerce stand-ins), integration/ (Podman smoke test)
bin/            build-zip.sh, build-icons.mjs, preview.php; not shipped
```

## Hooks

| Filter | Default | Use |
|---|---|---|
| `carbon_pay_api_base` | `https://api.carbon.ir` | Point at `stage-api.carbon.ir`, `dev-api.carbon.ir` or a local carbon-service. There is no environment setting. |
| `carbon_pay_token_ttl` | `1200` | Must match `CARBON_GATEWAY_ONLINE_TIMEOUT` (seconds) |
| `carbon_pay_http_client` | `WpHttpClient` | Inject an `Api\HttpClient` |
| `carbon_pay_settings_links` | carbon.ir | Merchant-panel and docs URLs in the settings header |
| `carbon_pay_form_fields` | enabled, merchant code | Gateway settings fields. The title is fixed (`Settings::TITLE`) even if a field is added. |
| `carbon_pay_auto_reconcile` | `true` | `false` stops the background «بررسی با کربن» of recent unpaid Carbon orders |
| `carbon_pay_api_request` (action) | | Fired after every Carbon API call with `(path, error kind or null, ms, token)`; feeds the API health report |
| `carbon_pay_identity_capability` | `manage_woocommerce` | Capability to reveal the payer's full national code on the order screen |
| `carbon_pay_icon` | `assets/logos/carbon-pay-icon.svg` | Gateway icon in wp-admin. The storefront shows the designed label (`templates/checkout/label.php`) instead. |

## Known limitations

- WP-Cron runs only when the site gets visits. A quiet store should call `wp-cron.php` from a system cron every five minutes.
- Item rows sent to Carbon can be more than the order's lines: a total that does not divide by the quantity is split into rows of the same product with prices one Rial apart, so the rows add up to `invoice_amount` exactly (`PaymentRequestBuilder`).
- `woocommerce_receipt_*` runs after headers are sent, so the handoff uses JS + `<noscript>` meta refresh instead of a server redirect.
- Fonts (Vazirmatn variable, Phosphor woff2) are shipped whole and load only on checkout, order and settings pages. Vazirmatn has no Persian-digit variant, so amounts are converted to Persian digits in PHP (`Support\Format`).
