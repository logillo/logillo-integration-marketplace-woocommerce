<?php
namespace Logillo\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the parcel terminal list into the checkout block.
 */
final class TerminalBlockIntegration implements \Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface {
	const HANDLE = 'logillo-terminal-block';

	public function get_name() {
		return 'logillo-terminal';
	}

	public function initialize() {
		wp_register_script(
			self::HANDLE,
			plugins_url( 'assets/terminal-block.js', LOGILLO_SHIPPING_FILE ),
			array( 'wp-element', 'wp-data', 'wp-plugins', 'wc-settings', 'wc-blocks-checkout', 'wc-blocks-data-store' ),
			LOGILLO_SHIPPING_VERSION,
			true
		);
		wp_set_script_translations( self::HANDLE, 'logillo-shipping', LOGILLO_SHIPPING_DIR . 'languages' );
	}

	public function get_script_handles() {
		return array( self::HANDLE );
	}

	public function get_editor_script_handles() {
		return array();
	}

	public function get_script_data() {
		return array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'labels'  => array(
				'choose' => __( 'Choose a parcel terminal', 'logillo-shipping' ),
				'filter' => __( 'Search by city, street or name', 'logillo-shipping' ),
				'none'   => __( 'No parcel terminal matches.', 'logillo-shipping' ),
				'load'   => __( 'Loading parcel terminals…', 'logillo-shipping' ),
				/* translators: %d: how many more parcel terminals match */
				'more'   => __( '%d more — keep typing to narrow the list.', 'logillo-shipping' ),
			),
		);
	}
}
