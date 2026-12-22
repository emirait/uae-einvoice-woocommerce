<?php
/**
 * Sends orders and refunds as UAE e-invoices and credit notes, and follows their status.
 *
 * The state of each order or refund is in its meta (WooCommerce's order API, so both order storages work):
 * _emirait_state, _emirait_uuid, _emirait_message, _emirait_sent_at, and, once sent, _emirait_number and
 * _emirait_issue_date. Background work runs in WooCommerce's Action Scheduler (WooCommerce > Status > Scheduled
 * Actions, group "emirait-einvoice").
 *
 * @package EmiraIT_UAE_Einvoice
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sending, status and scheduling.
 */
class EmiraIT_Einvoice_Documents {

	const TO_SEND   = 'to_send';
	const QUEUED    = 'queued';
	const SUBMITTED = 'submitted';
	const ACCEPTED  = 'accepted';
	const FAILED    = 'failed';
	const REJECTED  = 'rejected';
	const ERROR     = 'error';
	const UNKNOWN   = 'unknown';

	/** The API's final statuses, and the state each one gives. */
	const FINAL_STATES = array(
		'success'  => self::ACCEPTED,
		'failed'   => self::FAILED,
		'rejected' => self::REJECTED,
		'error'    => self::ERROR,
	);

	/** On its way: the status is asked for every 15 minutes. */
	const ON_ITS_WAY = array( self::QUEUED, self::SUBMITTED );

	/** Sent, as far as anyone knows: such a document is corrected with a credit note, never sent again. */
	const SENT = array( self::QUEUED, self::SUBMITTED, self::ACCEPTED, self::UNKNOWN );

	/** A document with no final answer after this long is marked unknown and no longer asked for. */
	const POLL_DAYS = 7;

