<?php
/**
 * "E-invoice" box on the order edit screen (HPOS and legacy post storage).
 *
 * @package Codixio\EInvoice
 */

namespace Codixio\EInvoice;

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;

defined( 'ABSPATH' ) || exit;

/**
 * Admin order box and generate action.
 */
class Order_Box {

	const ACTION = 'codixio_einvoice_generate';
	const BOX_ID = 'codixio-einvoice';

	/**
	 * Side boxes of the WooCommerce order screen in their default order.
	 */
	const WOOCOMMERCE_SIDE_BOXES = array( 'woocommerce-order-actions', 'woocommerce-order-source-data', 'woocommerce-customer-history', 'woocommerce-order-notes' );

	/**
	 * Generator.
	 *
	 * @var Generator
	 */
	private $generator;

	/**
	 * Constructor.
	 *
	 * @param Generator $generator Generator.
	 */
	public function __construct( Generator $generator ) {
		$this->generator = $generator;
	}

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add_box' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Adds the box to the order screen of the active order storage.
	 */
	public function add_box(): void {
		$hpos   = class_exists( CustomOrdersTableController::class ) && wc_get_container()->get( CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled();
		$screen = $hpos ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( self::BOX_ID, __( 'E-invoice', 'codixio-e-invoice' ), array( $this, 'render' ), $screen, 'side', 'default' );
		add_filter( 'get_user_option_meta-box-order_' . $screen, array( self::class, 'box_order' ) );
	}

	/**
	 * Places the box directly below "Order actions" through the stored box
	 * order of the user. A merchant who placed the box keeps that place; in a
	 * stored order without the box it is inserted below "Order actions".
	 *
	 * @param mixed $order Stored order (array of comma separated ids per context) or false.
	 * @return mixed
	 */
	public static function box_order( $order ) {
		if ( is_array( $order ) && ! empty( $order ) ) {
			foreach ( $order as $ids ) {
				if ( in_array( self::BOX_ID, explode( ',', (string) $ids ), true ) ) {
					return $order;
				}
			}
			$side = explode( ',', (string) ( $order['side'] ?? '' ) );
		} else {
			$order = array();
			$side  = self::WOOCOMMERCE_SIDE_BOXES;
		}
		$position = array_search( 'woocommerce-order-actions', $side, true );
		if ( false === $position ) {
			return empty( $order ) ? false : $order;
		}
		array_splice( $side, $position + 1, 0, self::BOX_ID );
		$order['side'] = implode( ',', $side );
		return $order;
	}

	/**
	 * URL of the generate action.
	 *
	 * @param int $order_id  Order id.
	 * @param int $refund_id Refund id, 0 for the invoice.
	 * @return string
	 */
	public static function generate_url( int $order_id, int $refund_id = 0 ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'    => self::ACTION,
					'order_id'  => $order_id,
					'refund_id' => $refund_id,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION . '_' . $order_id . '_' . $refund_id
		);
	}

	/**
	 * Renders the box.
	 *
	 * @param \WP_Post|\WC_Order $post_or_order Post (legacy) or order (HPOS).
	 */
	public function render( $post_or_order ): void {
		$order = $post_or_order instanceof \WP_Post ? wc_get_order( $post_or_order->ID ) : $post_or_order;
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$notice = $order->get_meta( Generator::META_NOTICE );
		if ( is_array( $notice ) && ! empty( $notice['lines'] ) ) {
			$class = Generator::NOTICE_ERROR === $notice['type'] ? 'notice-error' : ( Generator::NOTICE_SUCCESS === $notice['type'] ? 'notice-success' : 'notice-info' );
			echo '<div class="notice inline ' . esc_attr( $class ) . '" style="margin:0 0 12px;">';
			foreach ( (array) $notice['lines'] as $line ) {
				echo '<p>' . esc_html( (string) $line ) . '</p>';
			}
			echo '</div>';
		}

		if ( ! Options::is_connected() ) {
			echo '<p>' . esc_html( Messages::not_connected() ) . '</p>';
		}

		$links = Downloads::links( $order );
		if ( ! empty( $links ) ) {
			echo '<ul>';
			foreach ( $links as $link ) {
				echo '<li><a href="' . esc_url( $link['url'] ) . '">' . esc_html( $link['label'] ) . '</a></li>';
			}
			echo '</ul>';
		}

		if ( null === Generator::document( $order ) && Options::is_connected() ) {
			echo '<p><a class="button button-primary" href="' . esc_url( self::generate_url( $order->get_id() ) ) . '">' . esc_html__( 'Create e-invoice', 'codixio-e-invoice' ) . '</a></p>';
		}

		if ( null !== Generator::document( $order ) && Options::is_connected() ) {
			foreach ( $order->get_refunds() as $refund ) {
				if ( null === Generator::document( $refund ) ) {
					/* translators: %s: refund amount */
					$label = sprintf( __( 'Create credit note for refund %s', 'codixio-e-invoice' ), Messages::money( abs( (float) $refund->get_amount() ), $order->get_currency() ) );
					echo '<p><a class="button" href="' . esc_url( self::generate_url( $order->get_id(), $refund->get_id() ) ) . '">' . esc_html( $label ) . '</a></p>';
				}
			}
		}
	}

	/**
	 * Handles the generate action and returns to the order.
	 */
	public function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified by check_admin_referer() below.
		$order_id  = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$refund_id = isset( $_GET['refund_id'] ) ? absint( $_GET['refund_id'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		check_admin_referer( self::ACTION . '_' . $order_id . '_' . $refund_id );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to create e-invoices.', 'codixio-e-invoice' ), '', array( 'response' => 403 ) );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			wp_die( esc_html__( 'Order not found.', 'codixio-e-invoice' ), '', array( 'response' => 404 ) );
		}

		$this->run( $order, $refund_id );
		wp_safe_redirect( $order->get_edit_order_url() );
		exit;
	}

	/**
	 * Runs the generation for the invoice or one refund of the order.
	 *
	 * @param \WC_Order $order     Order.
	 * @param int       $refund_id Refund id, 0 for the invoice.
	 * @return bool
	 */
	public function run( \WC_Order $order, int $refund_id ): bool {
		if ( 0 === $refund_id ) {
			return $this->generator->create_invoice( $order, Generator::TRIGGER_MANUAL );
		}
		$refund = wc_get_order( $refund_id );
		if ( ! $refund instanceof \WC_Order_Refund || $refund->get_parent_id() !== $order->get_id() ) {
			return false;
		}
		return $this->generator->create_credit_note( $refund, Generator::TRIGGER_MANUAL );
	}
}
