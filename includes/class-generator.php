<?php
/**
 * Creates e-invoices (380) for orders and credit notes (381) for refunds.
 *
 * Flow: business customer check, mapping, number reservation, one API call,
 * private storage, order meta and order note. Every outcome is shown in the
 * order box; nothing is sent while the connection is switched off.
 *
 * @package Codixio\EInvoice
 */

namespace Codixio\EInvoice;

defined( 'ABSPATH' ) || exit;

/**
 * Generation service.
 */
class Generator {

	const META_DOCUMENT = '_codixio_einvoice';
	const META_NUMBER   = '_codixio_einvoice_number';
	const META_NOTICE   = '_codixio_einvoice_notice';

	const TRIGGER_MANUAL    = 'manual';
	const TRIGGER_AUTOMATIC = 'automatic';

	const NOTICE_SUCCESS = 'success';
	const NOTICE_INFO    = 'info';
	const NOTICE_ERROR   = 'error';

	const LOCK_SECONDS = 120;

	/**
	 * Longest wait for a parallel creation: API timeout (30 s) plus storage.
	 */
	const WAIT_SECONDS = 35;

	/**
	 * API client.
	 *
	 * @var Api_Client
	 */
	private $client;

	/**
	 * Mapper.
	 *
	 * @var Invoice_Mapper
	 */
	private $mapper;

	/**
	 * Order reader.
	 *
	 * @var Order_Reader
	 */
	private $reader;

	/**
	 * Counter.
	 *
	 * @var Invoice_Counter
	 */
	private $counter;

	/**
	 * Constructor.
	 *
	 * @param Api_Client|null      $client  API client.
	 * @param Invoice_Counter|null $counter Counter.
	 */
	public function __construct( ?Api_Client $client = null, ?Invoice_Counter $counter = null ) {
		$this->client  = $client ? $client : new Api_Client();
		$this->counter = $counter ? $counter : new Invoice_Counter();
		$this->mapper  = new Invoice_Mapper();
		$this->reader  = new Order_Reader();
	}

	/**
	 * Stored document info of an order or refund, null when none.
	 *
	 * @param \WC_Abstract_Order $order Order or refund.
	 * @return array|null
	 */
	public static function document( \WC_Abstract_Order $order ): ?array {
		$document = $order->get_meta( self::META_DOCUMENT );
		return is_array( $document ) && ! empty( $document['file'] ) ? $document : null;
	}

	/**
	 * Stored document info read from the database, bypassing the loaded object.
	 *
	 * @param \WC_Abstract_Order $order Order or refund.
	 * @return array|null
	 */
	private static function stored_document( \WC_Abstract_Order $order ): ?array {
		$order->read_meta_data( true );
		return self::document( $order );
	}

	/**
	 * Creates the e-invoice of an order.
	 *
	 * @param \WC_Order $order   Order.
	 * @param string    $trigger TRIGGER_MANUAL or TRIGGER_AUTOMATIC.
	 * @return bool True when a document exists afterwards.
	 */
	public function create_invoice( \WC_Order $order, string $trigger = self::TRIGGER_MANUAL ): bool {
		if ( null !== self::document( $order ) ) {
			return true;
		}
		if ( ! Options::is_connected() ) {
			$this->notice( $order, self::NOTICE_ERROR, array( Messages::not_connected() ) );
			return false;
		}

		$snapshot = $this->reader->order( $order );
		try {
			$this->mapper->assert_business_customer( $snapshot );
		} catch ( Mapping_Exception $exception ) {
			$this->notice( $order, self::NOTICE_INFO, array( Messages::not_required() ) );
			if ( self::TRIGGER_MANUAL === $trigger ) {
				$order->add_order_note( Messages::not_required() );
			}
			return false;
		}

		$context = $this->context( $order, $snapshot, Invoice_Mapper::TYPE_INVOICE, '' );
		return $this->generate( $order, $order, $snapshot, $context );
	}

