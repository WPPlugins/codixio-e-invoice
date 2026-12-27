<?php
/**
 * Download of stored e-invoices for the order owner and shop managers.
 *
 * @package Codixio\EInvoice
 */

namespace Codixio\EInvoice;

defined( 'ABSPATH' ) || exit;

/**
 * Download handler and customer account links.
 */
class Downloads {

	const ACTION = 'codixio_einvoice_download';

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'handle' ) );
		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'account_actions' ), 10, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'order_details' ) );
		// v2 and v3 (also webhooks, batch and wc-analytics), and the opt-in wc/v4.
		add_filter( 'woocommerce_rest_prepare_shop_order_object', array( $this, 'hide_document_meta' ) );
		add_filter( 'woocommerce_rest_prepare_shop_order_refund_object', array( $this, 'hide_document_meta' ) );
		add_filter( 'woocommerce_rest_api_v4_orders_item_response', array( $this, 'hide_document_meta' ) );
		add_filter( 'woocommerce_rest_api_v4_refunds_item_response', array( $this, 'hide_document_meta' ) );
	}

	/**
	 * Removes the document entry from the meta data of WooCommerce REST API responses.
	 *
	 * The whole entry is removed, not only the storage name: a client that writes the
	 * meta data it read back with PUT then leaves the entry untouched, so the document
	 * stays linked to the order.
	 *
	 * @param \WP_REST_Response|mixed $response Response.
	 * @return \WP_REST_Response|mixed
	 */
	public function hide_document_meta( $response ) {
		if ( ! $response instanceof \WP_REST_Response ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) || empty( $data['meta_data'] ) || ! is_array( $data['meta_data'] ) ) {
			return $response;
		}
		$data['meta_data'] = array_values(
			array_filter(
				$data['meta_data'],
				static function ( $meta ) {
					$key = $meta instanceof \WC_Meta_Data ? $meta->key : ( is_array( $meta ) ? ( $meta['key'] ?? '' ) : '' );
					return Generator::META_DOCUMENT !== $key;
				}
			)
		);
		$response->set_data( $data );
		return $response;
	}

	/**
	 * Download URL with nonce. The nonce is bound to the current user.
	 *
	 * @param int        $order_id Order id.
	 * @param int|string $document "invoice" or a refund id.
	 * @return string
	 */
	public static function url( int $order_id, $document = 'invoice' ): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'order_id' => $order_id,
				'document' => (string) $document,
				'_wpnonce' => wp_create_nonce( self::nonce_action( $order_id, (string) $document ) ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Nonce action per order and document.
	 *
	 * @param int    $order_id Order id.
	 * @param string $document Document key.
	 * @return string
	 */
	private static function nonce_action( int $order_id, string $document ): string {
		return self::ACTION . '_' . $order_id . '_' . $document;
	}

	/**
	 * Whether a user may download the documents of an order: shop managers
	 * (manage_woocommerce) or the logged-in customer who owns the order.
	 *
	 * @param \WC_Order $order   Order.
	 * @param int       $user_id User id, 0 for anonymous.
	 * @return bool
	 */
	public static function can_download( \WC_Order $order, int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( user_can( $user_id, 'manage_woocommerce' ) ) {
			return true;
		}
		return (int) $order->get_customer_id() === $user_id;
	}

	/**
	 * Resolves the requested document or a WP_Error with HTTP status.
	 *
	 * @param int    $order_id Order id.
	 * @param string $document Document key.
	 * @param string $nonce    Nonce.
	 * @return array|\WP_Error Array with path, name and mime type.
	 */
	public function authorize( int $order_id, string $document, string $nonce ) {
		$denied = new \WP_Error( 'codixio_einvoice_forbidden', __( 'You are not allowed to download this document.', 'codixio-e-invoice' ), array( 'status' => 403 ) );
		$user   = get_current_user_id();
		if ( $user <= 0 || ! wp_verify_nonce( $nonce, self::nonce_action( $order_id, $document ) ) ) {
			return $denied;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! self::can_download( $order, $user ) ) {
			return $denied;
		}

		$target = $order;
		if ( 'invoice' !== $document ) {
			$refund = wc_get_order( absint( $document ) );
			if ( ! $refund instanceof \WC_Order_Refund || $refund->get_parent_id() !== $order->get_id() ) {
				return $denied;
			}
			$target = $refund;
		}

		$info = Generator::document( $target );
		$path = null !== $info ? Document_Store::path( $info['file'] ) : '';
		if ( '' === $path ) {
			return new \WP_Error( 'codixio_einvoice_missing', __( 'The document does not exist.', 'codixio-e-invoice' ), array( 'status' => 404 ) );
		}
		return array(
			'path' => $path,
			'name' => Document_Store::public_name( $info ),
			'mime' => 'pdf' === Document_Store::extension( $info['format'] ) ? 'application/pdf' : 'application/xml',
		);
	}

	/**
	 * Streams the document or stops with 403/404.
	 */
	public function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce is verified in authorize().
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$document = isset( $_GET['document'] ) ? sanitize_key( wp_unslash( $_GET['document'] ) ) : 'invoice';
		$nonce    = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$result = $this->authorize( $order_id, $document, $nonce );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => (int) ( $data['status'] ?? 403 ) ) );
		}

		nocache_headers();
		header( 'Content-Type: ' . $result['mime'] );
		header( 'Content-Disposition: attachment; filename="' . $result['name'] . '"' );
		header( 'Content-Length: ' . (string) filesize( $result['path'] ) );
		header( 'X-Content-Type-Options: nosniff' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams the stored document.
		readfile( $result['path'] );
		exit;
	}

	/**
	 * Adds a download action to the order list in My account.
	 *
	 * @param array     $actions Actions.
	 * @param \WC_Order $order   Order.
	 * @return array
	 */
	public function account_actions( $actions, $order ) {
		if ( $order instanceof \WC_Order && null !== Generator::document( $order ) && self::can_download( $order, get_current_user_id() ) ) {
			$actions['codixio-einvoice'] = array(
				'url'  => self::url( $order->get_id() ),
				'name' => __( 'E-invoice', 'codixio-e-invoice' ),
			);
		}
		return $actions;
	}

	/**
	 * Lists invoice and credit notes below the order details in My account.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function order_details( $order ): void {
		if ( ! $order instanceof \WC_Order || ! self::can_download( $order, get_current_user_id() ) ) {
			return;
		}
		$links = self::links( $order );
		if ( empty( $links ) ) {
			return;
		}
		echo '<section class="codixio-einvoice-downloads"><h2>' . esc_html__( 'E-invoice', 'codixio-e-invoice' ) . '</h2><ul>';
		foreach ( $links as $link ) {
			echo '<li><a href="' . esc_url( $link['url'] ) . '">' . esc_html( $link['label'] ) . '</a></li>';
		}
		echo '</ul></section>';
	}

	/**
	 * Download links of an order and its refunds.
	 *
	 * @param \WC_Order $order Order.
	 * @return array[] Each with url and label.
	 */
	public static function links( \WC_Order $order ): array {
		$links    = array();
		$document = Generator::document( $order );
		if ( null !== $document ) {
			$links[] = array(
				'url'   => self::url( $order->get_id() ),
				/* translators: 1: invoice number, 2: format */
				'label' => sprintf( __( 'E-invoice %1$s (%2$s)', 'codixio-e-invoice' ), $document['number'], Generator::format_label( $document['format'] ) ),
			);
		}
		foreach ( $order->get_refunds() as $refund ) {
			$credit = Generator::document( $refund );
			if ( null !== $credit ) {
				$links[] = array(
					'url'   => self::url( $order->get_id(), $refund->get_id() ),
					/* translators: 1: credit note number, 2: format */
					'label' => sprintf( __( 'Credit note %1$s (%2$s)', 'codixio-e-invoice' ), $credit['number'], Generator::format_label( $credit['format'] ) ),
				);
			}
		}
		return $links;
	}
}
