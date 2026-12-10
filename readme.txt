=== CHIP Woo Convert Currency ===
Contributors: chipasia
Tags: chip
Requires at least: 6.3
Tested up to: 7.2
Stable tag: 1.3.6
Requires PHP: 7.4
License: GPLv3
License URI: http://www.gnu.org/licenses/gpl-3.0.html

Convert unsupported currency to MYR for CHIP for WooCommerce.

== Description ==
Convert unsupported currency to MYR for CHIP for WooCommerce.

== Screenshots ==
* N/A

== Changelog ==

= 1.3.6 2026-12-10 =
* Fixed - Saving the settings now clears the cached exchange rate for every currency, not only the store currency, so a new rate is used immediately for shoppers paying in another currency.
* Fixed - A failed rate lookup is remembered for a minute instead of being retried by every checkout, so a provider outage no longer adds a request timeout to each order. Checkout still refuses to convert rather than charging a wrong amount, and saving the settings clears the mark.
* Fixed - The fixed rate is validated when it is saved: an empty, zero, negative or non-numeric value is reported in the settings screen and the previous rate is kept, instead of being stored and first seen by the buyer at checkout.

= 1.3.5 2026-12-10 =
* Fixed - An order re-priced after the payment page was opened no longer completes at the older, lower amount: a converted payment is only confirmed while the order still totals what the payment was created for, so a re-priced order stays on hold for review instead of completing.
* Fixed - The purchase total is now converted with the same exchange rate as the order total, so a flow that charges that field is no longer billed the source-currency figure as ringgit.
* Fixed - A subscription's payment-method change is no longer treated as a converted order, so it does not record an amount that can never be confirmed.
* Changed - A zero-amount purchase (free trial, saved-card verification) records nothing to confirm, instead of an entry that can never match.
* Fixed - The repository no longer ships a `vendor` symlink, so `composer install`, `phpunit` and `phpcs` work on a fresh checkout, and `.gitignore` now matches that path whether it is a directory or a link.

= 1.3.4 2026-12-10 =
* Fixed - Converted orders now complete instead of being left on hold when CHIP for WooCommerce 2.2.3 or later is installed: the converted amount and currency are recorded on the order and confirmed when the payment callback arrives.
* Fixed - An empty or invalid fixed rate no longer converts every price to RM 0.00; checkout reports an error instead of taking a zero payment.
* Fixed - The exchange rate is fetched for the currency being charged, and cached per currency, instead of always using the store currency's rate for every currency.
* Fixed - The fixed charge is applied once to the order total instead of once per line item and per unit, and a zero amount (free trial, saved-card verification) stays zero.
* Fixed - Amounts are sent to the gateway as integer cents instead of floats.
* Fixed - Fixed Rate is available on stores whose currency is not MYR, and refuses a currency the store does not use instead of applying the wrong rate.
* Fixed - A conversion failure is logged before checkout reports it, so a subscription renewal that stops can be diagnosed.

[See changelog for all versions](https://raw.githubusercontent.com/CHIPAsia/chip-woocommerce-convert-currency/main/changelog.txt).

== Installation ==

= Minimum Requirements =

* PHP 7.4 or greater is required (PHP 8.0 or greater is recommended)
* MySQL 5.6 or greater, OR MariaDB version 10.1 or greater, is required

= Automatic installation =

Automatic installation is the easiest option -- WordPress will handle the file transfer, and you won’t need to leave your web browser. To do an automatic install of WooCommerce, log in to your WordPress dashboard, navigate to the Plugins menu, and click “Add New.”

In the search field type “CHIP Woo Convert Currency,” then click “Search Plugins.” Once you’ve found us,  you can view details about it such as the point release, rating, and description. Most importantly of course, you can install it by clicking! Click “Install Now,” and WordPress will take it from there.

= Manual installation =

Manual installation method requires downloading the CHIP Woo Convert Currency plugin and uploading it to your web server via your favorite FTP application. The WordPress codex contains [instructions on how to do this here](https://wordpress.org/support/article/managing-plugins/#manual-plugin-installation).

= Updating =

Automatic updates should work smoothly, but we still recommend you back up your site.

== Frequently Asked Questions ==

= Who is the API Provider? =

There are 2 API providers. First is Bank Negara Malaysia (default API) and the second is from OpenExchangeRate.

== Links ==

[CHIP Website](https://www.chip-in.asia)

[Terms of Service](https://www.chip-in.asia/terms-of-service)

[Privacy Policy](https://www.chip-in.asia/privacy-policy)

[CHIP Merchants & DEV Community](https://www.facebook.com/groups/3210496372558088)
