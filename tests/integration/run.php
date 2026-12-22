<?php
/**
 * Integration tests: real WooCommerce orders and refunds, the EmiraIT API mocked at the HTTP layer.
 *
 * Run inside a WordPress with WooCommerce and this plugin active:
 *     wp eval-file wp-content/plugins/emirait-uae-einvoice/tests/integration/run.php
 *
 * Every run makes its own products and orders. It exits non-zero when a check fails.
 *
 * @package EmiraIT_UAE_Einvoice
 */

// phpcs:disable

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! class_exists( 'EmiraIT_Einvoice_Documents' ) ) {
	fwrite( STDERR, "Run this with wp eval-file, with WooCommerce and the plugin active.\n" );
	exit( 1 );
}

final class EIM_Test {
	public static $failed = 0;
	public static $passed = 0;
	/** @var array[] Answers the mocked API gives, in order: [status, envelope]. */
	public static $answers = array();
	/** @var array[] Requests made: [method, url, headers, body]. */
	public static $requests = array();

	public static function check( $condition, $label, $detail = null ) {
		if ( $condition ) {
			++self::$passed;
			return;
		}
		++self::$failed;
		echo "FAIL: $label\n";
		if ( null !== $detail ) {
			echo '      ' . str_replace( "\n", "\n      ", is_string( $detail ) ? $detail : var_export( $detail, true ) ) . "\n";
		}
	}

	public static function same( $expected, $actual, $label ) {
		self::check( $expected === $actual, $label, array( 'expected' => $expected, 'actual' => $actual ) );
	}

	public static function answer( $status, $code, $data = array(), $message = '' ) {
		self::$answers[] = array( $status, array( 'ok' => $status < 300, 'code' => $code, 'message' => $message ? $message : $code, 'data' => $data ) );
	}

	public static function last_request() {
		return end( self::$requests );
	}

	public static function section( $name ) {
		echo "- $name\n";
	}
}

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( false === strpos( $url, 'einvoice-api.emirait-app.com' ) ) {
			return $pre;
		}
		EIM_Test::$requests[] = array( $args['method'], $url, $args['headers'], null !== $args['body'] ? json_decode( $args['body'], true ) : null );
		$answer               = array_shift( EIM_Test::$answers );
		if ( ! $answer ) {
			return new WP_Error( 'http_request_failed', 'No mocked answer for ' . $url );
		}
		return array(
			'response' => array( 'code' => $answer[0], 'message' => '' ),
			'body'     => wp_json_encode( $answer[1] ),
			'headers'  => array(),
			'cookies'  => array(),
		);
	},
	10,
	3
);

// ----------------------------------------------------------------------
// Setup: the shop, its taxes and products.
// ----------------------------------------------------------------------

global $wpdb;
$run            = substr( md5( (string) microtime( true ) ), 0, 6 );
$GLOBALS['run'] = $run; // wp eval-file runs this in a function: the helpers read it from here.

update_option( 'woocommerce_calc_taxes', 'yes' );
update_option( 'woocommerce_tax_based_on', 'billing' );
update_option( 'woocommerce_prices_include_tax', 'no' );
update_option( 'woocommerce_currency', 'AED' );
update_option( 'woocommerce_shipping_tax_class', 'inherit' );
update_option( 'emirait_einvoice_api_key', 'eim_test_integration0000000000000000' );
update_option( 'emirait_einvoice_seller_trn', '104325221000003' );
update_option( 'emirait_einvoice_seller_name', 'Demo Trading LLC' );
update_option( 'emirait_einvoice_seller_street', 'Sheikh Zayed Road, Building 5' );
update_option( 'emirait_einvoice_seller_city', 'Dubai' );
update_option( 'emirait_einvoice_seller_emirate', 'DXB' );
update_option( 'emirait_einvoice_auto_send', 'no' );
update_option( 'emirait_einvoice_exchange_rates', "USD = 3.6725\n" );
delete_option( 'emirait_einvoice_credit_reason' );
delete_option( 'emirait_einvoice_class_zero-rate' );
delete_option( 'emirait_einvoice_base_url' );

if ( ! in_array( 'zero-rate', WC_Tax::get_tax_class_slugs(), true ) ) {
	WC_Tax::create_tax_class( 'Zero rate', 'zero-rate' );
}
if ( ! in_array( 'ten-test', WC_Tax::get_tax_class_slugs(), true ) ) {
	WC_Tax::create_tax_class( 'Ten test', 'ten-test' );
}
$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" );
WC_Tax::_insert_tax_rate( array( 'tax_rate_country' => '', 'tax_rate' => '5.0000', 'tax_rate_name' => 'VAT', 'tax_rate_shipping' => 1, 'tax_rate_class' => '', 'tax_rate_priority' => 1, 'tax_rate_order' => 1 ) );
WC_Tax::_insert_tax_rate( array( 'tax_rate_country' => '', 'tax_rate' => '0.0000', 'tax_rate_name' => 'VAT 0%', 'tax_rate_shipping' => 1, 'tax_rate_class' => 'zero-rate', 'tax_rate_priority' => 1, 'tax_rate_order' => 1 ) );
WC_Tax::_insert_tax_rate( array( 'tax_rate_country' => '', 'tax_rate' => '10.0000', 'tax_rate_name' => 'Ten', 'tax_rate_shipping' => 1, 'tax_rate_class' => 'ten-test', 'tax_rate_priority' => 1, 'tax_rate_order' => 1 ) );
WC_Cache_Helper::invalidate_cache_group( 'taxes' );

