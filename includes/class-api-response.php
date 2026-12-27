<?php
/**
 * Result of one call to the Codixio API.
 *
 * @package Codixio\EInvoice
 */

namespace Codixio\EInvoice;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable API response.
 */
class Api_Response {

	const KIND_SUCCESS          = 'success';
	const KIND_NOT_CONNECTED    = 'not_connected';
	const KIND_UNAUTHORIZED     = 'unauthorized';
	const KIND_PAYMENT_REQUIRED = 'payment_required';
	const KIND_FORBIDDEN        = 'forbidden';
	const KIND_INVALID          = 'invalid';
	const KIND_RATE_LIMITED     = 'rate_limited';
	const KIND_UNAVAILABLE      = 'unavailable';
	const KIND_TIMEOUT          = 'timeout';
	const KIND_ERROR            = 'error';

	/**
	 * HTTP status, 0 when no response arrived.
	 *
	 * @var int
	 */
	public $status;

	/**
	 * Raw response body.
	 *
	 * @var string
	 */
	public $body;

	/**
	 * Content type without parameters.
	 *
	 * @var string
	 */
	public $content_type;

	/**
	 * Codixio-Request-Id header, else trace_id of a problem response.
	 *
	 * @var string
	 */
	public $request_id;

	/**
	 * Codixio-Price-Amount header.
	 *
	 * @var string
	 */
	public $price_amount;

	/**
	 * Codixio-Price-Currency header.
	 *
	 * @var string
	 */
	public $price_currency;

	/**
	 * Retry-After header in seconds, 0 when absent.
	 *
	 * @var int
	 */
	public $retry_after;

	/**
	 * Decoded problem details (RFC 9457) or JSON body, null otherwise.
	 *
	 * @var array|null
	 */
	public $problem;

	/**
	 * Response category, one of the KIND_* constants.
	 *
	 * @var string
	 */
	public $kind;

	/**
	 * Constructor.
	 *
	 * @param string     $kind           Response category.
	 * @param int        $status         HTTP status.
	 * @param string     $body           Body.
	 * @param string     $content_type   Content type.
	 * @param string     $request_id     Request id.
	 * @param string     $price_amount   Price.
	 * @param string     $price_currency Currency.
	 * @param int        $retry_after    Retry-After seconds.
	 * @param array|null $problem        Decoded JSON body.
	 */
	public function __construct( string $kind, int $status = 0, string $body = '', string $content_type = '', string $request_id = '', string $price_amount = '', string $price_currency = '', int $retry_after = 0, ?array $problem = null ) {
		$this->kind           = $kind;
		$this->status         = $status;
		$this->body           = $body;
		$this->content_type   = $content_type;
		$this->request_id     = $request_id;
		$this->price_amount   = $price_amount;
		$this->price_currency = $price_currency;
		$this->retry_after    = $retry_after;
		$this->problem        = $problem;
	}

	/**
	 * True for 2xx responses.
	 *
	 * @return bool
	 */
	public function is_success(): bool {
		return self::KIND_SUCCESS === $this->kind;
	}

	/**
	 * Category for an HTTP status.
	 *
	 * @param int $status HTTP status.
	 * @return string
	 */
	public static function kind_for_status( int $status ): string {
		if ( $status >= 200 && $status < 300 ) {
			return self::KIND_SUCCESS;
		}
		$map = array(
			400 => self::KIND_INVALID,
			401 => self::KIND_UNAUTHORIZED,
			402 => self::KIND_PAYMENT_REQUIRED,
			403 => self::KIND_FORBIDDEN,
			422 => self::KIND_INVALID,
			429 => self::KIND_RATE_LIMITED,
			503 => self::KIND_UNAVAILABLE,
		);
		if ( isset( $map[ $status ] ) ) {
			return $map[ $status ];
		}
		return $status >= 500 ? self::KIND_UNAVAILABLE : self::KIND_ERROR;
	}
}
