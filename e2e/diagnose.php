<?php
/**
 * What the dev suite's shop holds when a test fails, for the workflow's log:
 * the plugin's settings (never the key), setup, the zone's methods, the
 * plugin's log, and the rates a cart to Tallinn gets. Run: wp eval-file.
 */
$settings = Logillo\Shipping\Settings::get();
unset( $settings['api_key'] );
echo "settings: ", wp_json_encode( array_intersect_key( $settings, array_flip( array( 'region', 'party_name', 'party_id', 'debug', 'pickup_city', 'pickup_country', 'terminal_default_price' ) ) ) ), "\n";
echo "setup ready: ", Logillo\Shipping\Setup::ready() ? 'yes' : 'no', '; missing: ', wp_json_encode( Logillo\Shipping\Setup::missing( Logillo\Shipping\Settings::get() ) ), "\n";
foreach ( WC_Shipping_Zones::get_zones() as $zone ) {
	echo "zone {$zone['zone_name']}: ", wp_json_encode( array_map( static function ( $l ) { return $l->code; }, $zone['zone_locations'] ) ), "\n";
	foreach ( $zone['shipping_methods'] as $method ) {
		echo "  method {$method->id}:{$method->instance_id} '{$method->get_title()}' enabled={$method->enabled}\n";
	}
}
$product = wc_get_products( array( 'limit' => 1 ) )[0];
$package = array(
	'contents'      => array( 'x' => array( 'product_id' => $product->get_id(), 'quantity' => 1, 'data' => $product, 'line_total' => 12, 'line_tax' => 0 ) ),
	'contents_cost' => 12,
	'destination'   => array( 'country' => 'EE', 'state' => '', 'postcode' => '10111', 'city' => 'Tallinn', 'address' => 'Example street 5', 'address_2' => '' ),
);
WC()->shipping()->load_shipping_methods( $package );
$zone = WC_Shipping_Zones::get_zone_matching_package( $package );
echo "package zone: ", $zone->get_zone_name(), "\n";
foreach ( $zone->get_shipping_methods( true ) as $method ) {
	try {
		$method->rates = array();
		$method->calculate_shipping( $package );
		echo "  {$method->id}: ", wp_json_encode( array_map( static function ( $r ) { return $r->get_label() . ' ' . $r->get_cost(); }, array_values( $method->rates ) ) ), "\n";
	} catch ( Throwable $e ) {
		echo "  {$method->id}: ", get_class( $e ), ': ', $e->getMessage(), "\n";
	}
}
foreach ( glob( WP_CONTENT_DIR . '/uploads/wc-logs/logillo*' ) ?: array() as $file ) {
	echo "log ", basename( $file ), ":\n", implode( '', array_slice( file( $file ), -40 ) );
}
