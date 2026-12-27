<?php
/**
 * Reads WooCommerce orders and refunds into the plain snapshot used by Invoice_Mapper.
 *
 * @package Codixio\EInvoice
 */

namespace Codixio\EInvoice;

defined( 'ABSPATH' ) || exit;

/**
 * WC_Order to snapshot.
 */
class Order_Reader {

	/**
	 * Snapshot of an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public function order( \WC_Order $order ): array {
		return array(
			'currency'           => $order->get_currency(),
			'prices_include_tax' => (bool) $order->get_prices_include_tax(),
			'paid'               => null !== $order->get_date_paid(),
			'buyer'              => $this->buyer( $order ),
			'shipping'           => $this->shipping( $order ),
			'has_goods'          => $this->has_goods( $order ),
			'buyer_reference'    => $this->buyer_reference( $order ),
			'items'              => $this->items( $order, false ),
			'coupon_codes'       => $order->get_coupon_codes(),
			'order_total'        => (string) $order->get_total(),
		);
	}

	/**
	 * Snapshot of a refund as a credit note: buyer from the parent order,
	 * refunded items with positive amounts, no discounts.
	 *
	 * @param \WC_Order_Refund $refund Refund.
	 * @param \WC_Order        $order  Parent order.
	 * @return array
	 */
	public function refund( \WC_Order_Refund $refund, \WC_Order $order ): array {
		return array(
			'currency'           => $order->get_currency(),
			'prices_include_tax' => (bool) $order->get_prices_include_tax(),
			'paid'               => (bool) $refund->get_refunded_payment(),
			'buyer'              => $this->buyer( $order ),
			'shipping'           => $this->shipping( $order ),
			'has_goods'          => $this->has_goods( $order ),
			'buyer_reference'    => $this->buyer_reference( $order ),
			'items'              => $this->items( $refund, true ),
			'coupon_codes'       => array(),
			'order_total'        => (string) abs( (float) $refund->get_amount() ),
		);
	}

	/**
	 * Billing data and VAT ID of the buyer.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	private function buyer( \WC_Order $order ): array {
		$vat_key = Options::text( 'buyer_vat_meta_key' );
		return array(
			'company'    => $order->get_billing_company(),
			'first_name' => $order->get_billing_first_name(),
			'last_name'  => $order->get_billing_last_name(),
			'address_1'  => $order->get_billing_address_1(),
			'address_2'  => $order->get_billing_address_2(),
			'postcode'   => $order->get_billing_postcode(),
			'city'       => $order->get_billing_city(),
			'country'    => $order->get_billing_country(),
			'email'      => $order->get_billing_email(),
			'vat_id'     => '' !== $vat_key ? (string) $order->get_meta( $vat_key ) : '',
		);
	}

	/**
	 * Shipping address; the country is empty when the order has none.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	private function shipping( \WC_Order $order ): array {
		return array(
			'company'    => $order->get_shipping_company(),
			'first_name' => $order->get_shipping_first_name(),
			'last_name'  => $order->get_shipping_last_name(),
			'address_1'  => $order->get_shipping_address_1(),
			'address_2'  => $order->get_shipping_address_2(),
			'postcode'   => $order->get_shipping_postcode(),
			'city'       => $order->get_shipping_city(),
			'country'    => $order->get_shipping_country(),
		);
	}

	/**
	 * True when the order contains a product that is not virtual (goods).
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private function has_goods( \WC_Order $order ): bool {
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			/** Line item with product data. @var \WC_Order_Item_Product $item */
			if ( ! $this->is_virtual( $item ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * True for a line of a virtual product (service, download). A deleted
	 * product counts as goods.
	 *
	 * @param \WC_Order_Item_Product $item Line item.
	 * @return bool
	 */
	private function is_virtual( \WC_Order_Item_Product $item ): bool {
		$product = $item->get_product();
		return $product instanceof \WC_Product && $product->is_virtual();
	}

	/**
	 * Leitweg-ID from the configured order field, else the default buyer reference.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	private function buyer_reference( \WC_Order $order ): string {
		$key = Options::text( 'leitweg_meta_key' );
		if ( '' !== $key ) {
			$value = trim( (string) $order->get_meta( $key ) );
			if ( '' !== $value ) {
				return $value;
			}
		}
		$default = Options::text( 'buyer_reference' );
		return '' !== $default ? $default : '-';
	}

	/**
	 * Products, shipping and fees with net amounts and applied tax rates.
	 *
	 * @param \WC_Abstract_Order $order  Order or refund.
	 * @param bool               $negate True for refunds (amounts stored negative).
	 * @return array[]
	 */
	private function items( \WC_Abstract_Order $order, bool $negate ): array {
		$parent = $negate ? wc_get_order( $order->get_parent_id() ) : $order;
		$rates  = $this->rate_percents( $parent instanceof \WC_Abstract_Order ? $parent : $order );
		$sign   = $negate ? -1 : 1;
		$items  = array();

		foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			$type  = $item->get_type();
			$taxes = $item->get_taxes();
			$total = $sign * (float) $item->get_total();

			if ( $negate && 0.0 === $total && 0.0 === (float) $item->get_total_tax() ) {
				continue;
			}

			$applied = array();
			foreach ( ( $taxes['total'] ?? array() ) as $rate_id => $amount ) {
				$applied[] = array(
					'rate_percent' => $rates[ $rate_id ] ?? (string) \WC_Tax::get_rate_percent_value( $rate_id ),
					'amount'       => (string) ( $sign * (float) $amount ),
				);
			}

			$entry = array(
				'type'      => 'line_item' === $type ? 'product' : $type,
				'name'      => $item->get_name(),
				'sku'       => '',
				'quantity'  => 1,
				'subtotal'  => (string) $total,
				'total'     => (string) $total,
				'total_tax' => (string) ( $sign * (float) $item->get_total_tax() ),
				'taxes'     => $applied,
				'virtual'   => false,
			);
			if ( 'line_item' === $type ) {
				/** Line item with product data. @var \WC_Order_Item_Product $item */
				$product           = $item->get_product();
				$entry['sku']      = $product ? (string) $product->get_sku() : '';
				$entry['quantity'] = abs( (float) $item->get_quantity() );
				$entry['subtotal'] = $negate ? (string) $total : (string) $item->get_subtotal();
				$entry['virtual']  = $this->is_virtual( $item );
			}
			$items[] = $entry;
		}
		return $items;
	}

	/**
	 * Rate percent per tax rate id from the tax lines of the order.
	 *
	 * @param \WC_Abstract_Order $order Order.
	 * @return array<int, string>
	 */
	private function rate_percents( \WC_Abstract_Order $order ): array {
		$rates = array();
		foreach ( $order->get_items( 'tax' ) as $tax_item ) {
			/** Tax line. @var \WC_Order_Item_Tax $tax_item */
			$percent = $tax_item->get_rate_percent();
			if ( null !== $percent && '' !== $percent ) {
				$rates[ $tax_item->get_rate_id() ] = (string) $percent;
			}
		}
		return $rates;
	}
}
