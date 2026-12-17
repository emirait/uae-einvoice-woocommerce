<?php
/**
 * Helpers that need neither WordPress nor WooCommerce, so they are unit tested on their own.
 *
 * @package EmiraIT_UAE_Einvoice
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure helpers: TRNs, emirates, the reason codes, and the idempotency key.
 */
class EmiraIT_Einvoice_Util {

	const GET_KEY_URL = 'https://www.emirait.com/e-invoicing/integration-request?utm_source=woocommerce-module&utm_medium=erp-module&utm_campaign=api-key';

	const SUPPORT_URL = 'https://www.emirait.com/e-invoicing/integration-request?utm_source=woocommerce-module&utm_medium=erp-module&utm_campaign=support';

	const GUIDE_URL = 'https://www.emirait.com/e-invoicing/erp/woocommerce/install?utm_source=woocommerce-module&utm_medium=erp-module&utm_campaign=guide';

	/** The VAT rates a UAE e-invoice line can carry. */
	const VAT_RATES = array( 0.0, 5.0 );

	/** Why an exempt (E) supply is exempt: UAE VAT Decree-Law Article 46(1)-(4). */
	const EXEMPTION_CODES = array(
		'DL8.46.1' => 'Financial services (Art. 46.1)',
		'DL8.46.2' => 'Residential building, lease or sale (Art. 46.2)',
		'DL8.46.3' => 'Bare land (Art. 46.3)',
		'DL8.46.4' => 'Local passenger transport (Art. 46.4)',
	);

	/** Why a credit note is issued: Decree-Law Article 61(1)(a)-(e), or a volume discount. */
	const CREDIT_REASONS = array(
		'DL8.61.1.A' => 'Supply cancelled',
		'DL8.61.1.B' => 'Tax treatment changed',
		'DL8.61.1.C' => 'Price or consideration changed',
		'DL8.61.1.D' => 'Goods or services returned',
		'DL8.61.1.E' => 'Tax charged in error',
		'VD'         => 'Volume discount (no single invoice)',
	);

	const DEFAULT_CREDIT_REASON = 'DL8.61.1.C';

	/** The emirates by the codes the API uses, with the names and abbreviations people type. */
	const EMIRATES = array(
		'AUH' => array( 'abu dhabi', 'abudhabi', 'al ain', 'alain', 'auh', 'az', 'ad' ),
		'DXB' => array( 'dubai', 'dxb', 'du' ),
		'SHJ' => array( 'sharjah', 'shj', 'sh' ),
		'AJM' => array( 'ajman', 'ajm', 'aj' ),
		'UAQ' => array( 'umm al quwain', 'umm al-quwain', 'umm al qaiwain', 'ummal quwain', 'uaq', 'uq' ),
		'RAK' => array( 'ras al khaimah', 'ras al-khaimah', 'ras alkhaimah', 'rak', 'rk' ),
		'FUJ' => array( 'fujairah', 'al fujairah', 'fuj', 'fu' ),
	);

	const EMIRATE_NAMES = array(
		'AUH' => 'Abu Dhabi',
		'DXB' => 'Dubai',
		'SHJ' => 'Sharjah',
		'AJM' => 'Ajman',
		'UAQ' => 'Umm Al Quwain',
		'RAK' => 'Ras Al Khaimah',
		'FUJ' => 'Fujairah',
	);

	/**
	 * The 15-digit TRN in a tax number as people type it ("AE 100-123-456-700-003"), or null.
	 *
	 * @param mixed $value The typed value.
	 * @return string|null
	 */
	public static function trn_of( $value ) {
		$digits = preg_replace( '/\D/', '', (string) $value );
		return strlen( $digits ) === 15 ? $digits : null;
	}

	/**
	 * A UAE TRN (they start with 1), or null. Saudi VAT numbers also have 15 digits, but start with 3.
	 *
	 * @param mixed $value The typed value.
	 * @return string|null
	 */
	public static function uae_trn_of( $value ) {
		$trn = self::trn_of( $value );
		return ( null !== $trn && '1' === $trn[0] ) ? $trn : null;
	}

