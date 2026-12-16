<?php
/**
 * The EmiraIT e-invoicing API client.
 *
 * The API is described at https://www.emirait.com/e-invoicing/api-integration/docs. This plugin only uses:
 *
 *     GET  /v1/account                      test the key
 *     GET  /v1/vats/{trn}, POST /v1/vats    register the shop's TRN
 *     POST /v1/invoices/simple[/validate]   send / validate an invoice (the API builds the PINT AE XML)
 *     GET  /v1/invoices/{uuid}              status, PDF and compliance links
 *     GET  /v1/invoices?direction=in        e-invoices received by the shop
 *     GET  /v1/received/{uuid}              content of a received e-invoice
 *
 * @package EmiraIT_UAE_Einvoice
 */

defined( 'ABSPATH' ) || exit;

/**
 * One API answer: the HTTP status and the {ok, code, message, data} envelope.
 */
class EmiraIT_Einvoice_Response {

	/** Answers that mean "try again later". IN_PROGRESS: the same document is being sent by another request. */
	const RETRYABLE_CODES = array( 'NETWORK_ERROR', 'RATE_LIMITED', 'UPSTREAM_RATE_LIMITED', 'UPSTREAM_UNAVAILABLE', 'MAINTENANCE', 'IN_PROGRESS', 'CONCURRENT_SUBMISSION' );

	/** @var int */
	public $status;
	/** @var bool */
	public $ok;
	/** @var string */
	public $code;
	/** @var string */
	public $message;
	/** @var array */
	public $data;

	/**
	 * @param int    $status  HTTP status, 0 when nothing came back.
	 * @param bool   $ok      The envelope's ok.
	 * @param string $code    The envelope's code.
	 * @param string $message The envelope's message.
	 * @param mixed  $data    The envelope's data.
	 */
	public function __construct( $status, $ok, $code, $message, $data = array() ) {
		$this->status  = (int) $status;
		$this->ok      = (bool) $ok;
		$this->code    = (string) $code;
		$this->message = (string) $message;
		$this->data    = is_array( $data ) ? $data : array();
	}

	/** @return bool */
	public function retryable() {
		return in_array( $this->code, self::RETRYABLE_CODES, true ) || 429 === $this->status || $this->status >= 500;
	}

	/**
	 * Every problem the API listed, as lines a bookkeeper can act on.
	 *
	 * @return string[]
	 */
	public function errors() {
		$lines  = array();
		$errors = isset( $this->data['errors'] ) && is_array( $this->data['errors'] ) ? $this->data['errors'] : array();
		foreach ( $errors as $field => $messages ) {
			foreach ( (array) $messages as $text ) {
				$lines[] = $field . ': ' . $text;
			}
		}
		$results = isset( $this->data['validation_results'] ) && is_array( $this->data['validation_results'] ) ? $this->data['validation_results'] : array();
		foreach ( $results as $result ) {
			if ( is_array( $result ) && ! empty( $result['text'] ) ) {
				$lines[] = (string) $result['text'];
			}
		}
		return $lines;
	}

	/**
	 * The message to show: a plain one for account problems, else the API's own message and listed errors.
	 *
	 * @return string
	 */
	public function explain() {
		if ( $this->ok ) {
			return $this->message;
		}
		$plain = self::plain_messages();
		if ( isset( $plain[ $this->code ] ) ) {
			return $plain[ $this->code ];
		}
		return implode( "\n", array_merge( array( $this->message ), $this->errors() ) );
	}

	/** Whether the answer is about the account (key, plan), so the "Get an API key / contact us" link helps. */
	public function is_account_problem() {
		return isset( self::plain_messages()[ $this->code ] ) || in_array( $this->status, array( 401, 402, 403 ), true );
	}