function eim_product( $name, $price, $tax_class = '', $meta = array() ) {
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_regular_price( (string) $price );
	$product->set_tax_class( $tax_class );
	$product->set_sku( 'T-' . sanitize_title( $name ) . '-' . $GLOBALS['run'] );
	foreach ( $meta as $key => $value ) {
		$product->update_meta_data( $key, $value );
	}
	$product->save();
	return $product;
}

$chair  = eim_product( 'Office chair', 100 );
$book   = eim_product( 'Printed book', 40, 'zero-rate' );
$rent   = eim_product( 'Flat rent', 1000, 'zero-rate', array( '_emirait_vat_category' => 'E:DL8.46.2' ) );
$export = eim_product( 'Consulting abroad', 500, 'zero-rate', array( '_emirait_vat_category' => 'O' ) );
$ten    = eim_product( 'Odd tax item', 10, 'ten-test' );

function eim_order( $lines, $args = array() ) {
	$args  = array_merge(
		array(
			'trn'      => '169000000000003',
			'company'  => 'Pilot Buyer LLC',
			'country'  => 'AE',
			'state'    => 'AUH',
			'city'     => 'Abu Dhabi',
			'street'   => 'Corniche Road',
			'status'   => 'processing',
			'shipping' => 0,
			'coupon'   => null,
			'fee'      => null,
			'currency' => 'AED',
			'payment'  => 'cod',
		),
		$args
	);
	$order = wc_create_order();
	$order->set_currency( $args['currency'] );
	$order->set_billing_first_name( 'Sara' );
	$order->set_billing_last_name( 'Ahmed' );
	$order->set_billing_company( $args['company'] );
	$order->set_billing_address_1( $args['street'] );
	$order->set_billing_city( $args['city'] );
	$order->set_billing_state( $args['state'] );
	$order->set_billing_country( $args['country'] );
	$order->set_billing_email( 'buyer@example.com' );
	$order->set_payment_method( $args['payment'] );
	if ( $args['trn'] ) {
		$order->update_meta_data( '_billing_emirait_trn', $args['trn'] );
	}
	foreach ( $lines as $line ) {
		$order->add_product( $line[0], $line[1] );
	}
	if ( $args['shipping'] ) {
		$ship = new WC_Order_Item_Shipping();
		$ship->set_method_title( 'Flat rate' );
		$ship->set_method_id( 'flat_rate' );
		$ship->set_total( $args['shipping'] );
		$order->add_item( $ship );
	}
	if ( $args['fee'] ) {
		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Loyalty discount' );
		$fee->set_amount( $args['fee'] );
		$fee->set_total( $args['fee'] );
		$fee->set_tax_status( 'taxable' );
		$order->add_item( $fee );
	}
	$order->calculate_totals();
	if ( $args['coupon'] ) {
		$order->apply_coupon( $args['coupon'] );
	}
	$order->set_status( $args['status'] );
	$order->save();
	return wc_get_order( $order->get_id() );
}

function eim_lines_by_name( $payload ) {
	$out = array();
	foreach ( $payload['lines'] as $line ) {
		$out[ $line['name'] ] = $line;
	}
	return $out;
}

$coupon = new WC_Coupon();
$coupon->set_code( 'ten' . $run );
$coupon->set_discount_type( 'percent' );
$coupon->set_amount( 10 );
$coupon->save();

// ----------------------------------------------------------------------
EIM_Test::section( 'Helpers' );
// ----------------------------------------------------------------------

EIM_Test::same( '100123456700003', EmiraIT_Einvoice_Util::uae_trn_of( 'AE 100-123-456-700-003' ), 'a typed TRN keeps its digits' );
EIM_Test::same( null, EmiraIT_Einvoice_Util::uae_trn_of( '300123456700003' ), 'a Saudi VAT number is not a UAE TRN' );
EIM_Test::same( null, EmiraIT_Einvoice_Util::uae_trn_of( '12345' ), 'a short number is not a TRN' );
EIM_Test::same( 'DXB', EmiraIT_Einvoice_Util::emirate_code( '', 'Dubai' ), 'Dubai from the city' );
EIM_Test::same( 'AUH', EmiraIT_Einvoice_Util::emirate_code( 'Al Ain', null ), 'Al Ain is in Abu Dhabi' );
EIM_Test::same( 'RAK', EmiraIT_Einvoice_Util::emirate_code( 'Ras Al-Khaimah' ), 'Ras Al-Khaimah' );
EIM_Test::same( 'UAQ', EmiraIT_Einvoice_Util::emirate_code( 'UAQ' ), 'a code stays' );
EIM_Test::same( null, EmiraIT_Einvoice_Util::emirate_code( 'Kerala', 'Kochi' ), 'not an emirate' );
EIM_Test::same( array( 'USD' => 3.6725, 'EUR' => 4.0 ), EmiraIT_Einvoice_Util::parse_rates( "USD = 3.6725\neur: 4\nbad line" ), 'exchange rates are read' );
EIM_Test::same( 'sandbox', EmiraIT_Einvoice_Util::environment( 'eim_test_abc' ), 'a sandbox key' );
EIM_Test::same( 'live', EmiraIT_Einvoice_Util::environment( 'eim_live_abc' ), 'a live key' );
EIM_Test::same( null, EmiraIT_Einvoice_Util::environment( 'sk_live_abc' ), 'not a key' );
EIM_Test::same( 'eim_test_…0000', EmiraIT_Einvoice_Util::masked( 'eim_test_integration0000000000000000' ), 'the key is masked' );
EIM_Test::same(
	array( 'a' => 0, 'b' => array( 'c' => 'x' ), 'l' => array( 1, 2 ) ),
	EmiraIT_Einvoice_Util::clean( array( 'a' => 0, 'b' => array( 'c' => 'x', 'd' => '' ), 'e' => null, 'f' => array(), 'l' => array( 1, 2 ) ) ),
	'clean keeps zero and drops empty values'
);
$key1 = EmiraIT_Einvoice_Util::idempotency_key( 'https://shop.test', 12, array( 'b' => 1, 'a' => 2 ) );
$key2 = EmiraIT_Einvoice_Util::idempotency_key( 'https://shop.test', 12, array( 'a' => 2, 'b' => 1 ) );
$key3 = EmiraIT_Einvoice_Util::idempotency_key( 'https://shop.test', 12, array( 'a' => 3, 'b' => 1 ) );
EIM_Test::check( $key1 === $key2 && $key1 !== $key3 && 0 === strpos( $key1, 'woocommerce-' ), 'the idempotency key follows the content, not the key order', array( $key1, $key2, $key3 ) );

