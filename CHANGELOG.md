# Changelog

## 1.0.3

- Shipping without VAT takes the VAT category of the shipping tax class; when that is "based on cart items", the
  category of the goods' tax class (it was always zero rated).
- The 15-minute job is scheduled once an API key is set, and removed when the plugin is deactivated.
- The "needs WooCommerce" notice shows on the Plugins screen only, to those who can activate plugins.

## 1.0.2

- The plugin is now called EmiraIT UAE eInvoice (WordPress.org does not allow "WooCommerce" in a plugin's name). The Plugins screen links to the installation guide and to support.

## 1.0.1

- Received e-invoices: the list shows each document's number, type, supplier, date and total. The API's list gives
  only the uuid of a received document, so each one is read once and its summary kept.

## 1.0.0

First release, for WooCommerce 8.2 and later:
- send orders of business customers as UAE e-invoices: one at a time, from the orders list, or automatically when an
  order is completed or paid;
- refunds as credit notes, with their UAE reason;
- check an order for free before sending;
- status, messages, the PDF and the compliance record on the order, and the status in the orders list;
- buyer TRN at the classic and block checkout, in My Account and on the order screen;
- the emirates as the UAE's states;
- UAE VAT category (zero rated, exempt with its code, out of scope) by tax class and by product;
- received e-invoices listed in WooCommerce.
