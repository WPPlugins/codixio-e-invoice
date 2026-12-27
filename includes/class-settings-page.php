<?php
/**
 * Settings tab WooCommerce > Settings > E-invoice.
 *
 * @package Codixio\EInvoice
 */

namespace Codixio\EInvoice;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce settings page.
 */
class Settings_Page extends \WC_Settings_Page {

	const TAB              = Options::SETTINGS_TAB;
	const ACCOUNT_CACHE    = 'codixio_einvoice_account';
	const TERMS_URL        = 'https://legal.codixio.com/apps/codixio-api/terms';
	const PRIVACY_URL      = 'https://legal.codixio.com/apps/codixio-api/privacy';
	const DPA_URL          = 'https://legal.codixio.com/apps/codixio-api/dpa';
	const REQUIRED_SELLER  = array( 'seller_name', 'seller_address_1', 'seller_postcode', 'seller_city', 'seller_country', 'seller_contact_name', 'seller_contact_phone', 'seller_contact_email', 'seller_electronic_email', 'seller_iban' );
	const ACCOUNT_CACHE_TT = 60;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id    = self::TAB;
		$this->label = __( 'E-invoice', 'codixio-e-invoice' );
		parent::__construct();

		add_action( 'woocommerce_admin_field_codixio_api_key', array( $this, 'render_api_key' ) );
		add_action( 'woocommerce_admin_field_codixio_account', array( $this, 'render_account' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Options::PREFIX . 'api_key', array( $this, 'sanitize_api_key' ), 10, 3 );
	}

