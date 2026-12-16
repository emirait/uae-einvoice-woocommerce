<?php
/**
 * The settings: where they are stored, the API client built from them, and the two connection buttons.
 *
 * @package EmiraIT_UAE_Einvoice
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings under WooCommerce > Settings > UAE E-Invoicing.
 */
class EmiraIT_Einvoice_Settings {

	const PREFIX = 'emirait_einvoice_';

	const DEFAULT_RATES = 'USD = 3.6725';

	public static function init() {
		add_filter(
			'woocommerce_get_settings_pages',
			static function ( $pages ) {
				require_once EMIRAIT_EINVOICE_DIR . 'includes/class-emirait-einvoice-settings-page.php';
				$pages[] = new EmiraIT_Einvoice_Settings_Page();
				return $pages;
			}
		);
		add_action( 'wp_ajax_emirait_einvoice_test', array( __CLASS__, 'ajax_test' ) );
		add_action( 'wp_ajax_emirait_einvoice_register', array( __CLASS__, 'ajax_register' ) );
	}

	/**
	 * One setting.
	 *
	 * @param string $name    Name without the prefix.
	 * @param mixed  $default Value when unset.
	 * @return mixed
	 */
	public static function get( $name, $default = '' ) {
		return get_option( self::PREFIX . $name, $default );
	}

	/** The API key: EMIRAIT_EINVOICE_API_KEY in wp-config.php wins over the saved one. */
	public static function api_key() {
		if ( defined( 'EMIRAIT_EINVOICE_API_KEY' ) && constant( 'EMIRAIT_EINVOICE_API_KEY' ) ) {
			return trim( (string) constant( 'EMIRAIT_EINVOICE_API_KEY' ) );
		}
		return trim( (string) self::get( 'api_key' ) );
	}

	/** Has a key: the shop takes part in e-invoicing. */
	public static function is_ready() {
		return null !== EmiraIT_Einvoice_Util::environment( self::api_key() );
	}

	/** Whether orders and refunds are sent by themselves. */
	public static function auto_send() {
		return 'yes' === self::get( 'auto_send', 'no' );
	}

	/**
	 * The API client with the saved key.
	 *
	 * @return EmiraIT_Einvoice_Api
	 */
	public static function client() {
		$versions = sprintf( 'WooCommerce %s; WordPress %s', defined( 'WC_VERSION' ) ? WC_VERSION : '?', get_bloginfo( 'version' ) );
		$base     = trim( (string) self::get( 'base_url' ) );
		return new EmiraIT_Einvoice_Api( self::api_key(), $base ? $base : null, $versions );
	}

	/** The store address, as WooCommerce has it: defaults for the seller fields. */
	public static function store_defaults() {
		$country = explode( ':', (string) get_option( 'woocommerce_default_country', 'AE' ) );
		$city    = (string) get_option( 'woocommerce_store_city', '' );
		return array(
			'name'     => get_bloginfo( 'name' ),
			'street'   => (string) get_option( 'woocommerce_store_address', '' ),
			'street2'  => (string) get_option( 'woocommerce_store_address_2', '' ),
			'city'     => $city,
			'postcode' => (string) get_option( 'woocommerce_store_postcode', '' ),
			'emirate'  => (string) EmiraIT_Einvoice_Util::emirate_code( isset( $country[1] ) ? $country[1] : '', $city ),
		);
	}

	/**
	 * The seller as the API wants it. Empty fields fall back to the store address.
	 *
	 * @return array
	 */
	public static function seller() {
		$defaults = self::store_defaults();
		$value    = static function ( $name ) use ( $defaults ) {
			$saved = trim( (string) self::get( 'seller_' . $name ) );
			return '' !== $saved ? $saved : $defaults[ $name ];
		};
		return array(
			'trn'     => EmiraIT_Einvoice_Util::trn_of( self::get( 'seller_trn' ) ),
			'name'    => $value( 'name' ),
			'address' => array(
				'street'            => $value( 'street' ),
				'additional_street' => $value( 'street2' ),
				'city'              => $value( 'city' ),
				'postal_code'       => $value( 'postcode' ),
				'emirate'           => $value( 'emirate' ),
			),
		);
	}

	/**
	 * The UAE category of a WooCommerce tax class at 0%: "Z", "E:DL8.46.x" or "O".
	 *
	 * @param string $tax_class The class slug ("" is the standard class).
	 * @return string
	 */
	public static function class_category( $tax_class ) {
		$slug = '' === (string) $tax_class ? 'standard' : sanitize_key( $tax_class );
		return (string) self::get( 'class_' . $slug, 'Z' );
	}

