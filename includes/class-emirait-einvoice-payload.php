<?php
/**
 * An order (invoice) or a refund (credit note) as the API's simple invoice JSON. The API builds the PINT AE XML.
 *
 * @package EmiraIT_UAE_Einvoice
 */

defined( 'ABSPATH' ) || exit;

/**
 * Maps WooCommerce orders and refunds to the simple invoice JSON, and says what stops one from being sent.
 */
class EmiraIT_Einvoice_Payload {

	/** Order statuses that are never e-invoiced: nothing was sold (yet). */
	const NOT_SOLD = array( 'pending', 'failed', 'cancelled', 'checkout-draft', 'draft', 'trash', 'auto-draft' );

	/** Payment methods paid by card, by their WooCommerce id. Other ids containing "stripe" or "card" count too. */
	const CARD_METHODS = array( 'woocommerce_payments', 'square_credit_card', 'ppcp-credit-card-gateway', 'checkoutcom_card_payment', 'ngenius', 'telr', 'paytabs_all', 'amazon_payment_services_cc', 'tap' );

	// ------------------------------------------------------------------
	// Which orders are e-invoiced, and what stops one.
	// ------------------------------------------------------------------

	/**
	 * Why this order or refund is not for a UAE e-invoice at all, or null. Auto-send skips these quietly.
	 *
	 * @param WC_Order|WC_Order_Refund $doc The order or refund.
	 * @return string|null
	 */
	public static function not_for_einvoicing( $doc ) {
		$order = self::order_of( $doc );
		if ( ! $order ) {
			return __( 'The order of this refund was deleted.', 'emirait-uae-einvoice' );
		}
		if ( ! EmiraIT_Einvoice_Checkout::buyer_trn( $order ) && ! EmiraIT_Einvoice_Checkout::buyer_endpoint( $order ) ) {
			return __( 'The customer has no TRN, so this order is not e-invoiced: UAE e-invoices are for business customers. Add the TRN to the billing address to send it.', 'emirait-uae-einvoice' );
		}
		if ( $doc instanceof WC_Order_Refund ) {
			$state = EmiraIT_Einvoice_Documents::state( $order );
			if ( ! in_array( $state, EmiraIT_Einvoice_Documents::SENT, true ) && EmiraIT_Einvoice_Documents::TO_SEND !== $state ) {
				return __( 'The order was not sent as a UAE e-invoice, so its refund has no credit note to send.', 'emirait-uae-einvoice' );
			}
			if ( (float) $doc->get_amount() <= 0 ) {
				return __( 'This refund has no amount.', 'emirait-uae-einvoice' );
			}
		} elseif ( in_array( $order->get_status(), self::NOT_SOLD, true ) ) {
			return __( 'Only orders that are paid, on hold or completed are sent as UAE e-invoices.', 'emirait-uae-einvoice' );
		}
		return null;
	}

	/**
	 * What must be fixed before this document can be sent, or null.
	 *
	 * @param WC_Order|WC_Order_Refund $doc The order or refund.
	 * @return string|null
	 */
	public static function problem( $doc ) {
		if ( ! wc_tax_enabled() ) {
			return __( 'Taxes are off in WooCommerce. Turn them on (WooCommerce > Settings > General) and add the UAE VAT rate of 5%.', 'emirait-uae-einvoice' );
		}
		$seller = EmiraIT_Einvoice_Settings::seller();
		if ( ! $seller['trn'] ) {
			return __( "Enter your business's TRN in WooCommerce > Settings > UAE E-Invoicing.", 'emirait-uae-einvoice' );
		}
		$order    = self::order_of( $doc );
		$currency = $order->get_currency();
		if ( 'AED' !== $currency && ! self::exchange_rate( $doc ) ) {
			/* translators: %s: a currency code. */
			return sprintf( __( 'Add the AED exchange rate of %s in WooCommerce > Settings > UAE E-Invoicing > VAT categories and currencies.', 'emirait-uae-einvoice' ), $currency );
		}
		$lines = self::lines( $doc );
		if ( is_string( $lines ) ) {
			return $lines;
		}
		if ( ! $lines ) {
			return __( 'This document has no lines to send.', 'emirait-uae-einvoice' );
		}
		return null;
	}

	// ------------------------------------------------------------------
	// The simple invoice JSON.
	// ------------------------------------------------------------------

