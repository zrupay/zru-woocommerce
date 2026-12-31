=== Zru for WooCommerce ===
Contributors: zrupay
Tags: woocommerce, zru, payments, gateway, credit card
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept payments in WooCommerce through the payment gateways connected to your Zru account, with a single integration.

== Description ==

[Zru](https://www.zrupay.com) is a payment orchestration platform: connect your payment gateways and methods to your Zru account and offer them all in your WooCommerce checkout with this plugin.

* Redirect to the Zru payment page, or show it embedded in your shop (iFrame).
* The payment carries the full order detail: products, quantities, SKU, shipping and discounts.
* Orders are marked as paid by signed server-to-server notifications.
* The order shows the payment method the customer used, for example "Zru (Bizum)".
* Payment method surcharges are added to the order as a line of their own.
* Partial and total refunds from the WooCommerce refund tool. Refunds made from the Zru panel are registered in the order too.
* Subscriptions with automatic renewals, with WooCommerce Subscriptions: free trials, sign-up fees, change of payment method by the customer and refunds of every renewal.
* Compatible with the block checkout and with high-performance order storage (HPOS).
* Developers can add their own values to the payment with the `zru_extra_values` filter.

Your shop must be reachable from the internet so Zru can notify the payments.

== External services ==

This plugin connects to the Zru API (https://api.zrupay.com) to create the payments and the refunds of your orders. It is required for the plugin to work.

* When a customer places an order with Zru as the payment method, the plugin sends to Zru the order detail (products, amounts, shipping, discounts, currency), the customer name, email, phone, billing and shipping address, the customer id in your shop, and the URLs of your shop Zru must return the customer and send the notifications to.
* When you refund an order from WooCommerce, the plugin sends to Zru the identifier of the payment and the amount to refund.
* With WooCommerce Subscriptions, when a renewal is due the plugin sends to Zru the identifier of the payment authorization of the customer, the amount to charge, the renewal order number and the same customer data as in a payment. When a subscription ends or the customer changes its payment method, the plugin asks Zru to remove that authorization.

The customer is then taken to the payment page hosted by Zru. The service is provided by Zru (https://www.zrupay.com): [terms and conditions](https://www.zrupay.com/p/terminos-y-condiciones), [legal notice](https://www.zrupay.com/p/aviso-legal).

== Installation ==

= Automatic installation =

Log in to your WordPress dashboard, go to Plugins > Add New Plugin, search for "Zru" and click "Install Now" on Zru for WooCommerce. Then click "Activate".

= Manual installation =

Download the plugin zip, go to Plugins > Add New Plugin > Upload Plugin, select the zip and click "Install Now". Then click "Activate".

= Configuration =

You need a [Zru](https://www.zrupay.com) account. Go to WooCommerce > Settings > Payments > Zru and enter the public key and the secret key of your Zru environment.

== Frequently Asked Questions ==

= The customer has paid but the order is still pending payment =

Zru marks the order as paid with a notification sent to your shop. Check that your shop is reachable from the internet (a shop on localhost or behind a password is not), and look at WooCommerce > Status > Logs, source "zru".

= Where do I refund a payment? =

In the order screen, click "Refund", enter the amount and click "Refund via Zru".

= Can I sell subscriptions? =

Yes, with the WooCommerce Subscriptions plugin. The customer authorizes the payment method in the first order and every renewal is charged automatically. If a renewal is rejected, the renewal order is left as Failed with the reason and WooCommerce Subscriptions applies its retry rules.

= A renewal order is still pending payment =

Zru accepted the charge but has not confirmed it yet, or did not answer. The order is completed when the notification of Zru arrives and it is not charged again meanwhile. Check the payment in your Zru panel.

= The order total is higher than the products and shipping =

The payment method chosen by the customer has a surcharge in Zru. It is shown in the order as the line "Payment method surcharge".

== Screenshots ==

1. Settings of the plugin in WooCommerce > Settings > Payments > Zru.
2. Zru as a payment method on the checkout.
3. A paid order, with the payment method used and the Zru payment note.

== Changelog ==

= 1.2.0 =
* Subscriptions with WooCommerce Subscriptions: the customer authorizes the payment method once and every renewal is charged automatically, with its own renewal order and Zru sale ID.
* Free trials, sign-up fees, changes of amount or date, suspension, reactivation and several subscriptions in one order are supported.
* The customer can change the payment method of a subscription from "My account", and pay a failed renewal.
* The Zru authorization is removed when the subscription is cancelled or expires. An authorization removed from the Zru panel turns the subscription into one of manual renewal.
* Refunds of renewal orders, from WooCommerce and from the Zru panel.
* The `zru_extra_values` filter receives `authorization` as type for these payments, instead of `subscription`.
* Subscriptions created with previous versions are not migrated.

= 1.1.1 =
* The order screen of the dashboard shows the payment method used, "Payment via Zru (name)", instead of only "Zru".

= 1.1.0 =
* The payment carries the full order detail: products with quantity, price and SKU, fees, shipping and discounts.
* New `zru_extra_values` filter to add values to the `extra` field of the payment.
* Notifications are verified by signature; only a completed payment marks the order as paid; duplicated notifications are ignored and a second payment of the same order is reported in the order.
* Payment method surcharges are added to the order as a fee line, and the payment method used is shown in the order.
* Refunds: the reason is shown when Zru rejects one, and refunds made from the Zru panel are registered in the order.
* The secret key is write-only in the settings.
* Timeouts and error handling in the calls to the Zru API.
* The payment page is shown in the language of the customer, and leaving it returns to the checkout without cancelling the order.
* Removed the "Text in thank you page" setting, which had no effect.
* Requires WordPress 6.5, WooCommerce 8.2 and PHP 7.4.

= 1.0.4 =
* Updated the attributes of the payment iframe.

== Upgrade Notice ==

= 1.2.0 =
Subscriptions with automatic renewals (requires WooCommerce Subscriptions). Subscriptions created with previous versions are not migrated.

= 1.1.1 =
The order screen now shows the payment method used by the customer.

= 1.1.0 =
Security: payment notifications are now verified by signature. Requires WordPress 6.5, WooCommerce 8.2 and PHP 7.4.