$res = new EmiraIT_Einvoice_Response( 422, false, 'INVALID_FIELDS', 'Fix these.', array( 'errors' => array( 'buyer.address.emirate' => array( 'Missing.' ) ), 'validation_results' => array( array( 'flag' => 'fatal', 'text' => '[ibr-1] Rule.' ) ) ) );
EIM_Test::same( "Fix these.\nbuyer.address.emirate: Missing.\n[ibr-1] Rule.", $res->explain(), 'errors are listed' );
$res = new EmiraIT_Einvoice_Response( 402, false, 'SUBSCRIPTION_REQUIRED', 'x' );
EIM_Test::check( false !== strpos( $res->explain(), 'sandbox' ) && $res->is_account_problem(), 'account problems get a plain message' );
EIM_Test::check( ( new EmiraIT_Einvoice_Response( 503, false, 'X', '' ) )->retryable(), '5xx is retried' );
EIM_Test::check( ! ( new EmiraIT_Einvoice_Response( 422, false, 'VALIDATION_FAILED', '' ) )->retryable(), '422 is not retried' );

// ----------------------------------------------------------------------
EIM_Test::section( 'Which orders are e-invoiced' );
// ----------------------------------------------------------------------

$b2c = eim_order( array( array( $chair, 1 ) ), array( 'trn' => null, 'company' => '' ) );
EIM_Test::check( null !== EmiraIT_Einvoice_Payload::not_for_einvoicing( $b2c ), 'a customer without a TRN is not e-invoiced' );
$peppol = eim_order( array( array( $chair, 1 ) ), array( 'trn' => null, 'country' => 'DE', 'state' => '', 'city' => 'Berlin' ) );
$peppol->update_meta_data( '_billing_emirait_peppol', '0088:4000000000001' );
$peppol->save();
EIM_Test::same( null, EmiraIT_Einvoice_Payload::not_for_einvoicing( $peppol ), 'a buyer with a Peppol address is e-invoiced' );
$pending = eim_order( array( array( $chair, 1 ) ), array( 'status' => 'pending' ) );
EIM_Test::check( null !== EmiraIT_Einvoice_Payload::not_for_einvoicing( $pending ), 'an unpaid (pending) order is not e-invoiced' );
$odd = eim_order( array( array( $ten, 1 ) ) );
EIM_Test::check( false !== strpos( (string) EmiraIT_Einvoice_Payload::problem( $odd ), '10%' ), 'a 10% tax is refused', EmiraIT_Einvoice_Payload::problem( $odd ) );
$eur = eim_order( array( array( $chair, 1 ) ), array( 'currency' => 'EUR' ) );
EIM_Test::check( false !== strpos( (string) EmiraIT_Einvoice_Payload::problem( $eur ), 'EUR' ), 'a currency without a rate is refused' );

// ----------------------------------------------------------------------
EIM_Test::section( 'Invoice JSON' );
// ----------------------------------------------------------------------

