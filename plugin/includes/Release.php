<?php
namespace Logillo\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * A release's facts and the update file shops read, from the plugin's own
 * files: the plugin header and readme.txt are where a version is stated.
 * `make release` writes update.json from them; the updater reads it back.
 * Free of WordPress, so it runs in the tests and the release script.
 */
final class Release {
	/** The zip a release carries; its folder inside is the plugin's slug. */
	const PACKAGE = 'logillo-shipping.zip';

	/** A plugin header's field, e.g. "Version", else ''. */
	public static function header( $main_php, $field ) {
		return preg_match( '/^[ \t\/*#@]*' . preg_quote( $field, '/' ) . ':[ \t]*(.+?)[ \t]*$/mi', $main_php, $m ) ? $m[1] : '';
	}

	/** The version the plugin defines as LOGILLO_SHIPPING_VERSION, else ''. */
	public static function defined_version( $main_php ) {
		return preg_match( "/define\(\s*'LOGILLO_SHIPPING_VERSION',\s*'([^']+)'\s*\)/", $main_php, $m ) ? $m[1] : '';
	}

	/** Each version's changelog lines from readme.txt, newest first. */
	public static function changelog( $readme ) {
		$section = strstr( $readme, '== Changelog ==' );
		if ( false === $section ) {
			return array();
		}
		$versions = array();
		$current  = null;
		foreach ( preg_split( '/\R/', substr( $section, strlen( '== Changelog ==' ) ) ) as $line ) {
			if ( preg_match( '/^==[^=]/', $line ) ) {
				break;
			}
			if ( preg_match( '/^=\s*(\S+)\s*=$/', trim( $line ), $m ) ) {
				$current              = $m[1];
				$versions[ $current ] = array();
			} elseif ( null !== $current && preg_match( '/^\*\s+(.+)$/', trim( $line ), $m ) ) {
				$versions[ $current ][] = $m[1];
			}
		}
		return $versions;
	}

	/** Why the files cannot be released as they are; none when they can. */
	public static function problems( $main_php, $readme ) {
		$version   = self::header( $main_php, 'Version' );
		$problems  = array();
		$changelog = self::changelog( $readme );
		if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $version ) ) {
			$problems[] = "the plugin header's Version is not x.y.z: '{$version}'";
		}
		if ( self::defined_version( $main_php ) !== $version ) {
			$problems[] = "LOGILLO_SHIPPING_VERSION is '" . self::defined_version( $main_php ) . "', the header's Version '{$version}'";
		}
		if ( self::header( $readme, 'Stable tag' ) !== $version ) {
			$problems[] = "readme.txt's Stable tag is '" . self::header( $readme, 'Stable tag' ) . "', the header's Version '{$version}'";
		}
		if ( empty( $changelog[ $version ] ) ) {
			$problems[] = "readme.txt's changelog has no entry for {$version}";
		}
		if ( 0 !== strpos( self::header( $main_php, 'Update URI' ), 'https://github.com/' ) ) {
			$problems[] = "the plugin header's Update URI is not a GitHub repository";
		}
		return $problems;
	}

	/** The update file of the release the files state. */
	public static function manifest( $main_php, $readme ) {
		$version = self::header( $main_php, 'Version' );
		return array(
			'name'         => self::header( $main_php, 'Plugin Name' ),
			'version'      => $version,
			'package'      => self::header( $main_php, 'Update URI' ) . '/releases/download/v' . $version . '/' . self::PACKAGE,
			'url'          => self::header( $main_php, 'Plugin URI' ),
			'requires'     => self::header( $main_php, 'Requires at least' ),
			'requires_php' => self::header( $main_php, 'Requires PHP' ),
			'tested'       => self::header( $readme, 'Tested up to' ),
			'changelog'    => self::changelog( $readme ),
		);
	}

	/**
	 * The update WordPress is offered from an update file, else null when
	 * the file names no version or no package.
	 */
	public static function offer( $manifest, $slug ) {
		if ( ! is_array( $manifest ) || ! isset( $manifest['version'], $manifest['package'] )
			|| ! preg_match( '/^\d+\.\d+\.\d+$/', (string) $manifest['version'] )
			|| ! preg_match( '#^https?://#', (string) $manifest['package'] ) ) {
			return null;
		}
		$offer = array(
			'slug'    => $slug,
			'version' => (string) $manifest['version'],
			'package' => (string) $manifest['package'],
		);
		foreach ( array( 'url', 'requires', 'requires_php', 'tested' ) as $field ) {
			if ( isset( $manifest[ $field ] ) && is_string( $manifest[ $field ] ) && '' !== $manifest[ $field ] ) {
				$offer[ $field ] = $manifest[ $field ];
			}
		}
		return $offer;
	}

	/** An update file's changelog as HTML, each version a heading and list. */
	public static function changelog_html( $manifest ) {
		$html = '';
		foreach ( isset( $manifest['changelog'] ) && is_array( $manifest['changelog'] ) ? $manifest['changelog'] : array() as $version => $lines ) {
			$html .= '<h4>' . htmlspecialchars( (string) $version, ENT_QUOTES ) . '</h4><ul>';
			foreach ( (array) $lines as $line ) {
				$html .= '<li>' . htmlspecialchars( (string) $line, ENT_QUOTES ) . '</li>';
			}
			$html .= '</ul>';
		}
		return $html;
	}
}
