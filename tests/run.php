<?php
/**
 * Unit tests for the plugin's WordPress-free core: units, parcels, the
 * collection schedule and the rate book. Run: php tests/run.php
 */

define( 'ABSPATH', __DIR__ . '/' );

$includes = dirname( __DIR__ ) . '/plugin/includes/';
foreach ( array( 'Units', 'Parcels', 'Schedule', 'RateBook', 'PointLimits', 'Release', 'TerminalCheck', 'ContractCheck', 'SyncPlan' ) as $class ) {
	require $includes . $class . '.php';
}

use Logillo\Shipping\ContractCheck;
use Logillo\Shipping\Parcels;
use Logillo\Shipping\PointLimits;
use Logillo\Shipping\RateBook;
use Logillo\Shipping\Release;
use Logillo\Shipping\Schedule;
use Logillo\Shipping\SyncPlan;
use Logillo\Shipping\Units;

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

// Units.
check( 'grams to kilograms', Units::to_kg( 500, 'g' ), 0.5 );
check( 'pounds to kilograms', Units::to_kg( 2, 'lbs' ), 0.90718474 );
check( 'kilograms stay', Units::to_kg( 1.25, 'kg' ), 1.25 );
check( 'metres to centimetres', Units::to_cm( 1.2, 'm' ), 120.0 );
check( 'inches to centimetres', Units::to_cm( 10, 'in' ), 25.4 );
check( 'millimetres to centimetres', Units::to_cm( 155, 'mm' ), 15.5 );

// Parcels.
$rules = array(
	'default_weight'    => 0.5,
	'packaging_weight'  => 0.2,
	'box'               => array( 30, 20, 15 ),
	'max_parcel_weight' => 25,
);
check(
	'the box grows to fit the largest item, goods plus packaging',
	Parcels::pack( array( array( 'quantity' => 2, 'weightKg' => 1.5, 'lengthCm' => 10, 'widthCm' => 40, 'heightCm' => 30 ) ), $rules ),
	array( array( 'code' => 'PACK', 'lengthCm' => 40, 'widthCm' => 30, 'heightCm' => 15, 'weightKg' => 3.2, 'quantity' => 1 ) )
);
check(
	'a product without a weight weighs the default, without sizes takes the box',
	Parcels::pack( array( array( 'quantity' => 3 ) ), $rules ),
	array( array( 'code' => 'PACK', 'lengthCm' => 30, 'widthCm' => 20, 'heightCm' => 15, 'weightKg' => 1.7, 'quantity' => 1 ) )
);
check(
	'goods heavier than the limit split evenly over more boxes',
	Parcels::pack( array( array( 'quantity' => 4, 'weightKg' => 15 ) ), $rules ),
	array( array( 'code' => 'PACK', 'lengthCm' => 30, 'widthCm' => 20, 'heightCm' => 15, 'weightKg' => 20.2, 'quantity' => 3 ) )
);
check( 'nothing to ship is no parcel', Parcels::pack( array( array( 'quantity' => 0, 'weightKg' => 1 ) ), $rules ), array() );
check(
	'sizes are rounded up to whole centimetres',
	Parcels::pack( array( array( 'quantity' => 1, 'weightKg' => 0.3, 'lengthCm' => 35.2, 'widthCm' => 5, 'heightCm' => 5 ) ), $rules )[0]['lengthCm'],
	36
);

// Schedule (2026-11-17 is a Tuesday).
$tallinn = new DateTimeZone( 'Europe/Tallinn' );
$at      = static function ( $moment ) use ( $tallinn ) {
	return new DateTimeImmutable( $moment, $tallinn );
};
check( 'before the cut-off: today', Schedule::collection_date( $at( '2026-11-17 10:00' ), '14:00', 0 )->format( 'Y-m-d' ), '2026-11-17' );
check( 'at the cut-off: the next working day', Schedule::collection_date( $at( '2026-11-17 14:00' ), '14:00', 0 )->format( 'Y-m-d' ), '2026-11-18' );
check( 'Friday after the cut-off: Monday', Schedule::collection_date( $at( '2026-11-20 15:00' ), '14:00', 0 )->format( 'Y-m-d' ), '2026-11-23' );
check( 'Saturday: Monday', Schedule::collection_date( $at( '2026-11-21 09:00' ), '14:00', 0 )->format( 'Y-m-d' ), '2026-11-23' );
check( 'a day to prepare: the next working day', Schedule::collection_date( $at( '2026-11-17 10:00' ), '14:00', 1 )->format( 'Y-m-d' ), '2026-11-18' );
check( 'two days to prepare from Thursday: Monday', Schedule::collection_date( $at( '2026-11-19 10:00' ), '14:00', 2 )->format( 'Y-m-d' ), '2026-11-23' );
list( $ready, $close ) = Schedule::window( $at( '2026-11-18 00:00' ), '09:00', '17:00' );
check( 'the window opens at the ready time', $ready->format( DATE_RFC3339 ), '2026-11-18T09:00:00+02:00' );
check( 'the window closes at the collect-by time', $close->format( DATE_RFC3339 ), '2026-11-18T17:00:00+02:00' );
list( , $short ) = Schedule::window( $at( '2026-11-18 00:00' ), '16:30', '16:00' );
check( 'a window closing before it opens lasts an hour', $short->format( 'H:i' ), '17:30' );

