<?php
/**
 * User-facing texts for results and errors, shown in the order box and as order notes.
 *
 * @package Codixio\EInvoice
 */

namespace Codixio\EInvoice;

defined( 'ABSPATH' ) || exit;

/**
 * Translatable messages.
 */
class Messages {

	const PRICING_URL = 'https://api.codixio.com/pricing';

	/**
	 * Support forum of the plugin in the WordPress plugin directory.
	 */
	const SUPPORT_URL = 'https://wordpress.org/support/plugin/codixio-e-invoice/';

	/**
	 * Field error code of the service for a field it does not know.
	 */
	const CODE_UNKNOWN_FIELD = 'unknown_field';

	/**
	 * Most findings listed per error, the rest is summarised.
	 */
	const MAX_FINDINGS = 20;

	/**
	 * Message for consumer orders.
	 *
	 * @return string
	 */
	public static function not_required(): string {
		return __( 'This order needs no e-invoice: it has neither a company name nor a VAT ID (consumer order). Nothing was sent.', 'codixio-e-invoice' );
	}

	/**
	 * Message while the connection is switched off.
	 *
	 * @return string
	 */
	public static function not_connected(): string {
		return __( 'The connection to the Codixio API is switched off or no API key is stored (WooCommerce > Settings > E-invoice). Nothing was sent.', 'codixio-e-invoice' );
	}

	/**
	 * Labels of the settings fields referenced by mapping errors.
	 *
	 * @param string $field Field key.
	 * @return string
	 */
	public static function field_label( string $field ): string {
		$labels = array(
			'name'               => __( 'Company name', 'codixio-e-invoice' ),
			'address_1'          => __( 'Street and number', 'codixio-e-invoice' ),
			'postcode'           => __( 'Postcode', 'codixio-e-invoice' ),
			'city'               => __( 'City', 'codixio-e-invoice' ),
			'country'            => __( 'Country', 'codixio-e-invoice' ),
			'vat_id'             => __( 'VAT ID or tax number', 'codixio-e-invoice' ),
			'contact_name'       => __( 'Contact name', 'codixio-e-invoice' ),
			'contact_phone'      => __( 'Contact phone', 'codixio-e-invoice' ),
			'contact_email'      => __( 'Contact e-mail', 'codixio-e-invoice' ),
			'electronic_address' => __( 'E-mail address for e-invoices', 'codixio-e-invoice' ),
			'iban'               => __( 'IBAN', 'codixio-e-invoice' ),
		);
		return $labels[ $field ] ?? $field;
	}

	/**
	 * Text for a mapping failure.
	 *
	 * @param Mapping_Exception $exception Failure.
	 * @return string
	 */
	public static function mapping_error( Mapping_Exception $exception ): string {
		$params = $exception->get_params();
		$first  = isset( $params[0] ) ? $params[0] : '';
		switch ( $exception->get_reason() ) {
			case Mapping_Exception::NOT_REQUIRED:
				return self::not_required();
			case Mapping_Exception::SELLER_FIELDS_MISSING:
				/* translators: %s: comma separated list of settings fields */
				return sprintf( __( 'Seller data incomplete (XRechnung rules BR-DE-1 and BR-DE-2). Please fill in under WooCommerce > Settings > E-invoice: %s', 'codixio-e-invoice' ), implode( ', ', array_map( array( self::class, 'field_label' ), $params ) ) );
			case Mapping_Exception::BUYER_EMAIL_MISSING:
				return __( 'The billing address has no e-mail address; it is required as the electronic address of the buyer.', 'codixio-e-invoice' );
			case Mapping_Exception::BUYER_ADDRESS_INCOMPLETE:
				return __( 'The billing address needs postcode, city and country.', 'codixio-e-invoice' );
			case Mapping_Exception::BUYER_VAT_ID_MISSING:
				/* translators: %s: item name */
				return sprintf( __( 'Item "%s" is charged without VAT to a buyer in another EU country, but the order has no VAT ID of the buyer (a tax-exempt intra-Community supply and the reverse charge need it).', 'codixio-e-invoice' ), $first );
			case Mapping_Exception::SELLER_VAT_ID_MISSING:
				/* translators: %s: item name */
				return sprintf( __( 'Item "%s" is a tax-exempt intra-Community supply, which needs the VAT ID of the seller. Please enter it under WooCommerce > Settings > E-invoice.', 'codixio-e-invoice' ), $first );
			case Mapping_Exception::EXEMPTION_REASON_MISSING:
				/* translators: %s: item name */
				return sprintf( __( 'Item "%s" has no VAT. Please enter the exemption reason for tax-exempt sales in the settings.', 'codixio-e-invoice' ), $first );
			case Mapping_Exception::MULTIPLE_TAX_RATES:
				/* translators: %s: item name */
				return sprintf( __( 'Item "%s" has more than one VAT rate. An e-invoice line carries exactly one rate.', 'codixio-e-invoice' ), $first );
			case Mapping_Exception::NEGATIVE_LINE:
				/* translators: %s: item name */
				return sprintf( __( 'Item "%s" has a negative amount and cannot be invoiced as a line.', 'codixio-e-invoice' ), $first );
			case Mapping_Exception::NO_LINES:
			default:
				return __( 'The document has no items that can be invoiced.', 'codixio-e-invoice' );
		}
	}

