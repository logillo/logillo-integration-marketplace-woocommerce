<?php
namespace Logillo\Marketplace;

defined( 'ABSPATH' ) || exit;

/**
 * Where a shop platform keeps what the library caches: WordPress
 * transients and options, PrestaShop's configuration or cache.
 */
interface Store {
	/** The value kept under $key, or null when none is (or it expired). */
	public function get( $key );

	/** Keeps $value under $key for $ttl seconds; 0 keeps it until replaced. */
	public function set( $key, $value, $ttl );

	public function delete( $key );
}
