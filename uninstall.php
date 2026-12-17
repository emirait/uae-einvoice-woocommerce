<?php
/**
 * Removes the settings, the kept summaries of received e-invoices and the scheduled jobs. The e-invoice state on orders
 * is kept: it records what was sent.
 *
 * @package EmiraIT_UAE_Einvoice
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$emirait_options = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'emirait_einvoice_' ) . '%' ) );
foreach ( $emirait_options as $emirait_option ) {
	delete_option( $emirait_option );
}
// The summaries of received e-invoices (transients).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$emirait_transients = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_emirait_einvoice_' ) . '%' ) );
foreach ( $emirait_transients as $emirait_transient ) {
	delete_transient( substr( $emirait_transient, strlen( '_transient_' ) ) );
}
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	foreach ( array( 'emirait_einvoice_process', 'emirait_einvoice_send', 'emirait_einvoice_poll' ) as $emirait_hook ) {
		as_unschedule_all_actions( $emirait_hook );
	}
}