	/** @return array<string, string> */
	private static function plain_messages() {
		$invalid = __( 'The EmiraIT API key is not valid. Check it in WooCommerce > Settings > UAE E-Invoicing, or get one from EmiraIT.', 'emirait-uae-einvoice' );
		return array(
			'UNAUTHENTICATED'       => $invalid,
			'INVALID_API_KEY'       => $invalid,
			'SUBSCRIPTION_REQUIRED' => __( 'Your EmiraIT account is in sandbox. Contact EmiraIT to go live.', 'emirait-uae-einvoice' ),
			'SANDBOX_CLOSED'        => __( 'Your EmiraIT account is live now: use your live API key instead of the sandbox key.', 'emirait-uae-einvoice' ),
			'SUBSCRIPTION_INACTIVE' => __( 'Your EmiraIT plan needs attention. Contact EmiraIT.', 'emirait-uae-einvoice' ),
			'CREDITS_EXHAUSTED'     => __( 'Your EmiraIT plan has no documents left. Contact EmiraIT.', 'emirait-uae-einvoice' ),
			'VAT_LIMIT_REACHED'     => __( "This TRN's e-invoice limit is reached. Contact EmiraIT.", 'emirait-uae-einvoice' ),
			'VAT_NOT_ALLOWED'       => __( "The shop's TRN is not registered with EmiraIT. Use Register TRN in the UAE E-Invoicing settings.", 'emirait-uae-einvoice' ),
			'TRN_NOT_FOUND'         => __( "The shop has no valid 15-digit TRN. Set it in the UAE E-Invoicing settings.", 'emirait-uae-einvoice' ),
			'ACCOUNT_SUSPENDED'     => __( 'Your EmiraIT account is suspended. Contact EmiraIT.', 'emirait-uae-einvoice' ),
		);
	}
}

/**
 * The calls this plugin makes. The HTTP transport can be replaced (tests); by default it is wp_remote_request().
 */
class EmiraIT_Einvoice_Api {

	const BASE_URL = 'https://einvoice-api.emirait-app.com';

	const TIMEOUT = 30;

	/** @var string */
	private $api_key;
	/** @var string */
	private $base_url;
	/** @var string */
	private $user_agent;
	/** @var callable|null fn(string $method, string $url, array $headers, ?string $body): array{0:int,1:string}|string */
	private $transport;

	/**
	 * @param string        $api_key   The key.
	 * @param string|null   $base_url  Another API address (tests, staging).
	 * @param string        $versions  "WooCommerce x; WordPress y", for the User-Agent.
	 * @param callable|null $transport Replaces the HTTP call: returns [status, body], or an error message string.
	 */
	public function __construct( $api_key, $base_url = null, $versions = '', $transport = null ) {
		$this->api_key    = trim( (string) $api_key );
		$this->base_url   = rtrim( $base_url ? (string) $base_url : self::BASE_URL, '/' );
		$this->user_agent = sprintf( 'EmiraIT-WooCommerce/%s (%s)', defined( 'EMIRAIT_EINVOICE_VERSION' ) ? EMIRAIT_EINVOICE_VERSION : '?', $versions ? $versions : 'WooCommerce' );
		$this->transport  = $transport;
	}

	/** @return string|null "live", "sandbox" or null. */
	public function environment() {
		return EmiraIT_Einvoice_Util::environment( $this->api_key );
	}

	/**
	 * One call.
	 *
	 * @param string     $method  GET or POST.
	 * @param string     $path    The path under the base URL.
	 * @param array|null $body    JSON body.
	 * @param array      $query   Query parameters.
	 * @param array      $headers More headers.
	 * @return EmiraIT_Einvoice_Response
	 */
	public function request( $method, $path, $body = null, array $query = array(), array $headers = array() ) {
		$url = $this->base_url . $path . ( $query ? '?' . http_build_query( $query ) : '' );
		$all = array_merge(
			array(
				'Authorization' => 'Bearer ' . $this->api_key,
				'Accept'        => 'application/json',
				'User-Agent'    => $this->user_agent,
			),
			null !== $body ? array( 'Content-Type' => 'application/json' ) : array(),
			$headers
		);
		$json   = null !== $body ? (string) json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION ) : null;
		$result = $this->transport ? call_user_func( $this->transport, $method, $url, $all, $json ) : $this->http( $method, $url, $all, $json );

