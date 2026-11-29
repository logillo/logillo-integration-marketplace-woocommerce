<?php
namespace Logillo\Shipping;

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

		// Each parcel terminal option checks the shop's contract (ContractCheck).
		add_action( TerminalMethod::CHECK_HOOK, array( TerminalMethod::class, 'check_all' ) );
		// Activation schedules the job; an update installs without activating.
		add_action( 'init', array( self::class, 'schedule' ) );
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( TerminalMethod::CHECK_HOOK ) ) {
			wp_schedule_event( time() + 60, 'hourly', TerminalMethod::CHECK_HOOK );
		}
	}

	public static function activate() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::CRON_HOOK );
		}
		self::schedule();
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_unschedule_hook( TerminalMethod::CHECK_HOOK );
	}

	/**
	 * The API client built from the saved settings.
	 */
	public static function api() {
		$settings = Settings::get();
		return new ApiClient( $settings['api_base'], $settings['api_key'] );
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
