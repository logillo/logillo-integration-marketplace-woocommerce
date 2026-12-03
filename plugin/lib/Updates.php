<?php
namespace Logillo\Marketplace;

defined( 'ABSPATH' ) || exit;

/**
 * The update file a plugin's GitHub release carries (update.json): name,
 * version, package (the release's zip), url, requirements and changelog
 * (version => lines). A plugin reads the newest release's and offers it when
 * it is newer than the one installed.
 */
final class Updates {
	/** The update file when it names an x.y.z version and an https or http package, else null. */
	public static function valid( $manifest ) {
		if ( ! is_array( $manifest ) || empty( $manifest['package'] ) || ! isset( $manifest['version'] ) ) {
			return null;
		}
		if ( ! preg_match( '/^\d+\.\d+\.\d+$/', (string) $manifest['version'] ) || ! preg_match( '#^https?://#', (string) $manifest['package'] ) ) {
			return null;
		}
		return $manifest;
	}

	/** Whether the update file offers a version newer than $installed. */
	public static function newer( $manifest, $installed ) {
		$manifest = self::valid( $manifest );
		return null !== $manifest && version_compare( (string) $manifest['version'], (string) $installed, '>' );
	}

	/** The changelog as HTML, every line escaped. */
	public static function changelog_html( $manifest ) {
		$html = '';
		foreach ( isset( $manifest['changelog'] ) && is_array( $manifest['changelog'] ) ? $manifest['changelog'] : array() as $version => $lines ) {
			$html .= '<h4>' . htmlspecialchars( (string) $version, ENT_QUOTES, 'UTF-8' ) . '</h4><ul>';
			foreach ( (array) $lines as $line ) {
				$html .= '<li>' . htmlspecialchars( (string) $line, ENT_QUOTES, 'UTF-8' ) . '</li>';
			}
			$html .= '</ul>';
		}
		return $html;
	}
}