		if ( is_string( $result ) ) {
			return new EmiraIT_Einvoice_Response( 0, false, 'NETWORK_ERROR', 'EmiraIT could not be reached: ' . $result );
		}
		list( $status, $text ) = $result;
		$envelope              = json_decode( (string) $text, true );
		if ( ! is_array( $envelope ) ) {
			return new EmiraIT_Einvoice_Response( $status, false, 'BAD_RESPONSE', sprintf( 'Unexpected answer from EmiraIT (HTTP %d).', $status ) );
		}
		return new EmiraIT_Einvoice_Response(
			$status,
			! empty( $envelope['ok'] ),
			! empty( $envelope['code'] ) ? $envelope['code'] : 'UNKNOWN',
			isset( $envelope['message'] ) ? $envelope['message'] : '',
			isset( $envelope['data'] ) ? $envelope['data'] : array()
		);
	}

	/**
	 * The call through WordPress.
	 *
	 * @param string      $method  Method.
	 * @param string      $url     Address.
	 * @param array       $headers Headers.
	 * @param string|null $body    Body.
	 * @return array{0:int,1:string}|string
	 */
	private function http( $method, $url, array $headers, $body ) {
		$res = wp_remote_request(
			$url,
			array(
				'method'      => $method,
				'headers'     => $headers,
				'body'        => $body,
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'user-agent'  => $this->user_agent,
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res->get_error_message();
		}
		return array( (int) wp_remote_retrieve_response_code( $res ), (string) wp_remote_retrieve_body( $res ) );
	}

	/** @return EmiraIT_Einvoice_Response */
	public function account() {
		return $this->request( 'GET', '/v1/account' );
	}

	/**
	 * @param string $trn The TRN.
	 * @return EmiraIT_Einvoice_Response
	 */
	public function vat( $trn ) {
		return $this->request( 'GET', '/v1/vats/' . rawurlencode( $trn ) );
	}

	/**
	 * @param array $fields trn, tin, company_name, company_street, company_city, company_state, company_zip.
	 * @return EmiraIT_Einvoice_Response
	 */
	public function register_vat( array $fields ) {
		return $this->request( 'POST', '/v1/vats', $fields );
	}

	/**
	 * @param array $invoice The simple invoice JSON.
	 * @return EmiraIT_Einvoice_Response
	 */
	public function validate( array $invoice ) {
		return $this->request( 'POST', '/v1/invoices/simple/validate', $invoice );
	}

	/**
	 * @param array  $invoice         The simple invoice JSON.
	 * @param string $idempotency_key See EmiraIT_Einvoice_Util::idempotency_key().
	 * @return EmiraIT_Einvoice_Response
	 */
	public function send( array $invoice, $idempotency_key ) {
		return $this->request( 'POST', '/v1/invoices/simple', $invoice, array(), array( 'Idempotency-Key' => $idempotency_key ) );
	}

	/**
	 * @param string $uuid A document uuid or queue id.
	 * @return EmiraIT_Einvoice_Response
	 */
	public function status( $uuid ) {
		return $this->request( 'GET', '/v1/invoices/' . rawurlencode( $uuid ) );
	}

	/**
	 * @param int $page     Page, from 1.
	 * @param int $per_page Up to 100.
	 * @return EmiraIT_Einvoice_Response
	 */
	public function received_list( $page = 1, $per_page = 20 ) {
		return $this->request(
			'GET',
			'/v1/invoices',
			null,
			array(
				'direction' => 'in',
				'per_page'  => $per_page,
				'page'      => $page,
			)
		);
	}

	/**
	 * @param string $uuid The received document's uuid.
	 * @return EmiraIT_Einvoice_Response
	 */
	public function received( $uuid ) {
		return $this->request( 'GET', '/v1/received/' . rawurlencode( $uuid ) );
	}
}
