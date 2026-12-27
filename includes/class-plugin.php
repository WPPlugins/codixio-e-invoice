<?php
/**
 * Wires the plugin into WordPress and WooCommerce.
 *
 * @package Codixio\EInvoice
 */

namespace Codixio\EInvoice;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Bootstrap.
 */
class Plugin {

	/**
	 * Generator.
	 *
	 * @var Generator|null
	 */
	private $generator;

	/**
	 * Registers the early hooks.
	 */
	public function register(): void {
		add_action( 'before_woocommerce_init', array( $this, 'declare_compatibility' ) );
		add_action( 'woocommerce_init', array( $this, 'init' ) );
	}

	/**
	 * Declares compatibility with High-Performance Order Storage.
	 */
	public function declare_compatibility(): void {
		if ( class_exists( FeaturesUtil::class ) ) {
			FeaturesUtil::declare_compatibility( 'custom_order_tables', CODIXIO_EINVOICE_FILE, true );
		}
	}

	/**
	 * Registers the WooCommerce hooks.
	 */
	public function init(): void {
		$this->generator = new Generator();

		( new Order_Box( $this->generator ) )->register();
		( new Downloads() )->register();
		( new Emails() )->register();

		add_filter( 'woocommerce_get_settings_pages', array( $this, 'settings_page' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CODIXIO_EINVOICE_FILE ), array( $this, 'action_links' ) );

		// Priority 5: before WooCommerce sends the e-mails of the same status (priority 10).
		foreach ( Options::auto_statuses() as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this, 'on_status' ), 5, 2 );
		}
		if ( 'yes' === Options::get( 'auto_credit_notes' ) ) {
			add_action( 'woocommerce_order_fully_refunded', array( $this, 'on_refund' ), 5, 2 );
			add_action( 'woocommerce_order_partially_refunded', array( $this, 'on_refund' ), 5, 2 );
		}
	}

	/**
	 * Adds the settings tab.
	 *
	 * @param array $pages Settings pages.
	 * @return array
	 */
	public function settings_page( $pages ) {
		require_once CODIXIO_EINVOICE_DIR . 'includes/class-settings-page.php';
		$pages[] = new Settings_Page();
		return $pages;
	}

	/**
	 * Settings link on the plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		$url = admin_url( 'admin.php?page=wc-settings&tab=' . Options::SETTINGS_TAB );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'codixio-e-invoice' ) . '</a>' );
		return $links;
	}

	/**
	 * Automatic generation after a status change.
	 *
	 * @param int            $order_id Order id.
	 * @param \WC_Order|null $order    Order.
	 */
	public function on_status( $order_id, $order = null ): void {
		if ( ! Options::is_connected() ) {
			return;
		}
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			$this->generator->create_invoice( $order, Generator::TRIGGER_AUTOMATIC );
		}
	}

	/**
	 * Automatic credit note after a refund.
	 *
	 * @param int $order_id  Order id.
	 * @param int $refund_id Refund id.
	 */
	public function on_refund( $order_id, $refund_id ): void {
		if ( ! Options::is_connected() ) {
			return;
		}
		$refund = wc_get_order( $refund_id );
		if ( $refund instanceof \WC_Order_Refund ) {
			$this->generator->create_credit_note( $refund, Generator::TRIGGER_AUTOMATIC );
		}
	}

	/**
	 * Generator instance (after woocommerce_init).
	 *
	 * @return Generator|null
	 */
	public function generator(): ?Generator {
		return $this->generator;
	}
}
