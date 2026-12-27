<?php
/**
 * Maps a plain order snapshot to the create model of the Codixio API.
 *
 * Pure PHP without WordPress calls, so it can be tested in isolation. Amounts
 * are handled in integer cents; VAT per category and rate is computed like
 * EN 16931 (taxable amount times rate, rounded half up to two decimals), which
 * is how the API recomputes and compares every total.
 *
 * @package Codixio\EInvoice
 */

namespace Codixio\EInvoice;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exceptions carry reason codes; texts are escaped where they are printed.

/**
 * Order snapshot to invoice payload.
 */
class Invoice_Mapper {

	const TYPE_INVOICE     = '380';
	const TYPE_CREDIT_NOTE = '381';

	const CATEGORY_STANDARD     = 'S';
	const CATEGORY_ZERO         = 'Z';
	const CATEGORY_EXEMPT       = 'E';
	const CATEGORY_REVERSE      = 'AE';
	const CATEGORY_INTRA_EU     = 'K';
	const CATEGORY_EXPORT       = 'G';
	const PAYMENT_MEANS_SEPA_CT = '58';
	const UNIT_PIECE            = 'C62';
	const SCHEME_EMAIL          = 'EM';

	/**
	 * VAT exemption reason codes (CEF VATEX code list).
	 */
	const VATEX_REVERSE_CHARGE = 'VATEX-EU-AE';
	const VATEX_INTRA_EU       = 'VATEX-EU-IC';
	const VATEX_EXPORT         = 'VATEX-EU-G';

	/**
	 * EU member states (ISO 3166-1 alpha-2).
	 */
	const EU_COUNTRIES = array( 'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK' );

	/**
	 * Throws when no e-invoice is needed (consumer order without company and VAT ID).
	 *
	 * @param array $document Order snapshot.
	 * @throws Mapping_Exception With reason NOT_REQUIRED.
	 */
	public function assert_business_customer( array $document ): void {
		$buyer = $document['buyer'];
		if ( '' === trim( (string) $buyer['company'] ) && '' === trim( (string) $buyer['vat_id'] ) ) {
			throw new Mapping_Exception( Mapping_Exception::NOT_REQUIRED );
		}
	}

	/**
	 * Builds the request body for POST /v1/einvoice/create.
	 *
	 * @param array $document Order snapshot from Order_Reader.
	 * @param array $context  Seller data, number, dates and texts.
	 * @return array{payload: array, deviation_cents: int}
	 * @throws Mapping_Exception When the order cannot be mapped.
	 */
	public function map( array $document, array $context ): array {
		$this->assert_business_customer( $document );
		$seller = $this->seller( $context['seller'] );
		$buyer  = $this->buyer( $document['buyer'] );

		$delivery = $this->delivery_address( $document );
		$supply   = array(
			'seller_country'  => strtoupper( (string) $context['seller']['country'] ),
			'billing_country' => strtoupper( trim( (string) $document['buyer']['country'] ) ),
			'goods_country'   => $delivery['country'],
			'has_goods'       => $this->has_goods( $document ),
		);

		$lines      = array();
		$allowances = array();
		$groups     = array();
		foreach ( $document['items'] as $item ) {
			$tax   = $this->classify( $item, $supply, $document['buyer']['vat_id'], $context );
			$key   = $tax['category'] . '|' . $tax['rate_bp'];
			$total = self::to_cents( $item['total'] );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'category'     => $tax['category'],
					'rate_bp'      => $tax['rate_bp'],
					'line_cents'   => 0,
					'discount'     => 0,
					'credit_cents' => 0,
					'gross_cents'  => 0,
					'largest_line' => null,
				);
			}
			$groups[ $key ]['gross_cents'] += $total + self::to_cents( $item['total_tax'] );

			if ( $total < 0 ) {
				// A negative fee is a document level allowance, never a line (net price must not be negative).
				if ( 'fee' !== $item['type'] ) {
					throw new Mapping_Exception( Mapping_Exception::NEGATIVE_LINE, array( (string) $item['name'] ) );
				}
				$groups[ $key ]['credit_cents'] += -$total;
				$allowances[]                    = array(
					'amount_cents' => -$total,
					'reason'       => (string) $item['name'],
					'key'          => $key,
				);
				continue;
			}

			$net = 'product' === $item['type'] ? self::to_cents( $item['subtotal'] ) : $total;
			if ( $net < $total ) {
				$net = $total;
			}
			$groups[ $key ]['line_cents'] += $net;
			$groups[ $key ]['discount']   += $net - $total;

