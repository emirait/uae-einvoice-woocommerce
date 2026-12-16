<?php
/**
 * WooCommerce > Received e-invoices: the e-invoices suppliers sent to the shop's TRN, read from the API when the
 * page is opened. Nothing is stored: WooCommerce has no supplier bills to create.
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
		foreach ( array( __( 'Number', 'emirait-uae-einvoice' ), __( 'Type', 'emirait-uae-einvoice' ), __( 'Received', 'emirait-uae-einvoice' ), __( 'Your TRN', 'emirait-uae-einvoice' ), '' ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $items ) {
			echo '<tr><td colspan="5">' . esc_html__( 'Nothing received yet.', 'emirait-uae-einvoice' ) . '</td></tr>';
		}
		foreach ( $items as $item ) {
			$uuid = isset( $item['uuid'] ) ? (string) $item['uuid'] : '';
			$url  = add_query_arg(
				array(
					'page' => self::PAGE,
					'uuid' => $uuid,
				),
				admin_url( 'admin.php' )
			);
			echo '<tr><td>' . esc_html( isset( $item['invoice_number'] ) ? (string) $item['invoice_number'] : '' ) . '</td>';
			echo '<td>' . esc_html( self::type_label( isset( $item['type_code'] ) ? (string) $item['type_code'] : '' ) ) . '</td>';
			echo '<td>' . esc_html( self::date( isset( $item['submitted_at'] ) ? (string) $item['submitted_at'] : '' ) ) . '</td>';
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
