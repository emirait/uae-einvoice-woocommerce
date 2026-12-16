<?php
/**
 * The settings tab. Loaded only when WooCommerce builds its settings pages.
 *
 * @package EmiraIT_UAE_Einvoice
 */

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce > Settings > UAE E-Invoicing.
 */
class EmiraIT_Einvoice_Settings_Page extends WC_Settings_Page {

	public function __construct() {
		$this->id    = 'emirait_einvoice';
		$this->label = __( 'UAE E-Invoicing', 'emirait-uae-einvoice' );
		parent::__construct();

		add_action( 'woocommerce_admin_field_emirait_api_key', array( $this, 'api_key_field' ) );
		add_action( 'woocommerce_admin_field_emirait_buttons', array( $this, 'buttons_field' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_emirait_einvoice_api_key', array( $this, 'sanitize_api_key' ), 10, 3 );
		add_filter( 'woocommerce_admin_settings_sanitize_option_emirait_einvoice_seller_trn', array( $this, 'sanitize_trn' ) );
	}

	protected function get_own_sections() {
		return array(
			''      => __( 'Connection and sending', 'emirait-uae-einvoice' ),
			'taxes' => __( 'VAT categories and currencies', 'emirait-uae-einvoice' ),
		);
	}

	protected function get_settings_for_default_section() {
		$p        = EmiraIT_Einvoice_Settings::PREFIX;
		$defaults = EmiraIT_Einvoice_Settings::store_defaults();
		$emirates = array( '' => __( 'Choose…', 'emirait-uae-einvoice' ) ) + EmiraIT_Einvoice_Util::EMIRATE_NAMES;
		/* translators: %s: the value WooCommerce's store address holds. */
		$from_store = __( 'Leave empty to use the store address: %s', 'emirait-uae-einvoice' );
		$store_hint = static function ( $value ) use ( $from_store ) {
			return '' !== (string) $value ? sprintf( $from_store, $value ) : '';
		};

		return array(
			array(
				'title' => __( 'EmiraIT connection', 'emirait-uae-einvoice' ),
				'type'  => 'title',
				'desc'  => __( 'Orders and refunds of business customers (with a TRN) are sent as UAE e-invoices and credit notes in the Peppol PINT AE format, through the EmiraIT e-invoicing API. The UAE rules are applied by the API, so they stay current without updating this plugin.', 'emirait-uae-einvoice' ),
				'id'    => $p . 'connection',
			),
			array(
				'title' => __( 'API key', 'emirait-uae-einvoice' ),
				'type'  => 'emirait_api_key',
				'id'    => $p . 'api_key',
			),
			array( 'type' => 'emirait_buttons' ),
			array(
				'type' => 'sectionend',
				'id'   => $p . 'connection',
			),

			array(
				'title' => __( 'Your business (the seller)', 'emirait-uae-einvoice' ),
				'type'  => 'title',
				'desc'  => __( 'As registered for VAT. The UAE needs a street, a city and an emirate on every e-invoice.', 'emirait-uae-einvoice' ),
				'id'    => $p . 'seller',
			),
			array(
				'title'       => __( 'TRN', 'emirait-uae-einvoice' ),
				'desc'        => __( 'Your 15-digit VAT registration number. Then click Register TRN above.', 'emirait-uae-einvoice' ),
				'id'          => $p . 'seller_trn',
				'type'        => 'text',
				'placeholder' => '100XXXXXXXXXXX3',
			),
			array(
				'title'       => __( 'Legal name', 'emirait-uae-einvoice' ),
				'id'          => $p . 'seller_name',
				'type'        => 'text',
				'placeholder' => $defaults['name'],
				'desc'        => __( 'As on your trade licence. Leave empty to use the site title.', 'emirait-uae-einvoice' ),
			),
			array(
				'title'       => __( 'Street', 'emirait-uae-einvoice' ),
				'id'          => $p . 'seller_street',
				'type'        => 'text',
				'placeholder' => $defaults['street'],
				'desc'        => $store_hint( $defaults['street'] ),
			),
			array(
				'title'       => __( 'Street, line 2', 'emirait-uae-einvoice' ),
				'id'          => $p . 'seller_street2',
				'type'        => 'text',
				'placeholder' => $defaults['street2'],
			),
			array(
				'title'       => __( 'City', 'emirait-uae-einvoice' ),
				'id'          => $p . 'seller_city',
				'type'        => 'text',
				'placeholder' => $defaults['city'],
				'desc'        => $store_hint( $defaults['city'] ),
			),
			array(
				'title'   => __( 'Emirate', 'emirait-uae-einvoice' ),
				'id'      => $p . 'seller_emirate',
				'type'    => 'select',
				'options' => $emirates,
				'default' => $defaults['emirate'],
			),
			array(
				'title'       => __( 'Postcode / P.O. Box', 'emirait-uae-einvoice' ),
				'id'          => $p . 'seller_postcode',
				'type'        => 'text',
				'placeholder' => $defaults['postcode'],
			),
			array(
				'type' => 'sectionend',
				'id'   => $p . 'seller',
			),

			array(
				'title' => __( 'Sending', 'emirait-uae-einvoice' ),
				'type'  => 'title',
				'desc'  => __( 'Only orders with a buyer TRN (or a Peppol address) are e-invoiced: the UAE e-invoicing system is for business customers. Sandbox keys (eim_test_…) send nothing real.', 'emirait-uae-einvoice' ),
				'id'    => $p . 'sending',
			),
			array(
				'title'   => __( 'Send automatically', 'emirait-uae-einvoice' ),
				'desc'    => __( 'Send orders of business customers by themselves, and the credit notes of their refunds', 'emirait-uae-einvoice' ),
				'id'      => $p . 'auto_send',
				'type'    => 'checkbox',
				'default' => 'no',
			),
			array(
				'title'   => __( 'Send when the order is', 'emirait-uae-einvoice' ),
				'id'      => $p . 'send_status',
				'type'    => 'select',
				'default' => 'completed',
				'options' => array(
					'completed'  => __( 'Completed', 'emirait-uae-einvoice' ),
					'processing' => __( 'Processing (paid) or completed', 'emirait-uae-einvoice' ),
				),
			),
			array(
				'title'   => __( 'TRN at checkout', 'emirait-uae-einvoice' ),
				'desc'    => __( 'Ask business customers for their TRN at checkout (optional for the customer)', 'emirait-uae-einvoice' ),
				'id'      => $p . 'checkout_trn',
				'type'    => 'checkbox',
				'default' => 'yes',
			),
			array(
				'title'   => __( 'Credit note reason', 'emirait-uae-einvoice' ),
				'desc'    => __( 'Used for a refund unless you choose another on the order before sending it.', 'emirait-uae-einvoice' ),
				'id'      => $p . 'credit_reason',
				'type'    => 'select',
				'default' => EmiraIT_Einvoice_Util::DEFAULT_CREDIT_REASON,
				'options' => EmiraIT_Einvoice_Settings::credit_reason_options(),
			),
			array(
				'type' => 'sectionend',
				'id'   => $p . 'sending',
			),
		);
	}

	protected function get_settings_for_taxes_section() {
		$p        = EmiraIT_Einvoice_Settings::PREFIX;
		$settings = array(
			array(
				'title' => __( 'VAT categories', 'emirait-uae-einvoice' ),
				'type'  => 'title',
				'desc'  => __( 'A line with 5% VAT is always standard rated. For a line with no VAT, choose what it is for each tax class. A product can override this in its Tax settings.', 'emirait-uae-einvoice' ),
				'id'    => $p . 'categories',
			),
		);
		$classes = array( '' => __( 'Standard', 'emirait-uae-einvoice' ) );
		foreach ( WC_Tax::get_tax_classes() as $name ) {
			$classes[ sanitize_title( $name ) ] = $name;
		}
		foreach ( $classes as $slug => $name ) {
			$settings[] = array(
				/* translators: %s: a WooCommerce tax class. */
				'title'   => sprintf( __( '"%s" class at 0%%', 'emirait-uae-einvoice' ), $name ),
				'id'      => $p . 'class_' . ( '' === $slug ? 'standard' : sanitize_key( $slug ) ),
				'type'    => 'select',
				'default' => 'Z',
				'options' => EmiraIT_Einvoice_Settings::category_options(),
			);
		}
		$settings[] = array(
			'title'   => __( 'Out-of-scope reason', 'emirait-uae-einvoice' ),
			'desc'    => __( 'The text stated on out-of-scope lines.', 'emirait-uae-einvoice' ),
			'id'      => $p . 'out_of_scope_reason',
			'type'    => 'text',
			'default' => 'Outside the scope of UAE VAT',
		);
		$settings[] = array(
			'title'   => __( 'Unit code', 'emirait-uae-einvoice' ),
			'desc'    => __( 'UN/ECE unit for products: C62 (one), H87 (piece), KGM (kilogram), HUR (hour)…', 'emirait-uae-einvoice' ),
			'id'      => $p . 'unit_code',
			'type'    => 'text',
			'default' => 'C62',
		);
		$settings[] = array(
			'type' => 'sectionend',
			'id'   => $p . 'categories',
		);

		$settings[] = array(
			'title' => __( 'Other currencies', 'emirait-uae-einvoice' ),
			'type'  => 'title',
			'desc'  => __( 'An e-invoice in another currency than AED states the AED value of one unit. One currency per line, for example USD = 3.6725.', 'emirait-uae-einvoice' ),
			'id'    => $p . 'currencies',
		);
		$settings[] = array(
			'title'   => __( 'Exchange rates to AED', 'emirait-uae-einvoice' ),
			'id'      => $p . 'exchange_rates',
			'type'    => 'textarea',
			'default' => EmiraIT_Einvoice_Settings::DEFAULT_RATES,
			'css'     => 'height: 6em;',
		);
		$settings[] = array(
			'title'       => __( 'API address', 'emirait-uae-einvoice' ),
			'desc'        => __( 'Advanced: leave empty.', 'emirait-uae-einvoice' ),
			'id'          => $p . 'base_url',
			'type'        => 'url',
			'placeholder' => EmiraIT_Einvoice_Api::BASE_URL,
		);
		$settings[] = array(
			'type' => 'sectionend',
			'id'   => $p . 'currencies',
		);
		return $settings;
	}

	/**
	 * The key field: never printed back, only its environment and last characters.
	 *
	 * @param array $field The field.
	 */
	public function api_key_field( $field ) {
		$saved    = EmiraIT_Einvoice_Settings::api_key();
		$env      = EmiraIT_Einvoice_Util::environment( $saved );
		$constant = defined( 'EMIRAIT_EINVOICE_API_KEY' ) && constant( 'EMIRAIT_EINVOICE_API_KEY' );
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><label for="<?php echo esc_attr( $field['id'] ); ?>"><?php echo esc_html( $field['title'] ); ?></label></th>
			<td class="forminp">
				<?php if ( $constant ) : ?>
					<p><?php esc_html_e( 'Set in wp-config.php (EMIRAIT_EINVOICE_API_KEY).', 'emirait-uae-einvoice' ); ?></p>
				<?php else : ?>
					<input type="password" autocomplete="new-password" name="<?php echo esc_attr( $field['id'] ); ?>" id="<?php echo esc_attr( $field['id'] ); ?>" value="" style="min-width: 360px;"
						placeholder="<?php echo esc_attr( $saved ? __( 'Saved. Type a new key to replace it.', 'emirait-uae-einvoice' ) : 'eim_test_… / eim_live_…' ); ?>" />
				<?php endif; ?>
				<?php if ( $saved ) : ?>
					<p class="description">
						<code><?php echo esc_html( EmiraIT_Einvoice_Util::masked( $saved ) ); ?></code>
						<strong><?php echo esc_html( 'live' === $env ? __( 'Live', 'emirait-uae-einvoice' ) : ( 'sandbox' === $env ? __( 'Sandbox', 'emirait-uae-einvoice' ) : __( 'Not a valid key', 'emirait-uae-einvoice' ) ) ); ?></strong>
						<?php if ( ! $constant ) : ?>
							&nbsp; <label><input type="checkbox" name="emirait_einvoice_api_key_remove" value="1" /> <?php esc_html_e( 'Remove the saved key', 'emirait-uae-einvoice' ); ?></label>
						<?php endif; ?>
					</p>
				<?php else : ?>
					<p class="description emirait-get-key">
						<?php esc_html_e( 'You need an EmiraIT API key: a free sandbox to test, then a plan to go live.', 'emirait-uae-einvoice' ); ?>
						<a class="button button-primary" href="<?php echo esc_url( EmiraIT_Einvoice_Util::GET_KEY_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Get an API key', 'emirait-uae-einvoice' ); ?></a>
					</p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/** Test connection and Register TRN. */
	public function buttons_field() {
		wp_enqueue_script( 'emirait-einvoice-admin' );
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"></th>
			<td class="forminp">
				<button type="button" class="button emirait-settings-action" data-action="emirait_einvoice_test" data-nonce="<?php echo esc_attr( wp_create_nonce( 'emirait_einvoice_settings' ) ); ?>"><?php esc_html_e( 'Test connection', 'emirait-uae-einvoice' ); ?></button>
				<button type="button" class="button emirait-settings-action" data-action="emirait_einvoice_register" data-nonce="<?php echo esc_attr( wp_create_nonce( 'emirait_einvoice_settings' ) ); ?>"><?php esc_html_e( 'Register TRN', 'emirait-uae-einvoice' ); ?></button>
				<p class="description"><?php esc_html_e( 'Save first. Register TRN connects your business TRN (below) to your EmiraIT account, once.', 'emirait-uae-einvoice' ); ?></p>
				<div class="emirait-result" aria-live="polite"></div>
			</td>
		</tr>
		<?php
	}

	/**
	 * An empty field keeps the saved key; the "remove" box clears it.
	 *
	 * @param mixed $value     The sanitised value.
	 * @param array $option    The field.
	 * @param mixed $raw_value The posted value.
	 * @return string|null Null keeps the saved value.
	 */
	public function sanitize_api_key( $value, $option, $raw_value ) {
		// WooCommerce checked its settings nonce before saving.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! empty( $_POST['emirait_einvoice_api_key_remove'] ) ) {
			return '';
		}
		$key = trim( (string) $raw_value );
		if ( '' === $key ) {
			return null;
		}
		if ( ! EmiraIT_Einvoice_Util::environment( $key ) ) {
			WC_Admin_Settings::add_error( __( 'An EmiraIT API key starts with eim_test_ or eim_live_. The key was not changed.', 'emirait-uae-einvoice' ) );
			return null;
		}
		return preg_replace( '/[^A-Za-z0-9_]/', '', $key );
	}

	/**
	 * The TRN is kept as its 15 digits.
	 *
	 * @param mixed $value The sanitised value.
	 * @return string
	 */
	public function sanitize_trn( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		$trn = EmiraIT_Einvoice_Util::uae_trn_of( $value );
		if ( ! $trn ) {
			WC_Admin_Settings::add_error( __( 'A UAE TRN has 15 digits and starts with 1.', 'emirait-uae-einvoice' ) );
			return $value;
		}
		return $trn;
	}
}
