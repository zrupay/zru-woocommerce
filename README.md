# Zru for WooCommerce

Official WooCommerce payment plugin for the [Zru](https://www.zrupay.com) API. It lets your shop accept payments through the multiple payment gateways connected to your Zru account, with a single integration.

## Requirements

- WordPress 6.5 or later and WooCommerce 8.2 or later
- PHP 7.4 or later
- A [Zru account](https://www.zrupay.com) with an environment (public key + secret key)
- A publicly reachable shop URL, so Zru can deliver payment notifications. Without it the customer can pay, but the order is never marked as paid

- Optional: [WooCommerce Subscriptions](https://woocommerce.com/products/woocommerce-subscriptions/) to sell subscriptions (see [Subscriptions](#subscriptions))

The plugin works with both order storages of WooCommerce (high-performance order storage and the legacy one) and with both checkouts (blocks and classic shortcode).

## Installation

### From the WordPress dashboard (recommended)

1. Go to **Plugins > Add New Plugin**, search for "Zru" and click **Install Now** on *Zru for WooCommerce*.
2. Click **Activate**.

### Manual

1. Download [zru-for-woocommerce.zip](zru-for-woocommerce.zip) from this repository.
2. Go to **Plugins > Add New Plugin > Upload Plugin**, select the zip and click **Install Now**, then **Activate**. Alternatively, extract the zip and upload the `zru-for-woocommerce` folder to `wp-content/plugins/` (FTP/SFTP), then activate it in **Plugins**.

## Configuration

In **WooCommerce > Settings > Payments > Zru**:

| Field | Description |
|---|---|
| Enable/Disable | Offer Zru on the checkout |
| Public Key | Public key of your Zru environment |
| Secret Key | Secret key of your Zru environment. It is write-only: once saved it is never shown again, and leaving the field blank keeps the stored one |
| Title | Name of the payment method shown on the checkout |
| Description | Text shown with the payment method on the checkout |
| Integration | **Redirect** sends the customer to the Zru payment page; **iFrame** shows it embedded in the shop |
| Set order as completed after payment? | By default a paid order is left as **Processing**. Choose Yes to leave it as **Completed** |
| Icon | URL of an image shown with the payment method (optional) |

You can find the credentials of your environment in your Zru panel, under the environment settings.

The payment method is only offered on the checkout when it is enabled **and** both keys are set.

## How it works

1. On the checkout the customer selects the Zru payment method and places the order. WooCommerce creates the order as **Pending payment**.
2. The plugin creates a transaction in Zru with the full order detail (every product with its quantity, price and SKU, fees, shipping and discounts) and redirects the customer to the Zru payment page (or shows it in an iframe).
3. When the payment is completed, Zru notifies the shop server-to-server. The plugin verifies the notification signature and marks the order as paid. Repeated or simultaneous notifications register a single payment.
4. The Zru sale ID (the one needed to refund the payment) is stored as the transaction ID of the order. The order shows the payment method used by the customer, for example `Zru (Bizum)`, and a note with the Zru transaction ID, the sale ID, the payment method, the card (brand and masked number) and the surcharge.

If the customer leaves the payment page they go back to the checkout, and the order stays pending so they can try again.

Things worth knowing:

- A line whose total cannot be split into equal unit prices (3 units for 10.00, for example) is sent to Zru as a single unit named `Product × 3`.
- Cancelled, expired or failed payment attempts do not change the order: they are only written to the log.
- If the amount paid is lower than the order total, the order is left **On hold** with a note, never as paid.
- If an order that is already paid receives a second payment (the customer paid in two payment pages), the order gets a note warning of a possible duplicated payment so you can refund it from your Zru panel.

Everything the plugin does with a notification is written to **WooCommerce > Status > Logs**, in the `zru` source.

## Payment method surcharges

Zru can add a surcharge to specific payment methods. When the amount paid is higher than the order total, the plugin adds the difference to the order as a fee line called **Payment method surcharge**, so the order total and the confirmation email match what the customer paid.

- The surcharge is taken as a tax-included amount and the line has no tax.
- Coupons, taxes and the rest of the order are not changed by the surcharge.
- The surcharge can be refunded like any other line of the order.

## Refunds

Refunds use the refund tool of WooCommerce. In the order screen click **Refund**, enter the amounts and click **Refund … via Zru**: the plugin refunds that amount in Zru, in full or in part.

- If Zru rejects the refund, WooCommerce shows the reason and does not register the refund: no money has been refunded.
- Zru then notifies the shop, and the plugin leaves a note in the order confirming the refund.
- Refunds made from the Zru panel are registered in the order as a WooCommerce refund too (without restocking products). WooCommerce sends its usual refund email to the customer.
- When the whole payment has been refunded, WooCommerce changes the order to **Refunded**.
- WooCommerce never refunds more than what was paid.
- **Refund manually**, the other button of WooCommerce, registers the refund in the order without refunding any money in Zru.

Known limit: a refund notification of Zru has no identifier of its own. If one is sent again from the Zru panel, it cannot be told apart from a new refund of the same amount and would be registered again, as long as it does not exceed what is left to refund.

## Subscriptions

With [WooCommerce Subscriptions](https://woocommerce.com/products/woocommerce-subscriptions/) active, Zru can be used to pay subscriptions and their renewals are charged automatically. WooCommerce Subscriptions decides when and how much to charge; Zru keeps the payment method authorized by the customer.

1. **Sign-up.** For an order with a subscription the plugin creates a Zru *authorization* instead of a transaction. The customer pays the order total on the Zru payment page, which only offers the payment methods that can be charged again later. With a free trial nothing is charged: the customer only authorizes the payment method.
2. **Confirmation.** Zru notifies the shop, the order is marked as paid and the subscription becomes active. The authorization ID is stored in the subscription and shown in a note.
3. **Renewals.** When a renewal is due, WooCommerce Subscriptions creates the renewal order and the plugin charges its total to the authorization. The renewal order is marked as paid with its own Zru sale ID, so it can be refunded like any other order.
4. **Rejected charge.** The renewal order is left as **Failed** with the reason, and WooCommerce Subscriptions applies its own rules (retries, subscription on hold, emails to the customer). The customer can pay the failed order from *My account*: that payment creates a new authorization, which replaces the previous one.

Things worth knowing:

- Changes of amount, dates, shipping or coupons made in the subscription apply to the next renewal: every charge carries the total of its renewal order.
- Putting a subscription on hold and reactivating it needs nothing from Zru. When a subscription is **cancelled or expires**, the plugin removes its authorization in Zru.
- The customer can **change the payment method** of a subscription from *My account*: a new authorization of 0 is created, and when the customer confirms it the previous one is removed in Zru. This change always uses the redirection to Zru, also with the iFrame integration.
- If an authorization is **removed from the Zru panel**, the subscription is not cancelled: it becomes a subscription of manual renewal, with a note. It is automatic again when the customer pays a renewal with Zru or changes the payment method.
- Several subscriptions bought in the same order share one authorization, which is removed when none of them needs it.
- If Zru accepts a charge but confirms it later (asynchronous payment methods), or does not answer the call, the renewal order stays **Pending payment** with a note until the notification of Zru arrives, and is not charged a second time meanwhile. If the notification never arrives, check the payment in your Zru panel.
- A payment method surcharge can apply to the first payment only, never to the renewals.
- If WooCommerce Subscriptions is set to accept manual renewals only, orders with subscriptions are paid as normal transactions and no authorization is created.
- Subscriptions created with versions of this plugin before 1.2.0 used a different model and are not migrated: their renewals are not charged by this version.

Tested with WooCommerce Subscriptions 9.6.

## Adding your own values to `extra`

The plugin sends the customer and address data in the `extra` field of the Zru transaction. Other plugins (or your theme) can add their own values, without modifying this plugin, with the `zru_extra_values` filter:

```php
add_filter( 'zru_extra_values', function ( $values, $type, $order, $extra ) {
    // $type   'transaction' or 'authorization' (orders with a subscription and their renewals)
    // $order  WC_Order being paid
    // $extra  values already set by the Zru plugin (read-only)
    $values['my_key'] = 'my value';
    $values['test']   = array( 'label' => 'test', 'value' => 'test' );
    return $values;
}, 10, 4 );
```

The returned keys are merged into `extra`. A value can be anything that can be encoded as JSON, nested arrays included. Keys already set by the Zru plugin cannot be overridden, and only `extra` can be changed.

## Building the zip

`dev/build-zip.sh` builds the installable zip, `zru-for-woocommerce.zip`: run it before committing a release.

## Changelog

### 1.2.0

- Subscriptions with WooCommerce Subscriptions: the customer authorizes the payment method once and every renewal is charged automatically by the shop, with its own renewal order and Zru sale ID.
- Free trials, sign-up fees, changes of amount or date, suspension, reactivation and several subscriptions in one order are supported.
- The customer can change the payment method of a subscription from *My account*, and pay a failed renewal.
- The Zru authorization is removed when the subscription is cancelled or expires. An authorization removed from the Zru panel turns the subscription into one of manual renewal.
- Refunds of renewal orders, from WooCommerce and from the Zru panel.
- The `zru_extra_values` filter receives `authorization` as type for these payments, instead of `subscription`.
- Subscriptions created with previous versions are not migrated.

### 1.1.1

- The order screen of the dashboard shows the payment method used, "Payment via Zru (name)", instead of only "Zru".

### 1.1.0

- The transaction carries the full order detail: products with quantity, price and SKU, fees, shipping and discounts.
- New `zru_extra_values` filter to add values to the `extra` field. `extra` now includes the plugin version, and the address data is cleaner.
- Notifications: verified by signature, without requests to the Zru API; only a completed payment marks the order as paid; lock per order against duplicated processing; warning when an order is paid twice; logging in the WooCommerce logs.
- Payment method surcharges are added to the order as a fee line, and the payment method used is shown in the order.
- Refunds: partial and total from the WooCommerce refund tool, with the reason shown when Zru rejects one, and refunds made from the Zru panel are registered in the order.
- The secret key is write-only in the settings, and keys are trimmed when saved.
- Timeouts and error handling in the calls to the Zru API: an error no longer breaks the checkout.
- The payment page is in the language of the customer, and leaving it returns to the checkout without cancelling the order.
- Removed the "Text in thank you page" setting, which had no effect.
- Requires WordPress 6.5, WooCommerce 8.2 and PHP 7.4.

## Support

- Documentation: [docs.zrupay.com](https://docs.zrupay.com)
- Email: [support@zrupay.com](mailto:support@zrupay.com)

## License

GPLv2 or later.
