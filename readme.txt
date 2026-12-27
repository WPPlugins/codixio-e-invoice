=== Codixio E-Invoice for WooCommerce ===
Contributors: codixio
Tags: e-invoice, xrechnung, zugferd, invoice, woocommerce
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create XRechnung (CII or UBL) and ZUGFeRD e-invoices from WooCommerce orders of business customers through the Codixio API.

== Description ==

From 2027, German businesses have to issue e-invoices to their business customers. This plugin creates them from your WooCommerce orders:

* ZUGFeRD PDF (readable PDF with embedded XML, profile EN 16931), XRechnung CII or XRechnung UBL.
* One button "Create e-invoice" in the order, optionally automatic when an order reaches a status you choose.
* Credit notes (type 381) for refunds with items, referring to the original invoice.
* Attachment to the WooCommerce e-mails "Completed order", "Customer invoice" and "Refunded order" (can be switched off).
* Download for shop managers in the order and for the customer in "My account".
* Every invoice is validated by the service with the official KoSIT validator before it is delivered. Findings are shown in the order with rule id, location and text.
* Items, shipping and fees become invoice lines, coupons become allowances. VAT categories: standard rate, zero rate, exempt (for example the small business scheme), tax-exempt intra-Community supply of goods to a business in another EU country, reverse charge for services and downloads to a business in another EU country, and export outside the EU.

The plugin is a client of the Codixio API, a paid service. Each created e-invoice or credit note costs at most 0.10 EUR from your prepaid credit. 20 calls per month are free (one free quota per company, not for freemail addresses). See https://api.codixio.com/pricing. The plugin itself contains no limits and no locked features.

*Business customers only.* The plugin creates e-invoices only for orders with a company name or a VAT ID of the buyer. Consumer orders need no e-invoice and are never sent. The Codixio API is offered to businesses only.

*No legal or tax advice.* The service checks invoices formally against XRechnung and EN 16931. Amounts, tax rates and mandatory information remain your responsibility.

== External services ==