	/**
	 * The emirate code (AUH, DXB, ...) of a state or, failing that, of a city. Null when neither names an emirate.
	 *
	 * @param string|null $state A state code or name.
	 * @param string|null $city  A city name.
	 * @return string|null
	 */
	public static function emirate_code( $state, $city = null ) {
		foreach ( array( $state, $city ) as $value ) {
			$value = strtolower( trim( preg_replace( '/\s+/', ' ', str_replace( array( '_', '.' ), ' ', (string) $value ) ) ) );
			if ( '' === $value ) {
				continue;
			}
			$value = preg_replace( '/^(emirate of |ae-)/', '', $value );
			foreach ( self::EMIRATES as $code => $names ) {
				if ( in_array( $value, $names, true ) ) {
					return $code;
				}
			}
		}
		return null;
	}

	/**
	 * The environment a key belongs to: "live", "sandbox", or null for something that is not a key.
	 *
	 * @param string|null $key The API key.
	 * @return string|null
	 */
	public static function environment( $key ) {
		$key = trim( (string) $key );
		if ( 0 === strpos( $key, 'eim_live_' ) ) {
			return 'live';
		}
		if ( 0 === strpos( $key, 'eim_test_' ) ) {
			return 'sandbox';
		}
		return null;
	}

	/**
	 * A key shown without its secret part: "eim_test_…3f9a".
	 *
	 * @param string $key The API key.
	 * @return string
	 */
	public static function masked( $key ) {
		$key = trim( (string) $key );
		if ( strlen( $key ) < 14 ) {
			return '…';
		}
		return substr( $key, 0, 9 ) . '…' . substr( $key, -4 );
	}

	/**
	 * Drops empty values, so the API sees only what the shop really holds. Zero stays: it is a value.
	 *
	 * @param mixed $value A payload or part of one.
	 * @return mixed
	 */
	public static function clean( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$list = array_keys( $value ) === range( 0, count( $value ) - 1 );
		$out  = array();
		foreach ( $value as $key => $item ) {
			$item = self::clean( $item );
			if ( $list ) {
				$out[] = $item;
			} elseif ( null !== $item && false !== $item && '' !== $item && array() !== $item ) {
				$out[ $key ] = $item;
			}
		}
		return $out;
	}

	/**
	 * JSON with the keys of every object sorted, so the same invoice always gives the same text.
	 *
	 * @param mixed $value A payload.
	 * @return string
	 */
	public static function canonical_json( $value ) {
		return (string) json_encode( self::sorted( $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
	}

	/**
	 * Sorts the keys of every associative array, recursively.
	 *
	 * @param mixed $value A payload or part of one.
	 * @return mixed
	 */
	private static function sorted( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$value = array_map( array( __CLASS__, 'sorted' ), $value );
		if ( array() !== $value && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			ksort( $value, SORT_STRING );
		}
		return $value;
	}

	/**
	 * One key per version of a document: a retry of the same content repeats it, a corrected document does not.
	 *
	 * @param string     $site    The site's address.
	 * @param int|string $doc_id  The order or refund id.
	 * @param array      $payload The simple invoice JSON.
	 * @return string
	 */
	public static function idempotency_key( $site, $doc_id, array $payload ) {
		$digest  = substr( sha1( self::canonical_json( $payload ) ), 0, 12 );
		$site_id = substr( sha1( '' !== (string) $site ? (string) $site : 'site' ), 0, 8 );
		return 'woocommerce-' . $site_id . '-' . $doc_id . '-' . $digest;
	}

	/**
	 * The VAT rate of a line, snapped to the UAE rates when the stored amounts are only rounded: null when it is not
	 * a UAE VAT rate.
	 *
	 * @param float $percent The rate found.
	 * @return float|null
	 */
	public static function vat_rate( $percent ) {
		foreach ( self::VAT_RATES as $rate ) {
			if ( abs( (float) $percent - $rate ) < 0.001 ) {
				return $rate;
			}
		}
		return null;
	}

	/**
	 * Exchange rates from the settings text: one "USD = 3.6725" per line. Returns [currency => AED value].
	 *
	 * @param string $text The setting.
	 * @return array<string, float>
	 */
	public static function parse_rates( $text ) {
		$rates = array();
		foreach ( preg_split( '/[\r\n,;]+/', (string) $text ) as $line ) {
			if ( preg_match( '/^\s*([A-Za-z]{3})\s*[=:]\s*([0-9]+(?:\.[0-9]+)?)\s*$/', $line, $m ) && (float) $m[2] > 0 ) {
				$rates[ strtoupper( $m[1] ) ] = (float) $m[2];
			}
		}
		return $rates;
	}
}
