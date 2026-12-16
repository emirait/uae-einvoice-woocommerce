<?php
/**
 * The buyer's TRN (classic and block checkout, My Account, the order screen) and the UAE emirates as states.
 *
 * Everything ends up in the order meta "_billing_emirait_trn" (and the customer's "billing_emirait_trn").
 *
 * @package EmiraIT_UAE_Einvoice
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checkout and address fields.
 */
class EmiraIT_Einvoice_Checkout {

	const BLOCK_FIELD = 'emirait/trn';

	public static function init() {
		add_filter( 'woocommerce_states', array( __CLASS__, 'states' ) );
		add_filter( 'woocommerce_get_country_locale', array( __CLASS__, 'locale' ) );

		add_filter( 'woocommerce_admin_billing_fields', array( __CLASS__, 'admin_fields' ) );
		add_filter( 'woocommerce_customer_meta_fields', array( __CLASS__, 'profile_fields' ) );

		if ( 'yes' !== EmiraIT_Einvoice_Settings::get( 'checkout_trn', 'yes' ) ) {
			return;
		}
		add_filter( 'woocommerce_billing_fields', array( __CLASS__, 'billing_fields' ) );
		add_filter( 'woocommerce_checkout_posted_data', array( __CLASS__, 'posted_data' ) );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate' ), 10, 2 );
		add_action( 'woocommerce_after_save_address_validation', array( __CLASS__, 'validate_address' ), 10, 2 );

		add_action( 'woocommerce_init', array( __CLASS__, 'register_block_field' ) );
		add_action( 'woocommerce_set_additional_field_value', array( __CLASS__, 'save_block_field' ), 10, 4 );
	}

	/**
	 * The seven emirates as the UAE's states, when WooCommerce has none. The keys are the codes the API uses.
	 *
	 * @param array $states States by country.
	 * @return array
	 */
	public static function states( $states ) {
		if ( empty( $states['AE'] ) ) {
			$states['AE'] = array();
			foreach ( EmiraIT_Einvoice_Util::EMIRATE_NAMES as $code => $name ) {
				$states['AE'][ $code ] = $name;
			}
		}
		return $states;
	}

	/**
	 * Calls the UAE's state an emirate.
	 *
	 * @param array $locale Address formats by country.
	 * @return array
	 */
	public static function locale( $locale ) {
		$locale['AE']['state'] = array_merge(
			isset( $locale['AE']['state'] ) ? (array) $locale['AE']['state'] : array(),
			array( 'label' => __( 'Emirate', 'emirait-uae-einvoice' ) )
		);
		return $locale;
	}

	/** The checkout and My Account field. */
	public static function billing_fields( $fields ) {
		$fields['billing_emirait_trn'] = array(
			'label'       => __( 'TRN (for a tax invoice)', 'emirait-uae-einvoice' ),
			'description' => __( 'Business customers: your 15-digit VAT number.', 'emirait-uae-einvoice' ),
			'required'    => false,
			'class'       => array( 'form-row-wide' ),
			'priority'    => 35,
			'maxlength'   => 25,
		);
		return $fields;
	}

	/**
	 * Keeps only the digits of a typed TRN.
	 *
	 * @param array $data The posted checkout data.
	 * @return array
	 */
	public static function posted_data( $data ) {
		if ( ! empty( $data['billing_emirait_trn'] ) ) {
			$trn                         = EmiraIT_Einvoice_Util::uae_trn_of( $data['billing_emirait_trn'] );
			$data['billing_emirait_trn'] = $trn ? $trn : $data['billing_emirait_trn'];
		}
		return $data;
	}

	/**
	 * @param array    $data   The posted checkout data.
	 * @param WP_Error $errors The checkout errors.
	 */
	public static function validate( $data, $errors ) {
		if ( ! empty( $data['billing_emirait_trn'] ) && ! EmiraIT_Einvoice_Util::uae_trn_of( $data['billing_emirait_trn'] ) ) {
			$errors->add( 'billing_emirait_trn', self::invalid_message() );
		}
	}

