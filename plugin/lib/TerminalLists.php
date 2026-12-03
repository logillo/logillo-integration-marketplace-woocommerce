<?php
namespace Logillo\Marketplace;

defined( 'ABSPATH' ) || exit;

/**
 * The parcel terminal lists Logillo publishes as static files: an index of
 * the networks per country, and one list per country and network. The index
 * is read at most hourly; a list's file name changes with its content, so a
 * list is read once and kept until the index names a new one. The last index
 * read is kept, so checkout keeps its terminals when the files cannot be
 * reached.
 */
final class TerminalLists {
	const INDEX_CACHE = 'logillo_terminals_index';
	const INDEX_KEPT  = 'logillo_terminals_index_kept';
	const LIST_CACHE  = 'logillo_terminals_list_';

	/** @var string */
	private $base;
	/** @var Transport */
	private $transport;
	/** @var Store */
	private $cache;
	/** @var Store */
	private $kept;
	/** @var callable|null */
	private $log;

	/**
	 * @param Store         $cache What expires: the index for an hour, each list for 30 days.
	 * @param Store         $kept  What lasts: the last index read.
	 * @param callable|null $log   Called with a message and a level.
	 */
	public function __construct( $base, Transport $transport, Store $cache, Store $kept, $log = null ) {
		$this->base      = rtrim( (string) $base, '/' ) . '/';
		$this->transport = $transport;
		$this->cache     = $cache;
		$this->kept      = $kept;
		$this->log       = $log;
	}

	/** The networks with terminals in a country: key => name. */
	public function networks( $country ) {
		$out = array();
		foreach ( $this->entries( $country ) as $entry ) {
			$out[ (string) $entry['key'] ] = (string) $entry['network'];
		}
		return $out;
	}

	/**
	 * Every network in the index: key => array( name, the countries it has
	 * terminals in with their counts ).
	 */
	public function all_networks() {
		$index = $this->index();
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
	public function points( $country, $key ) {
		foreach ( $this->entries( $country ) as $entry ) {
			if ( (string) $entry['key'] !== (string) $key ) {
				continue;
			}
			$file  = (string) $entry['file'];
			$cache = self::LIST_CACHE . md5( $file );
			$list  = $this->cache->get( $cache );
			if ( ! is_array( $list ) ) {
				$list = $this->fetch( $file );
				if ( ! is_array( $list ) ) {
					return array();
				}
				$this->cache->set( $cache, $list, 30 * 86400 );
			}
			return isset( $list['points'] ) && is_array( $list['points'] ) ? $list['points'] : array();
		}
		return array();
	}

	/** The terminals of a network in a country that take these packages. */
	public function fitting( $country, $key, array $packages ) {
		return array_values(
			array_filter(
				$this->points( $country, $key ),
				static function ( $point ) use ( $packages ) {
					return is_array( $point ) && PointLimits::fits( $point, $packages );
				}
			)
		);
	}

	/** One terminal by its id, or null. */
	public function point( $country, $key, $id ) {
		foreach ( $this->points( $country, $key ) as $point ) {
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

	/** Forgets the index read, so the next use reads it again. */
	public function forget() {
		$this->cache->delete( self::INDEX_CACHE );
	}

	private function entries( $country ) {
		$index   = $this->index();
		$country = strtoupper( (string) $country );
		return isset( $index['countries'][ $country ] ) && is_array( $index['countries'][ $country ] ) ? $index['countries'][ $country ] : array();
	}

	private function index() {
		$index = $this->cache->get( self::INDEX_CACHE );
		if ( is_array( $index ) ) {
			return $index;
		}
		$index = $this->fetch( 'index.json' );
		if ( is_array( $index ) ) {
			$this->kept->set( self::INDEX_KEPT, $index, 0 );
		} else {
			$index = $this->kept->get( self::INDEX_KEPT );
			$index = is_array( $index ) ? $index : array();
		}
		// A failed read waits a few minutes before the next try, so a checkout
		// does not wait on unreachable files at every update.
		$this->cache->set( self::INDEX_CACHE, $index, $index ? 3600 : 300 );
		return $index;
	}

	private function fetch( $name ) {
		try {
			$response = $this->transport->request( 'GET', $this->base . ltrim( $name, '/' ), array( 'Accept' => 'application/json' ), null, 10 );
		} catch ( ApiError $e ) {
			$this->log( sprintf( 'Reading the parcel terminal list %s failed: %s', $name, $e->getMessage() ) );
			return null;
		}
		if ( 200 !== (int) $response['status'] ) {
			$this->log( sprintf( 'Reading the parcel terminal list %s failed: HTTP %d', $name, $response['status'] ) );
			return null;
		}
		$data = json_decode( (string) $response['body'], true );
		return is_array( $data ) ? $data : null;
	}

	private function log( $message ) {
		if ( $this->log ) {
			call_user_func( $this->log, $message, 'error' );
		}
	}
}
