=== Carbon Pay for WooCommerce ===
Contributors: carbonir
Tags: woocommerce, payment gateway, iran, bnpl, carbon
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.3-alpha.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept payments with Carbon purchasing power (cash, gold and silver) and credit aggregation: several credit services in one purchase.

== Description ==

Carbon Pay connects your WooCommerce store to the Carbon payment gateway (CPG). Your customers pay in two ways, or both at once, and you are settled immediately:

* **Purchasing power (قدرت خرید):** cash, and gold and silver holdings, spent directly at checkout.
* **Credit aggregation (تجمیع اعتبار):** credit and instalments from several credit services, combined in one purchase.

The plugin supports:

* Classic and block checkout
* HPOS (High-Performance Order Storage) compatible
* Sales reports, and a background check that finds payments whose return to the store was lost
* Persian (fa_IR) interface, designed for right-to-left stores

= Requirements =

* WooCommerce 8.9 or later (tested up to 11.4)
* Store currency Iranian Rial (IRR), Toman (IRT), thousand Rial (IRHR) or thousand Toman (IRHT). The gateway hides itself for other currencies.
* An active gateway in the Carbon panel (https://my.carbon.ir), with your server's IP address whitelisted

== External services ==

This plugin connects to the Carbon payment gateway API, operated by Carbon (https://carbon.ir), to create and verify payments. Without it the plugin cannot take payments.

* **When:** when a customer places an order with Carbon Pay, when the customer returns from the Carbon payment page (or Carbon notifies your store), when the store re-checks a payment, when a shop manager presses «بررسی با کربن» in the Carbon report, and every five minutes in the background for recent unpaid Carbon orders that reached the payment page (turn this off with the `carbon_pay_auto_reconcile` filter).
* **Where:** `https://api.carbon.ir`. The customer is then redirected to Carbon's hosted payment page.
* **What is sent:** your merchant code; the order number, date and total; the order's line items, fees and shipping (name, quantity, price, discount, tax); your store's return URL; and the customer's first name, last name, mobile number and national ID code, which Carbon requires to identify the payer. Verification requests send the payment token, the order number and the amount.

* **Terms of use:** https://carbon.ir/fa/terms-and-conditions
* **Privacy policy:** https://carbon.ir/fa/terms-and-conditions#art8 (article 8, privacy and data security)

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Go to WooCommerce › Settings › Payments and open "Carbon Pay".
3. Enter your merchant code.
4. Register the return URL shown below the settings, and your server's outgoing IP, in the Carbon panel.

Step-by-step guide in Persian: https://carbon.ir/blog/woocommerce-carbon-pay-plugin-setup/

== Frequently Asked Questions ==

= Why doesn't Carbon Pay appear at checkout? =

The gateway is only shown when it is enabled, a merchant code is set, and the store currency is IRR, IRT, IRHR or IRHT.

= Customers see "Could not connect to Carbon". =

Usually the merchant code is wrong or your server's IP is not whitelisted in the Carbon panel. The details are logged under WooCommerce › Status › Logs, source `carbon-pay`.

= How do I test before going live? =

Place a small order with Carbon Pay. Developers can point the plugin at another Carbon API with the `carbon_pay_api_base` filter.

= Can I change the payment method's title or description? =

No. Customers see the same Carbon name and copy in every store, so the title and description are fixed.

= Can I refund a Carbon order from WooCommerce? =

No. Refunds are handled with Carbon directly. WooCommerce can still record a manual refund on the order.

== Credits ==

* Vazirmatn font by Saber Rastikerdar and contributors, SIL Open Font License 1.1.
* Phosphor Icons, MIT License.

== Screenshots ==

1. Carbon Pay at checkout: the customer's Carbon purchasing power (cash, gold and silver, crypto) and credit aggregation.
2. Hand-off to the Carbon payment page, with a short countdown and a button to continue.
3. Payment result: paid, with the Carbon reference.
4. Payment result: status unknown, with a safe "check again" action that never invites a double charge.
5. Gateway settings with the return URL and the connection check.
6. The Carbon Pay box on the order screen.
7. Carbon report: sales, payment outcomes and the payment funnel for the last 7, 30 or 90 days, or 12 months.
8. Carbon report: unpaid orders to check with Carbon, and the connection status.
9. Carbon in the last 7 days, on the WordPress dashboard.

== Changelog ==

= 1.1.3-alpha.1 =
* New: «نمایش IP سرور» (Show server IP) in the gateway settings fetches the server's outgoing IP from ip.carbon.ir only when clicked, with a copy button.

= 1.1.2 =
* Changed: the payment method has a new name at checkout, in WooCommerce › Settings › Payments and on new orders: «کربن — درگاه یکپارچه پرداخت اقساطی» (Carbon, unified instalment payment gateway). Existing orders keep the old name.

= 1.1.1 =
* New: the checkout and settings now present credit aggregation (تجمیع اعتبار) next to purchasing power.
* Fixed: the "Guide" button in the settings opens the setup guide, and the panel button opens the Carbon panel.
* Fixed: the "Manage" button of Carbon in WooCommerce › Settings › Payments no longer sticks to the title in right-to-left stores.
* Changed: clearer texts in the settings and the connection check.

= 1.1.0 =
* Important for stores priced in thousand Rial (IRHR) or thousand Toman (IRHT): 1.0.0 sent a tenth of the price to Carbon. The full amount is sent now. Payments started with the old amount are put on hold for you to review.
* Security: a return link without the order key no longer opens the private order page.
* Fixed: item amounts now add up exactly to the order total, including discounts that do not divide evenly and negative fees.
* Fixed: customers can pay from the emailed "pay for order" link.
* Fixed: in block checkout, the mobile and national code fields appear only when Carbon is selected.
* Fixed: a paid order no longer stays unpaid when the return to the store is lost. Unpaid orders are checked every five minutes, and Carbon is told to retry when the result is not final.
* Fixed: a payment whose amount no longer matches the order is put on hold instead of completing it.
* New: Carbon report with sales, payment outcomes, connection status, CSV export and a list of orders to check.
* New: the national code is masked on the order screen. Shop managers can reveal it.
* Changed: activating or updating the plugin no longer changes older orders.

= 1.0.0 =
* First public release.
* Pay with Carbon purchasing power: cash, gold and silver holdings, credit and instalments.
* Classic and block checkout, HPOS compatible.
* Clear result pages for every payment outcome: paid, pending, status unknown, cancelled, expired and failed.
* Connection check in the settings for the merchant code and the server IP whitelist.

== Upgrade Notice ==

= 1.1.3-alpha.1 =
Alpha test build: adds a manual server IP lookup button to the gateway settings.

= 1.1.2 =
New payment method name at checkout and in the payments list. Nothing to set up.

= 1.1.1 =
Texts for credit aggregation, working guide and panel links, and a tidier row in the payments list.

= 1.1.0 =
Security and payment fixes; update soon. If your store currency is thousand Rial or thousand Toman, stop taking Carbon payments until you have updated.

= 1.0.0 =
First public release.
