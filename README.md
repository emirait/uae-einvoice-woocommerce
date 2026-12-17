# EmiraIT UAE eInvoice: UAE e-invoicing (PINT AE) for WooCommerce

A free WooCommerce plugin by [EmiraIT](https://www.emirait.com/e-invoicing/erp/woocommerce?utm_source=github&utm_medium=readme&utm_campaign=woocommerce-module).
It sends the orders of business customers as **UAE e-invoices** in the Peppol **PINT AE** format, exchanged through an
accredited service provider, and their refunds as credit notes. Each e-invoice's status and PDF show on the order.

| | |
|---|---|
| WooCommerce | 8.2 or later (tested up to 11.3), on WordPress 6.4 or later and PHP 7.4 or later |
| Order storage | HPOS (order tables) and the older post storage |
| Checkout | Classic and block checkout |
| License | GPL-2.0-or-later |
| Needs | An EmiraIT API key: **[get one here](https://www.emirait.com/e-invoicing/integration-request?utm_source=github&utm_medium=readme&utm_campaign=api-key)** (a sandbox to test, then a plan to go live) |

## Features

- **Send** an order from its UAE e-invoice box, many from the orders list (*Bulk actions > Send UAE e-invoices*), or
  automatically when an order is completed (or paid).
- **Check** an order for free before sending. Missing fields are listed by name.
- **Status** on every order and in the orders list: submitted, accepted, or rejected with the reasons. Open the
  e-invoice PDF or its compliance record from the order. The status is updated every 15 minutes.
- **Credit notes** for refunds, by line or by amount, with their UAE reason (cancelled, returned, price changed, tax
  error, volume discount).
- **Buyer TRN** at checkout (classic and block), in My Account, in the customer's profile and on the order screen.
  Orders without one (consumers) are not e-invoiced.
- **Emirates** as the UAE's states in addresses.
- **VAT categories:** 5% is standard rated. At 0%, a line is zero rated, exempt (with the article of the VAT law) or out
  of scope, set per tax class or per product.
- **Received e-invoices** (*WooCommerce > Received e-invoices*): the e-invoices suppliers send to your TRN, with their
  lines, totals and PDF. WooCommerce has no supplier bills, so nothing is created from them.

An e-invoice that was sent cannot be cancelled: refund the order to issue a credit note.

The UAE rules (the Peppol address, emirate codes, tax subtotals, rounding) are applied by the EmiraIT API, so they
stay current without updating the plugin.

## Install

Download [`emirait-uae-einvoice.zip`](https://github.com/emirait/uae-einvoice-woocommerce/releases/latest/download/emirait-uae-einvoice.zip)
and upload it in *Plugins > Add New > Upload Plugin*. The
[installation guide](https://www.emirait.com/e-invoicing/erp/woocommerce/install?utm_source=github&utm_medium=readme&utm_campaign=woocommerce-module)
shows every step with screenshots. Then:

1. Open **WooCommerce > Settings > UAE E-Invoicing**. Paste your API key, enter your business's **TRN**, legal name and
   address (street, city, emirate; empty fields use the store address), and save.
2. Click **Test connection**, then **Register TRN**.
3. Taxes must be on, with a 5% VAT rate. If you sell zero-rated, exempt or out-of-scope items, set their category under
   *VAT categories and currencies* (per tax class) or in the product's *General > Tax* settings.
4. Open an order of a business customer (with a **TRN** in its billing address) and click **Send** in the *UAE
   e-invoice* box. Or turn on **Send automatically**.
5. For a refund, choose its **reason** in the box and click **Send credit note** (automatic when sending is automatic).

Sandbox keys (`eim_test_...`) send nothing real: use them to test. Live keys (`eim_live_...`) send real e-invoices.
To keep the key out of the database, put `define( 'EMIRAIT_EINVOICE_API_KEY', 'eim_live_...' );` in `wp-config.php`.

Background work runs in WooCommerce's Action Scheduler (*WooCommerce > Status > Scheduled Actions*, group
`emirait-einvoice`), so WP-Cron (or a real cron calling `wp-cron.php`) must run.

### Not supported yet

Reverse charge invoices, taxes other than 0% and 5% VAT, and e-invoices to consumers.

## For developers

| Filter | |
|---|---|
| `emirait_einvoice_payload` | The simple invoice JSON of an order or refund, before it is checked or sent |
| `emirait_einvoice_number` | The e-invoice number (default: the order number; refunds `<order>-CN<refund id>`) |
| `emirait_einvoice_payment_means` | The payment means code (cash 10, cheque 20, bank transfer 30 with IBAN, card 48, else 1) |
| `emirait_einvoice_exchange_rate` | The AED value of one unit of the order's currency |

The order meta `_emirait_state`, `_emirait_uuid` and `_emirait_message` hold each order's and refund's e-invoice
state. The buyer TRN is the order meta `_billing_emirait_trn`.

## Need help?

EmiraIT can install, configure and support the plugin for you, including adapting it to your shop:
[talk to us](https://www.emirait.com/e-invoicing/integration-request?utm_source=github&utm_medium=readme&utm_campaign=support)
or write to sales@emirait.com.

## Development

The tests run real WooCommerce orders and refunds inside WordPress, with the EmiraIT API mocked:

```bash
wp eval-file wp-content/plugins/emirait-uae-einvoice/tests/integration/run.php
```

GitHub Actions runs them on the newest and the oldest supported WordPress, WooCommerce and PHP, with both order
storages, and runs WordPress's Plugin Check. API reference: <https://www.emirait.com/e-invoicing/api-integration/docs>.

---

WooCommerce is a trademark of Automattic Inc. and WordPress is a trademark of the WordPress Foundation. EmiraIT is an
independent integrator, not affiliated with or endorsed by either.
