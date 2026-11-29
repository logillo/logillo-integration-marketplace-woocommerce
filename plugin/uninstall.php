<?php
/**
 * Removes the plugin's shop-wide settings. Zone settings go with the zones'
 * Logillo methods, and orders keep their booking details.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'woocommerce_logillo_settings' );
wp_clear_scheduled_hook( 'logillo_shipping_sync_statuses' );
delete_transient( 'logillo_shipping_update' );