This plugin connects to the Codixio API (https://api.codixio.com), operated by Codixio, to create e-invoices and to show your credit balance.

Nothing is sent after activation. Data is sent only after you switch on the connection under WooCommerce > Settings > E-invoice and store your API key.

* `POST https://api.codixio.com/v1/einvoice/create` is called when you click "Create e-invoice" or "Create credit note" in an order, when an order reaches one of the statuses you selected for automatic creation, or when a refund with items is created and automatic credit notes are switched on. It sends the invoice data of that order: invoice number and dates, your seller data from the settings (name, address, VAT ID or tax number, contact name, phone, e-mail, IBAN, BIC, payment terms), the billing data of the buyer (company or name, address, e-mail, VAT ID, Leitweg-ID if configured), for a tax-exempt intra-Community supply also the shipping address and the delivery date, the items with quantities, prices and VAT, shipping, fees, discounts and totals. The service returns the finished XML or PDF; it processes the invoice in memory and does not store its content.
* `GET https://api.codixio.com/v1/account` is called when you open the settings tab while the connection is switched on. It sends only your API key and returns your credit balance and free quota. This call is free of charge.

Every request carries your API key in the Authorization header and the User-Agent `codixio-woocommerce/<version>`.

* Terms of service: https://legal.codixio.com/apps/codixio-api/terms
* Privacy policy: https://legal.codixio.com/apps/codixio-api/privacy
* Data processing agreement: https://legal.codixio.com/apps/codixio-api/dpa

== Installation ==

1. Install and activate WooCommerce and this plugin.
2. Create an account and an API key at https://api.codixio.com (the key starts with apk_). Top up credit when the free quota is not enough.
3. Go to WooCommerce > Settings > E-invoice, switch on the connection, enter the API key and your seller data (address, contact, IBAN). The required fields for XRechnung (rules BR-DE-1 and BR-DE-2) are checked when saving.
4. If you use a plugin that stores the VAT ID of your customers, enter its order field (meta key) in the settings.
5. Open a business order and click "Create e-invoice".

== Frequently Asked Questions ==

= Which orders get an e-invoice? =

Orders with a company name or a VAT ID in the billing data. For consumer orders the plugin shows "This order needs no e-invoice" and sends nothing.

= Where are the files stored? =

In the folder `codixio-e-invoice` below the WordPress uploads directory (usually `wp-content/uploads/codixio-e-invoice/`). The files are not encrypted, so you keep your issued invoices even without this plugin. Every stored file name contains a random part and never leaves the server: e-mail attachments and downloads are named after the invoice number, for example `RE-1.pdf`. Downloads run through WordPress with a permission check: shop managers and the customer who owns the order.

On Apache, a `.htaccess` file in the folder blocks direct web access. nginx ignores `.htaccess` files; block the folder in your server configuration, for example with `location ^~ /wp-content/uploads/codixio-e-invoice/ { deny all; }`.

= Which buyer reference is used? =

Between businesses the placeholder "-" is sufficient according to the German Federal Ministry of Finance. For public buyers you can configure an order field that holds the Leitweg-ID.

= Which VAT category does an item without VAT get? =

The plugin follows the VAT that WooCommerce charged; an item with VAT is standard rated. For an item without VAT it looks at the order:

* Goods (products that are not virtual) count by the country of the shipping address, without one by the billing address. To a business in another EU country with a VAT ID the item becomes a tax-exempt intra-Community supply (category K); the invoice then carries the VAT IDs of buyer and seller, the delivery address and the delivery date.
* Virtual products (services, downloads) count by the country of the billing address. To a business in another EU country with a VAT ID the item becomes a reverse charge item (category AE).
* Outside the EU the item is an export (category G). In your own country it is zero rated, or exempt with the reason from the settings, for example the small business scheme.
* Shipping and fees follow the goods; in an order of virtual products only they follow the services.

Without the VAT ID of the buyer, or for an intra-Community supply without your own VAT ID, the plugin shows a message and sends nothing. Whether an order is really tax exempt is your decision; the plugin does not check it.

= How can I try the plugin before I top up credit? =

Without a stored API key the plugin sends nothing and costs nothing, so you can install it and enter your settings first. To create e-invoices you need an account at https://api.codixio.com. 20 calls per month are free (one free quota per company, not for freemail addresses). Beyond that you need prepaid credit: the minimum top-up is 10.00 EUR, each e-invoice or credit note costs at most 0.10 EUR (see https://api.codixio.com/pricing). Failed calls are not charged.

= What happens when I deactivate or delete the plugin? =

Deactivating keeps everything: after activating again, settings and e-invoices are back. Deleting the plugin removes its program files only. Your settings and the stored e-invoices in `wp-content/uploads/codixio-e-invoice/` stay, so you keep your issued invoices.

= What happens when my credit is used up? =

The API answers with "payment required"; the order shows the message with a link to top up. Nothing is charged for failed calls.

== Screenshots ==

1. The e-invoice of an order: created with one click, ready to download.
2. Credit note for a partial refund, next to the original invoice.
3. Settings: connection, credit and free quota, seller data.
4. Settings: format, automatic creation, e-mail attachment and buyer references.
5. Customers download their e-invoice in My account.

== Changelog ==

= 1.0.2 =
* The "E-invoice" box now sits directly below "Order actions" in the order sidebar, so it is visible without scrolling. If you have arranged the boxes yourself, your arrangement is kept.
* Fix: after a double click on "Create e-invoice" the box could say that the e-invoice is still being created although it was already done, and in rare cases a second paid call was possible. The second click now waits for the first one and shows its result.
* The price in the message after creating an e-invoice and in the order note now uses the number format of your language, for example "0,10 EUR" in German and "0.10 EUR" in English. The stored value is unchanged.
* Fix: e-invoices without VAT (EU, export, small business scheme) were rejected by the Codixio API, because the VAT breakdown used field names the API does not accept.
* Goods without VAT to a business in another EU country are now a tax-exempt intra-Community supply (category K) with the delivery address and the delivery date. Reverse charge (category AE) remains for virtual products such as services and downloads. Shipping and fees follow the goods.
* Clear message before any call when the VAT ID of the seller is missing for an intra-Community supply.
* When the Codixio API rejects a request because of an error in the plugin, the message names the affected fields and asks you to report it to support with the request ID.
* Tested in the browser with WordPress 7.2 and WooCommerce 11.4, with the block checkout and the classic checkout.

= 1.0.1 =
* Fix: fatal error "Class not found" on the plugins screen in some setups.
* Security: e-mail attachments and downloads are named after the invoice number only; the stored file name stays on the server. WooCommerce REST API responses and webhooks no longer contain the internal document record, so a client that reads an order and writes its meta data back keeps the e-invoice linked.
* The bundled German translation is loaded by WordPress itself.
* Tested with WordPress 7.2 and WooCommerce 11.4.

= 1.0.0 =
* First release: ZUGFeRD PDF, XRechnung CII and UBL from WooCommerce orders, credit notes for refunds, e-mail attachments, downloads in the order and in My account.

== Upgrade Notice ==

= 1.0.2 =
Fixes e-invoices without VAT (EU, export, small business scheme) and invoices goods to EU businesses as intra-Community supply.

= 1.0.1 =
Fixes a fatal error on the plugins screen and keeps stored invoice file names private.

= 1.0.0 =
First release.
