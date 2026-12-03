<?php
namespace Logillo\Shipping;

use Logillo\Marketplace\Store;

defined( 'ABSPATH' ) || exit;

/**
 * The library's store in WordPress: transients for what expires, options
 * for what lasts (a time to live of 0).
 */
final class WpStore implements Store {
	public function get( $key ) {
		$value = get_transient( $key );
		if ( false === $value ) {
			$value = get_option( $key, null );
		}
		return false === $value ? null : $value;
	}

	public function set( $key, $value, $ttl ) {
		if ( (int) $ttl > 0 ) {
			set_transient( $key, $value, (int) $ttl );
		} else {
			update_option( $key, $value, false );
		}
	}

	public function delete( $key ) {
		delete_transient( $key );
		delete_option( $key );
	}
}
