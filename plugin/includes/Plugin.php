<?php
namespace Logillo\Shipping;

use Logillo\Marketplace\ApiClient;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin into WordPress and WooCommerce.
 */
final class Plugin {
	const METHOD_ID = 'logillo';
	const CRON_HOOK = 'logillo_shipping_sync_statuses';

	public static function boot() {
		add_filter(
			'woocommerce_shipping_methods',
			static function ( $methods ) {
				$methods[ self::METHOD_ID ]    = ShippingMethod::class;
				$methods[ TerminalMethod::ID ] = TerminalMethod::class;
				return $methods;
			}
		);
		add_filter( 'woocommerce_cart_shipping_packages', array( Quoter::class, 'mark_pending_packages' ) );

		SettingsPage::register();
		TerminalCheckout::register();
		OrderAdmin::register();
		Tracking::register();
		Updater::register();

		NetworkSync::register();
		// 0.2.2 checked the contract hourly; that job is gone.
		add_action( 'init', array( self::class, 'drop_contract_job' ) );
	}

	public static function drop_contract_job() {
		if ( wp_next_scheduled( 'logillo_shipping_check_networks' ) ) {
			wp_unschedule_hook( 'logillo_shipping_check_networks' );
		}
	}

	public static function activate() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::CRON_HOOK );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * The API client built from the saved settings.
	 */
	public static function api() {
		$settings = Settings::get();
		return self::client( $settings['api_base'], $settings['api_key'] );
	}

	/** An API client for an address and key, as this plugin calls Logillo. */
	public static function client( $base, $key ) {
		return new ApiClient(
			$base,
			$key,
			new WpTransport(),
			'LogilloShipping/' . LOGILLO_SHIPPING_VERSION . ' WooCommerce/' . ( defined( 'WC_VERSION' ) ? WC_VERSION : '?' ),
			__( 'Enter the Logillo API key in WooCommerce → Settings → Shipping → Logillo.', 'logillo-shipping' )
		);
	}

	/**
	 * Writes to WooCommerce's log under the source "logillo". Errors always,
	 * the rest only with debug logging on.
	 */
	public static function log( $message, $level = 'info' ) {
		if ( 'error' !== $level && 'yes' !== Settings::get()['debug'] ) {
			return;
		}
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'logillo' ) );
		}
	}
}