			$index = count( $lines );
			if ( null === $groups[ $key ]['largest_line'] || $net > $lines[ $groups[ $key ]['largest_line'] ]['net_cents'] ) {
				$groups[ $key ]['largest_line'] = $index;
			}
			$lines[] = array(
				'name'      => (string) $item['name'],
				'sku'       => isset( $item['sku'] ) ? (string) $item['sku'] : '',
				'quantity'  => 'product' === $item['type'] ? abs( (float) $item['quantity'] ) : 1.0,
				'net_cents' => $net,
				'key'       => $key,
			);
		}

		if ( empty( $lines ) ) {
			throw new Mapping_Exception( Mapping_Exception::NO_LINES );
		}

		foreach ( $groups as $key => $group ) {
			if ( $group['discount'] > 0 ) {
				$allowances[] = array(
					'amount_cents' => $group['discount'],
					'reason'       => $context['discount_reason'],
					'key'          => $key,
				);
			}
		}

		if ( ! empty( $document['prices_include_tax'] ) ) {
			$this->preserve_gross( $groups, $lines );
		}

		$line_total      = 0;
		$allowance_total = 0;
		$tax_total       = 0;
		$breakdown       = array();
		$needs_breakdown = false;
		$intra_eu        = false;
		foreach ( $groups as $key => $group ) {
			$taxable = $group['line_cents'] - $group['discount'] - $group['credit_cents'];
			$tax     = self::tax_cents( $taxable, $group['rate_bp'] );

			$line_total      += $group['line_cents'];
			$allowance_total += $group['discount'] + $group['credit_cents'];
			$tax_total       += $tax;

			$intra_eu  = $intra_eu || self::CATEGORY_INTRA_EU === $group['category'];
			$entry     = array(
				'category'       => $group['category'],
				'rate'           => self::rate_number( $group['rate_bp'] ),
				'taxable_amount' => self::amount( $taxable ),
				'tax_amount'     => self::amount( $tax ),
			);
			$exemption = $this->exemption( $group['category'], $context );
			if ( null !== $exemption ) {
				$needs_breakdown = true;
				$entry           = array_merge( $entry, $exemption );
			}
			$breakdown[] = $entry;
		}

		$tax_basis = $line_total - $allowance_total;
		$grand     = $tax_basis + $tax_total;
		$paid      = ! empty( $document['paid'] );

		$payload = array(
			'number'          => (string) $context['number'],
			'type_code'       => $context['type_code'],
			'issue_date'      => $context['issue_date'],
			'currency_code'   => strtoupper( (string) $document['currency'] ),
			'buyer_reference' => '' !== trim( (string) $document['buyer_reference'] ) ? trim( (string) $document['buyer_reference'] ) : '-',
		);
		if ( ! $paid && $grand > 0 ) {
			$payload['due_date'] = $context['due_date'];
		}
		if ( ! empty( $context['delivery_date'] ) ) {
			$payload['delivery_date'] = $context['delivery_date'];
		} elseif ( $intra_eu ) {
			// BR-IC-11: an intra-Community supply needs the delivery date; not completed yet means delivered with the invoice.
			$payload['delivery_date'] = $context['issue_date'];
		}
		if ( $intra_eu ) {
			// BR-IC-12: deliver-to address with country.
			$payload['deliver_to'] = array(
				'name'    => '' !== $delivery['name'] ? $delivery['name'] : $buyer['name'],
				'address' => $this->address( $delivery['address_1'], $delivery['address_2'], $delivery['postcode'], $delivery['city'], $delivery['country'] ),
			);
		}
		if ( ! empty( $context['order_reference'] ) ) {
			$payload['order_reference'] = (string) $context['order_reference'];
		}
		if ( ! empty( $context['preceding_invoice_number'] ) ) {
			$payload['preceding_invoice'] = array( 'number' => (string) $context['preceding_invoice_number'] );
		}
		if ( '' !== trim( (string) $context['payment_terms'] ) ) {
			$payload['notes'] = array( array( 'text' => trim( (string) $context['payment_terms'] ) ) );
		}
		$payload['seller']  = $seller;
		$payload['buyer']   = $buyer;
		$payload['payment'] = $this->payment( $context['seller'], (string) $context['number'] );
		$payload['lines']   = $this->lines( $lines, $groups );

		if ( ! empty( $allowances ) ) {
			$payload['allowances'] = array();
			foreach ( $allowances as $allowance ) {
				$group                   = $groups[ $allowance['key'] ];
				$payload['allowances'][] = array(
					'amount'       => self::amount( $allowance['amount_cents'] ),
					'reason'       => $allowance['reason'],
					'vat_category' => $group['category'],
					'vat_rate'     => self::rate_number( $group['rate_bp'] ),
				);
			}
		}

		$totals = array(
			'line_total' => self::amount( $line_total ),
		);
		if ( ! empty( $allowances ) ) {
			$totals['allowance_total'] = self::amount( $allowance_total );
		}
		$totals['tax_basis_total'] = self::amount( $tax_basis );
		$totals['tax_total']       = self::amount( $tax_total );
		$totals['grand_total']     = self::amount( $grand );
		if ( $paid ) {
			$totals['prepaid_amount'] = self::amount( $grand );
			$totals['payable_amount'] = self::amount( 0 );
		} else {
			$totals['payable_amount'] = self::amount( $grand );
		}
		$payload['totals'] = $totals;

		if ( $needs_breakdown ) {
			$payload['vat_breakdown'] = $breakdown;
		}

		return array(
			'payload'         => $payload,
			'deviation_cents' => $grand - abs( self::to_cents( $document['order_total'] ) ),
		);
	}

	/**
	 * Seller party (BG-4) with contact (BG-6, BR-DE-2).
	 *
	 * @param array $seller Seller settings.
	 * @return array
	 * @throws Mapping_Exception When required seller data is missing.
	 */
	private function seller( array $seller ): array {
		$missing = array();
		foreach ( array( 'name', 'address_1', 'postcode', 'city', 'country', 'contact_name', 'contact_phone', 'contact_email', 'electronic_address', 'iban' ) as $field ) {
			if ( '' === trim( (string) ( $seller[ $field ] ?? '' ) ) ) {
				$missing[] = $field;
			}
		}
		if ( '' === trim( (string) ( $seller['vat_id'] ?? '' ) ) && '' === trim( (string) ( $seller['tax_number'] ?? '' ) ) ) {
			$missing[] = 'vat_id';
		}
		if ( ! empty( $missing ) ) {
			throw new Mapping_Exception( Mapping_Exception::SELLER_FIELDS_MISSING, $missing );
		}

		$party = array(
			'name'               => trim( $seller['name'] ),
			'electronic_address' => array(
				'scheme' => self::SCHEME_EMAIL,
				'value'  => trim( $seller['electronic_address'] ),
			),
			'address'            => $this->address( $seller['address_1'], $seller['address_2'] ?? '', $seller['postcode'], $seller['city'], $seller['country'] ),
			'contact'            => array(
				'name'  => trim( $seller['contact_name'] ),
				'phone' => trim( $seller['contact_phone'] ),
				'email' => trim( $seller['contact_email'] ),
			),
		);
		if ( '' !== trim( (string) ( $seller['vat_id'] ?? '' ) ) ) {
			$party['vat_id'] = self::compact( $seller['vat_id'] );
		}
		if ( '' !== trim( (string) ( $seller['tax_number'] ?? '' ) ) ) {
			$party['tax_number'] = trim( $seller['tax_number'] );
		}
		return $party;
	}

	/**
	 * Buyer party (BG-7) from the billing address.
	 *
	 * @param array $buyer Billing data.
	 * @return array
	 * @throws Mapping_Exception When the e-mail or the address is incomplete.
	 */
	private function buyer( array $buyer ): array {
		if ( '' === trim( (string) $buyer['email'] ) ) {
			throw new Mapping_Exception( Mapping_Exception::BUYER_EMAIL_MISSING );
		}
		$missing = array();
		foreach ( array( 'postcode', 'city', 'country' ) as $field ) {
			if ( '' === trim( (string) $buyer[ $field ] ) ) {
				$missing[] = $field;
			}
		}
		if ( ! empty( $missing ) ) {
			throw new Mapping_Exception( Mapping_Exception::BUYER_ADDRESS_INCOMPLETE, $missing );
		}

		$person = trim( $buyer['first_name'] . ' ' . $buyer['last_name'] );
		$name   = '' !== trim( (string) $buyer['company'] ) ? trim( $buyer['company'] ) : $person;

		$party = array(
			'name'               => $name,
			'electronic_address' => array(
				'scheme' => self::SCHEME_EMAIL,
				'value'  => trim( $buyer['email'] ),
			),
			'address'            => $this->address( $buyer['address_1'], $buyer['address_2'], $buyer['postcode'], $buyer['city'], $buyer['country'] ),
		);
		if ( '' !== trim( (string) $buyer['vat_id'] ) ) {
			$party['vat_id'] = self::compact( $buyer['vat_id'] );
		}
		return $party;
	}

	/**
	 * Postal address (BG-5 / BG-8).
	 *
	 * @param string $line1    Street.
	 * @param string $line2    Additional line.
	 * @param string $postcode Post code.
	 * @param string $city     City.
	 * @param string $country  ISO country code.
	 * @return array
	 */
	private function address( $line1, $line2, $postcode, $city, $country ): array {
		$address = array();
		if ( '' !== trim( (string) $line1 ) ) {
			$address['line1'] = trim( (string) $line1 );
		}
		if ( '' !== trim( (string) $line2 ) ) {
			$address['line2'] = trim( (string) $line2 );
		}
		$address['city']         = trim( (string) $city );
		$address['post_code']    = trim( (string) $postcode );
		$address['country_code'] = strtoupper( trim( (string) $country ) );
		return $address;
	}

	/**
	 * Payment instructions (BG-16, BR-DE-1): SEPA credit transfer to the seller account.
	 *
	 * @param array  $seller Seller settings.
	 * @param string $number Invoice number used as remittance information.
	 * @return array
	 */
	private function payment( array $seller, string $number ): array {
		$transfer = array(
			'iban'         => self::compact( $seller['iban'] ),
			'account_name' => trim( $seller['name'] ),
		);
		if ( '' !== trim( (string) ( $seller['bic'] ?? '' ) ) ) {
			$transfer['bic'] = self::compact( $seller['bic'] );
		}
		return array(
			'means_code'             => self::PAYMENT_MEANS_SEPA_CT,
			'remittance_information' => $number,
			'credit_transfer'        => $transfer,
		);
	}

	/**
	 * Delivery address of the goods: the shipping address, without one the billing address.
	 *
	 * @param array $document Order snapshot.
	 * @return array{name: string, address_1: string, address_2: string, postcode: string, city: string, country: string}
	 */
	private function delivery_address( array $document ): array {
		$shipping = isset( $document['shipping'] ) && is_array( $document['shipping'] ) ? $document['shipping'] : array();
		$source   = '' !== trim( (string) ( $shipping['country'] ?? '' ) ) ? $shipping : $document['buyer'];
		$person   = trim( ( $source['first_name'] ?? '' ) . ' ' . ( $source['last_name'] ?? '' ) );
		$company  = trim( (string) ( $source['company'] ?? '' ) );
		return array(
			'name'      => '' !== $company ? $company : $person,
			'address_1' => (string) ( $source['address_1'] ?? '' ),
			'address_2' => (string) ( $source['address_2'] ?? '' ),
			'postcode'  => (string) ( $source['postcode'] ?? '' ),
			'city'      => (string) ( $source['city'] ?? '' ),
			'country'   => strtoupper( trim( (string) ( $source['country'] ?? '' ) ) ),
		);
	}

	/**
	 * True when the order contains goods (a product that is not virtual). For a
	 * credit note the snapshot carries the value of the original order.
	 *
	 * @param array $document Order snapshot.
	 * @return bool
	 */
	private function has_goods( array $document ): bool {
		if ( isset( $document['has_goods'] ) ) {
			return (bool) $document['has_goods'];
		}
		foreach ( $document['items'] as $item ) {
			if ( 'product' === $item['type'] && empty( $item['virtual'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * VAT category and rate of one item. Without VAT, goods are judged by the
	 * delivery country and services (virtual products) by the billing country;
	 * shipping and fees follow the goods, in orders of services only the services.
	 *
	 * @param array  $item         Snapshot item.
	 * @param array  $supply       Seller, billing and goods country, has_goods.
	 * @param string $buyer_vat_id Buyer VAT ID.
	 * @param array  $context      Mapping context.
	 * @return array{category: string, rate_bp: int}
	 * @throws Mapping_Exception On several rates per item or missing data for exempt categories.
	 */
	private function classify( array $item, array $supply, $buyer_vat_id, array $context ): array {
		$rates = array();
		foreach ( $item['taxes'] as $tax ) {
			$rates[ self::rate_bp( $tax['rate_percent'] ) ] = true;
		}
		$positive = array_filter(
			array_keys( $rates ),
			static function ( $bp ) {
				return $bp > 0;
			}
		);
		if ( count( $positive ) > 1 ) {
			throw new Mapping_Exception( Mapping_Exception::MULTIPLE_TAX_RATES, array( (string) $item['name'] ) );
		}
		if ( 1 === count( $positive ) ) {
			return array(
				'category' => self::CATEGORY_STANDARD,
				'rate_bp'  => (int) reset( $positive ),
			);
		}

		$goods   = 'product' === $item['type'] ? empty( $item['virtual'] ) : $supply['has_goods'];
		$country = $goods ? $supply['goods_country'] : $supply['billing_country'];

		$domestic = '' === $country || $supply['seller_country'] === $country;
		if ( $domestic ) {
			if ( ! empty( $rates ) ) {
				return array(
					'category' => self::CATEGORY_ZERO,
					'rate_bp'  => 0,
				);
			}
			if ( '' === trim( (string) $context['exemption_reason'] ) ) {
				throw new Mapping_Exception( Mapping_Exception::EXEMPTION_REASON_MISSING, array( (string) $item['name'] ) );
			}
			return array(
				'category' => self::CATEGORY_EXEMPT,
				'rate_bp'  => 0,
			);
		}

		if ( in_array( $country, self::EU_COUNTRIES, true ) ) {
			if ( '' === trim( (string) $buyer_vat_id ) ) {
				throw new Mapping_Exception( Mapping_Exception::BUYER_VAT_ID_MISSING, array( (string) $item['name'] ) );
			}
			if ( ! $goods ) {
				return array(
					'category' => self::CATEGORY_REVERSE,
					'rate_bp'  => 0,
				);
			}
			// BR-IC-2: an intra-Community supply needs the VAT ID of the seller.
			if ( '' === trim( (string) ( $context['seller']['vat_id'] ?? '' ) ) ) {
				throw new Mapping_Exception( Mapping_Exception::SELLER_VAT_ID_MISSING, array( (string) $item['name'] ) );
			}
			return array(
				'category' => self::CATEGORY_INTRA_EU,
				'rate_bp'  => 0,
			);
		}

		return array(
			'category' => self::CATEGORY_EXPORT,
			'rate_bp'  => 0,
		);
	}

	/**
	 * Exemption reason for categories E, AE, K and G (BR-E-10, BR-AE-10, BR-IC-10, BR-G-10).
	 *
	 * @param string $category VAT category.
	 * @param array  $context  Mapping context with the reason texts.
	 * @return array|null
	 */
	private function exemption( string $category, array $context ) {
		if ( self::CATEGORY_REVERSE === $category ) {
			return array(
				'exemption_reason'      => $context['reverse_charge_reason'],
				'exemption_reason_code' => self::VATEX_REVERSE_CHARGE,
			);
		}
		if ( self::CATEGORY_INTRA_EU === $category ) {
			return array(
				'exemption_reason'      => $context['intra_eu_reason'],
				'exemption_reason_code' => self::VATEX_INTRA_EU,
			);
		}
		if ( self::CATEGORY_EXPORT === $category ) {
			return array(
				'exemption_reason'      => $context['export_reason'],
				'exemption_reason_code' => self::VATEX_EXPORT,
			);
		}
		if ( self::CATEGORY_EXEMPT === $category ) {
			return array( 'exemption_reason' => trim( (string) $context['exemption_reason'] ) );
		}
		return null;
	}

	/**
	 * With prices entered including tax the gross amount per rate is authoritative.
	 * Shifts the net amount of the largest line by the smallest number of cents so
	 * that net plus VAT computed per EN 16931 equals the gross amount of the order.
	 *
	 * @param array $groups VAT groups (by reference).
	 * @param array $lines  Lines (by reference).
	 */
	private function preserve_gross( array &$groups, array &$lines ): void {
		foreach ( $groups as &$group ) {
			if ( null === $group['largest_line'] || 0 === $group['rate_bp'] ) {
				continue;
			}
			$taxable = $group['line_cents'] - $group['discount'] - $group['credit_cents'];
			foreach ( array( 0, 1, -1, 2, -2, 3, -3 ) as $shift ) {
				$candidate = $taxable + $shift;
				if ( $candidate + self::tax_cents( $candidate, $group['rate_bp'] ) !== $group['gross_cents'] ) {
					continue;
				}
				if ( 0 !== $shift && $lines[ $group['largest_line'] ]['net_cents'] + $shift > 0 ) {
					$lines[ $group['largest_line'] ]['net_cents'] += $shift;
					$group['line_cents']                          += $shift;
				}
				break;
			}
		}
		unset( $group );
	}

	/**
	 * Invoice lines (BG-25).
	 *
	 * @param array $lines  Collected lines.
	 * @param array $groups VAT groups.
	 * @return array
	 */
	private function lines( array $lines, array $groups ): array {
		$result = array();
		foreach ( $lines as $index => $line ) {
			$group = $groups[ $line['key'] ];
			$entry = array(
				'id'   => (string) ( $index + 1 ),
				'name' => $line['name'],
			);
			$entry = array_merge( $entry, self::quantity_and_price( $line['quantity'], $line['net_cents'] ) );

			$entry['net_amount']   = self::amount( $line['net_cents'] );
			$entry['vat_category'] = $group['category'];
			$entry['vat_rate']     = self::rate_number( $group['rate_bp'] );
			if ( '' !== $line['sku'] ) {
				$entry['seller_item_id'] = $line['sku'];
			}
			$result[] = $entry;
		}
		return $result;
	}

	/**
	 * Quantity and net price such that quantity times price, rounded to cents,
	 * equals the line net amount (BT-131). Falls back to a base quantity
	 * (BT-149) equal to the quantity when no price with six decimals fits.
	 *
	 * @param float $quantity  Quantity.
	 * @param int   $net_cents Line net amount in cents.
	 * @return array
	 */
	private static function quantity_and_price( float $quantity, int $net_cents ): array {
		if ( $quantity <= 0 ) {
			$quantity = 1.0;
		}
		$quantity_number = self::plain_number( $quantity );
		foreach ( array( 2, 4, 6 ) as $decimals ) {
			$price = round( $net_cents / 100 / $quantity, $decimals );
			if ( self::half_up( $price * $quantity * 100 ) === $net_cents ) {
				return array(
					'quantity'  => $quantity_number,
					'unit_code' => self::UNIT_PIECE,
					'net_price' => self::plain_number( $price ),
				);
			}
		}
		return array(
			'quantity'            => $quantity_number,
			'unit_code'           => self::UNIT_PIECE,
			'net_price'           => self::amount( $net_cents ),
			'price_base_quantity' => $quantity_number,
		);
	}

	/**
	 * VAT amount in cents: taxable amount times rate, rounded half up (EN 16931 BR-CO-17).
	 *
	 * @param int $taxable_cents Taxable amount in cents.
	 * @param int $rate_bp       Rate in hundredths of a percent (19 % = 1900).
	 * @return int
	 */
	public static function tax_cents( int $taxable_cents, int $rate_bp ): int {
		$product = $taxable_cents * $rate_bp;
		$sign    = $product < 0 ? -1 : 1;
		return $sign * intdiv( abs( $product ) + 5000, 10000 );
	}

	/**
	 * Decimal value to integer cents, rounded half up.
	 *
	 * @param mixed $value Amount as string, int or float.
	 * @return int
	 */
	public static function to_cents( $value ): int {
		return self::half_up( (float) $value * 100 );
	}

	/**
	 * Rate in percent to hundredths of a percent.
	 *
	 * @param mixed $percent Rate in percent.
	 * @return int
	 */
	public static function rate_bp( $percent ): int {
		return self::half_up( (float) $percent * 100 );
	}

	/**
	 * Rounds half away from zero, tolerant to binary float noise.
	 *
	 * @param float $value Value.
	 * @return int
	 */
	private static function half_up( float $value ): int {
		return (int) round( round( $value, 6 ), 0, PHP_ROUND_HALF_UP );
	}

	/**
	 * Cents to a JSON number with at most two decimals.
	 *
	 * @param int $cents Amount in cents.
	 * @return float
	 */
	private static function amount( int $cents ): float {
		return round( $cents / 100, 2 );
	}

	/**
	 * Rate in hundredths of a percent to a JSON number.
	 *
	 * @param int $rate_bp Rate.
	 * @return int|float
	 */
	private static function rate_number( int $rate_bp ) {
		return self::plain_number( $rate_bp / 100 );
	}

	/**
	 * Integer when integral, else float.
	 *
	 * @param float $value Value.
	 * @return int|float
	 */
	private static function plain_number( float $value ) {
		return floor( $value ) === $value ? (int) $value : $value;
	}

	/**
	 * Removes spaces from identifiers such as IBAN and VAT ID.
	 *
	 * @param string $value Identifier.
	 * @return string
	 */
	private static function compact( $value ): string {
		return strtoupper( (string) preg_replace( '/\s+/', '', (string) $value ) );
	}
}
