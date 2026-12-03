<?php
namespace Logillo\Shipping;

use Logillo\Marketplace\Regions as Region;

defined( 'ABSPATH' ) || exit;

/**
 * The Logillo regions (the library's Regions) as this plugin offers them.
 *
 * Development is listed only on a test site whose wp-config.php sets
 * LOGILLO_SHIPPING_DEV. LOGILLO_SHIPPING_API_BASE and
 * LOGILLO_SHIPPING_LISTS_BASE there override the addresses, for testing
 * against a stand-in API.
 */
final class Regions {
	const DEFAULT_REGION = Region::DEFAULT_REGION;

	/** The regions as a shop picks them: key => name. */
	public static function options() {
		$names = array(
			'eu-north' => __( 'Europe (EU North)', 'logillo-shipping' ),
			'dev'      => __( 'Development (Logillo testing)', 'logillo-shipping' ),
		);
		$out   = array();
		foreach ( Region::all( self::dev() ) as $key => $region ) {
			$out[ $key ] = isset( $names[ $key ] ) ? $names[ $key ] : $region['name'];
		}
		return $out;
	}

	public static function key( $region ) {
		return Region::key( $region, self::dev() );
	}

	public static function api_base( $region ) {
		return Region::api_base( $region, self::dev(), defined( 'LOGILLO_SHIPPING_API_BASE' ) ? (string) LOGILLO_SHIPPING_API_BASE : '' );
	}

	public static function lists_base( $region ) {
		return Region::lists_base( $region, self::dev(), defined( 'LOGILLO_SHIPPING_LISTS_BASE' ) ? (string) LOGILLO_SHIPPING_LISTS_BASE : '' );
	}

	private static function dev() {
		return defined( 'LOGILLO_SHIPPING_DEV' ) && LOGILLO_SHIPPING_DEV;
	}
}