	/**
	 * Creates the credit note of a refund with items.
	 *
	 * @param \WC_Order_Refund $refund  Refund.
	 * @param string           $trigger TRIGGER_MANUAL or TRIGGER_AUTOMATIC.
	 * @return bool True when a document exists afterwards.
	 */
	public function create_credit_note( \WC_Order_Refund $refund, string $trigger = self::TRIGGER_MANUAL ): bool {
		$order = wc_get_order( $refund->get_parent_id() );
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}
		if ( null !== self::document( $refund ) ) {
			return true;
		}
		if ( ! Options::is_connected() ) {
			$this->notice( $order, self::NOTICE_ERROR, array( Messages::not_connected() ) );
			return false;
		}

		$invoice = self::document( $order );
		if ( null === $invoice ) {
			$message = __( 'A credit note refers to the original e-invoice, but this order has none yet. Please create the e-invoice first.', 'codixio-e-invoice' );
			$this->notice( $order, self::NOTICE_ERROR, array( $message ) );
			if ( self::TRIGGER_MANUAL === $trigger ) {
				$order->add_order_note( $message );
			}
			return false;
		}

		$snapshot = $this->reader->refund( $refund, $order );
		if ( empty( $snapshot['items'] ) ) {
			$message = __( 'This refund has no items. A credit note is created only for refunds with items.', 'codixio-e-invoice' );
			$this->notice( $order, self::NOTICE_INFO, array( $message ) );
			if ( self::TRIGGER_MANUAL === $trigger ) {
				$order->add_order_note( $message );
			}
			return false;
		}

