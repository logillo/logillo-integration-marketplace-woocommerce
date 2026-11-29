<?php
/**
 * The release facts `make release` needs, from the plugin's own files:
 *   php dev/release.php check      problems that stop a release, exit 1 on any
 *   php dev/release.php manifest   update.json of the version stated
 *   php dev/release.php notes      that version's changelog, for the release
 */

define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/plugin/includes/Release.php';

use Logillo\Shipping\Release;

$plugin   = dirname( __DIR__ ) . '/plugin/';
$main_php = file_get_contents( $plugin . 'logillo-shipping.php' );
$readme   = file_get_contents( $plugin . 'readme.txt' );
$command  = isset( $argv[1] ) ? $argv[1] : '';

if ( 'check' === $command ) {
	$problems = Release::problems( $main_php, $readme );
	foreach ( $problems as $problem ) {
		fwrite( STDERR, "release: {$problem}\n" );
	}
	exit( $problems ? 1 : 0 );
}
if ( 'manifest' === $command ) {
	echo json_encode( Release::manifest( $main_php, $readme ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), "\n";
	exit( 0 );
}
if ( 'notes' === $command ) {
	$version = Release::header( $main_php, 'Version' );
	foreach ( Release::changelog( $readme )[ $version ] as $line ) {
		echo "* {$line}\n";
	}
	exit( 0 );
}
fwrite( STDERR, "usage: php dev/release.php check|manifest|notes\n" );
exit( 2 );
