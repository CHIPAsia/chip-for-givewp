=== CHIP for GiveWP ===
Contributors: chipasia, wanzulnet, awisqirani
Tags: chip
Requires at least: 6.3
Tested up to: 7.2
Stable tag: 1.4.4
Requires PHP: 7.4
License: GPLv3
License URI: http://www.gnu.org/licenses/gpl-3.0.html

CHIP - Better Payment & Business Solutions. Securely accept payment with CHIP for GiveWP.

== Description ==

This is an official CHIP plugin for GiveWP.

CHIP is a comprehensive Digital Finance Platform specifically designed to support and empower Micro, Small and Medium Enterprises (MSMEs). We provide a suite of solutions encompassing payment collection, expense management, risk mitigation, and treasury management.

Our aim is to help businesses streamline their financial processes, reduce
operational complexity, and drive growth.

With CHIP, you gain a financial partner committed to simplifying, digitizing, and enhancing your financial operations for ultimate success.

This plugin will enable your GiveWP site to be integrated with CHIP as documented in the [API Documentation](https://docs.chip-in.asia).

== Screenshots ==
* Fill up the form with Brand ID and Secret Key. Tick Enable API and Save changes to activate.
* Optionally, you may set the Brand ID and Secret Key on form basis.
* Donation page. Optionally, the billing fields can be disabled.
* Donation confirmation.
* Give donation page list.

== Changelog ==

= 1.4.4 - 2026-12-13 =
* Security - A cancel link now carries a signature bound to its own donation, so the publicly known redirect passphrase can no longer cancel another donor's donation. A cancel link created before this update is answered with a 403 and the donation is left untouched; the donor starts the donation again.
* Security - A callback or redirect can no longer change a donation that does not belong to this gateway: the gateway is resolved before any status is written, and a request for another gateway is answered with a 403.
* Security - The refund button now records the refund and refuses a second refund of the same donation, including two requests that arrive at the same time; it also checks the gateway and the stored transaction before calling CHIP.
* Security - Uninstalling removes both secret keys and the per-form overrides, including the copies GiveWP 4.x keeps in its own form-meta table, together with the cached public keys.
* Security - CHIP is no longer offered on a donation form where the merchant disabled it, and a hand-made checkout request cannot create a CHIP payment for that form.
* Changed - The secret keys are now stored encrypted when the site runs GiveWP 4.21.0.1 or newer, which removes them from the core settings export and from a readable database copy. Define GIVE_ENCRYPTION_KEY in wp-config.php to keep them readable across a host move or a salt change; if they cannot be decrypted the gateway is not offered and an administrator is told which screen to enter them on.
* Fixed - Log entries that were written with a donation id went to an existing log row instead of a new one, so some entries never appeared under Tools, Logs.
* Changed - Declared support for WordPress 7.2.

[See changelog for all versions](https://github.com/CHIPAsia/chip-for-givewp/releases).

== Installation ==

= Demo =

[Test with WordPress](https://tastewp.com/new/?pre-installed-plugin-slug=chip-for-givewp&pre-installed-plugin-slug=give&redirect=plugins.php&ni=true)

= Minimum Requirements =

* WordPress 6.3 or greater

= Automatic installation =

Automatic installation is the easiest option as WordPress handles the file transfers itself and you don’t need to leave your web browser. To do an automatic install of CHIP for GiveWP, log in to your WordPress dashboard, navigate to the Plugins menu and click Add New.

In the search field type "CHIP for GiveWP" and click Search Plugins. Once you’ve found our plugin you can view details about it such as the point release, rating and description. Most importantly of course, you can install it by simply clicking “Install Now”.

= Manual installation =

The manual installation method involves downloading our plugin and uploading it to your webserver via your favorite FTP application. The
WordPress codex contains [instructions on how to do this here](http://codex.wordpress.org/Managing_Plugins#Manual_Plugin_Installation).

= Updating =

Automatic updates should work like a charm; as always though, ensure you backup your site just in case.

== Frequently Asked Questions ==

= Where is the Brand ID and Secret Key located? =

Both are in the CHIP merchant portal at [portal.chip-in.asia](https://portal.chip-in.asia). Your Secret Key is under Developers > API Keys, and your Brand ID is under Developers > Brands. Test mode and live mode use separate keys.

= How do I connect the plugin to my CHIP account? =

Open the GiveWP settings, go to Payment Gateways, enable CHIP, then open the CHIP section and enter your Brand ID and Secret Key. Save the settings. The CHIP option then appears at checkout.

Each donation form can use the global settings or its own credentials: open the form editor and use the CHIP tab. Choose Global Option to follow the settings above, Customize to enter different credentials for that form, or Disable to remove CHIP from that form only.

= What currencies are supported? =

MYR (Malaysian Ringgit) only. A donation in any other currency is not sent to CHIP: the donor is returned to the form and the reason is written to the GiveWP logs.

= Which payment methods can donors choose? =

Every method that is enabled for your brand on the CHIP payment page, for example FPX, cards (Visa, Mastercard, Maestro), DuitNow QR, Apple Pay, Google Pay, ShopeePay, Touch 'n Go, GrabPay, Maybank QR, Atome and Stablecoin.

To limit the list, tick the methods you want in Payment Method Whitelist in the CHIP settings. Leave every box unticked to offer all methods enabled on your brand. Methods that your brand has not enabled, or that do not support the donation amount, are not shown to the donor.

= Does this plugin work with GiveWP 3.0 donation forms? =

Yes. The plugin registers both the legacy gateway, used by forms created before GiveWP 3.0, and the gateway for the GiveWP 3.x Visual Form Builder, so existing and new forms can both accept CHIP.

= Does CHIP for GiveWP support recurring donations? =

No. The plugin processes one-time donations only. Recurring Donations needs a gateway that can store a payment method and charge it again later; CHIP for GiveWP does not create or charge recurring payments.

= Is card data stored on my site? =

No. The donor is redirected to CHIP's payment page to enter their details, so card data never reaches your WordPress database.

= Do I need to set a webhook URL or a public key? =

No. Every donation tells CHIP where to send the success callback, and the plugin fetches CHIP's public key automatically to verify the X-Signature header of each callback. There is no webhook URL to configure in the CHIP dashboard.

Your site must be reachable from the internet for callbacks to arrive. A donation is also updated when the donor is redirected back to the site after paying, which covers the case where a callback could not be delivered.

= Why is a donation still marked Pending? =

A CHIP donation is created as Pending and becomes Complete only after CHIP confirms the payment: from the success callback to your site, or when the donor returns to the site after paying. A donation that stays Pending means neither of those reached the site.

Check the following:

* GiveWP > Tools > Logs, source "CHIP for GiveWP version ...", for the callback and API result for that donation.
* The site is reachable from the internet. A site behind HTTP authentication, a maintenance mode or a firewall that blocks the callback cannot confirm the payment.
* The donation total matches the amount recorded by CHIP. A mismatch is logged and the donation status is not changed.
* The payment is shown as paid in your CHIP dashboard.

= How do I refund a donation? =

Open the donation in GiveWP and click Refund on the donation details page. The full amount is refunded through CHIP and the donation status becomes Refunded. Only completed donations that have a CHIP transaction ID can be refunded.

To disable the refund button site-wide, add the line below to your wp-config.php file:

`define( 'GWP_CHIP_DISABLE_REFUND_PAYMENT', true );`

= How can I test the integration without taking real money? =

Enable Test Mode under Settings > Payment Gateways in GiveWP, then enter your Test Secret Key in the CHIP settings. Test keys only work against test purchases and never move real money. Donations made while test mode is on are noted as test donations in the donation record.

= Where can I find the plugin logs? =

GiveWP > Tools > Logs, with the source "CHIP for GiveWP version X.Y.Z". Entries include the CHIP API response for the donation, which is usually enough to see why a payment was rejected or left pending.

= How long does a donor have to complete the payment? =

Enable Due Strict in the CHIP settings and set Due Strict Timing, in minutes, to limit how long the payment can be completed after the donation is created. The default is 60 minutes. Clear the timing field to remove the limit.

= Can I change the text on the form or the page donors return to? =

Yes. Donation Instructions appears on the form and after submission, and can be set globally or per form. Success URL and Cancel URL send donors to your own pages after paying or after cancelling; leave them empty to use the GiveWP donation confirmation page and the donation form.

= What is the minimum donation amount? =

RM 1.00. Some payment methods also have their own minimum amount, set by CHIP, and a method that does not support the donation amount is not offered to the donor.

= Are my CHIP keys encrypted in the database? =

On GiveWP 4.21.0.1 and newer the Secret Key and the Test Secret Key are stored encrypted, so a core settings export or a copy of the database no longer contains them in readable form. The encryption key is derived from your site salts unless you define GIVE_ENCRYPTION_KEY in wp-config.php. Define it before you move the database to another host or regenerate the salts, otherwise the stored keys cannot be read after the move: the gateway is then not offered at checkout and the Plugins screen tells you to enter the keys again on GiveWP Settings, Gateways, CHIP.

= Can I customise the checkout request or the redirect? =

Yes. The plugin provides the gwp_chip_purchase_params filter for the purchase sent to CHIP, gwp_chip_checkout_url for the checkout URL the donor is sent to, gwp_chip_content for the donation instructions, and gwp_chip_setting_fields for the settings fields. The gwp_chip_before_info_fields and gwp_chip_after_info_fields actions add markup around the CHIP fieldset.

= Where can I find documentation? =

You can visit our [API documentation](https://docs.chip-in.asia/) for your reference.

= What CHIP API services used in this plugin? =

This plugin relies on the CHIP API ([GWP_CHIP_ROOT_URL](https://gate.chip-in.asia)) as follows:

* **POST /purchases/** - create a payment for a donation
* **GET /purchases/&lt;id&gt;** - read the payment status
* **POST /purchases/&lt;id&gt;/refund** - refund a donation
* **GET /public_key/** - fetch the public key used to verify callbacks
* **GET /company_statements/** - resolve the company UID the public key is stored against
* **GET /payment_methods/** - check the methods available for the brand and amount when a whitelist is configured

== Links ==

[CHIP Website](https://www.chip-in.asia)

[Terms of Service](https://www.chip-in.asia/terms-of-service)

[Privacy Policy](https://www.chip-in.asia/privacy-policy)

[API Documentation](https://docs.chip-in.asia/)

[CHIP Merchants & DEV Community](https://www.facebook.com/groups/3210496372558088)
