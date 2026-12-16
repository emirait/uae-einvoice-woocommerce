<?php
/**
 * The order screen's "UAE e-invoice" box, the orders list's column and bulk action, and the admin script.
 *
 * @package EmiraIT_UAE_Einvoice
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin screens.
 */
class EmiraIT_Einvoice_Admin {

	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_box' ) );
		add_action( 'wp_ajax_emirait_einvoice_order', array( __CLASS__, 'ajax_order' ) );

		// The orders list, with WooCommerce's order tables (HPOS) and with posts.
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_filter( 'bulk_actions-edit-shop_order', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'bulk_notice' ) );
	}

	public static function assets() {
		wp_register_script( 'emirait-einvoice-admin', EMIRAIT_EINVOICE_URL . 'assets/admin.js', array(), EMIRAIT_EINVOICE_VERSION, true );
		wp_localize_script(
			'emirait-einvoice-admin',
			'emiraitEinvoice',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'working' => __( 'Working…', 'emirait-uae-einvoice' ),
				'getKey'  => __( 'Get an API key', 'emirait-uae-einvoice' ),
				'keyUrl'  => EmiraIT_Einvoice_Util::GET_KEY_URL,
				'failed'  => __( 'The request failed. Reload the page and try again.', 'emirait-uae-einvoice' ),
			)
		);
		wp_register_style( 'emirait-einvoice-admin', EMIRAIT_EINVOICE_URL . 'assets/admin.css', array(), EMIRAIT_EINVOICE_VERSION );

		$screen = get_current_screen();
		$ids    = array( 'shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders', 'woocommerce_page_wc-settings', 'woocommerce_page_emirait-einvoice-received' );
		if ( $screen && in_array( $screen->id, $ids, true ) ) {
			wp_enqueue_script( 'emirait-einvoice-admin' );
			wp_enqueue_style( 'emirait-einvoice-admin' );
		}
	}

	public static function meta_box() {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( 'emirait-einvoice', __( 'UAE e-invoice', 'emirait-uae-einvoice' ), array( __CLASS__, 'render_box' ), $screen, 'side', 'default' );
	}

	/**
	 * @param WP_Post|WC_Order $post_or_order The order being edited.
	 */
	public static function render_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$nonce = wp_create_nonce( 'emirait_einvoice_order' );
		echo '<div class="emirait-box" data-nonce="' . esc_attr( $nonce ) . '">';

		if ( ! EmiraIT_Einvoice_Settings::is_ready() ) {
			echo '<p>' . esc_html__( 'Add your EmiraIT API key in WooCommerce > Settings > UAE E-Invoicing to send UAE e-invoices.', 'emirait-uae-einvoice' ) . '</p>';
			echo '<p><a class="button button-primary" target="_blank" rel="noopener" href="' . esc_url( EmiraIT_Einvoice_Util::GET_KEY_URL ) . '">' . esc_html__( 'Get an API key', 'emirait-uae-einvoice' ) . '</a></p>';
			echo '</div>';
			return;
		}

		self::render_document( $order );

		$refunds = $order->get_refunds();
		if ( $refunds && in_array( EmiraIT_Einvoice_Documents::state( $order ), array_merge( EmiraIT_Einvoice_Documents::SENT, array( EmiraIT_Einvoice_Documents::TO_SEND ) ), true ) ) {
			echo '<h4 class="emirait-refunds">' . esc_html__( 'Credit notes', 'emirait-uae-einvoice' ) . '</h4>';
			foreach ( $refunds as $refund ) {
				self::render_document( $refund );
			}
		}
		echo '<div class="emirait-result" aria-live="polite"></div>';
		echo '</div>';
	}

	/**
	 * One order or refund: state, message and buttons.
	 *
	 * @param WC_Abstract_Order $doc The order or refund.
	 */
	private static function render_document( $doc ) {
		$state     = EmiraIT_Einvoice_Documents::state( $doc );
		$is_refund = $doc instanceof WC_Order_Refund;
		$sent      = in_array( $state, EmiraIT_Einvoice_Documents::SENT, true );
		$excluded  = $sent ? null : EmiraIT_Einvoice_Payload::not_for_einvoicing( $doc );

		echo '<div class="emirait-doc" data-id="' . esc_attr( (string) $doc->get_id() ) . '">';
		if ( $is_refund ) {
			echo '<p class="emirait-doc-title"><strong>' . esc_html( EmiraIT_Einvoice_Payload::number( $doc ) ) . '</strong> &middot; ' . wp_kses_post( wc_price( $doc->get_amount(), array( 'currency' => $doc->get_currency() ) ) ) . '</p>';
		}
		if ( $excluded && '' === $state ) {
			echo '<p class="description">' . esc_html( $excluded ) . '</p></div>';
			return;
		}

		echo '<p><span class="emirait-state emirait-state-' . esc_attr( $state ? $state : 'none' ) . '">' . esc_html( EmiraIT_Einvoice_Documents::state_label( $state ) ) . '</span></p>';
		$message = (string) $doc->get_meta( '_emirait_message' );
		if ( '' !== $message ) {
			echo '<p class="emirait-message">' . nl2br( esc_html( $message ) ) . '</p>';
		}
		$uuid = (string) $doc->get_meta( '_emirait_uuid' );
		if ( $uuid ) {
			echo '<p class="description emirait-uuid">' . esc_html( $uuid ) . '</p>';
		}

		echo '<p class="emirait-buttons">';
		if ( $sent ) {
			self::button( 'refresh', __( 'Refresh status', 'emirait-uae-einvoice' ) );
			if ( EmiraIT_Einvoice_Documents::ACCEPTED === $state ) {
				self::button( 'pdf', __( 'PDF', 'emirait-uae-einvoice' ) );
				self::button( 'compliance', __( 'Compliance record', 'emirait-uae-einvoice' ) );
			}
		} else {
			if ( $is_refund ) {
				echo '<label class="emirait-reason">' . esc_html__( 'Reason', 'emirait-uae-einvoice' ) . ' <select class="emirait-reason-select">';
				$chosen = EmiraIT_Einvoice_Documents::credit_reason( $doc );
				foreach ( EmiraIT_Einvoice_Settings::credit_reason_options() as $code => $label ) {
					echo '<option value="' . esc_attr( $code ) . '"' . selected( $chosen, $code, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select></label><br>';
			}
			self::button( 'validate', __( 'Check', 'emirait-uae-einvoice' ) );
			self::button( 'send', $is_refund ? __( 'Send credit note', 'emirait-uae-einvoice' ) : __( 'Send', 'emirait-uae-einvoice' ), true );
		}
		echo '</p></div>';
	}

	/**
	 * @param string $action  What the button does.
	 * @param string $label   Its text.
	 * @param bool   $primary A primary button.
	 */
	private static function button( $action, $label, $primary = false ) {
		echo '<button type="button" class="button' . ( $primary ? ' button-primary' : '' ) . ' emirait-order-action" data-do="' . esc_attr( $action ) . '">' . esc_html( $label ) . '</button> ';
	}

	/** The box's buttons. */
	public static function ajax_order() {
		check_ajax_referer( 'emirait_einvoice_order' );
		$id  = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$do  = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$doc = $id ? wc_get_order( $id ) : null;
		if ( ! $doc ) {
			wp_send_json( array( 'ok' => false, 'message' => __( 'Order not found.', 'emirait-uae-einvoice' ) ) );
		}
		$order = EmiraIT_Einvoice_Payload::order_of( $doc );
		if ( ! $order || ! current_user_can( 'edit_shop_orders', $order->get_id() ) ) {
			wp_send_json( array( 'ok' => false, 'message' => __( 'You are not allowed to do this.', 'emirait-uae-einvoice' ) ), 403 );
		}
		if ( ! EmiraIT_Einvoice_Settings::is_ready() ) {
			wp_send_json(
				array(
					'ok'      => false,
					'message' => __( 'Add your EmiraIT API key in WooCommerce > Settings > UAE E-Invoicing first.', 'emirait-uae-einvoice' ),
					'get_key' => true,
				)
			);
		}

		if ( 'reason' === $do ) {
			$reason = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '';
			if ( $doc instanceof WC_Order_Refund && isset( EmiraIT_Einvoice_Util::CREDIT_REASONS[ $reason ] ) && ! in_array( EmiraIT_Einvoice_Documents::state( $doc ), EmiraIT_Einvoice_Documents::SENT, true ) ) {
				$doc->update_meta_data( '_emirait_credit_reason', $reason );
				$doc->save_meta_data();
			}
			wp_send_json( array( 'ok' => true, 'message' => '' ) );
		}

		if ( in_array( $do, array( 'pdf', 'compliance' ), true ) ) {
			wp_send_json( EmiraIT_Einvoice_Documents::link( $doc, $do ) );
		}

		if ( 'refresh' === $do ) {
			if ( $doc->get_meta( '_emirait_uuid' ) ) {
				$res = EmiraIT_Einvoice_Documents::poll( $doc );
				if ( ! $res->ok ) {
					wp_send_json( array( 'ok' => false, 'message' => $res->explain(), 'get_key' => $res->is_account_problem() ) );
				}
			}
			wp_send_json( array( 'ok' => true, 'reload' => true ) );
		}

		$why = EmiraIT_Einvoice_Documents::why_not( $doc );
		if ( $why ) {
			wp_send_json( array( 'ok' => false, 'message' => $why ) );
		}

		if ( 'validate' === $do ) {
			$res = EmiraIT_Einvoice_Settings::client()->validate( EmiraIT_Einvoice_Payload::build( $doc ) );
			wp_send_json(
				array(
					'ok'      => $res->ok,
					'message' => $res->ok ? __( 'The e-invoice is valid.', 'emirait-uae-einvoice' ) : $res->explain(),
					'get_key' => ! $res->ok && $res->is_account_problem(),
				)
			);
		}

		if ( 'send' === $do ) {
			$res = EmiraIT_Einvoice_Documents::send( $doc );
			if ( is_string( $res ) ) {
				wp_send_json( array( 'ok' => false, 'message' => $res ) );
			}
			wp_send_json(
				array(
					'ok'      => $res->ok,
					'message' => $res->explain(),
					'get_key' => ! $res->ok && $res->is_account_problem(),
					'reload'  => true,
				)
			);
		}
		wp_send_json( array( 'ok' => false, 'message' => __( 'Unknown action.', 'emirait-uae-einvoice' ) ) );
	}

	// ------------------------------------------------------------------
	// The orders list.
	// ------------------------------------------------------------------

	/**
	 * @param array $columns The list's columns.
	 * @return array
	 */
	public static function columns( $columns ) {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$out['emirait_einvoice'] = __( 'E-invoice', 'emirait-uae-einvoice' );
			}
		}
		if ( ! isset( $out['emirait_einvoice'] ) ) {
			$out['emirait_einvoice'] = __( 'E-invoice', 'emirait-uae-einvoice' );
		}
		return $out;
	}

	/**
	 * @param string      $column        The column.
	 * @param int|WC_Order $order_or_id The order (HPOS) or its post id.
	 */
	public static function column( $column, $order_or_id ) {
		if ( 'emirait_einvoice' !== $column ) {
			return;
		}
		$order = $order_or_id instanceof WC_Order ? $order_or_id : wc_get_order( $order_or_id );
		$state = $order ? EmiraIT_Einvoice_Documents::state( $order ) : '';
		if ( '' === $state ) {
			echo '<span class="na">&ndash;</span>';
			return;
		}
		echo '<span class="emirait-state emirait-state-' . esc_attr( $state ) . '" title="' . esc_attr( (string) $order->get_meta( '_emirait_message' ) ) . '">' . esc_html( EmiraIT_Einvoice_Documents::state_label( $state ) ) . '</span>';
	}

	/**
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ) {
		$actions['emirait_einvoice_send'] = __( 'Send UAE e-invoices', 'emirait-uae-einvoice' );
		return $actions;
	}

	/**
	 * Queues what can be sent; the rest is counted.
	 *
	 * @param string $redirect_to Where to go after.
	 * @param string $action      The bulk action.
	 * @param int[]  $ids         The orders.
	 * @return string
	 */
	public static function handle_bulk( $redirect_to, $action, $ids ) {
		if ( 'emirait_einvoice_send' !== $action ) {
			return $redirect_to;
		}
		$queued  = 0;
		$skipped = 0;
		foreach ( array_slice( (array) $ids, 0, 500 ) as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order || ! current_user_can( 'edit_shop_orders', $order->get_id() ) || ! EmiraIT_Einvoice_Settings::is_ready()
				|| in_array( EmiraIT_Einvoice_Documents::state( $order ), EmiraIT_Einvoice_Documents::SENT, true )
				|| EmiraIT_Einvoice_Documents::why_not( $order ) ) {
				++$skipped;
				continue;
			}
			EmiraIT_Einvoice_Documents::queue( $order );
			++$queued;
		}
		return add_query_arg(
			array(
				'emirait_queued'  => $queued,
				'emirait_skipped' => $skipped,
			),
			$redirect_to
		);
	}

	public static function bulk_notice() {
		// Only counts, shown once after the bulk action redirects here.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['emirait_queued'] ) ) {
			return;
		}
		$queued  = absint( $_GET['emirait_queued'] );
		$skipped = isset( $_GET['emirait_skipped'] ) ? absint( $_GET['emirait_skipped'] ) : 0;
		// phpcs:enable
		echo '<div class="notice notice-info is-dismissible"><p>';
		/* translators: %d: number of orders. */
		echo esc_html( sprintf( _n( '%d order is being sent as a UAE e-invoice.', '%d orders are being sent as UAE e-invoices.', $queued, 'emirait-uae-einvoice' ), $queued ) );
		if ( $skipped ) {
			echo ' ';
			/* translators: %d: number of orders. */
			echo esc_html( sprintf( _n( '%d order was skipped: already sent, without a customer TRN, or with something to fix (open it to see what).', '%d orders were skipped: already sent, without a customer TRN, or with something to fix (open them to see what).', $skipped, 'emirait-uae-einvoice' ), $skipped ) );
		}
		echo '</p></div>';
	}
}