// Rate book.
$quotes = array(
	array( 'id' => 'eco-a', 'sellPrice' => 700, 'currency' => 'EUR', 'serviceTier' => array( 'code' => 'economy' ) ),
	array( 'id' => 'std', 'sellPrice' => 900, 'currency' => 'EUR', 'serviceTier' => array( 'code' => 'standard' ), 'carrierServiceId' => 'svc-std' ),
	array( 'id' => 'eco-b', 'sellPrice' => 500, 'currency' => 'EUR', 'serviceTier' => array( 'code' => 'economy' ), 'carrierServiceId' => 'svc-eco' ),
	array( 'id' => 'exp', 'sellPrice' => 1500, 'currency' => 'EUR', 'serviceTier' => array( 'code' => 'express' ) ),
	array( 'id' => 'none', 'sellPrice' => 800, 'currency' => 'EUR' ),
	array( 'id' => 'pln', 'sellPrice' => 100, 'currency' => 'PLN', 'serviceTier' => array( 'code' => 'economy' ) ),
	array( 'id' => 'unpriced', 'currency' => 'EUR' ),
);
$ids = static function ( array $chosen ) {
	return array_map(
		static function ( $quote ) {
			return $quote['id'];
		},
		$chosen
	);
};
check( 'tiers: the cheapest of each, cheapest first, in the shop currency', $ids( RateBook::select( $quotes, 'tiers', 'EUR' ) ), array( 'eco-b', 'none', 'std', 'exp' ) );
check( 'cheapest: one', $ids( RateBook::select( $quotes, 'cheapest', 'eur' ) ), array( 'eco-b' ) );
check( 'all: every priced quote in the shop currency', $ids( RateBook::select( $quotes, 'all', 'EUR' ) ), array( 'eco-b', 'eco-a', 'none', 'std', 'exp' ) );
check( 'no quote in the shop currency: none', RateBook::select( $quotes, 'tiers', 'SEK' ), array() );
check( 'markup percent and fixed', RateBook::shopper_cost( 789, 10, 0.5, 0 ), 9.18 );
check( 'rounded up to 0.50', RateBook::shopper_cost( 789, 10, 0.5, 0.5 ), 9.5 );
check( 'rounded up to whole', RateBook::shopper_cost( 789, 0, 0, 1 ), 8.0 );
check( 'a whole amount stays', RateBook::shopper_cost( 800, 0, 0, 1 ), 8.0 );
check( 'replacement: the same service', RateBook::replacement( $quotes, 'svc-std', 'economy', 'EUR' )['id'], 'std' );
check( 'replacement: else the cheapest of the same tier', RateBook::replacement( $quotes, 'svc-gone', 'express', 'EUR' )['id'], 'exp' );
check( 'replacement: else the cheapest', RateBook::replacement( $quotes, '', '', 'EUR' )['id'], 'eco-b' );
check( 'replacement: another currency when the shop currency has none', RateBook::replacement( $quotes, '', '', 'SEK' )['id'], 'pln' );
check( 'replacement: nothing priced', RateBook::replacement( array(), '', '', 'EUR' ), null );

// Parcel terminal limits.
$locker = array( 'maxPackages' => 1, 'maxWeightKg' => 30, 'maxLengthCm' => 36, 'maxWidthCm' => 60, 'maxHeightCm' => 64 );
$box    = static function ( $quantity, $kg, $l, $w, $h ) {
	return array( array( 'quantity' => $quantity, 'weightKg' => $kg, 'lengthCm' => $l, 'widthCm' => $w, 'heightCm' => $h ) );
};
check( 'a box within the compartment fits', PointLimits::fits( $locker, $box( 1, 5, 30, 20, 15 ) ), true );
check( 'the stated sides are a compartment whichever is length', PointLimits::fits( $locker, $box( 1, 5, 62, 58, 30 ) ), true );
check( 'a side over its rank does not fit', PointLimits::fits( $locker, $box( 1, 5, 70, 20, 15 ) ), false );
check( 'too heavy does not fit', PointLimits::fits( $locker, $box( 1, 31, 30, 20, 15 ) ), false );
check( 'too many packages do not fit', PointLimits::fits( $locker, $box( 2, 5, 30, 20, 15 ) ), false );
check( 'a terminal stating no limits takes anything', PointLimits::fits( array(), $box( 5, 80, 200, 100, 100 ) ), true );
check( 'two stated sides are read as length and width', PointLimits::fits( array( 'maxLengthCm' => 40, 'maxWidthCm' => 30 ), $box( 1, 1, 35, 31, 10 ) ), false );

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

