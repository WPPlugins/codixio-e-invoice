<?php
/**
 * Thin HTTP client for the Codixio API (https://api.codixio.com/openapi/v1.json).
 *
 * Sends nothing unless the merchant switched the connection on and stored an
 * API key. No retries: a 4xx is final, 429 and 503 are reported to the merchant.
 *
 * @package Codixio\EInvoice
 */

namespace Codixio\EInvoice;

defined( 'ABSPATH' ) || exit;

/**
 * Codixio API client.
 */
class Api_Client {

	const BASE_URL        = 'https://api.codixio.com';
	const PATH_CREATE     = '/v1/einvoice/create';
	const PATH_ACCOUNT    = '/v1/account';
	const TIMEOUT_SECONDS = 30;

	const PROFILE_EN16931   = 'en16931';
	const PROFILE_XRECHNUNG = 'xrechnung';

	/**
	 * Creates an e-invoice: XML for cii and ubl, a PDF for zugferd.
	 *
	 * @param array  $payload Invoice data (snake_case, EN 16931).
	 * @param string $syntax  cii, ubl or zugferd.
	 * @param string $profile ZUGFeRD profile, ignored for cii and ubl.
	 * @return Api_Response
	 */
	public function create_invoice( array $payload, string $syntax, string $profile = self::PROFILE_EN16931 ): Api_Response {
		$query = array( 'syntax' => $syntax );
		if ( Options::FORMAT_ZUGFERD === $syntax ) {
			$query['profile'] = $profile;
		}
		return $this->request(
			'POST',
			self::PATH_CREATE . '?' . http_build_query( $query ),
			array(
				'Content-Type' => 'application/json',
				'Accept'       => Options::FORMAT_ZUGFERD === $syntax ? 'application/pdf, application/problem+json' : 'application/xml, application/problem+json',
			),
			(string) wp_json_encode( $payload )
		);
	}

	/**
	 * Balance and free quota of the account (free of charge).
	 *
	 * @return Api_Response
	 */
	public function get_account(): Api_Response {
		return $this->request( 'GET', self::PATH_ACCOUNT, array( 'Accept' => 'application/json' ), null );
	}

	/**
	 * User-Agent sent with every call.
	 *
	 * @return string
	 */
	public static function user_agent(): string {
		return 'codixio-woocommerce/' . CODIXIO_EINVOICE_VERSION;
	}

	/**
	 * Performs one request.
	 *
	 * @param string      $method  HTTP method.
	 * @param string      $path    Path with query.
	 * @param array       $headers Extra headers.
	 * @param string|null $body    Request body.
	 * @return Api_Response
	 */
	private function request( string $method, string $path, array $headers, ?string $body ): Api_Response {
		if ( ! Options::is_connected() ) {
			return new Api_Response( Api_Response::KIND_NOT_CONNECTED );
		}

		$args = array(
			'method'      => $method,
			'timeout'     => self::TIMEOUT_SECONDS,
			'redirection' => 0,
			'user-agent'  => self::user_agent(),
			'headers'     => array_merge(
				array(
					'Authorization'   => 'Bearer ' . Options::api_key(),
					'Accept-Language' => 0 === strpos( determine_locale(), 'de' ) ? 'de' : 'en',
				),
				$headers
			),
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}

		$response = wp_remote_request( self::BASE_URL . $path, $args );
		if ( is_wp_error( $response ) ) {
			$timeout = false !== stripos( $response->get_error_message(), 'timed out' ) || false !== stripos( $response->get_error_message(), 'cURL error 28' );
			return new Api_Response( $timeout ? Api_Response::KIND_TIMEOUT : Api_Response::KIND_ERROR );
		}

		$status       = (int) wp_remote_retrieve_response_code( $response );
		$response_raw = (string) wp_remote_retrieve_body( $response );
		$content_type = strtolower( trim( explode( ';', (string) wp_remote_retrieve_header( $response, 'content-type' ) )[0] ) );

		$problem = null;
		if ( false !== strpos( $content_type, 'json' ) ) {
			$decoded = json_decode( $response_raw, true );
			$problem = is_array( $decoded ) ? $decoded : null;
		}

		$request_id = (string) wp_remote_retrieve_header( $response, 'codixio-request-id' );
		if ( '' === $request_id && is_array( $problem ) && isset( $problem['trace_id'] ) && is_scalar( $problem['trace_id'] ) ) {
			$request_id = (string) $problem['trace_id'];
		}

		return new Api_Response(
			Api_Response::kind_for_status( $status ),
			$status,
			$response_raw,
			$content_type,
			$request_id,
			(string) wp_remote_retrieve_header( $response, 'codixio-price-amount' ),
			(string) wp_remote_retrieve_header( $response, 'codixio-price-currency' ),
			(int) wp_remote_retrieve_header( $response, 'retry-after' ),
			$problem
		);
	}
}
