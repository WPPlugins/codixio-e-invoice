<?php
/**
 * Typed access to the plugin settings stored in wp_options.
 *
 * @package Codixio\EInvoice
 */

namespace Codixio\EInvoice;

defined( 'ABSPATH' ) || exit;

/**
 * Settings accessor.
 */
class Options {

	const PREFIX = 'codixio_einvoice_';

	/**
	 * Id of the tab under WooCommerce > Settings. Lives here because this class is
	 * always loaded, while the settings page class only loads on the settings screen.
	 */
	const SETTINGS_TAB = 'codixio_einvoice';

	const FORMAT_ZUGFERD = 'zugferd';
	const FORMAT_CII     = 'cii';
	const FORMAT_UBL     = 'ubl';

	const NUMBER_SOURCE_COUNTER = 'counter';
	const NUMBER_SOURCE_META    = 'meta';

	/**
	 * Default values per option (without prefix).
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'enabled'                 => 'no',
			'api_key'                 => '',
			'seller_name'             => '',
			'seller_address_1'        => '',
			'seller_address_2'        => '',
			'seller_postcode'         => '',
			'seller_city'             => '',
			'seller_country'          => 'DE',
			'seller_vat_id'           => '',
			'seller_tax_number'       => '',
			'seller_contact_name'     => '',
			'seller_contact_phone'    => '',
			'seller_contact_email'    => '',
			'seller_electronic_email' => '',
			'seller_iban'             => '',
			'seller_bic'              => '',
			'payment_terms'           => '',
			'payment_due_days'        => '14',
			'format'                  => self::FORMAT_ZUGFERD,
			'auto_statuses'           => array(),
			'auto_credit_notes'       => 'no',
			'attach_emails'           => 'yes',
			'buyer_vat_meta_key'      => '',
			'buyer_reference'         => '-',
			'leitweg_meta_key'        => '',
			'exemption_reason'        => '',
			'number_source'           => self::NUMBER_SOURCE_COUNTER,
			'number_prefix'           => 'RE-',
			'number_start'            => '1',
			'number_meta_key'         => '',
			'credit_note_prefix'      => 'GS-',
		);
	}

	/**
	 * Raw option value with default.
	 *
	 * @param string $name Option name without prefix.
	 * @return mixed
	 */
	public static function get( string $name ) {
		$defaults = self::defaults();
		return get_option( self::PREFIX . $name, $defaults[ $name ] ?? '' );
	}

	/**
	 * Option value as trimmed string.
	 *
	 * @param string $name Option name without prefix.
	 * @return string
	 */
	public static function text( string $name ): string {
		$value = self::get( $name );
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * True when the merchant switched the connection on and stored an API key.
	 * Nothing is ever sent to the API otherwise.
	 *
	 * @return bool
	 */
	public static function is_connected(): bool {
		return 'yes' === self::get( 'enabled' ) && '' !== self::api_key();
	}

	/**
	 * Stored API key.
	 *
	 * @return string
	 */
	public static function api_key(): string {
		return self::text( 'api_key' );
	}

	/**
	 * Masked form of the key for display: prefix and the last four characters.
	 *
	 * @param string $key API key.
	 * @return string
	 */
	public static function mask_key( string $key ): string {
		if ( '' === $key ) {
			return '';
		}
		if ( strlen( $key ) <= 8 ) {
			return str_repeat( '•', 8 );
		}
		return substr( $key, 0, 4 ) . str_repeat( '•', 8 ) . substr( $key, -4 );
	}

	/**
	 * Output format, one of the FORMAT_* constants.
	 *
	 * @return string
	 */
	public static function format(): string {
		$format = self::text( 'format' );
		return in_array( $format, array( self::FORMAT_ZUGFERD, self::FORMAT_CII, self::FORMAT_UBL ), true ) ? $format : self::FORMAT_ZUGFERD;
	}

	/**
	 * Order statuses (without wc- prefix) that trigger automatic generation.
	 *
	 * @return string[]
	 */
	public static function auto_statuses(): array {
		$statuses = self::get( 'auto_statuses' );
		if ( ! is_array( $statuses ) ) {
			return array();
		}
		return array_values(
			array_map(
				static function ( $status ) {
					return 0 === strpos( (string) $status, 'wc-' ) ? substr( (string) $status, 3 ) : (string) $status;
				},
				$statuses
			)
		);
	}

	/**
	 * Seller data for the mapping.
	 *
	 * @return array<string, string>
	 */
	public static function seller(): array {
		return array(
			'name'               => self::text( 'seller_name' ),
			'address_1'          => self::text( 'seller_address_1' ),
			'address_2'          => self::text( 'seller_address_2' ),
			'postcode'           => self::text( 'seller_postcode' ),
			'city'               => self::text( 'seller_city' ),
			'country'            => strtoupper( self::text( 'seller_country' ) ),
			'vat_id'             => self::text( 'seller_vat_id' ),
			'tax_number'         => self::text( 'seller_tax_number' ),
			'contact_name'       => self::text( 'seller_contact_name' ),
			'contact_phone'      => self::text( 'seller_contact_phone' ),
			'contact_email'      => self::text( 'seller_contact_email' ),
			'electronic_address' => self::text( 'seller_electronic_email' ),
			'iban'               => self::text( 'seller_iban' ),
			'bic'                => self::text( 'seller_bic' ),
		);
	}
}
