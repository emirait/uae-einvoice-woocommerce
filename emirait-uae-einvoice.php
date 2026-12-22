<?php
/**
 * Plugin Name:          EmiraIT UAE eInvoice
 * Plugin URI:           https://www.emirait.com/e-invoicing/erp/woocommerce
 * Description:          Sends orders and refunds of business customers as UAE e-invoices and credit notes (Peppol PINT AE) through the EmiraIT e-invoicing API, and shows their status and PDF on the order.
 * Version:              1.0.3
 * Requires at least:    6.4
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               EmiraIT
 * Author URI:           https://www.emirait.com/
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          emirait-uae-einvoice
 * WC requires at least: 8.2
 * WC tested up to:      11.4
 *
 * @package EmiraIT_UAE_Einvoice
 */

defined( 'ABSPATH' ) || exit;

define( 'EMIRAIT_EINVOICE_VERSION', '1.0.3' );
define( 'EMIRAIT_EINVOICE_FILE', __FILE__ );
define( 'EMIRAIT_EINVOICE_DIR', plugin_dir_path( __FILE__ ) );
define( 'EMIRAIT_EINVOICE_URL', plugin_dir_url( __FILE__ ) );

require_once EMIRAIT_EINVOICE_DIR . 'includes/class-emirait-einvoice-util.php';
require_once EMIRAIT_EINVOICE_DIR . 'includes/class-emirait-einvoice-api.php';

// Orders are read and written through the WooCommerce order API only, so both order storages work.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', EMIRAIT_EINVOICE_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', EMIRAIT_EINVOICE_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					// Only to those who can act on it, and only on the Plugins screen.
					$screen = get_current_screen();
					if ( ! current_user_can( 'activate_plugins' ) || ! $screen || 'plugins' !== $screen->id ) {
						return;
					}
					echo '<div class="notice notice-error"><p>' . esc_html__( 'EmiraIT UAE eInvoice needs WooCommerce. Install and activate WooCommerce first.', 'emirait-uae-einvoice' ) . '</p></div>';
				}
			);
			return;
		}
		require_once EMIRAIT_EINVOICE_DIR . 'includes/class-emirait-einvoice-settings.php';
		require_once EMIRAIT_EINVOICE_DIR . 'includes/class-emirait-einvoice-payload.php';
		require_once EMIRAIT_EINVOICE_DIR . 'includes/class-emirait-einvoice-documents.php';
		require_once EMIRAIT_EINVOICE_DIR . 'includes/class-emirait-einvoice-checkout.php';
		require_once EMIRAIT_EINVOICE_DIR . 'includes/class-emirait-einvoice-product.php';
		require_once EMIRAIT_EINVOICE_DIR . 'includes/class-emirait-einvoice-admin.php';
		require_once EMIRAIT_EINVOICE_DIR . 'includes/class-emirait-einvoice-received.php';

		EmiraIT_Einvoice_Settings::init();
		EmiraIT_Einvoice_Documents::init();
		EmiraIT_Einvoice_Checkout::init();
		EmiraIT_Einvoice_Product::init();
		EmiraIT_Einvoice_Admin::init();
		EmiraIT_Einvoice_Received::init();
	}
);

// Deactivated: the plugin's background jobs stop. The settings and the e-invoice state on orders are kept.
register_deactivation_hook(
	__FILE__,
	static function () {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( array( 'emirait_einvoice_process', 'emirait_einvoice_send', 'emirait_einvoice_poll' ) as $hook ) {
				as_unschedule_all_actions( $hook );
			}
		}
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	static function ( $links ) {
		$settings = '<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=emirait_einvoice' ) ) . '">' . esc_html__( 'Settings', 'emirait-uae-einvoice' ) . '</a>';
		array_unshift( $links, $settings );
		return $links;
	}
);

add_filter(
	'plugin_row_meta',
	static function ( $links, $file ) {
		if ( plugin_basename( __FILE__ ) === $file ) {
			$links[] = '<a href="' . esc_url( EmiraIT_Einvoice_Util::GUIDE_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Installation guide', 'emirait-uae-einvoice' ) . '</a>';
			$links[] = '<a href="' . esc_url( EmiraIT_Einvoice_Util::SUPPORT_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Support', 'emirait-uae-einvoice' ) . '</a>';
		}
		return $links;
	},
	10,
	2
);

register_deactivation_hook(
	__FILE__,
	static function () {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'emirait_einvoice_process' );
		}
	}
);