$order   = eim_order( array( array( $chair, 2 ), array( $book, 1 ), array( $rent, 1 ), array( $export, 1 ) ), array( 'shipping' => 20, 'coupon' => 'ten' . $run ) );
$payload = EmiraIT_Einvoice_Payload::build( $order );
$lines   = eim_lines_by_name( $payload );
EIM_Test::same( null, EmiraIT_Einvoice_Payload::problem( $order ), 'a standard order has nothing to fix' );
EIM_Test::same( 'invoice', $payload['type'], 'type' );
EIM_Test::same( (string) $order->get_order_number(), $payload['number'], 'the number is the order number' );
EIM_Test::same( $payload['issue_date'], $payload['due_date'], 'due on the order date' );
EIM_Test::same( '10', $payload['payment_means_code'], 'cash on delivery is cash' );
EIM_Test::same(
	array( 'trn' => '104325221000003', 'name' => 'Demo Trading LLC', 'address' => array( 'street' => 'Sheikh Zayed Road, Building 5', 'city' => 'Dubai', 'emirate' => 'DXB' ) ),
	$payload['seller'],
	'the seller from the settings'
);
EIM_Test::same(
	array( 'name' => 'Pilot Buyer LLC', 'trn' => '169000000000003', 'address' => array( 'street' => 'Corniche Road', 'city' => 'Abu Dhabi', 'emirate' => 'AUH', 'country' => 'AE' ) ),
	$payload['buyer'],
	'the buyer: company, TRN, emirate'
);
EIM_Test::same( 180.0, $lines['Office chair']['net_amount'], 'the coupon is taken off the line (2 x 100 - 10%)' );
EIM_Test::same( 2.0, $lines['Office chair']['quantity'], 'quantity' );
EIM_Test::same( 90.0, $lines['Office chair']['unit_price'], 'unit price after the coupon' );
EIM_Test::same( 'S', $lines['Office chair']['tax_category'], '5% is standard rated' );
EIM_Test::same( 5.0, $lines['Office chair']['tax_percent'], '5%' );
EIM_Test::same( 'C62', $lines['Office chair']['unit_code'], 'the unit from the settings' );
EIM_Test::same( $chair->get_sku(), $lines['Office chair']['sku'], 'the SKU' );
EIM_Test::same( 'Z', $lines['Printed book']['tax_category'], 'the zero-rate class is zero rated' );
EIM_Test::same( 0.0, $lines['Printed book']['tax_percent'], '0%' );
EIM_Test::same( 'E', $lines['Flat rent']['tax_category'], 'the product says exempt' );
EIM_Test::same( 'DL8.46.2', $lines['Flat rent']['exemption_reason_code'], 'with its exemption code' );
EIM_Test::same( 'O', $lines['Consulting abroad']['tax_category'], 'the product says out of scope' );
EIM_Test::same( 'Outside the scope of UAE VAT', $lines['Consulting abroad']['exemption_reason'], 'with the default reason' );
EIM_Test::same( 20.0, $lines['Flat rate']['net_amount'], 'shipping is a line' );
EIM_Test::same( 5.0, $lines['Flat rate']['tax_percent'], 'shipping with VAT' );
$sum = 0;
foreach ( $payload['lines'] as $line ) {
	$sum += $line['net_amount'] * ( 1 + $line['tax_percent'] / 100 );
}
EIM_Test::check( abs( $sum - $payload['total'] ) < 0.05, 'lines + VAT = the order total', array( $sum, $payload['total'] ) );
EIM_Test::same( round( (float) $order->get_total(), 2 ), $payload['total'], 'the total is the order total' );

update_option( 'emirait_einvoice_class_zero-rate', 'E:DL8.46.1' );
$lines = eim_lines_by_name( EmiraIT_Einvoice_Payload::build( $order ) );
EIM_Test::same( 'DL8.46.1', isset( $lines['Printed book']['exemption_reason_code'] ) ? $lines['Printed book']['exemption_reason_code'] : null, 'the tax class mapping applies when the product has none' );
EIM_Test::same( 'DL8.46.2', $lines['Flat rent']['exemption_reason_code'], 'the product wins over its class' );

// Shipping without VAT: its category comes from the shipping tax class, or from the goods when it is "based on cart items".
$zero  = eim_order( array( array( $book, 1 ) ), array( 'shipping' => 15 ) );
$lines = eim_lines_by_name( EmiraIT_Einvoice_Payload::build( $zero ) );
EIM_Test::same( 0.0, $lines['Flat rate']['tax_percent'], 'shipping of zero-rate goods has no VAT' );
EIM_Test::same( 'E', $lines['Flat rate']['tax_category'], 'shipping "based on cart items" takes the category of the goods\' class' );
update_option( 'woocommerce_shipping_tax_class', 'zero-rate' );
$zero  = eim_order( array( array( $book, 1 ) ), array( 'shipping' => 15 ) );
$lines = eim_lines_by_name( EmiraIT_Einvoice_Payload::build( $zero ) );
EIM_Test::same( 'DL8.46.1', isset( $lines['Flat rate']['exemption_reason_code'] ) ? $lines['Flat rate']['exemption_reason_code'] : null, 'shipping with its own tax class takes that class\'s category' );
update_option( 'woocommerce_shipping_tax_class', 'inherit' );
delete_option( 'emirait_einvoice_class_zero-rate' );

$usd     = eim_order( array( array( $chair, 1 ) ), array( 'currency' => 'USD', 'payment' => 'stripe' ) );
$payload = EmiraIT_Einvoice_Payload::build( $usd );
EIM_Test::same( 3.6725, isset( $payload['exchange_rate'] ) ? $payload['exchange_rate'] : null, 'USD gets its AED rate' );
EIM_Test::same( '48', $payload['payment_means_code'], 'Stripe is a card payment' );

$city_only = eim_order( array( array( $chair, 1 ) ), array( 'state' => '', 'city' => 'Sharjah' ) );
EIM_Test::same( 'SHJ', EmiraIT_Einvoice_Payload::build( $city_only )['buyer']['address']['emirate'], 'the emirate from the city when no state is set' );

