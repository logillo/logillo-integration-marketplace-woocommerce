<?php
/**
 * Plugin Name:          Logillo Shipping for WooCommerce
 * Plugin URI:           https://logillo.com/woocommerce
 * Update URI:           https://github.com/logillo/logillo-integration-marketplace-woocommerce
 * Description:          Live Logillo transport prices at checkout, booking from the order, carrier labels and tracking.
 * Version:              0.4.0
 * Requires at least:    6.2
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.0
 * WC tested up to:      10.9
 * Author:               Logillo
 * Author URI:           https://logillo.com
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          logillo-shipping
 * Domain Path:          /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'LOGILLO_SHIPPING_VERSION', '0.4.0' );
define( 'LOGILLO_SHIPPING_FILE', __FILE__ );
define( 'LOGILLO_SHIPPING_DIR', plugin_dir_path( __FILE__ ) );

// The plugin's classes in includes/; the shared Logillo library's in lib/,
// a copy of logillo-library-php-marketplace's src/ (make lib).
spl_autoload_register(
	static function ( $class ) {
		foreach ( array( 'Logillo\\Shipping\\' => 'includes/', 'Logillo\\Marketplace\\' => 'lib/' ) as $prefix => $folder ) {
			if ( strpos( $class, $prefix ) === 0 ) {
				$file = LOGILLO_SHIPPING_DIR . $folder . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
				if ( is_readable( $file ) ) {
					require $file;
				}
				return;
			}
		}
	}
);

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', LOGILLO_SHIPPING_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', LOGILLO_SHIPPING_FILE, true );
		}
	}
);

// At init, not before: WordPress 6.7 warns about translations loaded earlier.
add_action(
	'init',
	static function () {
		load_plugin_textdomain( 'logillo-shipping', false, dirname( plugin_basename( LOGILLO_SHIPPING_FILE ) ) . '/languages' );
	},
	0
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Logillo Shipping needs WooCommerce to be installed and active.', 'logillo-shipping' ) . '</p></div>';
				}
			);
			return;
		}
		\Logillo\Shipping\Plugin::boot();
	}
);

register_activation_hook( __FILE__, array( \Logillo\Shipping\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \Logillo\Shipping\Plugin::class, 'deactivate' ) );