	/** The AED value of one unit of each currency the shop sells in. */
	public static function exchange_rates() {
		return EmiraIT_Einvoice_Util::parse_rates( self::get( 'exchange_rates', self::DEFAULT_RATES ) );
	}

	/** The categories a tax class or a product can map to, for select fields. */
	public static function category_options() {
		$options = array( 'Z' => __( 'Zero rated', 'emirait-uae-einvoice' ) );
		foreach ( EmiraIT_Einvoice_Util::EXEMPTION_CODES as $code => $label ) {
			/* translators: %s: the reason a supply is exempt, with its article of the VAT law. */
			$options[ 'E:' . $code ] = sprintf( __( 'Exempt: %s', 'emirait-uae-einvoice' ), $label );
		}
		$options['O'] = __( 'Out of scope of UAE VAT', 'emirait-uae-einvoice' );
		return $options;
	}

	/** The credit note reasons, for select fields. */
	public static function credit_reason_options() {
		$options = array();
		foreach ( EmiraIT_Einvoice_Util::CREDIT_REASONS as $code => $label ) {
			$options[ $code ] = $label . ' (' . $code . ')';
		}
		return $options;
	}

	// ------------------------------------------------------------------
	// The buttons on the settings page.
	// ------------------------------------------------------------------

	public static function ajax_test() {
		check_ajax_referer( 'emirait_einvoice_settings' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'emirait-uae-einvoice' ) ), 403 );
		}
		$client = self::client();
		if ( ! $client->environment() ) {
			wp_send_json(
				array(
					'ok'      => false,
					'message' => __( 'Enter an EmiraIT API key (eim_test_… or eim_live_…) and save first.', 'emirait-uae-einvoice' ),
					'get_key' => true,
				)
			);
		}
		$res = $client->account();
		if ( $res->ok ) {
			$env = 'live' === $client->environment() ? __( 'Live', 'emirait-uae-einvoice' ) : __( 'Sandbox', 'emirait-uae-einvoice' );
			/* translators: %s: Live or Sandbox. */
			wp_send_json( array( 'ok' => true, 'message' => sprintf( __( 'Connected to EmiraIT (%s).', 'emirait-uae-einvoice' ), $env ) ) );
		}
		wp_send_json( array( 'ok' => false, 'message' => $res->explain(), 'get_key' => $res->is_account_problem() ) );
	}

	/** Registers the shop's TRN with EmiraIT, so its invoices can be sent and its received e-invoices read. */
	public static function ajax_register() {
		check_ajax_referer( 'emirait_einvoice_settings' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'emirait-uae-einvoice' ) ), 403 );
		}
		wp_send_json( self::register_trn() );
	}

	/** @return array{ok: bool, message: string, get_key?: bool} */
	public static function register_trn() {
		$client = self::client();
		if ( ! $client->environment() ) {
			return array(
				'ok'      => false,
				'message' => __( 'Enter an EmiraIT API key and save first.', 'emirait-uae-einvoice' ),
				'get_key' => true,
			);
		}
		$seller = self::seller();
		$trn    = $seller['trn'];
		if ( ! $trn ) {
			return array( 'ok' => false, 'message' => __( "Enter your business's 15-digit TRN and save first.", 'emirait-uae-einvoice' ) );
		}

		$existing = $client->vat( $trn );
		if ( $existing->ok ) {
			$status = isset( $existing->data['status'] ) ? (string) $existing->data['status'] : '?';
			return array(
				'ok'      => 'active' === $status,
				/* translators: 1: TRN, 2: its status at EmiraIT. */
				'message' => sprintf( __( 'TRN %1$s is registered with EmiraIT (status: %2$s).', 'emirait-uae-einvoice' ), $trn, $status ),
			);
		}
		if ( 404 !== $existing->status ) {
			return array( 'ok' => false, 'message' => $existing->explain(), 'get_key' => $existing->is_account_problem() );
		}

		$address = $seller['address'];
		$res     = $client->register_vat(
			array(
				'trn'            => $trn,
				'tin'            => substr( $trn, 0, 10 ),
				'company_name'   => $seller['name'],
				'company_street' => $address['street'],
				'company_city'   => $address['city'],
				'company_state'  => $address['emirate'],
				'company_zip'    => $address['postal_code'],
			)
		);
		return array( 'ok' => $res->ok, 'message' => $res->explain(), 'get_key' => $res->is_account_problem() );
	}
}