update_option( 'woocommerce_bacs_accounts', array( array( 'account_name' => 'Demo', 'iban' => 'AE07 0331 2345 6789 0123 456' ) ) );
$bank = eim_order( array( array( $chair, 1 ) ), array( 'payment' => 'bacs' ) );
$payload = EmiraIT_Einvoice_Payload::build( $bank );
EIM_Test::same( array( '30', 'AE070331234567890123456' ), array( $payload['payment_means_code'], isset( $payload['payee_iban'] ) ? $payload['payee_iban'] : null ), 'bank transfer with the IBAN' );

$discounted = eim_order( array( array( $chair, 2 ) ), array( 'fee' => -20 ) );
$lines      = eim_lines_by_name( EmiraIT_Einvoice_Payload::build( $discounted ) );
EIM_Test::same( -20.0, $lines['Loyalty discount']['net_amount'], 'a negative fee is a discount line' );

$foreign = eim_order( array( array( $chair, 1 ) ), array( 'country' => 'IN', 'state' => 'KL', 'city' => 'Kochi' ) );
EIM_Test::same( 'Kerala', EmiraIT_Einvoice_Payload::build( $foreign )['buyer']['address']['emirate'], 'a foreign buyer has its state name' );

// ----------------------------------------------------------------------
EIM_Test::section( 'Sending and status' );
// ----------------------------------------------------------------------

$order = eim_order( array( array( $chair, 2 ), array( $book, 1 ) ), array( 'shipping' => 20 ) );
EIM_Test::answer( 201, 'SUBMITTED', array( 'uuid' => 'uuid-1-' . $run, 'status' => 'submitted' ) );
$res   = EmiraIT_Einvoice_Documents::send( $order );
$order = wc_get_order( $order->get_id() );
$req   = EIM_Test::last_request();
EIM_Test::check( $res instanceof EmiraIT_Einvoice_Response && $res->ok, 'sent' );
EIM_Test::same( 'POST', $req[0], 'a POST' );
EIM_Test::check( '/v1/invoices/simple' === wp_parse_url( $req[1], PHP_URL_PATH ), 'to /v1/invoices/simple', $req[1] );
EIM_Test::check( 0 === strpos( $req[2]['Idempotency-Key'], 'woocommerce-' ), 'with an idempotency key' );
EIM_Test::check( 'Bearer eim_test_integration0000000000000000' === $req[2]['Authorization'], 'with the key' );
EIM_Test::check( 0 === strpos( $req[2]['User-Agent'], 'EmiraIT-WooCommerce/' ), 'with the User-Agent', $req[2]['User-Agent'] );
EIM_Test::same( 'submitted', EmiraIT_Einvoice_Documents::state( $order ), 'the state is submitted' );
EIM_Test::same( 'uuid-1-' . $run, $order->get_meta( '_emirait_uuid' ), 'the uuid is kept' );
EIM_Test::same( (string) $order->get_order_number(), $order->get_meta( '_emirait_number' ), 'the number sent is kept' );
$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
EIM_Test::check( $notes && false !== strpos( $notes[0]->content, 'uuid-1-' . $run ), 'a note on the order' );
$count = count( EIM_Test::$requests );
EIM_Test::same( 'Already sent.', EmiraIT_Einvoice_Documents::send( $order ), 'a sent order is not sent again' );
EIM_Test::same( $count, count( EIM_Test::$requests ), 'and no call is made' );

EIM_Test::answer( 200, 'OK', array( 'uuid' => 'uuid-1-' . $run, 'status' => 'success', 'print_url' => 'https://example.test/pdf', 'compliance_url' => 'https://example.test/c' ) );
EmiraIT_Einvoice_Documents::poll( $order );
$order = wc_get_order( $order->get_id() );
EIM_Test::same( 'accepted', EmiraIT_Einvoice_Documents::state( $order ), 'accepted after the status check' );
EIM_Test::answer( 200, 'OK', array( 'uuid' => 'uuid-1-' . $run, 'status' => 'success', 'print_url' => 'https://example.test/pdf', 'compliance_url' => 'https://example.test/c' ) );
EIM_Test::same( array( 'ok' => true, 'url' => 'https://example.test/pdf' ), EmiraIT_Einvoice_Documents::link( $order, 'pdf' ), 'the PDF link is fetched fresh' );
EIM_Test::same( '', (string) $order->get_meta( 'print_url' ), 'links are not stored' );

$rejected = eim_order( array( array( $chair, 1 ) ) );
EIM_Test::answer( 422, 'VALIDATION_FAILED', array( 'validation_results' => array( array( 'flag' => 'fatal', 'text' => '[ibr-127-ae] Due date.' ) ) ), 'The document failed 1 validation rule.' );
EmiraIT_Einvoice_Documents::send( $rejected );
$rejected = wc_get_order( $rejected->get_id() );
EIM_Test::same( 'rejected', EmiraIT_Einvoice_Documents::state( $rejected ), '422 is rejected' );
EIM_Test::check( false !== strpos( $rejected->get_meta( '_emirait_message' ), 'ibr-127-ae' ), 'with the failed rules' );

$busy = eim_order( array( array( $chair, 1 ) ) );
EIM_Test::answer( 503, 'UPSTREAM_UNAVAILABLE' );
EmiraIT_Einvoice_Documents::send( $busy );
EIM_Test::same( 'to_send', EmiraIT_Einvoice_Documents::state( wc_get_order( $busy->get_id() ) ), '503 is left to send later' );

