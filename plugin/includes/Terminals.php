<?php
namespace Logillo\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * The parcel terminal lists Logillo publishes as static files: an index of
 * the networks per country, and one list per country and network. The index
 * is read at most hourly; a list's file name changes with its content, so a
 * list is read once and kept until the index names a new one. The last index
 * read is kept, so checkout keeps its terminals when the files cannot be
 * reached.
 */
final class Terminals {
	const INDEX_CACHE = 'logillo_terminals_index';
	const INDEX_KEPT  = 'logillo_terminals_index_kept';
	const LIST_CACHE  = 'logillo_terminals_list_';

	/** The networks with terminals in a country: key => name. */
	public static function networks( $country ) {
		$out = array();
		foreach ( self::entries( $country ) as $entry ) {
			$out[ (string) $entry['key'] ] = (string) $entry['network'];
		}
		return $out;
	}

	/**
	 * Every network in the index: key => array( name, the countries it has
	 * terminals in with their counts ).
	 */
	public static function all_networks() {
		$index = self::index();
		$out   = array();
		foreach ( isset( $index['countries'] ) && is_array( $index['countries'] ) ? $index['countries'] : array() as $country => $entries ) {
			foreach ( (array) $entries as $entry ) {
				if ( ! isset( $entry['key'] ) ) {
					continue;
				}
				$key = (string) $entry['key'];
				if ( ! isset( $out[ $key ] ) ) {
					$out[ $key ] = array( 'name' => (string) $entry['network'], 'countries' => array() );
				}
				$out[ $key ]['countries'][ (string) $country ] = (int) $entry['points'];
			}
		}
		return $out;
	}

	/** A network's terminals in a country, by city and name; none when it has none there. */
	public static function points( $country, $key ) {
		foreach ( self::entries( $country ) as $entry ) {
			if ( (string) $entry['key'] !== (string) $key ) {
				continue;
			}
			$file  = (string) $entry['file'];
			$cache = self::LIST_CACHE . md5( $file );
			$list  = get_transient( $cache );
			if ( ! is_array( $list ) ) {
				$list = self::fetch( $file );
				if ( ! is_array( $list ) ) {
					return array();
				}
				set_transient( $cache, $list, 30 * DAY_IN_SECONDS );
			}
			return isset( $list['points'] ) && is_array( $list['points'] ) ? $list['points'] : array();
		}
		return array();
	}

	/** The terminals of a network in a country that take these packages. */
	public static function fitting( $country, $key, array $packages ) {
		return array_values(
			array_filter(
				self::points( $country, $key ),
				static function ( $point ) use ( $packages ) {
					return is_array( $point ) && PointLimits::fits( $point, $packages );
				}
			)
		);
	}

	/** One terminal by its id, or null. */
	public static function point( $country, $key, $id ) {
		foreach ( self::points( $country, $key ) as $point ) {
			if ( isset( $point['id'] ) && (string) $point['id'] === (string) $id ) {
				return $point;
			}
		}
		return null;
	}

	/** How a terminal reads to a customer: name, street, city. */
	public static function describe( array $point ) {
		return implode(
			', ',
			array_filter(
				array(
					isset( $point['name'] ) ? (string) $point['name'] : '',
					isset( $point['street'] ) ? (string) $point['street'] : '',
					isset( $point['city'] ) ? (string) $point['city'] : '',
				)
			)
		);
	}

	private static function entries( $country ) {
		$index   = self::index();
		$country = strtoupper( (string) $country );
		return isset( $index['countries'][ $country ] ) && is_array( $index['countries'][ $country ] ) ? $index['countries'][ $country ] : array();
	}

	private static function index() {
		$index = get_transient( self::INDEX_CACHE );
		if ( is_array( $index ) ) {
			return $index;
		}
		$index = self::fetch( 'index.json' );
		if ( is_array( $index ) ) {
			update_option( self::INDEX_KEPT, $index, false );
		} else {
			$index = get_option( self::INDEX_KEPT, array() );
			$index = is_array( $index ) ? $index : array();
		}
		// A failed read waits a few minutes before the next try, so a checkout
		// does not wait on unreachable files at every update.
		set_transient( self::INDEX_CACHE, $index, $index ? HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
		return $index;
	}

	private static function fetch( $name ) {
		$base     = trailingslashit( (string) Settings::get()['lists_base'] );
		$response = wp_remote_get( $base . ltrim( $name, '/' ), array( 'timeout' => 10 ) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			Plugin::log( sprintf( 'Reading the parcel terminal list %s failed: %s', $name, is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $response ) ), 'error' );
			return null;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? $data : null;
	}
}