	/**
	 * @param WC_Order|WC_Order_Refund $doc The order or refund. Check problem() first.
	 * @return array
	 */
	public static function build( $doc ) {
		$order     = self::order_of( $doc );
		$is_credit = $doc instanceof WC_Order_Refund;

		$payload = array(
			'type'       => $is_credit ? 'credit_note' : 'invoice',
			'number'     => self::number( $doc ),
			'issue_date' => self::issue_date( $doc ),
			'currency'   => $order->get_currency(),
			'seller'     => EmiraIT_Einvoice_Settings::seller(),
			'buyer'      => self::buyer( $order ),
			'lines'      => self::lines( $doc ),
			// What the customer pays: the API states the rounding.
			'total'      => round( abs( (float) ( $is_credit ? $doc->get_amount() : $doc->get_total() ) ), 2 ),
		);

		if ( $is_credit ) {
			$reason                        = EmiraIT_Einvoice_Documents::credit_reason( $doc );
			$payload['credit_reason_code'] = $reason;
			$payload['credit_reason']      = mb_substr( trim( (string) $doc->get_reason() ), 0, 500 );
			if ( 'VD' !== $reason ) {
				$payload['billing_reference'] = array(
					'number'     => self::sent_or( $order, '_emirait_number', self::number( $order ) ),
					'issue_date' => self::sent_or( $order, '_emirait_issue_date', self::issue_date( $order ) ),
				);
			}
		} else {
			$payload['due_date'] = $payload['issue_date'];
			$payload             = array_merge( $payload, self::payment_means( $order ) );
		}
		if ( 'AED' !== $payload['currency'] ) {
			$payload['exchange_rate'] = self::exchange_rate( $doc );
		}

		/**
		 * The simple invoice JSON of an order or refund, just before it is validated or sent.
		 *
		 * @param array                    $payload See https://www.emirait.com/e-invoicing/api-integration/docs.
		 * @param WC_Order|WC_Order_Refund $doc     The order or refund.
		 */
		$payload = apply_filters( 'emirait_einvoice_payload', $payload, $doc );
		return EmiraIT_Einvoice_Util::clean( $payload );
	}

	/**
	 * The e-invoice number: the order number, or "<order number>-CN<refund id>" for a credit note.
	 *
	 * @param WC_Order|WC_Order_Refund $doc The order or refund.
	 * @return string
	 */
	public static function number( $doc ) {
		$order  = self::order_of( $doc );
		$number = $doc instanceof WC_Order_Refund
			? $order->get_order_number() . '-CN' . $doc->get_id()
			: $order->get_order_number();
		/**
		 * The number of the e-invoice or credit note, for example the one of an invoice PDF plugin.
		 *
		 * @param string                   $number The number.
		 * @param WC_Order|WC_Order_Refund $doc    The order or refund.
		 */
		return mb_substr( (string) apply_filters( 'emirait_einvoice_number', $number, $doc ), 0, 200 );
	}

	/**
	 * The date of the order or refund, in the site's time zone.
	 *
	 * @param WC_Order|WC_Order_Refund $doc The order or refund.
	 * @return string
	 */
	public static function issue_date( $doc ) {
		$date = $doc->get_date_created();
		return $date ? $date->date( 'Y-m-d' ) : current_time( 'Y-m-d' );
	}

	/**
	 * The buyer from the billing address (or the shipping address when the billing one has no street).
	 *
	 * @param WC_Order $order The order.
	 * @return array
	 */
	public static function buyer( $order ) {
		$type    = '' !== trim( $order->get_billing_address_1() ) || '' === trim( $order->get_shipping_address_1() ) ? 'billing' : 'shipping';
		$get     = static function ( $field ) use ( $order, $type ) {
			$method = "get_{$type}_{$field}";
			return trim( (string) $order->$method() );
		};
		$country = strtoupper( $get( 'country' ) ? $get( 'country' ) : 'AE' );
		$state   = $get( 'state' );
		$city    = $get( 'city' );
		if ( 'AE' === $country ) {
			$emirate = EmiraIT_Einvoice_Util::emirate_code( $state, $city );
			$region  = $emirate ? $emirate : $state;
		} else {
			$states = WC()->countries ? WC()->countries->get_states( $country ) : array();
			$region = is_array( $states ) && isset( $states[ $state ] ) ? html_entity_decode( $states[ $state ], ENT_QUOTES ) : $state;
			$region = '' !== $region ? $region : $city; // Many countries have no states in WooCommerce.
		}
		$company = trim( $order->get_billing_company() );
		$name    = '' !== $company ? $company : trim( $order->get_formatted_billing_full_name() );

		return array(
			'name'     => mb_substr( $name, 0, 300 ),
			'trn'      => EmiraIT_Einvoice_Checkout::buyer_trn( $order ),
			'endpoint' => EmiraIT_Einvoice_Checkout::buyer_endpoint( $order ),
			'address'  => array(
				'street'            => $get( 'address_1' ),
				'additional_street' => $get( 'address_2' ),
				'city'              => $city,
				'postal_code'       => $get( 'postcode' ),
				'emirate'           => $region,
				'country'           => $country,
			),
		);
	}