	/**
	 * Lines describing an unsuccessful API response.
	 *
	 * @param Api_Response $response Response.
	 * @return string[]
	 */
	public static function api_error( Api_Response $response ): array {
		switch ( $response->kind ) {
			case Api_Response::KIND_NOT_CONNECTED:
				return array( self::not_connected() );
			case Api_Response::KIND_UNAUTHORIZED:
				return array( __( 'The Codixio API rejected the API key (401). Please check the key under WooCommerce > Settings > E-invoice.', 'codixio-e-invoice' ) );
			case Api_Response::KIND_PAYMENT_REQUIRED:
				/* translators: %s: URL of the price page */
				return array( sprintf( __( 'Not enough credit (402). Please top up your Codixio API credit: %s', 'codixio-e-invoice' ), self::PRICING_URL ) );
			case Api_Response::KIND_FORBIDDEN:
				return array_merge( array( __( 'The Codixio API refused the call (403).', 'codixio-e-invoice' ) ), self::problem_text( $response ) );
			case Api_Response::KIND_INVALID:
				/* translators: %d: HTTP status */
				$lines = array( sprintf( __( 'The Codixio API rejected the invoice data (%d). Findings:', 'codixio-e-invoice' ), $response->status ) );
				$lines = array_merge( $lines, self::problem_text( $response ), self::findings( $response->problem ) );
				if ( self::is_plugin_fault( $response ) ) {
					$lines[] = '' !== $response->request_id
						/* translators: 1: request id, 2: URL of the support forum */
						? sprintf( __( 'This is an error in the plugin, not in your data. Please report it to support with the request ID %1$s: %2$s', 'codixio-e-invoice' ), $response->request_id, self::SUPPORT_URL )
						/* translators: %s: URL of the support forum */
						: sprintf( __( 'This is an error in the plugin, not in your data. Please report it to support: %s', 'codixio-e-invoice' ), self::SUPPORT_URL );
				}
				return $lines;
			case Api_Response::KIND_RATE_LIMITED:
				return array( __( 'Too many requests to the Codixio API (429). Please try again in a few minutes.', 'codixio-e-invoice' ) );
			case Api_Response::KIND_UNAVAILABLE:
				/* translators: %d: HTTP status */
				return array( sprintf( __( 'The Codixio API is temporarily unavailable (%d). Please try again later.', 'codixio-e-invoice' ), $response->status ) );
			case Api_Response::KIND_TIMEOUT:
				return array( __( 'The Codixio API did not answer in time (timeout). Please try again later.', 'codixio-e-invoice' ) );
			default:
				/* translators: %d: HTTP status, 0 without response */
				return array( sprintf( __( 'Unexpected answer from the Codixio API (status %d). Please try again later.', 'codixio-e-invoice' ), $response->status ) );
		}
	}

	/**
	 * Message of a problem response (portal: message, else detail or title).
	 *
	 * @param Api_Response $response Response.
	 * @return string[]
	 */
	private static function problem_text( Api_Response $response ): array {
		$problem = is_array( $response->problem ) ? $response->problem : array();
		foreach ( array( 'message', 'detail', 'title' ) as $field ) {
			if ( isset( $problem[ $field ] ) && is_string( $problem[ $field ] ) && '' !== $problem[ $field ] ) {
				return array( $problem[ $field ] );
			}
		}
		return array();
	}

	/**
	 * True when a 400 answer points to the request the plugin built, not to the
	 * data of the merchant: a field the service does not know (code
	 * unknown_field, a JSON path or a deserializer message), or no field
	 * finding at all because the service could not read the request.
	 *
	 * @param Api_Response $response Response.
	 * @return bool
	 */
	public static function is_plugin_fault( Api_Response $response ): bool {
		if ( 400 !== $response->status ) {
			return false;
		}
		$problem = is_array( $response->problem ) ? $response->problem : array();
		$codes   = isset( $problem['codes'] ) && is_array( $problem['codes'] ) ? $problem['codes'] : array();
		if ( in_array( self::CODE_UNKNOWN_FIELD, $codes, true ) ) {
			return true;
		}
		$errors = isset( $problem['errors'] ) && is_array( $problem['errors'] ) ? $problem['errors'] : array();
		foreach ( $errors as $path => $messages ) {
			if ( 0 === strpos( (string) $path, '$' ) ) {
				return true;
			}
			foreach ( (array) $messages as $message ) {
				if ( is_string( $message ) && false !== stripos( $message, 'could not be mapped' ) ) {
					return true;
				}
			}
		}
		return array() === self::findings( $problem );
	}