	const GROUP = 'emirait-einvoice';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( 'emirait_einvoice_process', array( __CLASS__, 'process' ) );
		add_action( 'emirait_einvoice_send', array( __CLASS__, 'send_job' ) );
		add_action( 'emirait_einvoice_poll', array( __CLASS__, 'poll_job' ) );

		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_status' ), 20, 2 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_status' ), 20, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'on_cancelled' ), 20, 2 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'on_refunded' ), 20, 2 );
	}

	/** The recurring job, once an API key is set: every 15 minutes, it queues what is to send and asks for the status of the rest. */
	public static function schedule() {
		if ( ! EmiraIT_Einvoice_Settings::is_ready() || ! function_exists( 'as_has_scheduled_action' ) || as_has_scheduled_action( 'emirait_einvoice_process', null, self::GROUP ) ) {
			return;
		}
		as_schedule_recurring_action( time() + 60, 15 * MINUTE_IN_SECONDS, 'emirait_einvoice_process', array(), self::GROUP );
	}

	// ------------------------------------------------------------------
	// State.
	// ------------------------------------------------------------------

	/**
	 * @param WC_Abstract_Order $doc The order or refund.
	 * @return string The state, '' when never sent.
	 */
	public static function state( $doc ) {
		return (string) $doc->get_meta( '_emirait_state' );
	}

	/** Labels for the states. */
	public static function state_label( $state ) {
		$labels = array(
			''              => __( 'Not sent', 'emirait-uae-einvoice' ),
			self::TO_SEND   => __( 'To send', 'emirait-uae-einvoice' ),
			self::QUEUED    => __( 'Queued', 'emirait-uae-einvoice' ),
			self::SUBMITTED => __( 'Submitted', 'emirait-uae-einvoice' ),
			self::ACCEPTED  => __( 'Accepted', 'emirait-uae-einvoice' ),
			self::FAILED    => __( 'Failed', 'emirait-uae-einvoice' ),
			self::REJECTED  => __( 'Rejected', 'emirait-uae-einvoice' ),
			self::ERROR     => __( 'Error', 'emirait-uae-einvoice' ),
			self::UNKNOWN   => __( 'No final answer', 'emirait-uae-einvoice' ),
		);
		return isset( $labels[ $state ] ) ? $labels[ $state ] : $state;
	}

	/**
	 * Stores values on the order or refund without saving the rest of it (no order hooks run).
	 *
	 * @param WC_Abstract_Order $doc    The order or refund.
	 * @param array             $values Meta key => value.
	 */
	private static function save( $doc, array $values ) {
		foreach ( $values as $key => $value ) {
			$doc->update_meta_data( $key, $value );
		}
		$doc->save_meta_data();
	}

	/**
	 * A note on the order (a refund's notes go on its order).
	 *
	 * @param WC_Abstract_Order $doc  The order or refund.
	 * @param string            $text The note.
	 */
	private static function note( $doc, $text ) {
		$order = EmiraIT_Einvoice_Payload::order_of( $doc );
		if ( $order ) {
			if ( $doc instanceof WC_Order_Refund ) {
				/* translators: 1: credit note number, 2: what happened. */
				$text = sprintf( __( 'Credit note %1$s: %2$s', 'emirait-uae-einvoice' ), EmiraIT_Einvoice_Payload::number( $doc ), $text );
			}
			$order->add_order_note( $text );
		}
	}

	/**
	 * The credit note reason chosen on a refund, else the default from the settings.
	 *
	 * @param WC_Order_Refund $refund The refund.
	 * @return string
	 */
	public static function credit_reason( $refund ) {
		$reason = (string) $refund->get_meta( '_emirait_credit_reason' );
		if ( ! isset( EmiraIT_Einvoice_Util::CREDIT_REASONS[ $reason ] ) ) {
			$reason = (string) EmiraIT_Einvoice_Settings::get( 'credit_reason', EmiraIT_Einvoice_Util::DEFAULT_CREDIT_REASON );
		}
		return isset( EmiraIT_Einvoice_Util::CREDIT_REASONS[ $reason ] ) ? $reason : EmiraIT_Einvoice_Util::DEFAULT_CREDIT_REASON;
	}

	/**
	 * Why this document cannot be sent now, or null.
	 *
	 * @param WC_Abstract_Order $doc The order or refund.
	 * @return string|null
	 */
	public static function why_not( $doc ) {
		$reason = EmiraIT_Einvoice_Payload::not_for_einvoicing( $doc );
		return $reason ? $reason : EmiraIT_Einvoice_Payload::problem( $doc );
	}

	// ------------------------------------------------------------------
	// Automatic sending.
	// ------------------------------------------------------------------

	/**
	 * An order became processing or completed.
	 *
	 * @param int      $order_id The order id.
	 * @param WC_Order $order    The order.
	 */
	public static function on_status( $order_id, $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order || ! EmiraIT_Einvoice_Settings::auto_send() || ! EmiraIT_Einvoice_Settings::is_ready() ) {
			return;
		}
		$wanted = 'processing' === EmiraIT_Einvoice_Settings::get( 'send_status', 'completed' ) ? array( 'processing', 'completed' ) : array( 'completed' );
		if ( ! in_array( $order->get_status(), $wanted, true ) || '' !== self::state( $order ) || EmiraIT_Einvoice_Payload::not_for_einvoicing( $order ) ) {
			return;
		}
		$problem = EmiraIT_Einvoice_Payload::problem( $order );
		if ( $problem ) {
			// A business customer's order that will not go out by itself: say so on the order.
			self::save(
				$order,
				array(
					'_emirait_state'   => self::REJECTED,
					'_emirait_message' => $problem,
				)
			);
			/* translators: %s: what to fix. */
			self::note( $order, sprintf( __( 'Not sent as a UAE e-invoice: %s', 'emirait-uae-einvoice' ), $problem ) );
			return;
		}
		self::queue( $order );
	}

	/**
	 * A refund was made: its credit note follows the order's e-invoice.
	 *
	 * @param int $order_id  The order id.
	 * @param int $refund_id The refund id.
	 */
	public static function on_refunded( $order_id, $refund_id ) {
		$refund = wc_get_order( $refund_id );
		if ( ! $refund instanceof WC_Order_Refund || ! EmiraIT_Einvoice_Settings::auto_send() || ! EmiraIT_Einvoice_Settings::is_ready() ) {
			return;
		}
		if ( '' === self::state( $refund ) && ! EmiraIT_Einvoice_Payload::not_for_einvoicing( $refund ) ) {
			self::queue( $refund );
		}
	}

	/**
	 * Cancelling a sent order in WooCommerce does not cancel its e-invoice: say so on the order.
	 *
	 * @param int      $order_id The order id.
	 * @param WC_Order $order    The order.
	 */
	public static function on_cancelled( $order_id, $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( $order && in_array( self::state( $order ), self::SENT, true ) ) {
			$order->add_order_note( __( 'This order was sent as a UAE e-invoice. Cancelling it in WooCommerce does not cancel the e-invoice: refund it to issue a credit note.', 'emirait-uae-einvoice' ) );
		}
	}

	/**
	 * Marks a document to send, and sends it in the background.
	 *
	 * @param WC_Abstract_Order $doc The order or refund.
	 */
	public static function queue( $doc ) {
		self::save(
			$doc,
			array(
				'_emirait_state'   => self::TO_SEND,
				'_emirait_message' => '',
			)
		);
		self::enqueue( 'emirait_einvoice_send', $doc->get_id() );
	}

	/**
	 * An Action Scheduler job for one document, unless one is already waiting.
	 *
	 * @param string $hook The job.
	 * @param int    $id   The order or refund id.
	 */
	private static function enqueue( $hook, $id ) {
		if ( function_exists( 'as_enqueue_async_action' ) && ! as_has_scheduled_action( $hook, array( (int) $id ), self::GROUP ) ) {
			as_enqueue_async_action( $hook, array( (int) $id ), self::GROUP );
		}
	}

	/** The recurring job: queues the documents to send, and a status check for those on their way. */
	public static function process() {
		if ( ! EmiraIT_Einvoice_Settings::is_ready() ) {
			return;
		}
		foreach ( self::find( array( self::TO_SEND ) ) as $id ) {
			self::enqueue( 'emirait_einvoice_send', $id );
		}
		foreach ( self::find( self::ON_ITS_WAY ) as $id ) {
			self::enqueue( 'emirait_einvoice_poll', $id );
		}
	}

	/**
	 * Orders and refunds in these states, oldest first.
	 *
	 * @param string[] $states States.
	 * @return int[]
	 */
	public static function find( array $states ) {
		$ids = array();
		// One state at a time: meta_key / meta_value work with both order storages, meta_query only with HPOS.
		foreach ( $states as $state ) {
			$found = wc_get_orders(
				array(
					'type'       => array( 'shop_order', 'shop_order_refund' ),
					'status'     => array_keys( wc_get_order_statuses() ),
					'limit'      => 200,
					'return'     => 'ids',
					'orderby'    => 'date',
					'order'      => 'ASC',
					'meta_key'   => '_emirait_state', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => $state, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
			$ids   = array_merge( $ids, array_map( 'intval', $found ) );
		}
		return $ids;
	}

	/**
	 * Job: sends one document marked to send.
	 *
	 * @param int $id The order or refund id.
	 */
	public static function send_job( $id ) {
		$doc = wc_get_order( $id );
		if ( $doc && self::TO_SEND === self::state( $doc ) && EmiraIT_Einvoice_Settings::is_ready() ) {
			self::send( $doc );
		}
	}

	/**
	 * Job: asks for the status of one document.
	 *
	 * @param int $id The order or refund id.
	 */
	public static function poll_job( $id ) {
		$doc = wc_get_order( $id );
		if ( $doc && in_array( self::state( $doc ), self::ON_ITS_WAY, true ) && EmiraIT_Einvoice_Settings::is_ready() ) {
			self::poll( $doc );
		}
	}

	// ------------------------------------------------------------------
	// Sending and status.
	// ------------------------------------------------------------------

	/**
	 * Sends one order or refund and stores the answer. Two requests never send the same document at once.
	 *
	 * @param WC_Abstract_Order $doc The order or refund.
	 * @return EmiraIT_Einvoice_Response|string The answer, or why nothing was sent.
	 */
	public static function send( $doc ) {
		$lock = 'emirait_einvoice_lock_' . $doc->get_id();
		if ( ! add_option( $lock, time(), '', 'no' ) ) {
			if ( (int) get_option( $lock ) > time() - 5 * MINUTE_IN_SECONDS ) {
				return __( 'This document is being sent right now.', 'emirait-uae-einvoice' );
			}
			update_option( $lock, time(), false ); // Left by a request that died.
		}
		try {
			return self::send_unlocked( $doc );
		} finally {
			delete_option( $lock );
		}
	}

	/**
	 * @param WC_Abstract_Order $doc The order or refund.
	 * @return EmiraIT_Einvoice_Response|string
	 */
	private static function send_unlocked( $doc ) {
		$fresh = wc_get_order( $doc->get_id() ); // Another request may have sent it meanwhile.
		$doc   = $fresh ? $fresh : $doc;
		if ( in_array( self::state( $doc ), self::SENT, true ) ) {
			return __( 'Already sent.', 'emirait-uae-einvoice' );
		}

		if ( $doc instanceof WC_Order_Refund ) {
			$order       = EmiraIT_Einvoice_Payload::order_of( $doc );
			$order_state = $order ? self::state( $order ) : '';
			if ( self::TO_SEND === $order_state ) {
				return __( 'The order is sent first; this credit note follows on the next run.', 'emirait-uae-einvoice' );
			}
		}

		$why = self::why_not( $doc );
		if ( $why ) {
			if ( self::TO_SEND === self::state( $doc ) ) {
				self::save(
					$doc,
					array(
						'_emirait_state'   => self::REJECTED,
						'_emirait_message' => $why,
					)
				);
			}
			return $why;
		}

		$payload = EmiraIT_Einvoice_Payload::build( $doc );
		$key     = EmiraIT_Einvoice_Util::idempotency_key( home_url(), $doc->get_id(), $payload );
		$res     = EmiraIT_Einvoice_Settings::client()->send( $payload, $key );

		$existing = isset( $res->data['existing']['uuid'] ) ? (string) $res->data['existing']['uuid'] : '';
		if ( $res->ok || ( 'DUPLICATE_INVOICE' === $res->code && $existing ) ) {
			$uuid = $existing ? $existing : (string) ( ! empty( $res->data['uuid'] ) ? $res->data['uuid'] : ( isset( $res->data['queue_id'] ) ? $res->data['queue_id'] : '' ) );
			self::save(
				$doc,
				array(
					'_emirait_state'      => $res->ok && 'SUBMITTED' !== $res->code ? self::QUEUED : self::SUBMITTED,
					'_emirait_uuid'       => $uuid,
					'_emirait_message'    => $res->message,
					'_emirait_sent_at'    => time(),
					'_emirait_number'     => $payload['number'],
					'_emirait_issue_date' => $payload['issue_date'],
				)
			);
			/* translators: %s: the e-invoice id. */
			self::note( $doc, sprintf( __( 'Sent as a UAE e-invoice (%s).', 'emirait-uae-einvoice' ), $uuid ) );
			self::enqueue_later( $doc->get_id() );
		} elseif ( $res->retryable() ) {
			// Left for the next run.
			self::save(
				$doc,
				array(
					'_emirait_state'   => self::TO_SEND,
					'_emirait_message' => $res->explain(),
				)
			);
		} elseif ( in_array( $res->status, array( 400, 409, 422 ), true ) ) {
			self::save(
				$doc,
				array(
					'_emirait_state'   => self::REJECTED,
					'_emirait_message' => $res->explain(),
				)
			);
			/* translators: %s: the reasons. */
			self::note( $doc, sprintf( __( 'The UAE e-invoice was not accepted: %s', 'emirait-uae-einvoice' ), $res->explain() ) );
		} else {
			// Account problems (key, plan, TRN): nothing was sent; fix the account and send again.
			self::save(
				$doc,
				array(
					'_emirait_state'   => '',
					'_emirait_message' => $res->explain(),
				)
			);
		}
		return $res;
	}

	/**
	 * A first status check a minute after sending, so an accepted e-invoice shows quickly.
	 *
	 * @param int $id The order or refund id.
	 */
	private static function enqueue_later( $id ) {
		if ( function_exists( 'as_schedule_single_action' ) && ! as_has_scheduled_action( 'emirait_einvoice_poll', array( (int) $id ), self::GROUP ) ) {
			as_schedule_single_action( time() + MINUTE_IN_SECONDS, 'emirait_einvoice_poll', array( (int) $id ), self::GROUP );
		}
	}

	/**
	 * Asks for the status of a sent document and stores it.
	 *
	 * @param WC_Abstract_Order $doc The order or refund.
	 * @return EmiraIT_Einvoice_Response
	 */
	public static function poll( $doc ) {
		$state = self::state( $doc );
		$res   = EmiraIT_Einvoice_Settings::client()->status( (string) $doc->get_meta( '_emirait_uuid' ) );
		if ( ! $res->ok ) {
			// A queued document is unknown (404) until the gateway has replayed it.
			if ( ! $res->retryable() && ! ( 404 === $res->status && self::QUEUED === $state ) ) {
				self::save( $doc, array( '_emirait_message' => $res->explain() ) );
			}
			self::give_up_after_a_week( $doc );
			return $res;
		}

		$data   = $res->data;
		$values = array();
		if ( ! empty( $data['uuid'] ) && $data['uuid'] !== $doc->get_meta( '_emirait_uuid' ) ) {
			$values['_emirait_uuid'] = (string) $data['uuid']; // A queued document got its network id.
		}
		$status = isset( $data['status'] ) ? (string) $data['status'] : '';
		$final  = isset( self::FINAL_STATES[ $status ] ) ? self::FINAL_STATES[ $status ] : null;
		if ( $final ) {
			$values['_emirait_state']   = $final;
			$values['_emirait_message'] = ! empty( $data['error_message'] ) ? (string) $data['error_message'] : ( 'success' === $status ? __( 'Accepted.', 'emirait-uae-einvoice' ) : self::state_label( $final ) );
		} elseif ( 'submitted' === $status && self::QUEUED === $state ) {
			$values['_emirait_state'] = self::SUBMITTED;
		}
		if ( $values ) {
			self::save( $doc, $values );
		}
		if ( $final && $final !== $state ) {
			$detail = self::ACCEPTED === $final ? '' : ': ' . $values['_emirait_message'];
			/* translators: %s: Accepted, Rejected... */
			self::note( $doc, sprintf( __( 'UAE e-invoice status: %s', 'emirait-uae-einvoice' ), self::state_label( $final ) ) . $detail );
		}
		if ( ! $final ) {
			self::give_up_after_a_week( $doc );
		}
		return $res;
	}

	/**
	 * @param WC_Abstract_Order $doc The order or refund.
	 */
	private static function give_up_after_a_week( $doc ) {
		$sent_at = (int) $doc->get_meta( '_emirait_sent_at' );
		if ( in_array( self::state( $doc ), self::ON_ITS_WAY, true ) && $sent_at && $sent_at < time() - self::POLL_DAYS * DAY_IN_SECONDS ) {
			self::save( $doc, array( '_emirait_state' => self::UNKNOWN ) );
		}
	}

	/**
	 * A fresh link to the PDF or the compliance record. Not stored: the links are temporary.
	 *
	 * @param WC_Abstract_Order $doc  The order or refund.
	 * @param string            $kind pdf or compliance.
	 * @return array{ok: bool, url?: string, message?: string}
	 */
	public static function link( $doc, $kind ) {
		if ( ! $doc->get_meta( '_emirait_uuid' ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'This was not sent as a UAE e-invoice.', 'emirait-uae-einvoice' ),
			);
		}
		$res = self::poll( $doc );
		if ( ! $res->ok ) {
			return array(
				'ok'      => false,
				'message' => $res->explain(),
			);
		}
		$url = (string) ( 'compliance' === $kind ? ( isset( $res->data['compliance_url'] ) ? $res->data['compliance_url'] : '' ) : ( isset( $res->data['print_url'] ) ? $res->data['print_url'] : '' ) );
		if ( 0 !== strpos( $url, 'https://' ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'The document is not available yet. Try again in a few minutes.', 'emirait-uae-einvoice' ),
			);
		}
		return array(
			'ok'  => true,
			'url' => $url,
		);
	}
}