$account = eim_order( array( array( $chair, 1 ) ) );
EIM_Test::answer( 402, 'SUBSCRIPTION_REQUIRED' );
EmiraIT_Einvoice_Documents::send( $account );
$account = wc_get_order( $account->get_id() );
EIM_Test::same( '', EmiraIT_Einvoice_Documents::state( $account ), 'an account problem leaves the order unsent' );
EIM_Test::check( false !== strpos( $account->get_meta( '_emirait_message' ), 'sandbox' ), 'with a plain message' );

$dup = eim_order( array( array( $chair, 1 ) ) );
EIM_Test::answer( 409, 'DUPLICATE_INVOICE', array( 'existing' => array( 'uuid' => 'uuid-dup-' . $run ) ) );
EmiraIT_Einvoice_Documents::send( $dup );
$dup = wc_get_order( $dup->get_id() );
EIM_Test::same( array( 'submitted', 'uuid-dup-' . $run ), array( EmiraIT_Einvoice_Documents::state( $dup ), $dup->get_meta( '_emirait_uuid' ) ), 'a duplicate takes the existing uuid' );

$queued = eim_order( array( array( $chair, 1 ) ) );
EIM_Test::answer( 202, 'QUEUED', array( 'queue_id' => 'q-' . $run ) );
EmiraIT_Einvoice_Documents::send( $queued );
$queued = wc_get_order( $queued->get_id() );
EIM_Test::same( array( 'queued', 'q-' . $run ), array( EmiraIT_Einvoice_Documents::state( $queued ), $queued->get_meta( '_emirait_uuid' ) ), 'queued keeps the queue id' );
EIM_Test::answer( 404, 'NOT_FOUND' );
EmiraIT_Einvoice_Documents::poll( $queued );
EIM_Test::same( 'queued', EmiraIT_Einvoice_Documents::state( wc_get_order( $queued->get_id() ) ), 'a queued one stays queued while unknown' );
EIM_Test::answer( 200, 'OK', array( 'uuid' => 'real-' . $run, 'status' => 'submitted' ) );
EmiraIT_Einvoice_Documents::poll( $queued );
$queued = wc_get_order( $queued->get_id() );
EIM_Test::same( array( 'submitted', 'real-' . $run ), array( EmiraIT_Einvoice_Documents::state( $queued ), $queued->get_meta( '_emirait_uuid' ) ), 'then gets its network uuid' );

$old = eim_order( array( array( $chair, 1 ) ) );
$old->update_meta_data( '_emirait_state', 'submitted' );
$old->update_meta_data( '_emirait_uuid', 'old-' . $run );
$old->update_meta_data( '_emirait_sent_at', time() - 8 * DAY_IN_SECONDS );
$old->save();
EIM_Test::answer( 200, 'OK', array( 'uuid' => 'old-' . $run, 'status' => 'submitted' ) );
EmiraIT_Einvoice_Documents::poll( $old );
EIM_Test::same( 'unknown', EmiraIT_Einvoice_Documents::state( wc_get_order( $old->get_id() ) ), 'no final answer after a week' );

// ----------------------------------------------------------------------
EIM_Test::section( 'Credit notes' );
// ----------------------------------------------------------------------

$items  = array_values( $order->get_items() );
$chair_item = $items[0];
$refund = wc_create_refund(
	array(
		'order_id'   => $order->get_id(),
		'amount'     => 105,
		'reason'     => 'Returned one chair',
		'line_items' => array(
			$chair_item->get_id() => array(
				'qty'          => 1,
				'refund_total' => 100,
				'refund_tax'   => array( key( $chair_item->get_taxes()['total'] ) => 5 ),
			),
		),
	)
);
EIM_Test::check( $refund instanceof WC_Order_Refund, 'refund created', is_wp_error( $refund ) ? $refund->get_error_message() : null );
EIM_Test::same( null, EmiraIT_Einvoice_Documents::why_not( $refund ), 'the refund of a sent order can be sent' );
$credit = EmiraIT_Einvoice_Payload::build( $refund );
EIM_Test::same( 'credit_note', $credit['type'], 'a credit note' );
EIM_Test::same( $order->get_order_number() . '-CN' . $refund->get_id(), $credit['number'], 'numbered after the order' );
EIM_Test::same( 'DL8.61.1.C', $credit['credit_reason_code'], 'the default reason' );
EIM_Test::same( 'Returned one chair', $credit['credit_reason'], 'the refund reason as text' );
EIM_Test::same( array( 'number' => (string) $order->get_order_number(), 'issue_date' => $order->get_meta( '_emirait_issue_date' ) ), $credit['billing_reference'], 'it refers to the invoice sent' );
EIM_Test::same( 1, count( $credit['lines'] ), 'one line' );
EIM_Test::same( array( 1.0, 100.0, 'S', 5.0 ), array( $credit['lines'][0]['quantity'], $credit['lines'][0]['net_amount'], $credit['lines'][0]['tax_category'], $credit['lines'][0]['tax_percent'] ), 'positive amounts' );
EIM_Test::same( 105.0, $credit['total'], 'the refunded amount' );
EIM_Test::check( ! isset( $credit['due_date'] ) && ! isset( $credit['payment_means_code'] ), 'no due date or payment means' );

$refund->update_meta_data( '_emirait_credit_reason', 'VD' );
$refund->save_meta_data();
$credit = EmiraIT_Einvoice_Payload::build( $refund );
EIM_Test::check( 'VD' === $credit['credit_reason_code'] && ! isset( $credit['billing_reference'] ), 'a volume discount has no invoice reference' );
$refund->update_meta_data( '_emirait_credit_reason', 'DL8.61.1.D' );
$refund->save_meta_data();