	/**
	 * The lines of an order (products, shipping, fees) or of a refund, as the API wants them. A text when a line
	 * cannot be stated on a UAE e-invoice.
	 *
	 * @param WC_Order|WC_Order_Refund $doc The order or refund.
	 * @return array|string
	 */
	public static function lines( $doc ) {
		$lines = array();
		foreach ( $doc->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			$line = self::line( $item );
			if ( is_string( $line ) ) {
				return $line;
			}
			if ( $line ) {
				$lines[] = $line;
			}
		}
		if ( $doc instanceof WC_Order_Refund ) {
			$rest = self::refund_rest( $doc, $lines );
			if ( is_string( $rest ) ) {
				return $rest;
			}
			if ( $rest ) {
				$lines[] = $rest;
			}
		}
		$unit = strtoupper( trim( (string) EmiraIT_Einvoice_Settings::get( 'unit_code', 'C62' ) ) );
		foreach ( $lines as &$line ) {
			if ( 'line_item' === $line['type'] ) {
				$line['unit_code'] = preg_match( '/^[A-Z0-9]{1,3}$/', $unit ) ? $unit : 'C62';
			}
			unset( $line['type'], $line['tax'] );
		}
		return $lines;
	}

	/**
	 * One line. Refund lines hold negative amounts in WooCommerce; a credit note's are positive.
	 *
	 * @param WC_Order_Item $item A product, shipping or fee line.
	 * @return array|string|null Null for an empty line.
	 */
	private static function line( $item ) {
		$sign     = $item->get_order() instanceof WC_Order_Refund ? -1 : 1;
		$net      = round( $sign * (float) $item->get_total(), 2 );
		$quantity = $item instanceof WC_Order_Item_Product ? $sign * (float) $item->get_quantity() : 1.0;
		if ( 0.0 === $net && 0.0 === (float) $quantity ) {
			return null;
		}
		if ( $item instanceof WC_Order_Item_Shipping && 0.0 === $net ) {
			return null; // Free shipping.
		}
		$quantity = $quantity ? $quantity : 1.0; // An amount refunded on a line without returning items.

		$found   = self::percent( $item );
		$percent = EmiraIT_Einvoice_Util::vat_rate( $found );
		if ( null === $percent ) {
			return sprintf(
				/* translators: 1: line name, 2: its VAT rate. */
				__( '"%1$s" has VAT of %2$s%%. UAE e-invoices support VAT of 5%% or 0%% only.', 'emirait-uae-einvoice' ),
				$item->get_name(),
				wc_format_decimal( $found, 2, true )
			);
		}
		$tax = $percent > 0 ? array( 'category' => 'S' ) : self::zero_category( $item );

		$line = array(
			'type'                  => $item->get_type(),
			'name'                  => mb_substr( self::name( $item ), 0, 500 ),
			'sku'                   => null,
			'quantity'              => $quantity,
			'unit_code'             => $item instanceof WC_Order_Item_Product ? null : 'C62',
			'unit_price'            => round( $net / $quantity, 6 ),
			// After coupons, excluding VAT, in the order currency.
			'net_amount'            => $net,
			'tax_category'          => $tax['category'],
			'tax_percent'           => $percent,
			'exemption_reason_code' => isset( $tax['code'] ) ? $tax['code'] : null,
			'exemption_reason'      => isset( $tax['reason'] ) ? $tax['reason'] : null,
			'tax'                   => $tax,
		);
		if ( $item instanceof WC_Order_Item_Product ) {
			$product     = $item->get_product();
			$line['sku'] = $product ? mb_substr( (string) $product->get_sku(), 0, 100 ) : null;
		}
		return $line;
	}

