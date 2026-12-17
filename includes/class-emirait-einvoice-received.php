<?php
/**
 * WooCommerce > Received e-invoices: the e-invoices suppliers sent to the shop's TRN, read from the API when the
 * page is opened. No bills are created (WooCommerce has none); only a short summary of each is kept, for the list.
 *
 * @package EmiraIT_UAE_Einvoice
 */

defined( 'ABSPATH' ) || exit;

/**
 * The received e-invoices page.
 */
class EmiraIT_Einvoice_Received {

	const PAGE = 'emirait-einvoice-received';

	const PER_PAGE = 20;

	/** Transient prefix of the received e-invoices' summaries. */
	const CACHE = 'emirait_einvoice_rcv_';

	/** At most this long reading summaries for one page; the rest show on the next visit. */
	const LOOKUP_SECONDS = 15;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
	}

	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'Received e-invoices', 'emirait-uae-einvoice' ), __( 'Received e-invoices', 'emirait-uae-einvoice' ), 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		echo '<div class="wrap emirait-received"><h1>' . esc_html__( 'Received e-invoices', 'emirait-uae-einvoice' ) . '</h1>';
		if ( ! EmiraIT_Einvoice_Settings::is_ready() ) {
			echo '<p>' . esc_html__( 'UAE e-invoices your suppliers send to your TRN are listed here. Add your EmiraIT API key in WooCommerce > Settings > UAE E-Invoicing first.', 'emirait-uae-einvoice' ) . '</p>';
			echo '<p><a class="button button-primary" target="_blank" rel="noopener" href="' . esc_url( EmiraIT_Einvoice_Util::GET_KEY_URL ) . '">' . esc_html__( 'Get an API key', 'emirait-uae-einvoice' ) . '</a></p></div>';
			return;
		}
		// Read-only page: the uuid and the page number only choose what to show.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$uuid = isset( $_GET['uuid'] ) ? sanitize_text_field( wp_unslash( $_GET['uuid'] ) ) : '';
		$page = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		if ( preg_match( '/^[A-Za-z0-9-]{8,64}$/', $uuid ) ) {
			self::render_one( $uuid );
		} else {
			self::render_list( $page );
		}
		echo '</div>';
	}

	/**
	 * @param int $page The page.
	 */
	private static function render_list( $page ) {
		$res = EmiraIT_Einvoice_Settings::client()->received_list( $page, self::PER_PAGE );
		if ( ! $res->ok ) {
			self::error( $res );
			return;
		}
		$items = isset( $res->data['items'] ) && is_array( $res->data['items'] ) ? $res->data['items'] : array();
		echo '<p>' . esc_html__( 'E-invoices and credit notes sent to your TRN by suppliers, newest first. Enter them in your accounts as usual.', 'emirait-uae-einvoice' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Number', 'emirait-uae-einvoice' ), __( 'Type', 'emirait-uae-einvoice' ), __( 'Supplier', 'emirait-uae-einvoice' ), __( 'Date', 'emirait-uae-einvoice' ), __( 'Total', 'emirait-uae-einvoice' ), __( 'Your TRN', 'emirait-uae-einvoice' ), '' ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $items ) {
			echo '<tr><td colspan="7">' . esc_html__( 'Nothing received yet.', 'emirait-uae-einvoice' ) . '</td></tr>';
		}
		$until = microtime( true ) + self::LOOKUP_SECONDS;
		foreach ( $items as $item ) {
			$uuid    = isset( $item['uuid'] ) ? (string) $item['uuid'] : '';
			$summary = $uuid ? self::summary( $uuid, microtime( true ) < $until ) : array();
			$url     = add_query_arg(
				array(
					'page' => self::PAGE,
					'uuid' => $uuid,
				),
				admin_url( 'admin.php' )
			);
			$number = ! empty( $item['invoice_number'] ) ? (string) $item['invoice_number'] : ( isset( $summary['number'] ) ? $summary['number'] : '' );
			$type   = ! empty( $item['type_code'] ) ? (string) $item['type_code'] : ( isset( $summary['type'] ) ? $summary['type'] : '' );
			$total  = isset( $summary['total'] ) ? self::amount( $summary['total'] ) : '';
			echo '<tr><td><strong>' . esc_html( $number ) . '</strong></td>';
			echo '<td>' . esc_html( self::type_label( $type ) ) . '</td>';
			echo '<td>' . esc_html( isset( $summary['supplier'] ) ? $summary['supplier'] : '' ) . '</td>';
			echo '<td>' . esc_html( isset( $summary['date'] ) && '' !== $summary['date'] ? $summary['date'] : self::date( isset( $item['submitted_at'] ) ? (string) $item['submitted_at'] : '' ) ) . '</td>';
			echo '<td>' . esc_html( '' !== $total ? $summary['currency'] . ' ' . $total : '' ) . '</td>';
			echo '<td>' . esc_html( isset( $item['trn'] ) ? (string) $item['trn'] : '' ) . '</td>';
			echo '<td>' . ( $uuid ? '<a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'View', 'emirait-uae-einvoice' ) . '</a>' : '' ) . '</td></tr>';
		}
		echo '</tbody></table><p>';
		$base = admin_url( 'admin.php?page=' . self::PAGE );
		if ( $page > 1 ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $page - 1, $base ) ) . '">&larr; ' . esc_html__( 'Newer', 'emirait-uae-einvoice' ) . '</a> ';
		}
		if ( count( $items ) >= self::PER_PAGE ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $page + 1, $base ) ) . '">' . esc_html__( 'Older', 'emirait-uae-einvoice' ) . ' &rarr;</a>';
		}
		echo '</p>';
	}

	/**
	 * One received e-invoice.
	 *
	 * @param string $uuid Its uuid.
	 */
	private static function render_one( $uuid ) {
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">&larr; ' . esc_html__( 'All received e-invoices', 'emirait-uae-einvoice' ) . '</a></p>';
		$client = EmiraIT_Einvoice_Settings::client();
		$res    = $client->received( $uuid );
		$doc    = $res->ok && isset( $res->data['requestPayload'] ) && is_array( $res->data['requestPayload'] ) ? $res->data['requestPayload'] : null;
		if ( ! $doc ) {
			self::error( $res );
			return;
		}
		$currency = (string) self::get( $doc, 'Invoice.DocumentCurrencyCode', 'AED' );
		$supplier = self::get( $doc, 'AccountingSupplierParty.PartyName' );
		$supplier = $supplier ? $supplier : self::get( $doc, 'AccountingSupplierParty.PartyLegalEntity.RegistrationName' );

		echo '<h2>' . esc_html( self::type_label( (string) self::get( $doc, 'Invoice.InvoiceTypeCode' ) ) . ' ' . self::get( $doc, 'Invoice.InvoiceNumber' ) ) . '</h2>';
		echo '<table class="form-table"><tbody>';
		$facts = array(
			__( 'Supplier', 'emirait-uae-einvoice' )     => $supplier,
			__( 'Supplier TRN', 'emirait-uae-einvoice' ) => self::get( $doc, 'AccountingSupplierParty.PartyTaxCompanyID' ),
			__( 'Date', 'emirait-uae-einvoice' )         => self::get( $doc, 'Invoice.IssueDate' ),
			__( 'Due', 'emirait-uae-einvoice' )          => self::get( $doc, 'Invoice.DueDate' ),
			__( 'Currency', 'emirait-uae-einvoice' )     => $currency,
		);
		foreach ( $facts as $label => $value ) {
			if ( '' !== (string) $value ) {
				echo '<tr><th>' . esc_html( $label ) . '</th><td>' . esc_html( (string) $value ) . '</td></tr>';
			}
		}
		echo '</tbody></table>';

		$lines = self::get( $doc, 'InvoiceLine' );
		$lines = is_array( $lines ) && $lines ? $lines : self::get( $doc, 'CreditNoteLine' );
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Item', 'emirait-uae-einvoice' ) . '</th><th class="num">' . esc_html__( 'Quantity', 'emirait-uae-einvoice' ) . '</th><th class="num">' . esc_html__( 'Price', 'emirait-uae-einvoice' ) . '</th><th class="num">' . esc_html__( 'VAT', 'emirait-uae-einvoice' ) . '</th><th class="num">' . esc_html__( 'Amount', 'emirait-uae-einvoice' ) . '</th></tr></thead><tbody>';
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			$quantity = self::get( $line, 'InvoicedQuantity' );
			$quantity = '' !== (string) $quantity ? $quantity : self::get( $line, 'CreditedQuantity' );
			$percent  = self::get( $line, 'Item.ClassifiedTaxCategory.Percent' );
			$percent  = '' !== (string) $percent ? $percent : self::get( $line, 'Item.ClassifiedTaxCategory.TaxCategoryPercent' );
			$name     = self::get( $line, 'Item.Name' );
			echo '<tr><td>' . esc_html( (string) ( $name ? $name : self::get( $line, 'Item.Description' ) ) ) . '</td>';
			echo '<td class="num">' . esc_html( (string) $quantity ) . '</td>';
			echo '<td class="num">' . esc_html( self::amount( self::get( $line, 'Price.PriceAmount' ) ) ) . '</td>';
			echo '<td class="num">' . esc_html( '' !== (string) $percent ? (float) $percent . '%' : '' ) . '</td>';
			echo '<td class="num">' . esc_html( self::amount( self::get( $line, 'LineExtensionAmount' ) ) ) . '</td></tr>';
		}
		echo '</tbody><tfoot>';
		$totals = array(
			__( 'Total excluding VAT', 'emirait-uae-einvoice' ) => self::get( $doc, 'LegalMonetaryTotal.TaxExclusiveAmount' ),
			__( 'Total including VAT', 'emirait-uae-einvoice' ) => self::get( $doc, 'LegalMonetaryTotal.TaxInclusiveAmount' ),
			__( 'Amount due', 'emirait-uae-einvoice' )          => self::get( $doc, 'LegalMonetaryTotal.PayableAmount' ),
		);
		foreach ( $totals as $label => $value ) {
			if ( '' !== (string) $value ) {
				echo '<tr><th colspan="4" class="num">' . esc_html( $label ) . '</th><th class="num">' . esc_html( $currency . ' ' . self::amount( $value ) ) . '</th></tr>';
			}
		}
		echo '</tfoot></table>';

		$status = $client->status( $uuid );
		$pdf    = $status->ok && isset( $status->data['print_url'] ) ? (string) $status->data['print_url'] : '';
		if ( 0 === strpos( $pdf, 'https://' ) ) {
			echo '<p><a class="button button-primary" target="_blank" rel="noopener" href="' . esc_url( $pdf ) . '">' . esc_html__( 'PDF', 'emirait-uae-einvoice' ) . '</a></p>';
		}
	}

	/**
	 * Number, type, supplier, date and total of a received e-invoice. The list from the API carries only its uuid, so
	 * the document is read once and kept: a received e-invoice never changes.
	 *
	 * @param string $uuid  Its uuid.
	 * @param bool   $fetch Read it from the API when it is not kept yet.
	 * @return array Empty when it is not known.
	 */
	public static function summary( $uuid, $fetch = true ) {
		$key  = self::CACHE . md5( $uuid );
		$kept = get_transient( $key );
		if ( is_array( $kept ) ) {
			return $kept;
		}
		if ( ! $fetch ) {
			return array();
		}
		$res = EmiraIT_Einvoice_Settings::client()->received( $uuid );
		$doc = $res->ok && isset( $res->data['requestPayload'] ) && is_array( $res->data['requestPayload'] ) ? $res->data['requestPayload'] : null;
		if ( ! $doc ) {
			return array();
		}
		$supplier = self::get( $doc, 'AccountingSupplierParty.PartyName' );
		$summary  = array(
			'number'   => (string) self::get( $doc, 'Invoice.InvoiceNumber' ),
			'type'     => (string) self::get( $doc, 'Invoice.InvoiceTypeCode' ),
			'supplier' => (string) ( $supplier ? $supplier : self::get( $doc, 'AccountingSupplierParty.PartyLegalEntity.RegistrationName' ) ),
			'date'     => (string) self::get( $doc, 'Invoice.IssueDate' ),
			'currency' => (string) self::get( $doc, 'Invoice.DocumentCurrencyCode', 'AED' ),
			'total'    => (string) self::get( $doc, 'LegalMonetaryTotal.PayableAmount' ),
		);
		set_transient( $key, $summary, 90 * DAY_IN_SECONDS );
		return $summary;
	}

	/**
	 * @param EmiraIT_Einvoice_Response $res A failed answer.
	 */
	private static function error( $res ) {
		echo '<div class="notice notice-error inline"><p>' . nl2br( esc_html( $res->explain() ) ) . '</p>';
		if ( $res->is_account_problem() ) {
			echo '<p><a class="button" target="_blank" rel="noopener" href="' . esc_url( EmiraIT_Einvoice_Util::SUPPORT_URL ) . '">' . esc_html__( 'Contact EmiraIT', 'emirait-uae-einvoice' ) . '</a></p>';
		}
		echo '</div>';
	}

	/**
	 * A value at a dotted path, or ''. A list on the way gives its first element.
	 *
	 * @param mixed  $data The document.
	 * @param string $path For example "Invoice.InvoiceNumber".
	 * @param mixed  $default When missing.
	 * @return mixed
	 */
	private static function get( $data, $path, $default = '' ) {
		foreach ( explode( '.', $path ) as $key ) {
			if ( is_array( $data ) && ! isset( $data[ $key ] ) && isset( $data[0] ) && is_array( $data[0] ) ) {
				$data = $data[0];
			}
			if ( ! is_array( $data ) || ! isset( $data[ $key ] ) ) {
				return $default;
			}
			$data = $data[ $key ];
		}
		return $data;
	}

	private static function amount( $value ) {
		return '' === (string) $value || ! is_numeric( $value ) ? '' : number_format_i18n( (float) $value, 2 );
	}

	private static function date( $value ) {
		$time = strtotime( $value );
		return $time ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) : $value;
	}

	private static function type_label( $code ) {
		return in_array( $code, array( '381', '81', '261' ), true ) ? __( 'Credit note', 'emirait-uae-einvoice' ) : __( 'Invoice', 'emirait-uae-einvoice' );
	}
}
