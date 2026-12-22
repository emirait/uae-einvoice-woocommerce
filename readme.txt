=== EmiraIT UAE eInvoice ===
Contributors: sainulabidnv
Tags: woocommerce, e-invoicing, uae, vat, peppol
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send the WooCommerce orders of business customers as UAE e-invoices (Peppol PINT AE), with credit notes for refunds, status and PDF on the order.

== Description ==

UAE e-invoicing for WooCommerce. The UAE is moving to mandatory e-invoicing for business sales: tax invoices and credit notes are exchanged in the Peppol PINT AE format through an accredited service provider (ASP). Businesses with revenue of AED 50 million or more go live on 1 January 2027; all others must appoint an ASP by 31 March 2027 and go live by 1 July 2027.

This free plugin sends the orders of your business customers from WooCommerce as UAE e-invoices, through the EmiraIT e-invoicing API. [See how it works](https://www.emirait.com/e-invoicing/erp/woocommerce?utm_source=wordpress&utm_medium=readme&utm_campaign=product-page) or follow the [installation guide with screenshots](https://www.emirait.com/e-invoicing/erp/woocommerce/install?utm_source=wordpress&utm_medium=readme&utm_campaign=guide).

* **Send** an order as a UAE e-invoice from the order screen, many at once from the orders list, or automatically when an order is completed (or paid).
* **Check** an order for free before sending it. Missing or wrong details are listed by name.
* **Status** on every order: submitted, accepted, or rejected with the reasons. Open the e-invoice PDF or its compliance record from the order. Statuses are updated every 15 minutes.
* **Credit notes** for refunds, with their UAE reason (returned goods, price change, cancellation, tax error, volume discount).
* **Buyer TRN at checkout**, in the classic and the block checkout, in My Account and on the order screen.
* **Emirates** as the UAE's states in addresses.
* **VAT categories:** standard rated at 5%; zero rated, exempt (with the article of the VAT law) or out of scope at 0%, by tax class or by product.
* **Received e-invoices:** see the e-invoices your suppliers send to your TRN, with their PDF.

Only orders with a buyer TRN (or a Peppol address) are e-invoiced. Orders of consumers are left as they are.

The UAE rules (the Peppol address, emirate codes, tax totals, rounding) are applied by the EmiraIT API, so they stay current without updating the plugin. Works with WooCommerce's order tables (HPOS) and with the older post storage.

= You need an EmiraIT API key =

Sending needs an EmiraIT account: a sandbox key (eim_test_…) to test, then a plan to go live (eim_live_…). [Get an API key](https://www.emirait.com/e-invoicing/integration-request?utm_source=wordpress&utm_medium=readme&utm_campaign=api-key).

EmiraIT can also install and configure the plugin for you, including adapting it to your shop: [talk to us](https://www.emirait.com/e-invoicing/integration-request?utm_source=wordpress&utm_medium=readme&utm_campaign=support).

= Not supported yet =

Reverse charge invoices, taxes other than 0% and 5% VAT, and e-invoices to consumers.

== External services ==

This plugin connects to the EmiraIT e-invoicing API (https://einvoice-api.emirait-app.com), which passes the documents to the UAE e-invoicing network through an accredited service provider. Nothing is sent until you add an API key.

* When you click Test connection, Register TRN, Check or Send, and when an order or refund is sent automatically, the plugin sends: your business name, TRN and address; the customer's name, TRN or Peppol address and billing address; and the order's number, date, currency, lines (product name, SKU, quantity, amounts, VAT), totals and payment method.
* Every 15 minutes, for documents on their way, it asks for their status. The Received e-invoices page asks for the documents sent to your TRN when you open it.

The service is provided by EmiraIT: [terms of service](https://www.emirait.com/terms-of-service), [privacy policy](https://www.emirait.com/privacy-policy), [API documentation](https://www.emirait.com/e-invoicing/api-integration/docs).

== Installation ==

1. Install and activate the plugin (WooCommerce must be active).
2. Go to WooCommerce > Settings > UAE E-Invoicing. Paste your API key, enter your business's TRN, legal name and address (street, city, emirate), and save.
3. Click Test connection, then Register TRN.
4. Make sure taxes are on (WooCommerce > Settings > General) with a 5% VAT rate. If you sell zero-rated, exempt or out-of-scope items, set their category under UAE E-Invoicing > VAT categories and currencies, or on the product.
5. Open an order of a business customer (with a TRN in its billing address) and click Send in the UAE e-invoice box. Or turn on Send automatically.

Every step, with screenshots: [Install the UAE e-invoicing plugin for WooCommerce](https://www.emirait.com/e-invoicing/erp/woocommerce/install?utm_source=wordpress&utm_medium=readme&utm_campaign=guide).

To keep the key out of the database, add `define( 'EMIRAIT_EINVOICE_API_KEY', 'eim_live_...' );` to wp-config.php.

== Frequently Asked Questions ==

= When does UAE e-invoicing start? =

Businesses with revenue of AED 50 million or more go live on 1 January 2027. All others must appoint an accredited service provider by 31 March 2027 and go live by 1 July 2027. Test with a sandbox key now: nothing real is sent.

= Is the plugin free? =

Yes. Sending e-invoices needs an EmiraIT account with a plan; the sandbox is free to test with. [Ask for a key or a price](https://www.emirait.com/e-invoicing/integration-request?utm_source=wordpress&utm_medium=readme&utm_campaign=faq).

= Are orders of consumers sent? =

No. The UAE e-invoicing system is for business customers: only orders with a buyer TRN, or a Peppol address for a business buyer abroad, are sent.

= Can I cancel an e-invoice? =

No. An e-invoice that was sent stays sent. Refund the order instead: the refund becomes a credit note.

= Which number does the e-invoice get? =

The order number. A credit note gets the order number followed by -CN and the refund number. Developers can change this with the `emirait_einvoice_number` filter.

= What happens when the EmiraIT API cannot be reached? =

The order stays "To send" and is sent on the next run, every 15 minutes. A document is never sent twice: each one carries an idempotency key.

= Does it work without WP-Cron? =

The background work runs in WooCommerce's Action Scheduler (WooCommerce > Status > Scheduled Actions, group emirait-einvoice), which needs WP-Cron or a real cron job calling wp-cron.php.

== Screenshots ==

1. The UAE e-invoice box on an accepted order: its PDF, compliance record and credit note.
2. An order checked before sending: the e-invoice is valid and ready to send.
3. The orders list with each order's e-invoice status. Orders of consumers are not e-invoiced.
4. A refund's credit note with its UAE reason, ready to send.
5. The buyer's TRN at checkout.
6. Settings: API key and Test connection.
7. Settings: Register TRN connects your business TRN to your EmiraIT account.
8. Settings: your business's TRN, legal name and address.
9. VAT categories: zero rated, exempt or out of scope for each tax class.
10. Received e-invoices: the documents your suppliers send to your TRN.

== Changelog ==

= 1.0.3 =
* Shipping without VAT takes the VAT category of its tax class, or of the goods when it is based on cart items.
* The background job starts once an API key is set, and stops when the plugin is deactivated.

= 1.0.2 =
* The plugin is now called EmiraIT UAE eInvoice.
* Installation guide and Support links on the Plugins screen.

= 1.0.1 =
* Received e-invoices: the list shows each document's number, type, supplier, date and total.

= 1.0.0 =
* First release: send orders and refunds as UAE e-invoices and credit notes, check before sending, status and PDF on the order, buyer TRN at checkout, emirates, VAT categories by tax class and product, received e-invoices.

== Upgrade Notice ==

= 1.0.3 =
The right VAT category for zero-rated or exempt shipping.

= 1.0.2 =
New plugin name, and links to the installation guide and support.

= 1.0.1 =
The received e-invoices list shows numbers, suppliers and totals.

= 1.0.0 =
First release.