	/**
	 * Settings fields.
	 *
	 * @return array
	 */
	protected function get_settings_for_default_section() {
		$p         = Options::PREFIX;
		$defaults  = Options::defaults();
		$countries = function_exists( 'WC' ) && WC()->countries ? WC()->countries->get_countries() : array();

		return array(
			array(
				'title' => __( 'Connection to the Codixio API', 'codixio-e-invoice' ),
				'type'  => 'title',
				'id'    => $p . 'connection',
				'desc'  => self::connection_text(),
			),
			array(
				'title'   => __( 'Connection', 'codixio-e-invoice' ),
				'desc'    => __( 'Send order data to the Codixio API to create e-invoices', 'codixio-e-invoice' ),
				'id'      => $p . 'enabled',
				'type'    => 'checkbox',
				'default' => $defaults['enabled'],
			),
			array(
				'title' => __( 'API key', 'codixio-e-invoice' ),
				'id'    => $p . 'api_key',
				'type'  => 'codixio_api_key',
			),
			array(
				'title' => __( 'Account', 'codixio-e-invoice' ),
				'type'  => 'codixio_account',
			),
			array(
				'type' => 'sectionend',
				'id'   => $p . 'connection',
			),

			array(
				'title' => __( 'Seller', 'codixio-e-invoice' ),
				'type'  => 'title',
				'id'    => $p . 'seller',
				'desc'  => __( 'XRechnung requires payment instructions (rule BR-DE-1) and a seller contact (rule BR-DE-2). Fields marked with * are checked when saving.', 'codixio-e-invoice' ),
			),
			$this->text( 'seller_name', __( 'Company name *', 'codixio-e-invoice' ) ),
			$this->text( 'seller_address_1', __( 'Street and number *', 'codixio-e-invoice' ) ),
			$this->text( 'seller_address_2', __( 'Address line 2', 'codixio-e-invoice' ) ),
			$this->text( 'seller_postcode', __( 'Postcode *', 'codixio-e-invoice' ) ),
			$this->text( 'seller_city', __( 'City *', 'codixio-e-invoice' ) ),
			array(
				'title'   => __( 'Country *', 'codixio-e-invoice' ),
				'id'      => $p . 'seller_country',
				'type'    => 'select',
				'class'   => 'wc-enhanced-select',
				'options' => $countries,
				'default' => $defaults['seller_country'],
			),
			$this->text( 'seller_vat_id', __( 'VAT ID', 'codixio-e-invoice' ), __( 'VAT ID or tax number is required.', 'codixio-e-invoice' ) ),
			$this->text( 'seller_tax_number', __( 'Tax number', 'codixio-e-invoice' ) ),
			$this->text( 'seller_contact_name', __( 'Contact name *', 'codixio-e-invoice' ) ),
			$this->text( 'seller_contact_phone', __( 'Contact phone *', 'codixio-e-invoice' ) ),
			$this->text( 'seller_contact_email', __( 'Contact e-mail *', 'codixio-e-invoice' ), '', 'email' ),
			$this->text( 'seller_electronic_email', __( 'E-mail address for e-invoices *', 'codixio-e-invoice' ), __( 'Electronic address of the seller (BT-34, scheme EM).', 'codixio-e-invoice' ), 'email' ),
			$this->text( 'seller_iban', __( 'IBAN *', 'codixio-e-invoice' ) ),
			$this->text( 'seller_bic', __( 'BIC', 'codixio-e-invoice' ) ),
			array(
				'title'    => __( 'Payment terms', 'codixio-e-invoice' ),
				'id'       => $p . 'payment_terms',
				'type'     => 'textarea',
				'desc_tip' => __( 'Printed as a note on the invoice, e.g. "Payable within 14 days without deduction."', 'codixio-e-invoice' ),
				'default'  => $defaults['payment_terms'],
			),
			array(
				'title'             => __( 'Days until due', 'codixio-e-invoice' ),
				'id'                => $p . 'payment_due_days',
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => 0,
					'step' => 1,
				),
				'desc_tip'          => __( 'Due date of unpaid orders: issue date plus these days.', 'codixio-e-invoice' ),
				'default'           => $defaults['payment_due_days'],
			),
			$this->text( 'exemption_reason', __( 'Exemption reason for tax-exempt sales', 'codixio-e-invoice' ), __( 'Required only for domestic items without VAT that are not zero rated, e.g. small business exemption.', 'codixio-e-invoice' ) ),
			array(
				'type' => 'sectionend',
				'id'   => $p . 'seller',
			),

			array(
				'title' => __( 'Invoices', 'codixio-e-invoice' ),
				'type'  => 'title',
				'id'    => $p . 'invoices',
			),
			array(
				'title'   => __( 'Format', 'codixio-e-invoice' ),
				'id'      => $p . 'format',
				'type'    => 'select',
				'options' => array(
					Options::FORMAT_ZUGFERD => __( 'ZUGFeRD PDF (readable PDF with embedded XML)', 'codixio-e-invoice' ),
					Options::FORMAT_CII     => __( 'XRechnung CII (XML)', 'codixio-e-invoice' ),
					Options::FORMAT_UBL     => __( 'XRechnung UBL (XML)', 'codixio-e-invoice' ),
				),
				'default' => $defaults['format'],
			),
			array(
				'title'    => __( 'Create automatically at status', 'codixio-e-invoice' ),
				'id'       => $p . 'auto_statuses',
				'type'     => 'multiselect',
				'class'    => 'wc-enhanced-select',
				'options'  => wc_get_order_statuses(),
				'default'  => $defaults['auto_statuses'],
				'desc_tip' => __( 'Empty: only with the button in the order. Each e-invoice is one paid API call.', 'codixio-e-invoice' ),
			),
			array(
				'title'   => __( 'Credit notes', 'codixio-e-invoice' ),
				'desc'    => __( 'Create a credit note automatically for refunds with items', 'codixio-e-invoice' ),
				'id'      => $p . 'auto_credit_notes',
				'type'    => 'checkbox',
				'default' => $defaults['auto_credit_notes'],
			),
			array(
				'title'   => __( 'E-mail attachment', 'codixio-e-invoice' ),
				'desc'    => __( 'Attach the e-invoice to the e-mails "Completed order" and "Customer invoice", and the credit note to "Refunded order"', 'codixio-e-invoice' ),
				'id'      => $p . 'attach_emails',
				'type'    => 'checkbox',
				'default' => $defaults['attach_emails'],
			),
			$this->text( 'buyer_vat_meta_key', __( 'Order field with the buyer VAT ID', 'codixio-e-invoice' ), __( 'Meta key under which your VAT ID plugin (for example Germanized, German Market or an EU VAT plugin) stores the VAT ID of the buyer. Its documentation names the key.', 'codixio-e-invoice' ) ),
			$this->text( 'buyer_reference', __( 'Buyer reference', 'codixio-e-invoice' ), __( 'Between businesses the placeholder "-" is sufficient (German Federal Ministry of Finance, FAQ e-invoicing).', 'codixio-e-invoice' ) ),
			$this->text( 'leitweg_meta_key', __( 'Order field with the Leitweg-ID', 'codixio-e-invoice' ), __( 'For public buyers: when this order field is filled, its value replaces the buyer reference.', 'codixio-e-invoice' ) ),
			array(
				'title'   => __( 'Invoice number', 'codixio-e-invoice' ),
				'id'      => $p . 'number_source',
				'type'    => 'select',
				'options' => array(
					Options::NUMBER_SOURCE_COUNTER => __( 'Own counter with prefix', 'codixio-e-invoice' ),
					Options::NUMBER_SOURCE_META    => __( 'Existing order field', 'codixio-e-invoice' ),
				),
				'default' => $defaults['number_source'],
			),
			$this->text( 'number_prefix', __( 'Prefix', 'codixio-e-invoice' ) ),
			array(
				'title'             => __( 'First number', 'codixio-e-invoice' ),
				'id'                => $p . 'number_start',
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => 1,
					'step' => 1,
				),
				/* translators: %d: last issued number */
				'desc'              => sprintf( __( 'Used only before the first number is issued. Last issued number: %d', 'codixio-e-invoice' ), ( new Invoice_Counter() )->current() ),
				'default'           => $defaults['number_start'],
			),
			$this->text( 'number_meta_key', __( 'Order field with the invoice number', 'codixio-e-invoice' ), __( 'Only for the source "Existing order field".', 'codixio-e-invoice' ) ),
			$this->text( 'credit_note_prefix', __( 'Prefix for credit notes', 'codixio-e-invoice' ), __( 'Credit notes always use the own counter.', 'codixio-e-invoice' ) ),
			array(
				'type' => 'sectionend',
				'id'   => $p . 'invoices',
			),
		);
	}

	/**
	 * Text field definition.
	 *
	 * @param string $name  Option name without prefix.
	 * @param string $title Label.
	 * @param string $desc  Description.
	 * @param string $type  Field type.
	 * @return array
	 */
	private function text( string $name, string $title, string $desc = '', string $type = 'text' ): array {
		$defaults = Options::defaults();
		return array(
			'title'   => $title,
			'id'      => Options::PREFIX . $name,
			'type'    => $type,
			'desc'    => $desc,
			'default' => $defaults[ $name ],
		);
	}

	/**
	 * Description of the connection section: what is sent, when, and the legal texts.
	 *
	 * @return string
	 */
	public static function connection_text(): string {
		return sprintf(
			/* translators: 1: terms URL, 2: privacy URL, 3: DPA URL, 4: pricing URL */
			__( 'While the connection is switched off, the plugin sends nothing. When you create an e-invoice, the invoice data of the order (seller and buyer data, items, amounts) is sent to the Codixio API; each e-invoice costs at most 0.10 EUR from your credit. For business customers only. No legal or tax advice. Terms: %1$s, privacy: %2$s, data processing agreement: %3$s, prices: %4$s', 'codixio-e-invoice' ),
			self::TERMS_URL,
			self::PRIVACY_URL,
			self::DPA_URL,
			Messages::PRICING_URL
		);
	}

	/**
	 * API key field: the stored key is never printed, only a masked hint.
	 *
	 * @param array $field Field definition.
	 */
	public function render_api_key( $field ): void {
		$key = Options::api_key();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><label for="<?php echo esc_attr( $field['id'] ); ?>"><?php echo esc_html( $field['title'] ); ?></label></th>
			<td class="forminp">
				<input type="password" id="<?php echo esc_attr( $field['id'] ); ?>" name="<?php echo esc_attr( $field['id'] ); ?>" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== $key ? Options::mask_key( $key ) : 'apk_…' ); ?>" class="regular-text" />
				<p class="description">
					<?php
					echo esc_html(
						'' !== $key
							? __( 'A key is stored. Leave empty to keep it, or enter a new key.', 'codixio-e-invoice' )
							: __( 'Create an API key in your Codixio API account; it starts with apk_.', 'codixio-e-invoice' )
					);
					?>
				</p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Keeps the stored key when the field is left empty.
	 *
	 * @param mixed $value     Sanitized value.
	 * @param array $option    Field.
	 * @param mixed $raw_value Raw value.
	 * @return string
	 */
	public function sanitize_api_key( $value, $option, $raw_value ) {
		$new = trim( (string) $raw_value );
		if ( '' === $new ) {
			return Options::api_key();
		}
		delete_transient( self::ACCOUNT_CACHE );
		return sanitize_text_field( $new );
	}

	/**
	 * Balance from GET /v1/account (free of charge), only while connected.
	 *
	 * @param array $field Field definition.
	 */
	public function render_account( $field ): void {
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $field['title'] ); ?></th>
			<td class="forminp">
				<?php
				foreach ( self::account_lines() as $line ) {
					echo '<p>' . esc_html( $line ) . '</p>';
				}
				?>
				<p><a href="<?php echo esc_url( Messages::PRICING_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Prices and credit', 'codixio-e-invoice' ); ?></a></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Lines describing balance and free quota.
	 *
	 * @param Api_Client|null $client Client.
	 * @return string[]
	 */
	public static function account_lines( ?Api_Client $client = null ): array {
		if ( ! Options::is_connected() ) {
			return array( __( 'The connection is switched off. No data is sent.', 'codixio-e-invoice' ) );
		}
		$cached = get_transient( self::ACCOUNT_CACHE );
		if ( is_array( $cached ) ) {
			$account = $cached;
		} else {
			$response = ( $client ? $client : new Api_Client() )->get_account();
			if ( ! $response->is_success() || ! is_array( $response->problem ) ) {
				return Messages::api_error( $response );
			}
			$account = $response->problem;
			set_transient( self::ACCOUNT_CACHE, $account, self::ACCOUNT_CACHE_TT );
		}

		$balance = isset( $account['balance'] ) && is_array( $account['balance'] ) ? $account['balance'] : array();
		$lines   = array(
			sprintf(
				/* translators: 1: available amount, 2: reserved amount, 3: currency */
				__( 'Credit: %1$s available, %2$s reserved (%3$s).', 'codixio-e-invoice' ),
				(string) ( $balance['available'] ?? '0' ),
				(string) ( $balance['reserved'] ?? '0' ),
				(string) ( $balance['currency'] ?? '' )
			),
		);
		foreach ( ( $account['free_quota'] ?? array() ) as $quota ) {
			if ( is_array( $quota ) && 'e_invoice' === ( $quota['service'] ?? '' ) ) {
				/* translators: 1: used calls, 2: free calls per month */
				$lines[] = sprintf( __( 'Free quota this month: %1$s of %2$s used.', 'codixio-e-invoice' ), (string) $quota['used_this_month'], (string) $quota['per_month'] );
			}
		}
		return $lines;
	}

	/**
	 * Saves and checks the BR-DE-1 and BR-DE-2 fields when the connection is on.
	 */
	public function save() {
		parent::save();
		foreach ( self::validation_errors() as $error ) {
			\WC_Admin_Settings::add_error( $error );
		}
	}

	/**
	 * Errors of the current settings.
	 *
	 * @return string[]
	 */
	public static function validation_errors(): array {
		if ( 'yes' !== Options::get( 'enabled' ) ) {
			return array();
		}
		$errors = array();
		if ( '' === Options::api_key() ) {
			$errors[] = __( 'Please enter an API key, otherwise nothing is sent.', 'codixio-e-invoice' );
		}

		$seller  = Options::seller();
		$missing = array();
		$map     = array(
			'seller_name'             => 'name',
			'seller_address_1'        => 'address_1',
			'seller_postcode'         => 'postcode',
			'seller_city'             => 'city',
			'seller_country'          => 'country',
			'seller_contact_name'     => 'contact_name',
			'seller_contact_phone'    => 'contact_phone',
			'seller_contact_email'    => 'contact_email',
			'seller_electronic_email' => 'electronic_address',
			'seller_iban'             => 'iban',
		);
		foreach ( self::REQUIRED_SELLER as $option ) {
			if ( '' === $seller[ $map[ $option ] ] ) {
				$missing[] = Messages::field_label( $map[ $option ] );
			}
		}
		if ( '' === $seller['vat_id'] && '' === $seller['tax_number'] ) {
			$missing[] = Messages::field_label( 'vat_id' );
		}
		if ( ! empty( $missing ) ) {
			/* translators: %s: list of fields */
			$errors[] = sprintf( __( 'Missing seller data for XRechnung (BR-DE-1, BR-DE-2): %s', 'codixio-e-invoice' ), implode( ', ', $missing ) );
		}
		if ( '' !== $seller['iban'] && ! self::is_valid_iban( $seller['iban'] ) ) {
			$errors[] = __( 'The IBAN is not valid (check digits).', 'codixio-e-invoice' );
		}
		if ( Options::NUMBER_SOURCE_META === Options::text( 'number_source' ) && '' === Options::text( 'number_meta_key' ) ) {
			$errors[] = __( 'Please enter the order field with the invoice number.', 'codixio-e-invoice' );
		}
		return $errors;
	}

	/**
	 * IBAN check digits (ISO 13616, modulo 97).
	 *
	 * @param string $iban IBAN.
	 * @return bool
	 */
	public static function is_valid_iban( string $iban ): bool {
		$iban = strtoupper( (string) preg_replace( '/\s+/', '', $iban ) );
		if ( ! preg_match( '/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/', $iban ) ) {
			return false;
		}
		$moved     = substr( $iban, 4 ) . substr( $iban, 0, 4 );
		$remainder = 0;
		foreach ( str_split( $moved ) as $char ) {
			$digits = ctype_alpha( $char ) ? (string) ( ord( $char ) - 55 ) : $char;
			foreach ( str_split( $digits ) as $digit ) {
				$remainder = ( $remainder * 10 + (int) $digit ) % 97;
			}
		}
		return 1 === $remainder;
	}
}
