<?php
/**
 * Gap-free invoice counter in wp_options without an own table.
 *
 * One UPDATE with LAST_INSERT_ID(expr) increments and reads the value in a
 * single atomic statement; MySQL and MariaDB return the value per connection,
 * so two concurrent requests never receive the same number.
 *
 * @package Codixio\EInvoice
 */

namespace Codixio\EInvoice;

defined( 'ABSPATH' ) || exit;

/**
 * Atomic counter.
 */
class Invoice_Counter {

	const OPTION = 'codixio_einvoice_counter';

	/**
	 * Option name of the counter row.
	 *
	 * @var string
	 */
	private $option;

	/**
	 * Constructor.
	 *
	 * @param string $option Option name holding the last issued value.
	 */
	public function __construct( string $option = self::OPTION ) {
		$this->option = $option;
	}

	/**
	 * Increments the counter row and remembers the new value (placeholders: table, option name).
	 */
	const INCREMENT_SQL = 'UPDATE %i SET option_value = LAST_INSERT_ID( CAST( option_value AS UNSIGNED ) + 1 ) WHERE option_name = %s';

	/**
	 * Issues the next number.
	 *
	 * @param int $start First number when the counter does not exist yet.
	 * @return int
	 * @throws \RuntimeException When the database refuses the update.
	 */
	public function next( int $start = 1 ): int {
		global $wpdb;

		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- atomic increment (the options API has no compare-and-set); INCREMENT_SQL is a constant with placeholders only.
			$updated = $wpdb->query( $wpdb->prepare( self::INCREMENT_SQL, $wpdb->options, $this->option ) );
			if ( false === $updated ) {
				break;
			}
			if ( $updated > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- value of the increment above, per connection.
				$value = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
				wp_cache_delete( $this->option, 'options' );
				return $value;
			}
			// First use: INSERT IGNORE never overwrites a row another request created meanwhile.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, $this->option, (string) max( 0, $start - 1 ) ) );
			wp_cache_delete( $this->option, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		throw new \RuntimeException( 'Invoice counter could not be incremented.' );
	}

	/**
	 * Last issued value, 0 when none.
	 *
	 * @return int
	 */
	public function current(): int {
		wp_cache_delete( $this->option, 'options' );
		return (int) get_option( $this->option, 0 );
	}
}
