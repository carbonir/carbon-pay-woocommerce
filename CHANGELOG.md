# Changelog

## 1.1.3-alpha.1

### Added
- «نمایش IP سرور» in the gateway settings: requests `ip.carbon.ir` from the WordPress server and shows its outgoing IP with a copy button. The request runs only when the button is clicked.

## 1.1.2

### Changed
- The payment method is now «کربن — درگاه یکپارچه پرداخت اقساطی», and its checkout label «کربن | درگاه یکپارچه پرداخت اقساطی». Existing orders keep the title they were placed with.

## 1.1.1

### Added
- Credit aggregation (تجمیع اعتبار) next to purchasing power: payment method title and label, checkout chips with a one-line explanation, settings header and order box.

### Fixed
- «راهنما» in the settings opens the setup guide on carbon.ir/blog, and the panel button opens `my.carbon.ir`.
- WooCommerce › Settings › Payments: «مدیریت» sat against Carbon's title in RTL, because WooCommerce's stylesheet flips those margins twice. The rule covers Carbon's row only.

### Changed
- «پنل پذیرندگی» is now «پنل کاربری», and the connection check text is shorter.

## 1.1.0

Fixes the issues of a merchant's review of 1.0.0.

### Fixed
- **IRHR / IRHT stores were charged a tenth of the price.** The factors are ×1,000 and ×10,000 Rial. A payment started by 1.0.0 with the old amount puts the order on hold instead of completing it.
- **Private order page.** A return without the order key was redirected to the order-received URL, key included. It now goes to the shop page; the payment is still verified. (security)
- Items add up to `invoice_amount` exactly: totals that do not divide by the quantity are split into rows, negative fees become discounts, any other difference gets its own row.
- Paying from the order-pay link failed because billing names were expected in the form. They are read from the order.
- Block checkout: mobile and national code are inside the Carbon option, not in the contact section of every order.
- Verify is asked with the amount the token was created with, and its answer must match the token and amount. A paid amount that differs from the order total goes on hold for review. A changed total no longer reuses the old payment.
- Server callbacks get 503 while there is no final result, and 404 for an unknown order, instead of always 200.
- A lock per order keeps the browser return, the server callback and the background check from completing an order twice.
- The «وضعیت نامشخص» card no longer offers to pay again.

### Changed
- Activating or updating the plugin no longer changes older orders; a job 1.0.0 left queued is cancelled.
- The payer's national code is masked on the order screen; `carbon_pay_identity_capability` decides who can reveal it.
- The order screen shows the amount sent to Carbon and the last check.

### Reports («گزارش کربن», WooCommerce › گزارش کربن)
- KPI tiles for 7 / 30 / 90 days or 12 months, each compared with the period before: Carbon revenue, paid orders, payment success rate, average order, Carbon's share of store revenue and median time to pay.
- Charts (dependency-free SVG, Persian calendar): daily revenue (Carbon against other payment methods), payment outcomes, checkout funnel (chose Carbon → reached Carbon → paid), paid and failed per day, time to pay, hour of day and attempts to pay.
- Carbon API health: calls, error rate, average latency and errors by kind, counted per day without storing request data.
- Recent Carbon orders, and CSV export of the range (formula-safe, no payer identity).
- WordPress dashboard widget «کربن در ۷ روز گذشته» with a sales sparkline.

### Reconciliation
- Orders to check are listed with the time and result of the last check.
- «بررسی با کربن» on unpaid orders that reached Carbon (one by one or all at once): asks Carbon's verify API about every token the order has and completes the order when Carbon reports it paid, so a lost callback or webhook no longer leaves a paid order unpaid. A "not paid" answer changes nothing.
- A WP-Cron job does the same every five minutes for recent Carbon orders (`carbon_pay_auto_reconcile` filter to turn it off). Cleared on deactivation.

## 1.0.0

First public release.

### Payments
- Pay with Carbon purchasing power (cash, gold and silver, crypto, credit and instalments) through the Carbon CPG API (`/v1/cpg/payments`, `/verify`).
- Classic and block checkout; HPOS compatible. The block checkout place-order button reads «پرداخت با کربن».
- The payment result comes from verify only. A `?status=failed` query never cancels an order the bank has paid.
- Failed payments set the order to `failed` and keep it payable. Result cards cover paid, pending (re-checked automatically), status unknown («بررسی دوباره»), cancelled, expired (20-minute token) and failed.
- Server-to-server callbacks get a JSON 200 with no redirect and no session notices.
- Payer errors (Shahkar mismatch, inquiry outage, minimum amount, name script) are shown next to the field. Merchant-side errors (merchant code, IP whitelist, inactive gateway) are hidden from payers and logged under source `carbon-pay`.
- Payment tokens are reused when the hand-off page reloads, and every token issued for an order is accepted on callback.
- Refunds are not sent to Carbon. WooCommerce can still record a manual refund.

### Admin
- Settings: on/off switch and merchant code. The title and description are fixed Carbon copy, and the plugin always uses `api.carbon.ir` (developers can change it with the `carbon_pay_api_base` filter).
- «بررسی اتصال» checks the merchant code as typed against Carbon and reports whether the code is accepted, the gateway is inactive, the server IP is not whitelisted, or Carbon is unreachable. Nothing is created at Carbon.
- The settings show the return URL to register in the Carbon merchant panel.
- A «پرداخت کربن» box on the order screen shows the payer details, the payment status and the Carbon reference.

### Design
- One scoped stylesheet (`.carbon-pay`, no `!important`) that works on light and dark storefronts and right-to-left themes.
- Bundled, GPL-compatible assets: Vazirmatn font (SIL OFL 1.1) and a Phosphor Icons subset (MIT). No CDN.

### Quality
- PHPUnit on PHP 7.4, 8.3 and 8.5, node:test for the scripts, and a WordPress + WooCommerce integration smoke test (`tests/integration/run.sh`).