		$context = $this->context( $order, $snapshot, Invoice_Mapper::TYPE_CREDIT_NOTE, (string) $invoice['number'] );
		return $this->generate( $refund, $order, $snapshot, $context );
	}

	/**
	 * Shared generation path.
	 *
	 * @param \WC_Abstract_Order $target   Order or refund that receives the document.
	 * @param \WC_Order          $order    Order that receives notes and notices.
	 * @param array              $snapshot Snapshot.
	 * @param array              $context  Mapping context without number.
	 * @return bool
	 */
	private function generate( \WC_Abstract_Order $target, \WC_Order $order, array $snapshot, array $context ): bool {
		try {
			$context['number'] = 'PENDING';
			$this->mapper->map( $snapshot, $context );
		} catch ( Mapping_Exception $exception ) {
			$this->fail( $order, array( Messages::mapping_error( $exception ) ) );
			return false;
		}

		if ( ! $this->lock( $target->get_id() ) ) {
			// A parallel request (double click, second status change) is creating the document:
			// wait for it and keep its result instead of overwriting the notice.
			if ( $this->wait_for_unlock( $target->get_id() ) ) {
				return null !== self::stored_document( $target );
			}
			$this->notice( $order, self::NOTICE_INFO, array( __( 'An e-invoice for this document is being created right now. Please reload the page in a moment.', 'codixio-e-invoice' ) ) );
			return false;
		}

		try {
			// Created by a parallel request between the first check and the lock: no second call.
			if ( null !== self::stored_document( $target ) ) {
				return true;
			}
			$number = $this->number( $target, $order, Invoice_Mapper::TYPE_CREDIT_NOTE === $context['type_code'] );
			if ( '' === $number ) {
				/* translators: %s: meta key */
				$this->fail( $order, array( sprintf( __( 'The order field "%s" configured as invoice number source is empty.', 'codixio-e-invoice' ), Options::text( 'number_meta_key' ) ) ) );
				return false;
			}
			$context['number'] = $number;
			$mapped            = $this->mapper->map( $snapshot, $context );
			$format            = Options::format();
			$profile           = '-' !== $mapped['payload']['buyer_reference'] ? Api_Client::PROFILE_XRECHNUNG : Api_Client::PROFILE_EN16931;
			$response          = $this->client->create_invoice( $mapped['payload'], $format, $profile );

			if ( ! $response->is_success() || '' === $response->body ) {
				Logger::log(
					'warning',
					'create_failed',
					array(
						'order_id'   => $order->get_id(),
						'status'     => $response->status,
						'kind'       => $response->kind,
						'request_id' => $response->request_id,
					)
				);
				$lines = $response->is_success() ? array( Messages::api_error( new Api_Response( Api_Response::KIND_ERROR, $response->status ) )[0] ) : Messages::api_error( $response );
				if ( '' !== $response->request_id ) {
					/* translators: %s: request id */
					$lines[] = sprintf( __( 'Request ID: %s', 'codixio-e-invoice' ), $response->request_id );
				}
				$this->fail( $order, $lines );
				return false;
			}

			$file     = Document_Store::save( $number, $response->body, Document_Store::extension( $format ) );
			$document = array(
				'number'     => $number,
				'type_code'  => $context['type_code'],
				'format'     => $format,
				'file'       => $file,
				'request_id' => $response->request_id,
				'price'      => $response->price_amount,
				'currency'   => $response->price_currency,
				'created'    => time(),
			);
			$target->update_meta_data( self::META_DOCUMENT, $document );
			$target->save();

			$lines = array( $this->success_text( $document ) );
			if ( 0 !== $mapped['deviation_cents'] ) {
				/* translators: %s: amount with currency */
				$lines[] = sprintf( __( 'Note: the invoice total differs from the order total by %s, because EN 16931 computes VAT per rate on the sum of the lines.', 'codixio-e-invoice' ), Messages::money( $mapped['deviation_cents'] / 100, (string) $snapshot['currency'] ) );
			}
			$order->add_order_note( Messages::redact( implode( "\n", $lines ) ) );
			$this->notice( $order, self::NOTICE_SUCCESS, $lines );
			Logger::log(
				'info',
				'created',
				array(
					'order_id'   => $order->get_id(),
					'type_code'  => $context['type_code'],
					'request_id' => $response->request_id,
				)
			);
			return true;
		} catch ( \RuntimeException $exception ) {
			Logger::log(
				'error',
				'generation_error',
				array(
					'order_id' => $order->get_id(),
					'error'    => get_class( $exception ),
				)
			);
			$this->fail( $order, array( __( 'The e-invoice could not be stored. Please check that the uploads directory is writable.', 'codixio-e-invoice' ) ) );
			return false;
		} finally {
			$this->unlock( $target->get_id() );
		}
	}

	/**
	 * Mapping context from the settings.
	 *
	 * @param \WC_Order $order     Order.
	 * @param array     $snapshot  Snapshot.
	 * @param string    $type_code 380 or 381.
	 * @param string    $preceding Number of the original invoice for credit notes.
	 * @return array
	 */
	private function context( \WC_Order $order, array $snapshot, string $type_code, string $preceding ): array {
		$due_days  = max( 0, (int) Options::text( 'payment_due_days' ) );
		$completed = $order->get_date_completed();
		$codes     = $snapshot['coupon_codes'];
		return array(
			'seller'                   => Options::seller(),
			'type_code'                => $type_code,
			'issue_date'               => wp_date( 'Y-m-d' ),
			'due_date'                 => wp_date( 'Y-m-d', time() + $due_days * DAY_IN_SECONDS ),
			'delivery_date'            => $completed ? $completed->date_i18n( 'Y-m-d' ) : '',
			'order_reference'          => (string) $order->get_order_number(),
			'preceding_invoice_number' => $preceding,
			'payment_terms'            => Options::text( 'payment_terms' ),
			'exemption_reason'         => Options::text( 'exemption_reason' ),
			/* translators: %s: coupon codes */
			'discount_reason'          => empty( $codes ) ? __( 'Discount', 'codixio-e-invoice' ) : sprintf( __( 'Coupon: %s', 'codixio-e-invoice' ), implode( ', ', $codes ) ),
			'reverse_charge_reason'    => __( 'Reverse charge: the recipient is liable for VAT', 'codixio-e-invoice' ),
			'intra_eu_reason'          => __( 'VAT exempt intra-Community supply', 'codixio-e-invoice' ),
			'export_reason'            => __( 'Tax-exempt export delivery', 'codixio-e-invoice' ),
		);
	}

	/**
	 * Reserved number of the document, issued once and reused on retries.
	 *
	 * @param \WC_Abstract_Order $target      Order or refund.
	 * @param \WC_Order          $order       Order.
	 * @param bool               $credit_note True for credit notes.
	 * @return string Empty when the configured meta field is empty.
	 */
	private function number( \WC_Abstract_Order $target, \WC_Order $order, bool $credit_note ): string {
		$reserved = (string) $target->get_meta( self::META_NUMBER );
		if ( '' !== $reserved ) {
			return $reserved;
		}
		if ( ! $credit_note && Options::NUMBER_SOURCE_META === Options::text( 'number_source' ) ) {
			$key = Options::text( 'number_meta_key' );
			return '' !== $key ? trim( (string) $order->get_meta( $key ) ) : '';
		}
		$prefix = Options::text( $credit_note ? 'credit_note_prefix' : 'number_prefix' );
		$number = $prefix . $this->counter->next( max( 1, (int) Options::text( 'number_start' ) ) );
		$target->update_meta_data( self::META_NUMBER, $number );
		$target->save();
		return $number;
	}

	/**
	 * Success text for note and box.
	 *
	 * @param array $document Document info.
	 * @return string
	 */
	private function success_text( array $document ): string {
		$label = Invoice_Mapper::TYPE_CREDIT_NOTE === $document['type_code'] ? __( 'Credit note', 'codixio-e-invoice' ) : __( 'E-invoice', 'codixio-e-invoice' );
		/* translators: 1: document label, 2: number, 3: format, 4: request id, 5: price */
		return sprintf( __( '%1$s %2$s created (%3$s). Request ID: %4$s. Price: %5$s.', 'codixio-e-invoice' ), $label, $document['number'], self::format_label( $document['format'] ), '' !== $document['request_id'] ? $document['request_id'] : '-', Messages::price( (string) $document['price'], (string) $document['currency'] ) );
	}

	/**
	 * Human label of a format.
	 *
	 * @param string $format Format.
	 * @return string
	 */
	public static function format_label( string $format ): string {
		$labels = array(
			Options::FORMAT_ZUGFERD => __( 'ZUGFeRD PDF', 'codixio-e-invoice' ),
			Options::FORMAT_CII     => __( 'XRechnung CII', 'codixio-e-invoice' ),
			Options::FORMAT_UBL     => __( 'XRechnung UBL', 'codixio-e-invoice' ),
		);
		return $labels[ $format ] ?? $format;
	}

	/**
	 * Records a failure as order note and box notice.
	 *
	 * @param \WC_Order $order Order.
	 * @param string[]  $lines Lines.
	 */
	private function fail( \WC_Order $order, array $lines ): void {
		$order->add_order_note( Messages::redact( implode( "\n", $lines ) ) );
		$this->notice( $order, self::NOTICE_ERROR, $lines );
	}

	/**
	 * Stores the latest result for the order box.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $type  NOTICE_* constant.
	 * @param string[]  $lines Lines.
	 */
	private function notice( \WC_Order $order, string $type, array $lines ): void {
		$order->update_meta_data(
			self::META_NOTICE,
			array(
				'type'  => $type,
				'lines' => array_map( array( Messages::class, 'redact' ), $lines ),
				'time'  => time(),
			)
		);
		$order->save();
	}

	/**
	 * Acquires a short lock per document so that parallel requests do not
	 * create the same document twice (and pay twice).
	 *
	 * @param int $id Order or refund id.
	 * @return bool
	 */
	private function lock( int $id ): bool {
		global $wpdb;
		$name = 'codixio_einvoice_lock_' . $id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic insert as mutex.
		$acquired = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, $name, (string) time() ) );
		if ( 1 === $acquired ) {
			return true;
		}
		wp_cache_delete( $name, 'options' );
		$since = (int) get_option( $name, 0 );
		if ( $since > 0 && time() - $since > self::LOCK_SECONDS ) {
			$this->unlock( $id );
			return $this->lock( $id );
		}
		return false;
	}

	/**
	 * Waits until a parallel creation has released its lock.
	 *
	 * @param int $id Order or refund id.
	 * @return bool False when the lock is still held after WAIT_SECONDS.
	 */
	private function wait_for_unlock( int $id ): bool {
		$name     = 'codixio_einvoice_lock_' . $id;
		$deadline = microtime( true ) + self::WAIT_SECONDS;
		do {
			usleep( 250000 );
			wp_cache_delete( $name, 'options' );
			if ( false === get_option( $name, false ) ) {
				return true;
			}
		} while ( microtime( true ) < $deadline );
		return false;
	}

	/**
	 * Releases the lock.
	 *
	 * @param int $id Order or refund id.
	 */
	private function unlock( int $id ): void {
		delete_option( 'codixio_einvoice_lock_' . $id );
	}
}
