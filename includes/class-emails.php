<?php
/**
 * Attaches stored e-invoices to WooCommerce customer e-mails.
 *
 * @package Codixio\EInvoice
 */

namespace Codixio\EInvoice;

defined( 'ABSPATH' ) || exit;

/**
 * E-mail attachments.
 */
class Emails {

	const EMAIL_COMPLETED = 'customer_completed_order';
	const EMAIL_INVOICE   = 'customer_invoice';
	const EMAIL_REFUNDED  = 'customer_refunded_order';
	const EMAIL_PARTIAL   = 'customer_partially_refunded_order';

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_filter( 'woocommerce_email_attachments', array( $this, 'attachments' ), 10, 4 );
	}

	/**
	 * Adds the e-invoice to "Completed order" and "Customer invoice", and the
	 * credit note to "Refunded order" (full or partial), unless switched off in the settings.
	 *
	 * @param array     $attachments Attachment paths, keyed by attachment name where set.
	 * @param string    $email_id    E-mail id.
	 * @param mixed     $subject     E-mail object (order).
	 * @param \WC_Email $email       E-mail.
	 * @return array
	 */
	public function attachments( $attachments, $email_id, $subject = null, $email = null ) {
		if ( 'yes' !== Options::get( 'attach_emails' ) || ! $subject instanceof \WC_Order ) {
			return $attachments;
		}
		$attachments = is_array( $attachments ) ? $attachments : array();

		$target = null;
		if ( in_array( $email_id, array( self::EMAIL_COMPLETED, self::EMAIL_INVOICE ), true ) ) {
			$target = $subject;
		} elseif ( in_array( $email_id, array( self::EMAIL_REFUNDED, self::EMAIL_PARTIAL ), true ) && is_object( $email ) && isset( $email->refund ) && $email->refund instanceof \WC_Order_Refund ) {
			$target = $email->refund;
		}
		if ( null === $target ) {
			return $attachments;
		}

		$document = Generator::document( $target );
		$path     = null !== $document ? Document_Store::path( $document['file'] ) : '';
		if ( '' === $path ) {
			return $attachments;
		}
		// wp_mail() uses a string key as the attachment name, so the storage name stays on the server.
		$name   = Document_Store::public_name( $document );
		$unique = $name;
		for ( $i = 2; isset( $attachments[ $unique ] ); $i++ ) {
			$unique = $i . '-' . $name;
		}
		$attachments[ $unique ] = $path;
		return $attachments;
	}
}