	/**
	 * The name of a line. A refunded amount with no name of its own takes the order line's name.
	 *
	 * @param WC_Order_Item $item The line.
	 * @return string
	 */
	private static function name( $item ) {
		$name = trim( wp_strip_all_tags( (string) $item->get_name() ) );
		if ( '' !== $name ) {
			return $name;
		}
		if ( $item instanceof WC_Order_Item_Shipping ) {
			return __( 'Shipping', 'emirait-uae-einvoice' );
		}
		return $item instanceof WC_Order_Item_Fee ? __( 'Fee', 'emirait-uae-einvoice' ) : __( 'Item', 'emirait-uae-einvoice' );
	}

	/**
	 * The VAT rate of a line: the sum of the WooCommerce tax rates applied to it. When a rate was deleted since,
	 * the rate is worked out from the amounts.
	 *
	 * @param WC_Order_Item $item The line.
	 * @return float
	 */
	public static function percent( $item ) {
		$taxes   = $item->get_taxes();
		$applied = isset( $taxes['total'] ) && is_array( $taxes['total'] ) ? $taxes['total'] : array();
		$percent = 0.0;
		foreach ( $applied as $rate_id => $amount ) {
			if ( '' === $amount || null === $amount ) {
				continue;
			}
			$rate = WC_Tax::_get_tax_rate( $rate_id );
			if ( ! $rate ) {
				$net = abs( (float) $item->get_total() );
				return $net > 0 ? round( abs( (float) $item->get_total_tax() ) / $net * 100, 2 ) : 0.0;
			}
			$percent += (float) $rate['tax_rate'];
		}
		return round( $percent, 3 );
	}

	/**
	 * The UAE category of a line without VAT: the product's own setting, else its tax class's.
	 *
	 * @param WC_Order_Item $item The line.
	 * @return array{category: string, code?: string, reason?: string}
	 */
	private static function zero_category( $item ) {
		$value  = '';
		$reason = '';
		if ( $item instanceof WC_Order_Item_Product && $item->get_product() ) {
			$product = $item->get_product();
			$parent  = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : null;
			foreach ( array_filter( array( $product, $parent ) ) as $source ) {
				if ( '' === $value ) {
					$value  = (string) $source->get_meta( '_emirait_vat_category' );
					$reason = (string) $source->get_meta( '_emirait_out_of_scope_reason' );
				}
			}
		}
		if ( '' === $value ) {
			$value = EmiraIT_Einvoice_Settings::class_category( self::tax_class( $item ) );
		}
		if ( 0 === strpos( $value, 'E:' ) ) {
			return array(
				'category' => 'E',
				'code'     => substr( $value, 2 ),
			);
		}
		if ( 'O' === $value ) {
			$reason = '' !== trim( $reason ) ? $reason : (string) EmiraIT_Einvoice_Settings::get( 'out_of_scope_reason', 'Outside the scope of UAE VAT' );
			return array(
				'category' => 'O',
				'reason'   => mb_substr( $reason, 0, 500 ),
			);
		}
		return array( 'category' => 'Z' );
	}

	/**
	 * The tax class of a line, '' for the standard class. Shipping takes the shop's shipping tax class; when that is
	 * "based on cart items", it takes the class of the order's products, as WooCommerce does: standard when any
	 * product is standard, else the first product's class.
	 *
	 * @param WC_Order_Item $item The line.
	 * @return string
	 */
	private static function tax_class( $item ) {
		if ( ! $item instanceof WC_Order_Item_Shipping ) {
			return is_callable( array( $item, 'get_tax_class' ) ) ? (string) $item->get_tax_class() : '';
		}
		$class = (string) get_option( 'woocommerce_shipping_tax_class', 'inherit' );
		if ( 'inherit' !== $class ) {
			return $class;
		}
		$order = self::order_of( $item->get_order() );
		if ( ! $order ) {
			return '';
		}
		$classes = array();
		foreach ( $order->get_items( 'line_item' ) as $line ) {
			$classes[] = (string) $line->get_tax_class();
		}
		return ! $classes || in_array( '', $classes, true ) ? '' : $classes[0];
	}