	/**
	 * Findings of a rejected invoice: field errors (errors, codes), amount
	 * differences (mismatches) and validation violations with rule id, location
	 * and text (report.violations). Unknown shapes are ignored.
	 *
	 * @param array|null $problem Decoded problem details.
	 * @return string[]
	 */
	public static function findings( ?array $problem ): array {
		if ( null === $problem ) {
			return array();
		}
		$lines = array();

		$errors = isset( $problem['errors'] ) && is_array( $problem['errors'] ) ? $problem['errors'] : array();
		foreach ( $errors as $path => $messages ) {
			foreach ( (array) $messages as $message ) {
				if ( is_scalar( $message ) ) {
					$lines[] = $path . ': ' . $message;
				}
			}
		}
		$codes = isset( $problem['codes'] ) && is_array( $problem['codes'] ) ? $problem['codes'] : array();
		foreach ( $codes as $path => $code ) {
			if ( ! isset( $errors[ $path ] ) && is_scalar( $code ) ) {
				$lines[] = $path . ': ' . $code;
			}
		}

		$mismatches = isset( $problem['mismatches'] ) && is_array( $problem['mismatches'] ) ? $problem['mismatches'] : array();
		foreach ( $mismatches as $key => $mismatch ) {
			$lines[] = self::describe( is_string( $key ) ? $key : '', $mismatch );
		}

		foreach ( self::violations( $problem ) as $violation ) {
			$rule     = isset( $violation['rule_id'] ) && is_scalar( $violation['rule_id'] ) ? (string) $violation['rule_id'] : '';
			$location = isset( $violation['location'] ) && is_scalar( $violation['location'] ) ? (string) $violation['location'] : '';
			$text     = isset( $violation['message'] ) && is_scalar( $violation['message'] ) ? (string) $violation['message'] : '';
			$lines[]  = trim( $rule . ( '' !== $location ? ' (' . $location . ')' : '' ) . ': ' . $text, ': ' );
		}

		if ( count( $lines ) > self::MAX_FINDINGS ) {
			$rest  = count( $lines ) - self::MAX_FINDINGS;
			$lines = array_slice( $lines, 0, self::MAX_FINDINGS );
			/* translators: %d: number of further findings */
			$lines[] = sprintf( _n( '… and %d further finding.', '… and %d further findings.', $rest, 'codixio-e-invoice' ), $rest );
		}
		return $lines;
	}

	/**
	 * Violations from report, result or top level.
	 *
	 * @param array $problem Decoded body.
	 * @return array[]
	 */
	private static function violations( array $problem ): array {
		foreach ( array( 'report', 'result' ) as $container ) {
			if ( isset( $problem[ $container ]['violations'] ) && is_array( $problem[ $container ]['violations'] ) ) {
				return array_filter( $problem[ $container ]['violations'], 'is_array' );
			}
		}
		if ( isset( $problem['violations'] ) && is_array( $problem['violations'] ) ) {
			return array_filter( $problem['violations'], 'is_array' );
		}
		return array();
	}

	/**
	 * Compact "key=value" rendering of one mismatch entry.
	 *
	 * @param string $key   Entry key when the list is an object.
	 * @param mixed  $entry Entry.
	 * @return string
	 */
	private static function describe( string $key, $entry ): string {
		if ( ! is_array( $entry ) ) {
			return trim( $key . ': ' . ( is_scalar( $entry ) ? (string) $entry : '' ), ': ' );
		}
		$parts = array();
		foreach ( $entry as $name => $value ) {
			if ( is_scalar( $value ) ) {
				$parts[] = $name . '=' . $value;
			}
		}
		return trim( $key . ': ' . implode( ', ', $parts ), ': ' );
	}

	/**
	 * Plain text amount with currency, e.g. "0,01 €".
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency code.
	 * @return string
	 */
	public static function money( float $amount, string $currency ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Price from the API headers in the number format of the current language,
	 * e.g. "0,10 EUR" in German and "0.10 EUR" in English. The digits stay as
	 * sent; a value that is not a plain decimal number is shown unchanged.
	 *
	 * @param string $amount   Amount as sent in Codixio-Price-Amount, e.g. "0.10".
	 * @param string $currency Currency as sent in Codixio-Price-Currency.
	 * @return string
	 */
	public static function price( string $amount, string $currency ): string {
		global $wp_locale;
		$format = isset( $wp_locale->number_format ) && is_array( $wp_locale->number_format ) ? $wp_locale->number_format : array();
		$point  = html_entity_decode( (string) ( $format['decimal_point'] ?? '.' ), ENT_QUOTES, 'UTF-8' );
		$group  = html_entity_decode( (string) ( $format['thousands_sep'] ?? ',' ), ENT_QUOTES, 'UTF-8' );
		if ( 1 === preg_match( '/^(-?)(\d+)(?:\.(\d+))?$/', $amount, $parts ) ) {
			$amount = $parts[1] . number_format( (float) $parts[2], 0, '', $group ) . ( isset( $parts[3] ) ? $point . $parts[3] : '' );
		}
		return trim( $amount . ' ' . $currency );
	}

	/**
	 * Replaces every occurrence of the API key with a mask.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function redact( string $text ): string {
		$key = Options::api_key();
		if ( '' === $key ) {
			return $text;
		}
		return str_replace( $key, Options::mask_key( $key ), $text );
	}
}
