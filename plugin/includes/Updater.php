<?php
namespace Logillo\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Offers WordPress the plugin's newest release from its GitHub releases, so a
 * shop updates from its Plugins screen — or on its own, where the shop turned
 * auto-updates on. WordPress decides when to check and runs the update; this
 * only answers what the newest release is.
 *
 * The plugin header's Update URI names the repository; its newest release
 * carries update.json (Release::manifest) and the zip. A test site's
 * wp-config.php may point LOGILLO_SHIPPING_UPDATE_URL at another update file.
 */
final class Updater {
	const SLUG  = 'logillo-shipping';
	const CACHE = 'logillo_shipping_update';

	public static function register() {
		add_filter( 'update_plugins_github.com', array( self::class, 'offer' ), 10, 3 );
		add_filter( 'plugins_api', array( self::class, 'details' ), 10, 3 );
	}

	/** WordPress's update check for plugins whose Update URI is on GitHub. */
	public static function offer( $update, $plugin_data, $plugin_file ) {
		if ( plugin_basename( LOGILLO_SHIPPING_FILE ) !== $plugin_file ) {
			return $update;
		}
		$offer = Release::offer( self::manifest(), self::SLUG );
		return null === $offer ? $update : $offer;
	}

	/** The "View details" box of the plugin's update. */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! isset( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}
		$manifest = self::manifest();
		$offer    = Release::offer( $manifest, self::SLUG );
		if ( null === $offer ) {
			return $result;
		}
		return (object) array(
			'name'          => (string) ( $manifest['name'] ?? '' ),
			'slug'          => self::SLUG,
			'version'       => $offer['version'],
			'author'        => 'Logillo',
			'homepage'      => $offer['url'] ?? '',
			'requires'      => $offer['requires'] ?? '',
			'requires_php'  => $offer['requires_php'] ?? '',
			'tested'        => $offer['tested'] ?? '',
			'download_link' => $offer['package'],
			'sections'      => array( 'changelog' => Release::changelog_html( $manifest ) ),
		);
	}

	/**
	 * The newest release's update file: read at most every 6 hours, and an
	 * hour after a read that failed. Null while none could be read.
	 */
	private static function manifest() {
		$cached = get_transient( self::CACHE );
		if ( is_array( $cached ) && array_key_exists( 'manifest', $cached ) ) {
			return $cached['manifest'];
		}
		$response = wp_remote_get( self::url(), array( 'timeout' => 10 ) );
		$manifest = null;
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$decoded  = json_decode( wp_remote_retrieve_body( $response ), true );
			$manifest = is_array( $decoded ) ? $decoded : null;
		}
		if ( null === $manifest ) {
			Plugin::log( 'The update file could not be read: ' . self::url(), 'warning' );
		}
		set_transient( self::CACHE, array( 'manifest' => $manifest ), null === $manifest ? HOUR_IN_SECONDS : 6 * HOUR_IN_SECONDS );
		return $manifest;
	}

	private static function url() {
		if ( defined( 'LOGILLO_SHIPPING_UPDATE_URL' ) && '' !== (string) LOGILLO_SHIPPING_UPDATE_URL ) {
			return (string) LOGILLO_SHIPPING_UPDATE_URL;
		}
		$repository = get_file_data( LOGILLO_SHIPPING_FILE, array( 'uri' => 'Update URI' ) )['uri'];
		return rtrim( $repository, '/' ) . '/releases/latest/download/update.json';
	}
}
