<?php
/**
 * Private storage for generated e-invoices below the uploads directory.
 *
 * Files stay unencrypted, so merchants keep their issued invoices even without
 * this plugin. Each storage name carries a random token and never leaves the
 * server: mails and downloads use the clean name (number plus extension), and
 * downloads run through Downloads::handle() with nonce and permission checks.
 * The .htaccess file only works on Apache; on nginx deny the directory in the
 * server configuration (see readme, FAQ "Where are the files stored?").
 *
 * @package Codixio\EInvoice
 */

namespace Codixio\EInvoice;

defined( 'ABSPATH' ) || exit;

/**
 * File storage.
 */
class Document_Store {

	const DIRECTORY = 'codixio-e-invoice';

	/**
	 * Absolute directory, created and protected on first use.
	 *
	 * @return string
	 */
	public static function directory(): string {
		$uploads   = wp_upload_dir( null, false );
		$directory = trailingslashit( $uploads['basedir'] ) . self::DIRECTORY;
		self::protect( $directory );
		return $directory;
	}

	/**
	 * Creates the directory with deny rules and index file.
	 *
	 * @param string $directory Directory.
	 */
	private static function protect( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			wp_mkdir_p( $directory );
		}
		$files = array(
			'.htaccess'  => "# Codixio E-Rechnung: no direct access\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
			'index.html' => '',
		);
		foreach ( $files as $name => $content ) {
			$path = trailingslashit( $directory ) . $name;
			if ( ! file_exists( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- small static guard files next to the documents.
				file_put_contents( $path, $content );
			}
		}
	}

	/**
	 * Stores a document and returns its file name relative to the directory.
	 *
	 * @param string $number   Invoice number.
	 * @param string $contents File contents.
	 * @param string $extension pdf or xml.
	 * @return string
	 * @throws \RuntimeException When the file cannot be written.
	 */
	public static function save( string $number, string $contents, string $extension ): string {
		$base = sanitize_file_name( $number );
		$name = ( '' !== $base ? $base : 'e-invoice' ) . '-' . wp_generate_password( 24, false ) . '.' . $extension;
		$path = trailingslashit( self::directory() ) . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- binary document from the API.
		if ( false === file_put_contents( $path, $contents ) ) {
			throw new \RuntimeException( 'E-invoice file could not be written.' );
		}
		return $name;
	}

	/**
	 * Clean file name for recipients: invoice number plus extension, never the storage name.
	 *
	 * @param array $document Document info with number and format.
	 * @return string
	 */
	public static function public_name( array $document ): string {
		$base = sanitize_file_name( (string) ( $document['number'] ?? '' ) );
		return ( '' !== $base ? $base : 'e-invoice' ) . '.' . self::extension( (string) ( $document['format'] ?? '' ) );
	}

	/**
	 * File extension of a format.
	 *
	 * @param string $format Options::FORMAT_* value.
	 * @return string pdf or xml.
	 */
	public static function extension( string $format ): string {
		return Options::FORMAT_ZUGFERD === $format ? 'pdf' : 'xml';
	}

	/**
	 * Absolute path of a stored document, or empty string when unknown or outside the directory.
	 *
	 * @param string $name Relative file name.
	 * @return string
	 */
	public static function path( string $name ): string {
		if ( '' === $name || basename( $name ) !== $name ) {
			return '';
		}
		$path = trailingslashit( self::directory() ) . $name;
		return is_file( $path ) ? $path : '';
	}
}
