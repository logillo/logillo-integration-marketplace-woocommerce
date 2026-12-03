<?php
namespace Logillo\Marketplace;

defined( 'ABSPATH' ) || exit;

/**
 * The Logillo regions a shop connects to, and each one's addresses: its API
 * and its parcel terminal lists. A shop picks a region; the addresses come
 * with the plugin, so a plugin update can move them and no shop changes a
 * setting. The names are English: a plugin shows them in its own language.
 *
 * Development is listed only when the plugin asks for it, on a test site.
 */
final class Regions {
	const DEFAULT_REGION = 'eu-north';

	/** Every region: key => name, API address, terminal lists address. */
	public static function all( $with_dev = false ) {
		$regions = array(
			'eu-north' => array(
				'name'  => 'Europe (EU North)',
				'api'   => 'https://api.logillo.com/api/v1',
				'lists' => 'https://storage.googleapis.com/logillo-prod-eu-north-pickup-point-lists/v1/',
			),
		);
		if ( $with_dev ) {
			$regions['dev'] = array(
				'name'  => 'Development (Logillo testing)',
				'api'   => 'https://api.dev.logillo.com/api/v1',
				'lists' => 'https://storage.googleapis.com/logillo-dev-pickup-point-lists/v1/',
			);
		}
		return $regions;
	}

	/** A region's key as given when it is listed, else the default region's. */
	public static function key( $region, $with_dev = false ) {
		return isset( self::all( $with_dev )[ (string) $region ] ) ? (string) $region : self::DEFAULT_REGION;
	}

	/** The region's API address, or $override when a test site sets one. */
	public static function api_base( $region, $with_dev = false, $override = '' ) {
		return '' !== (string) $override ? (string) $override : self::all( $with_dev )[ self::key( $region, $with_dev ) ]['api'];
	}

	/** The region's terminal lists address, or $override when a test site sets one. */
	public static function lists_base( $region, $with_dev = false, $override = '' ) {
		return '' !== (string) $override ? (string) $override : self::all( $with_dev )[ self::key( $region, $with_dev ) ]['lists'];
	}
}