	/**
	 * The part of a refund not entered on its lines (a refund of an amount only). It becomes one line, which is
	 * possible when the order has one VAT rate and category.
	 *
	 * @param WC_Order_Refund $refund The refund.
	 * @param array           $lines  Its lines so far.
	 * @return array|string|null
	 */
	private static function refund_rest( $refund, array $lines ) {
		$entered = 0.0;
		foreach ( $refund->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			$entered += abs( (float) $item->get_total() ) + abs( (float) $item->get_total_tax() );
		}
		$rest = round( abs( (float) $refund->get_amount() ) - $entered, 2 );
		if ( $rest < 0.01 ) {
			return null;
		}

		$order = self::order_of( $refund );
		$kinds = array();
		foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			if ( 0.0 === round( (float) $item->get_total(), 2 ) ) {
				continue;
			}
			$line = self::line( $item );
			if ( is_array( $line ) ) {
				$kinds[ $line['tax_percent'] . '|' . wp_json_encode( $line['tax'] ) ] = $line;
			}
		}
		if ( 1 !== count( $kinds ) ) {
			return __( 'This refund is an amount only, and the order has lines with different VAT. Refund it by line (the quantity or amount of each line), so each part has its VAT.', 'emirait-uae-einvoice' );
		}
		$model = reset( $kinds );
		$net   = round( $rest / ( 1 + $model['tax_percent'] / 100 ), 2 );
		return array_merge(
			$model,
			array(
				'type'       => 'refund',
				/* translators: %s: order number. */
				'name'       => sprintf( __( 'Refund of order %s', 'emirait-uae-einvoice' ), $order->get_order_number() ),
				'sku'        => null,
				'quantity'   => 1.0,
				'unit_code'  => 'C62',
				'unit_price' => $net,
				'net_amount' => $net,
			)
		);
	}

	/**
	 * How the order is paid: cash on delivery 10, cheque 20, bank transfer with an IBAN 30, card 48, else 1.
	 *
	 * @param WC_Order $order The order.
	 * @return array
	 */
	public static function payment_means( $order ) {
		$method = (string) $order->get_payment_method();
		$means  = array( 'payment_means_code' => '1' );
		if ( 'cod' === $method ) {
			$means = array( 'payment_means_code' => '10' );
		} elseif ( 'cheque' === $method ) {
			$means = array( 'payment_means_code' => '20' );
		} elseif ( 'bacs' === $method ) {
			foreach ( (array) get_option( 'woocommerce_bacs_accounts', array() ) as $account ) {
				$iban = strtoupper( preg_replace( '/\s+/', '', isset( $account['iban'] ) ? (string) $account['iban'] : '' ) );
				if ( strlen( $iban ) >= 15 && ctype_alpha( substr( $iban, 0, 2 ) ) ) {
					$means = array(
						'payment_means_code' => '30',
						'payee_iban'         => $iban,
					);
					break;
				}
			}
		} elseif ( in_array( $method, self::CARD_METHODS, true ) || false !== strpos( $method, 'stripe' ) || false !== strpos( $method, 'card' ) ) {
			$means = array( 'payment_means_code' => '48' );
		}
		/**
		 * The payment means of an order: payment_means_code (UNCL4461) and, for 30, payee_iban.
		 *
		 * @param array    $means The payment means.
		 * @param WC_Order $order The order.
		 */
		return apply_filters( 'emirait_einvoice_payment_means', $means, $order );
	}

	/**
	 * The AED value of one unit of the document's currency, or null when unknown.
	 *
	 * @param WC_Order|WC_Order_Refund $doc The order or refund.
	 * @return float|null
	 */
	public static function exchange_rate( $doc ) {
		$currency = self::order_of( $doc )->get_currency();
		$rates    = EmiraIT_Einvoice_Settings::exchange_rates();
		/**
		 * The AED value of one unit of a currency, for the e-invoice of an order or refund in that currency.
		 *
		 * @param float|null               $rate     From the settings.
		 * @param string                   $currency The currency.
		 * @param WC_Order|WC_Order_Refund $doc      The order or refund.
		 */
		$rate = apply_filters( 'emirait_einvoice_exchange_rate', isset( $rates[ $currency ] ) ? $rates[ $currency ] : null, $currency, $doc );
		return $rate > 0 ? round( (float) $rate, 6 ) : null;
	}

	/**
	 * The order of a refund, or the order itself.
	 *
	 * @param WC_Order|WC_Order_Refund $doc The order or refund.
	 * @return WC_Order|null
	 */
	public static function order_of( $doc ) {
		if ( $doc instanceof WC_Order_Refund ) {
			$order = wc_get_order( $doc->get_parent_id() );
			return $order instanceof WC_Order ? $order : null;
		}
		return $doc;
	}

	/**
	 * A value stored when the document was sent, else the given one.
	 *
	 * @param WC_Abstract_Order $doc      The order or refund.
	 * @param string            $key      The meta key.
	 * @param string            $fallback The value now.
	 * @return string
	 */
	private static function sent_or( $doc, $key, $fallback ) {
		$value = (string) $doc->get_meta( $key );
		return '' !== $value ? $value : $fallback;
	}
}
