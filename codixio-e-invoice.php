<?php
/**
 * Plugin Name:          Codixio E-Invoice for WooCommerce
 * Description:          Creates XRechnung and ZUGFeRD e-invoices from WooCommerce orders of business customers through the Codixio API.
 * Version:              1.0.2
 * Requires at least:    7.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Codixio
 * Author URI:           https://api.codixio.com
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          codixio-e-invoice
 * Domain Path:          /languages
 * WC requires at least: 11.0
 * WC tested up to:      11.4
 *
 * @package Codixio\EInvoice
 */

defined( 'ABSPATH' ) || exit;

define( 'CODIXIO_EINVOICE_VERSION', '1.0.2' );
define( 'CODIXIO_EINVOICE_FILE', __FILE__ );
define( 'CODIXIO_EINVOICE_DIR', plugin_dir_path( __FILE__ ) );

require_once CODIXIO_EINVOICE_DIR . 'includes/class-mapping-exception.php';
require_once CODIXIO_EINVOICE_DIR . 'includes/class-invoice-mapper.php';
require_once CODIXIO_EINVOICE_DIR . 'includes/class-options.php';
require_once CODIXIO_EINVOICE_DIR . 'includes/class-api-response.php';
require_once CODIXIO_EINVOICE_DIR . 'includes/class-api-client.php';
require_once CODIXIO_EINVOICE_DIR . 'includes/class-messages.php';
require_once CODIXIO_EINVOICE_DIR . 'includes/class-logger.php';
require_once CODIXIO_EINVOICE_DIR . 'includes/class-invoice-counter.php';
require_once CODIXIO_EINVOICE_DIR . 'includes/class-document-store.php';
require_once CODIXIO_EINVOICE_DIR . 'includes/class-order-reader.php';
require_once CODIXIO_EINVOICE_DIR . 'includes/class-generator.php';
require_once CODIXIO_EINVOICE_DIR . 'includes/class-downloads.php';
require_once CODIXIO_EINVOICE_DIR . 'includes/class-emails.php';
require_once CODIXIO_EINVOICE_DIR . 'includes/class-order-box.php';
require_once CODIXIO_EINVOICE_DIR . 'includes/class-plugin.php';

$GLOBALS['codixio_einvoice'] = new Codixio\EInvoice\Plugin();
$GLOBALS['codixio_einvoice']->register();