EIM_Test::answer( 201, 'SUBMITTED', array( 'uuid' => 'cn-' . $run, 'status' => 'submitted' ) );
EmiraIT_Einvoice_Documents::send( $refund );
$refund = wc_get_order( $refund->get_id() );
EIM_Test::same( 'submitted', EmiraIT_Einvoice_Documents::state( $refund ), 'the credit note is sent' );
EIM_Test::same( 'DL8.61.1.D', EIM_Test::last_request()[3]['credit_reason_code'], 'with the chosen reason' );
$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
EIM_Test::check( false !== strpos( $notes[0]->content, 'Credit note' ), 'the note goes on the order', $notes[0]->content );

$simple = eim_order( array( array( $chair, 2 ) ) );
$simple->update_meta_data( '_emirait_state', 'accepted' );
$simple->save();
$amount_only = wc_create_refund( array( 'order_id' => $simple->get_id(), 'amount' => 21 ) );
$credit      = EmiraIT_Einvoice_Payload::build( $amount_only );
EIM_Test::same( array( 20.0, 5.0, 'S' ), array( $credit['lines'][0]['net_amount'], $credit['lines'][0]['tax_percent'], $credit['lines'][0]['tax_category'] ), 'an amount-only refund is one line at the order\'s rate' );

$mixed = eim_order( array( array( $chair, 1 ), array( $book, 1 ) ) );
$mixed->update_meta_data( '_emirait_state', 'accepted' );
$mixed->save();
$mixed_refund = wc_create_refund( array( 'order_id' => $mixed->get_id(), 'amount' => 30 ) );
EIM_Test::check( false !== strpos( (string) EmiraIT_Einvoice_Payload::problem( $mixed_refund ), 'by line' ), 'an amount-only refund of a mixed order asks for lines' );

$unsent_refund = wc_create_refund( array( 'order_id' => $rejected->get_id(), 'amount' => 10 ) );
EIM_Test::check( null !== EmiraIT_Einvoice_Payload::not_for_einvoicing( $unsent_refund ), 'the refund of an order not sent has no credit note' );

// ----------------------------------------------------------------------
EIM_Test::section( 'Automatic sending' );
// ----------------------------------------------------------------------

update_option( 'emirait_einvoice_auto_send', 'yes' );
update_option( 'emirait_einvoice_send_status', 'completed' );
$auto = eim_order( array( array( $chair, 1 ) ), array( 'status' => 'processing' ) );
EIM_Test::same( '', EmiraIT_Einvoice_Documents::state( wc_get_order( $auto->get_id() ) ), 'not sent while processing' );
$auto->update_status( 'completed' );
$auto = wc_get_order( $auto->get_id() );
EIM_Test::same( 'to_send', EmiraIT_Einvoice_Documents::state( $auto ), 'marked to send when completed' );
EIM_Test::check( as_has_scheduled_action( 'emirait_einvoice_send', array( $auto->get_id() ), 'emirait-einvoice' ), 'a send job is queued' );
EIM_Test::answer( 201, 'SUBMITTED', array( 'uuid' => 'auto-' . $run, 'status' => 'submitted' ) );
EmiraIT_Einvoice_Documents::send_job( $auto->get_id() );
EIM_Test::same( 'submitted', EmiraIT_Einvoice_Documents::state( wc_get_order( $auto->get_id() ) ), 'the job sends it' );

$auto_b2c = eim_order( array( array( $chair, 1 ) ), array( 'trn' => null, 'company' => '', 'status' => 'processing' ) );
$auto_b2c->update_status( 'completed' );
EIM_Test::same( '', EmiraIT_Einvoice_Documents::state( wc_get_order( $auto_b2c->get_id() ) ), 'a consumer order is left alone' );

$auto_bad = eim_order( array( array( $ten, 1 ) ), array( 'status' => 'processing' ) );
$auto_bad->update_status( 'completed' );
$auto_bad = wc_get_order( $auto_bad->get_id() );
EIM_Test::same( 'rejected', EmiraIT_Einvoice_Documents::state( $auto_bad ), 'a business order that cannot be sent says why' );

$auto_refund = wc_create_refund( array( 'order_id' => $auto->get_id(), 'amount' => 10.5 ) );
EIM_Test::same( 'to_send', EmiraIT_Einvoice_Documents::state( wc_get_order( $auto_refund->get_id() ) ), 'its refund is marked to send' );

update_option( 'emirait_einvoice_send_status', 'processing' );
$auto_paid = eim_order( array( array( $chair, 1 ) ), array( 'status' => 'pending' ) );
$auto_paid->update_status( 'processing' );
EIM_Test::same( 'to_send', EmiraIT_Einvoice_Documents::state( wc_get_order( $auto_paid->get_id() ) ), 'sent when paid, if so set' );
update_option( 'emirait_einvoice_auto_send', 'no' );

$waiting = EmiraIT_Einvoice_Documents::find( array( 'to_send' ) );
EIM_Test::check( in_array( $auto_refund->get_id(), $waiting, true ) && in_array( $busy->get_id(), $waiting, true ), 'the recurring job finds orders and refunds to send', $waiting );
EIM_Test::check( in_array( $queued->get_id(), EmiraIT_Einvoice_Documents::find( EmiraIT_Einvoice_Documents::ON_ITS_WAY ), true ), 'and those on their way' );

