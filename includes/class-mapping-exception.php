<?php
/**
 * Raised when an order cannot be mapped to the invoice model.
 *
 * The exception carries a machine-readable reason code and parameters so that
 * the mapping itself stays free of WordPress functions; the user-facing text is
 * resolved by Messages::mapping_error().
 *
 * @package Codixio\EInvoice
 */

namespace Codixio\EInvoice;

defined( 'ABSPATH' ) || exit;

/**
 * Mapping failure with reason code.
 */
class Mapping_Exception extends \RuntimeException {

	const NOT_REQUIRED             = 'not_required';
	const SELLER_FIELDS_MISSING    = 'seller_fields_missing';
	const BUYER_EMAIL_MISSING      = 'buyer_email_missing';
	const BUYER_ADDRESS_INCOMPLETE = 'buyer_address_incomplete';
	const BUYER_VAT_ID_MISSING     = 'buyer_vat_id_missing';
	const SELLER_VAT_ID_MISSING    = 'seller_vat_id_missing';
	const EXEMPTION_REASON_MISSING = 'exemption_reason_missing';
	const MULTIPLE_TAX_RATES       = 'multiple_tax_rates';
	const NO_LINES                 = 'no_lines';
	const NEGATIVE_LINE            = 'negative_line';

	/**
	 * Reason code, one of the class constants.
	 *
	 * @var string
	 */
	private $reason;

	/**
	 * Parameters for the message (field names, item names).
	 *
	 * @var string[]
	 */
	private $params;

	/**
	 * Constructor.
	 *
	 * @param string   $reason Reason code.
	 * @param string[] $params Message parameters.
	 */
	public function __construct( string $reason, array $params = array() ) {
		parent::__construct( $reason );
		$this->reason = $reason;
		$this->params = $params;
	}

	/**
	 * Reason code.
	 *
	 * @return string
	 */
	public function get_reason(): string {
		return $this->reason;
	}

	/**
	 * Message parameters.
	 *
	 * @return string[]
	 */
	public function get_params(): array {
		return $this->params;
	}
}
