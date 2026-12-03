<?php
/**
 * Unit tests for what this plugin keeps of its own: release facts. The
 * shared core is tested in logillo-library-php-marketplace. Run:
 * php tests/run.php
 */

define( 'ABSPATH', __DIR__ . '/' );

require dirname( __DIR__ ) . '/plugin/includes/Release.php';

use Logillo\Shipping\Release;

$failures = 0;
$checks   = 0;

function check( $name, $got, $want ) {
	global $failures, $checks;
	$checks++;
	$same = is_float( $want ) || is_float( $got ) ? abs( (float) $got - (float) $want ) < 0.0001 : $got === $want;
	if ( ! $same ) {
		$failures++;
		fwrite( STDERR, "FAIL {$name}\n  got:  " . var_export( $got, true ) . "\n  want: " . var_export( $want, true ) . "\n" );
	}
}

// Releases: the update file comes from the plugin's own files.
$main_php = file_get_contents( dirname( __DIR__ ) . '/plugin/logillo-shipping.php' );
$readme   = file_get_contents( dirname( __DIR__ ) . '/plugin/readme.txt' );
$version  = Release::header( $main_php, 'Version' );
$manifest = Release::manifest( $main_php, $readme );
check( 'the plugin as it is can be released', Release::problems( $main_php, $readme ), array() );
check( "the header's Version is the version defined", Release::defined_version( $main_php ), $version );
check( 'WC requires at least is not read as Requires at least', Release::header( $main_php, 'Requires at least' ), '6.2' );
check( 'the package is the zip of that exact release', $manifest['package'], "https://github.com/logillo/logillo-integration-marketplace-woocommerce/releases/download/v{$version}/logillo-shipping.zip" );
check( 'the changelog leads with the version released', array_keys( $manifest['changelog'] )[0], $version );
check( 'the changelog ends at the next section', Release::changelog( "== Changelog ==\n= 1.0.0 =\n* One\n\n== Upgrade Notice ==\n* Not a change\n" ), array( '1.0.0' => array( 'One' ) ) );
check(
	'a version stated differently in each place cannot be released',
	count( Release::problems( str_replace( "'LOGILLO_SHIPPING_VERSION', '{$version}'", "'LOGILLO_SHIPPING_VERSION', '9.9.8'", $main_php ), str_replace( "Stable tag: {$version}", 'Stable tag: 9.9.7', $readme ) ) ),
	2
);
check( 'a version without a changelog entry cannot be released', Release::problems( $main_php, str_replace( "= {$version} =", '= 0.0.0 =', $readme ) ), array( "readme.txt's changelog has no entry for {$version}" ) );
check(
	'an update file offers its version, package and requirements',
	Release::offer( $manifest, 'logillo-shipping' ),
	array( 'slug' => 'logillo-shipping', 'version' => $version, 'package' => $manifest['package'], 'url' => 'https://logillo.com/woocommerce', 'requires' => '6.2', 'requires_php' => '7.4', 'tested' => Release::header( $readme, 'Tested up to' ) )
);
check( 'an update file without a package offers nothing', Release::offer( array( 'version' => '1.0.0' ), 'logillo-shipping' ), null );
check( 'an update file with a version not x.y.z offers nothing', Release::offer( array( 'version' => 'latest', 'package' => 'https://example.com/a.zip' ), 'logillo-shipping' ), null );
check( 'a file that is no update file offers nothing', Release::offer( null, 'logillo-shipping' ), null );
check( 'changelog lines are escaped', Release::changelog_html( array( 'changelog' => array( '1.0.0' => array( 'a <b> & "c"' ) ) ) ), '<h4>1.0.0</h4><ul><li>a &lt;b&gt; &amp; &quot;c&quot;</li></ul>' );

fwrite( STDOUT, sprintf( "%d checks, %d failed\n", $checks, $failures ) );
exit( $failures ? 1 : 0 );