// What a parcel terminal option keeps of the contract checks, per country.
$now       = 1800000000;
$available = array( 'status' => 'available', 'at' => $now - 100, 'tried' => $now - 100, 'failed' => false );
check( 'delivers only on an answer that it does', array( ContractCheck::offered( $available ), ContractCheck::offered( array( 'status' => 'unavailable' ) ), ContractCheck::offered( null ) ), array( true, false, false ) );
$failed = ContractCheck::after( $available, array( 'status' => 'unavailable', 'error' => true ), $now );
check( 'a try that cannot reach Logillo keeps the last answer', array( $failed['status'], $failed['at'], $failed['failed'] ), array( 'available', $now - 100, true ) );
check( 'an answer replaces the record', ContractCheck::after( $available, array( 'status' => 'unavailable' ), $now ), array( 'status' => 'unavailable', 'at' => $now, 'tried' => $now, 'failed' => false ) );
check(
	'a 0.2.0 check becomes its country\'s record',
	ContractCheck::records( array( 'status' => 'available', 'country' => 'ee', 'at' => 5 ) ),
	array( 'EE' => array( 'status' => 'available', 'at' => 5, 'tried' => 5, 'failed' => false ) )
);
check( 'nothing saved: no records', ContractCheck::records( null ), array() );

// The plan of a network sync.
$zones    = array(
	array( 'id' => 1, 'name' => 'Baltics', 'countries' => array( 'EE', 'LV' ), 'keys' => array( 'lockers-b' ), 'courier' => false ),
	array( 'id' => 2, 'name' => 'Finland', 'countries' => array( 'FI' ), 'keys' => array(), 'courier' => true ),
	array( 'id' => 3, 'name' => 'Rest', 'countries' => array(), 'keys' => array(), 'courier' => false ),
);
$networks = array(
	'EE' => array( 'lockers-a' => 'Lockers A', 'lockers-b' => 'Lockers B' ),
	'LV' => array( 'lockers-a' => 'Lockers A' ),
	'FI' => array(),
);
$tasks = SyncPlan::tasks( $zones, $networks );
check(
	'per zone naming countries: its courier, then each network with the zone countries it has terminals in',
	array_map(
		static function ( $t ) {
			return $t['kind'] . ' ' . $t['zone'] . ' ' . $t['key'] . ' ' . implode( '+', $t['countries'] ) . ' ' . var_export( $t['outcome'], true );
		},
		$tasks
	),
	array( "courier Baltics  EE+LV 'deliver'", 'terminal Baltics lockers-a EE+LV NULL', "terminal Baltics lockers-b EE 'exists'", "courier Finland  FI 'exists'" )
);
check( 'a zone without a courier option gets one first, unchecked', SyncPlan::next( $tasks ), 0 );
$tasks[0]['outcome'] = 'created';
check( 'then the networks; one the zone has an option for is not checked', SyncPlan::next( $tasks ), 1 );
$tasks = array_values( array_slice( $tasks, 1 ) );
$task  = SyncPlan::advance( $tasks[0], SyncPlan::UNAVAILABLE );
check( 'a country without delivery checks the next', array( $task['outcome'], $task['next'] ), array( null, 1 ) );
check( 'the first country that delivers ends it: an option is made', SyncPlan::advance( $task, SyncPlan::AVAILABLE )['outcome'], 'deliver' );
check( 'no country delivers: not delivered', SyncPlan::advance( $task, SyncPlan::UNAVAILABLE )['outcome'], SyncPlan::UNAVAILABLE );
check( 'no answer and no delivery: no answer, to sync again', SyncPlan::advance( SyncPlan::advance( $tasks[0], SyncPlan::NO_ANSWER ), SyncPlan::UNAVAILABLE )['outcome'], SyncPlan::NO_ANSWER );
$tasks[0]['outcome'] = 'created';
check( 'every task ended: nothing next, all done', array( SyncPlan::next( $tasks ), SyncPlan::progress( $tasks ) ), array( null, array( 3, 3 ) ) );

fwrite( STDOUT, sprintf( "%d checks, %d failed\n", $checks, $failures ) );
exit( $failures ? 1 : 0 );