// ----------------------------------------------------------------------
EIM_Test::section( 'Checkout and settings' );
// ----------------------------------------------------------------------

$block_order = eim_order( array( array( $chair, 1 ) ), array( 'trn' => null ) );
do_action( 'woocommerce_set_additional_field_value', 'emirait/trn', '169-000-000-000-003', 'other', $block_order );
EIM_Test::same( '169000000000003', $block_order->get_meta( '_billing_emirait_trn' ), 'the block checkout TRN lands in the billing meta' );
$posted = EmiraIT_Einvoice_Checkout::posted_data( array( 'billing_emirait_trn' => 'TRN 100 1234 5670 0003' ) );
EIM_Test::same( '100123456700003', $posted['billing_emirait_trn'], 'the classic checkout TRN keeps its digits' );
$errors = new WP_Error();
EmiraIT_Einvoice_Checkout::validate( array( 'billing_emirait_trn' => '12345' ), $errors );
EIM_Test::check( $errors->has_errors(), 'a wrong TRN stops the checkout' );
EIM_Test::check( isset( WC()->countries->get_states( 'AE' )['DXB'] ), 'the emirates are the UAE states' );

EIM_Test::answer( 404, 'NOT_FOUND' );
EIM_Test::answer( 201, 'VAT_ACTIVE', array( 'status' => 'active' ), 'VAT registered.' );
$reg = EmiraIT_Einvoice_Settings::register_trn();
$req = EIM_Test::last_request();
EIM_Test::check( $reg['ok'], 'register TRN', $reg );
EIM_Test::same( array( 'trn' => '104325221000003', 'tin' => '1043252210', 'company_name' => 'Demo Trading LLC', 'company_street' => 'Sheikh Zayed Road, Building 5', 'company_city' => 'Dubai', 'company_state' => 'DXB', 'company_zip' => '' ), $req[3], 'with the seller fields' );

// ----------------------------------------------------------------------
EIM_Test::section( 'Received e-invoices' );
// ----------------------------------------------------------------------

// The list gives only uuids (as the sandbox does); each document is read once for its number, supplier and total.
$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) $admins[0] );
$received_uuids = array( 'rcv-' . $run . '-a', 'rcv-' . $run . '-b' );
$received_list  = static function () use ( $received_uuids ) {
	$items = array();
	foreach ( $received_uuids as $uuid ) {
		$items[] = array( 'uuid' => $uuid, 'direction' => 'in', 'trn' => '104325221000003', 'invoice_number' => null, 'type_code' => null, 'status' => 'received', 'submitted_at' => '2026-12-17T07:24:38+00:00' );
	}
	EIM_Test::answer( 200, 'OK', array( 'items' => $items, 'page' => 1, 'per_page' => 20, 'total' => 2 ) );
};
$received_doc = static function ( $number, $type, $supplier, $total ) {
	EIM_Test::answer( 200, 'OK', array( 'requestPayload' => array(
		'Invoice'                 => array( 'InvoiceNumber' => $number, 'InvoiceTypeCode' => $type, 'IssueDate' => '2026-12-16', 'DocumentCurrencyCode' => 'AED' ),
		'AccountingSupplierParty' => array( 'PartyName' => $supplier, 'PartyTaxCompanyID' => '100111222300003' ),
		'LegalMonetaryTotal'      => array( 'PayableAmount' => $total ),
	) ) );
};
$received_list();
$received_doc( 'SUP-' . $run . '-1', '380', 'Sample Supplier LLC', '1050.00' );
$received_doc( 'SUP-' . $run . '-CN', '381', 'Sample Supplier LLC', '105.00' );
$before = count( EIM_Test::$requests );
ob_start();
EmiraIT_Einvoice_Received::render();
$html = ob_get_clean();
EIM_Test::same( 3, count( EIM_Test::$requests ) - $before, 'the list and each received document are read' );
EIM_Test::check( false !== strpos( $html, 'SUP-' . $run . '-1' ) && false !== strpos( $html, 'SUP-' . $run . '-CN' ), 'the list shows the numbers', $html );
EIM_Test::check( false !== strpos( $html, 'Sample Supplier LLC' ) && false !== strpos( $html, 'AED 1,050.00' ), 'with the supplier and the total' );
EIM_Test::check( false !== strpos( $html, 'Credit note' ), 'and the type' );
$received_list();
$before = count( EIM_Test::$requests );
ob_start();
EmiraIT_Einvoice_Received::render();
$again = ob_get_clean();
EIM_Test::same( 1, count( EIM_Test::$requests ) - $before, 'next time, only the list is read' );
EIM_Test::check( false !== strpos( $again, 'SUP-' . $run . '-1' ), 'and the numbers are still shown' );
foreach ( $received_uuids as $uuid ) {
	delete_transient( EmiraIT_Einvoice_Received::CACHE . md5( $uuid ) );
}

// ----------------------------------------------------------------------

EIM_Test::check( array() === EIM_Test::$answers, 'every mocked answer was used', count( EIM_Test::$answers ) );
update_option( 'emirait_einvoice_api_key', '' );
echo sprintf( "\n%d passed, %d failed\n", EIM_Test::$passed, EIM_Test::$failed );
if ( EIM_Test::$failed ) {
	exit( 1 );
}