	/**
	 * My Account > Addresses.
	 *
	 * @param int    $user_id      The customer.
	 * @param string $address_type billing or shipping.
	 */
	public static function validate_address( $user_id, $address_type ) {
		// WooCommerce checked its nonce before this action.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$value = isset( $_POST['billing_emirait_trn'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_emirait_trn'] ) ) : '';
		if ( 'billing' === $address_type && '' !== $value && ! EmiraIT_Einvoice_Util::uae_trn_of( $value ) ) {
			wc_add_notice( self::invalid_message(), 'error' );
		}
	}

	private static function invalid_message() {
		return __( 'A UAE TRN has 15 digits and starts with 1. Leave it empty if you do not have one.', 'emirait-uae-einvoice' );
	}

	/** The block checkout field (WooCommerce 8.9 and later). */
	public static function register_block_field() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'                => self::BLOCK_FIELD,
				'label'             => __( 'TRN (for a tax invoice)', 'emirait-uae-einvoice' ),
				'optionalLabel'     => __( 'TRN, business customers (optional)', 'emirait-uae-einvoice' ),
				'location'          => 'contact',
				'type'              => 'text',
				'required'          => false,
				'attributes'        => array(
					'autocomplete' => 'off',
					'maxLength'    => 25,
				),
				'sanitize_callback' => static function ( $value ) {
					$trn = EmiraIT_Einvoice_Util::uae_trn_of( $value );
					return $trn ? $trn : trim( (string) $value );
				},
				'validate_callback' => static function ( $value ) {
					if ( '' !== trim( (string) $value ) && ! EmiraIT_Einvoice_Util::uae_trn_of( $value ) ) {
						return new WP_Error( 'emirait_invalid_trn', self::invalid_message() );
					}
					return true;
				},
			)
		);
	}

	/**
	 * Copies the block field to the meta the classic checkout uses, so the rest of the plugin reads one place.
	 *
	 * @param string               $key    The field id.
	 * @param mixed                $value  Its value.
	 * @param string               $group  billing, shipping or other.
	 * @param WC_Order|WC_Customer $object The order or the customer.
	 */
	public static function save_block_field( $key, $value, $group, $object ) {
		if ( self::BLOCK_FIELD !== $key ) {
			return;
		}
		$trn = (string) EmiraIT_Einvoice_Util::uae_trn_of( $value );
		if ( $object instanceof WC_Order ) {
			$object->update_meta_data( '_billing_emirait_trn', $trn );
		} elseif ( $object instanceof WC_Customer ) {
			$object->update_meta_data( 'billing_emirait_trn', $trn );
		}
	}

	/**
	 * The order screen's billing address: the TRN and, for buyers without one, a Peppol address.
	 *
	 * @param array $fields Billing fields.
	 * @return array
	 */
	public static function admin_fields( $fields ) {
		$fields['emirait_trn']    = array(
			'label' => __( 'TRN', 'emirait-uae-einvoice' ),
			'show'  => true,
		);
		$fields['emirait_peppol'] = array(
			'label'       => __( 'Peppol address', 'emirait-uae-einvoice' ),
			'description' => __( 'Only for a business buyer without a UAE TRN, as scheme:id (for example 0088:1234567890123).', 'emirait-uae-einvoice' ),
			'show'        => false,
		);
		return $fields;
	}

	/**
	 * The customer's user profile.
	 *
	 * @param array $fields Profile fields.
	 * @return array
	 */
	public static function profile_fields( $fields ) {
		if ( isset( $fields['billing']['fields'] ) ) {
			$fields['billing']['fields']['billing_emirait_trn'] = array(
				'label'       => __( 'TRN', 'emirait-uae-einvoice' ),
				'description' => __( 'UAE VAT number (15 digits).', 'emirait-uae-einvoice' ),
			);
		}
		return $fields;
	}

	/**
	 * The buyer TRN of an order, or null.
	 *
	 * @param WC_Order $order The order.
	 * @return string|null
	 */
	public static function buyer_trn( $order ) {
		return EmiraIT_Einvoice_Util::uae_trn_of( $order->get_meta( '_billing_emirait_trn' ) );
	}

	/**
	 * The Peppol address of a buyer without a TRN ("scheme:id"), or null.
	 *
	 * @param WC_Order $order The order.
	 * @return string|null
	 */
	public static function buyer_endpoint( $order ) {
		$value = preg_replace( '/\s+/', '', (string) $order->get_meta( '_billing_emirait_peppol' ) );
		return preg_match( '/^\d{4}:\S+$/', $value ) ? $value : null;
	}
}
