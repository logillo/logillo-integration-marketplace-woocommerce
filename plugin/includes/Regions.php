<?php
namespace Logillo\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * The Logillo regions a shop connects to, and each one's addresses: its API
 * and its parcel terminal lists. A shop picks a region; the addresses come
 * with the plugin, so a plugin update can move them and no shop changes a
 * setting.
 *
 * Development is listed only on a test site whose wp-config.php sets
 * LOGILLO_SHIPPING_DEV. LOGILLO_SHIPPING_API_BASE and
 * LOGILLO_SHIPPING_LISTS_BASE there override the addresses, for testing
 * against a stand-in API.
 */
final class Regions {
	const DEFAULT_REGION = 'eu-north';

	/** Every region: key => name, API address, terminal lists address. */
	public static function all() {
		$regions = array(
			'eu-north' => array(
				'name'  => __( 'Europe (EU North)', 'logillo-shipping' ),
				'api'   => 'https://api.logillo.com/api/v1',
				'lists' => 'https://storage.googleapis.com/logillo-prod-eu-north-pickup-point-lists/v1/',
			),
		);
		if ( defined( 'LOGILLO_SHIPPING_DEV' ) && LOGILLO_SHIPPING_DEV ) {
			$regions['dev'] = array(
				'name'  => __( 'Development (Logillo testing)', 'logillo-shipping' ),
				'api'   => 'https://api.dev.logillo.com/api/v1',
				'lists' => 'https://storage.googleapis.com/logillo-dev-pickup-point-lists/v1/',
			);
		}
		return $regions;
	}

	/** The regions as a shop picks them: key => name. */
	public static function options() {
		return array_map(
			static function ( $region ) {
				return $region['name'];
			},
			self::all()
		);
	}

	/** A region's key as given, else the default region's. */
	public static function key( $region ) {
		return isset( self::all()[ (string) $region ] ) ? (string) $region : self::DEFAULT_REGION;
	}

	public static function api_base( $region ) {
		if ( defined( 'LOGILLO_SHIPPING_API_BASE' ) && '' !== (string) LOGILLO_SHIPPING_API_BASE ) {
			return (string) LOGILLO_SHIPPING_API_BASE;
		}
		return self::all()[ self::key( $region ) ]['api'];
	}

	public static function lists_base( $region ) {
		if ( defined( 'LOGILLO_SHIPPING_LISTS_BASE' ) && '' !== (string) LOGILLO_SHIPPING_LISTS_BASE ) {
			return (string) LOGILLO_SHIPPING_LISTS_BASE;
		}
		return self::all()[ self::key( $region ) ]['lists'];
	}
}
