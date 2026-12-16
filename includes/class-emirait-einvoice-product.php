<?php
/**
 * The UAE VAT category of a product sold at 0%: zero rated, exempt (with its reason) or out of scope.
 *
 * @package EmiraIT_UAE_Einvoice
 */

defined( 'ABSPATH' ) || exit;

/**
 * Product > General > Tax.
 */
class EmiraIT_Einvoice_Product {

	public static function init() {
		add_action( 'woocommerce_product_options_tax', array( __CLASS__, 'fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save' ) );
	}

	public static function fields() {
		echo '<div class="options_group show_if_simple show_if_variable show_if_external">';
		woocommerce_wp_select(
			array(
				'id'          => '_emirait_vat_category',
				'label'       => __( 'UAE VAT category', 'emirait-uae-einvoice' ),
				'options'     => array( '' => __( 'From the tax class', 'emirait-uae-einvoice' ) ) + EmiraIT_Einvoice_Settings::category_options(),
				'desc_tip'    => true,
				'description' => __( 'Only for UAE e-invoices, and only when this product is sold without VAT. With 5% VAT it is always standard rated.', 'emirait-uae-einvoice' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => '_emirait_out_of_scope_reason',
				'label'       => __( 'Out-of-scope reason', 'emirait-uae-einvoice' ),
				'desc_tip'    => true,
				'description' => __( 'For an out-of-scope product. Leave empty for the text in the UAE E-Invoicing settings.', 'emirait-uae-einvoice' ),
			)
		);
		echo '</div>';
	}

	/**
	 * @param WC_Product $product The product being saved.
	 */
	public static function save( $product ) {
		// WooCommerce checked the product form's nonce before this action.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$category = isset( $_POST['_emirait_vat_category'] ) ? sanitize_text_field( wp_unslash( $_POST['_emirait_vat_category'] ) ) : '';
		$reason   = isset( $_POST['_emirait_out_of_scope_reason'] ) ? sanitize_text_field( wp_unslash( $_POST['_emirait_out_of_scope_reason'] ) ) : '';
		// phpcs:enable
		if ( '' !== $category && ! isset( EmiraIT_Einvoice_Settings::category_options()[ $category ] ) ) {
			$category = '';
		}
		$product->update_meta_data( '_emirait_vat_category', $category );
		$product->update_meta_data( '_emirait_out_of_scope_reason', $reason );
	}
}
