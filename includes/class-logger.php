<?php
/**
 * Minimal diagnostics through the WooCommerce logger.
 *
 * Only event names, order ids, HTTP status and request ids are logged; never
 * invoice contents, personal data or the API key.
 *
 * @package Codixio\EInvoice
 */

namespace Codixio\EInvoice;

defined( 'ABSPATH' ) || exit;

/**
 * Logger facade.
 */
class Logger {

	const SOURCE = 'codixio-e-invoice';

	/**
	 * Logs one event.
	 *
	 * @param string $level   WooCommerce log level (info, warning, error).
	 * @param string $event   Event name in English.
	 * @param array  $context Scalar context (order_id, status, request_id, kind).
	 */
	public static function log( string $level, string $event, array $context = array() ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		$parts = array( $event );
		foreach ( $context as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$parts[] = $key . '=' . $value;
			}
		}
		wc_get_logger()->log( $level, Messages::redact( implode( ' ', $parts ) ), array( 'source' => self::SOURCE ) );
	}
}
