<?php
/**
 * End-to-end check against the mock API (the library's dev/mock-api.php), run inside a
 * WordPress with WooCommerce and this plugin active:
 *   wp eval-file dev/smoke.php
 * Prices a cart through a shipping zone, books an order on the chosen quote,
 * re-prices a stale one, reads its status and label, then removes what it
 * made. Placeholder data only.
 */

use Logillo\Shipping\Booking;
use Logillo\Shipping\Plugin;
use Logillo\Shipping\Settings;
use Logillo\Shipping\ShippingMethod;
use Logillo\Shipping\Tracking;

$failures = 0;
$check    = static function ( $name, $ok, $detail = '' ) use ( &$failures ) {
	if ( ! $ok ) {
		$failures++;
	}
	WP_CLI::log( ( $ok ? 'ok   ' : 'FAIL ' ) . $name . ( '' === $detail ? '' : ' — ' . $detail ) );
};

// Where the mock API listens, as seen from this WordPress.
$mock = getenv( 'LOGILLO_MOCK' ) ? getenv( 'LOGILLO_MOCK' ) : 'http://wordpress:9099';
$shown_regions = Logillo\Shipping\Regions::options();
// The plugin's addresses point at the mock, as a test site's wp-config.php does.
define( 'LOGILLO_SHIPPING_API_BASE', $mock . '/api/v1' );
define( 'LOGILLO_SHIPPING_LISTS_BASE', $mock . '/lists/v1/' );
define( 'LOGILLO_SHIPPING_UPDATE_URL', $mock . '/update.json?offer=1' );
wp_remote_request( $mock . '/__requests', array( 'method' => 'DELETE' ) );
// The mock's terminal lists are cached under the mock's address, apart from
// the site's own (the library's TerminalLists), and removed at the end.
$mock_lists = rtrim( $mock . '/lists/v1/', '/' ) . '/';
$mock_scope = '_' . substr( md5( $mock_lists ), 0, 12 );

$previous = get_option( Settings::OPTION, false );
update_option(
	Settings::OPTION,
	array(
		'api_key'             => 'test-key',
		'region'              => 'dev',
		'pickup_company'      => 'Example Shop OÜ',
		'pickup_contact_name' => 'Example Person',
		'pickup_phone'        => '+3725xxxxxxx',
		'pickup_email'        => 'warehouse@example.com',
		'pickup_street1'      => 'Näidise 1',
		'pickup_city'         => 'Tallinn',
		'pickup_postcode'     => '10111',
		'pickup_country'      => 'EE',
	)
);
Logillo\Shipping\SettingsPage::connect();
$settings = Settings::get();
$check( 'the key connects and names its company', 'Example Shop OÜ' === $settings['party_name'], $settings['party_name'] );
// Development is listed only where wp-config.php sets the test-site switch;
// elsewhere a saved "dev" falls back to the default region.
$dev_site = defined( 'LOGILLO_SHIPPING_DEV' ) && LOGILLO_SHIPPING_DEV;
$check( 'shops see only the real regions; Development needs the test-site switch', ( $dev_site ? array( 'eu-north', 'dev' ) : array( 'eu-north' ) ) === array_keys( $shown_regions ), implode( ', ', array_keys( $shown_regions ) ) );
$check( 'a region not listed falls back to the default, and the addresses come with it', ( $dev_site ? 'dev' : 'eu-north' ) === $settings['region'] && $mock . '/api/v1' === $settings['api_base'] && $mock . '/lists/v1/' === $settings['lists_base'], $settings['region'] );

// The shop-wide settings are their own section, Shipping → Logillo, not the courier's.
require_once WC()->plugin_path() . '/includes/admin/class-wc-admin-settings.php';
$sections = apply_filters( 'woocommerce_get_sections_shipping', array() );
$check( 'Shipping has a Logillo section, and the courier no tab of its own', 'Logillo' === ( $sections[ Logillo\Shipping\SettingsPage::SECTION ] ?? '' ) && ! ( new Logillo\Shipping\ShippingMethod() )->has_settings(), wp_json_encode( $sections ) );
$fields = apply_filters( 'woocommerce_get_settings_shipping', array(), Logillo\Shipping\SettingsPage::SECTION );
$posted = array();
foreach ( $fields as $field ) {
	if ( preg_match( '/^' . preg_quote( Settings::OPTION, '/' ) . '\[(\w+)\]$/', $field['id'] ?? '', $m ) ) {
		$posted[ $m[1] ] = (string) $settings[ $m[1] ];
	}
}
$posted['pickup_city'] = 'Tartu';
WC_Admin_Settings::save_fields( $fields, array( Settings::OPTION => $posted ) );
$after_save = get_option( Settings::OPTION );
$check( 'saving the section changes its fields and keeps the connection and the key', 'Tartu' === $after_save['pickup_city'] && $settings['party_id'] === $after_save['party_id'] && 'test-key' === $after_save['api_key'] && ! isset( $after_save['logillo_test'] ), wp_json_encode( array_diff_key( $after_save, array( 'api_key' => 1 ) ) ) );
Settings::update( array( 'pickup_city' => $settings['pickup_city'] ) );

// A value that breaks its rule is not saved; the rest is.
$bad = array( 'pickup_phone' => 'call me', 'pickup_to' => '08:00', 'pickup_city' => 'Tartu' ) + $posted;
WC_Admin_Settings::save_fields( $fields, array( Settings::OPTION => $bad ) );
$after_bad = get_option( Settings::OPTION );
$check( 'a phone that is none and a collect-by before ready-from are not saved; the rest is', $settings['pickup_phone'] === $after_bad['pickup_phone'] && $settings['pickup_to'] === $after_bad['pickup_to'] && 'Tartu' === $after_bad['pickup_city'], wp_json_encode( array( $after_bad['pickup_phone'], $after_bad['pickup_to'], $after_bad['pickup_city'] ) ) );
Settings::update( array( 'pickup_city' => $settings['pickup_city'] ) );

// Until the collection address is complete, Logillo is not offered and orders do not book.
Settings::update( array( 'pickup_contact_name' => '' ) );
$check( 'a blank contact person leaves the setup unfinished, and says so', ! Logillo\Shipping\Setup::ready() && 1 === count( Logillo\Shipping\Setup::todo() ) && false !== strpos( Logillo\Shipping\Setup::todo()[0], 'Contact person' ) );
Settings::update( array( 'pickup_contact_name' => $settings['pickup_contact_name'] ) );
$check( 'the full collection address finishes the setup', Logillo\Shipping\Setup::ready() );

$product = new WC_Product_Simple();
$product->set_name( 'Logillo smoke test mug' );
$product->set_regular_price( '12.00' );
$product->set_weight( '0.4' );
$product->set_length( '12' );
$product->set_width( '10' );
$product->set_height( '10' );
$product->save();

$zone = new WC_Shipping_Zone();
$zone->set_zone_name( 'Logillo smoke test' );
$zone->add_location( 'EE', 'country' );
$zone->save();
$instance_id = $zone->add_shipping_method( Plugin::METHOD_ID );
update_option( 'woocommerce_logillo_' . $instance_id . '_settings', array( 'title' => 'Delivery', 'display' => 'tiers', 'markup_percent' => '10', 'markup_fixed' => '0', 'round_to' => '0.1', 'free_from' => '', 'fallback_cost' => '', 'tax_status' => 'taxable' ) );

$package = array(
	'contents'      => array( array( 'data' => $product, 'quantity' => 2, 'line_total' => 24 ) ),
	'contents_cost' => 24,
	'cart_subtotal' => 24,
	'destination'   => array( 'country' => 'EE', 'state' => '', 'postcode' => '50101', 'city' => 'Tartu', 'address_1' => 'Näidise 2', 'address_2' => '' ),
);
$method = new ShippingMethod( $instance_id );
$method->calculate_shipping( $package );
$rates  = array_values( $method->rates );
$labels = array_map(
	static function ( $rate ) {
		return $rate->get_label() . ' = ' . $rate->get_cost();
	},
	$rates
);
$check( 'checkout offers the cheapest of each speed', 3 === count( $rates ), implode( ' | ', $labels ) );
$check( 'the standard price carries the markup, rounded up', isset( $rates[1] ) && '8.7' === (string) $rates[1]->get_cost(), isset( $rates[1] ) ? $rates[1]->get_cost() : '' );

$chosen = null;
foreach ( $rates as $rate ) {
	$meta = $rate->get_meta_data();
	if ( isset( $meta['_logillo_tier'] ) && 'standard' === $meta['_logillo_tier'] ) {
		$chosen = $rate;
	}
}

$make_order = static function () use ( $product, $chosen, $instance_id ) {
	$order = wc_create_order();
	$order->add_product( $product, 2 );
	$address = array(
		'first_name' => 'Example',
		'last_name'  => 'Customer',
		'address_1'  => 'Näidise 2',
		'city'       => 'Tartu',
		'postcode'   => '50101',
		'country'    => 'EE',
		'phone'      => '+3725xxxxxxx',
	);
	$order->set_address( $address, 'shipping' );
	$order->set_address( $address + array( 'email' => 'customer@example.com' ), 'billing' );
	$line = new WC_Order_Item_Shipping();
	$line->set_method_title( $chosen->get_label() );
	$line->set_method_id( Plugin::METHOD_ID );
	$line->set_instance_id( $instance_id );
	$line->set_total( $chosen->get_cost() );
	foreach ( $chosen->get_meta_data() as $key => $value ) {
		$line->add_meta_data( $key, $value, true );
	}
	$order->add_item( $line );
	$order->calculate_totals();
	$order->save();
	return $order;
};

$order   = $make_order();
$booked  = Booking::book( $order );
$order   = wc_get_order( $order->get_id() );
$check( 'the order books on the chosen quote', 'BKG-TEST-0001' === ( isset( $booked['bookingNumber'] ) ? $booked['bookingNumber'] : '' ) );
$check( 'the order keeps the booking', '01900000-0000-7000-8000-0000000000b2' === $order->get_meta( Booking::BOOKING_ID ) && 'https://tracking.example/0000TEST' === $order->get_meta( Booking::TRACKING_URL ) );
$check( 'booking an order again returns its booking', 'BKG-TEST-0001' === Booking::book( $order )['bookingNumber'] );
$check( 'the status is read', 'in_transit' === Tracking::refresh( $order ), (string) wc_get_order( $order->get_id() )->get_meta( Booking::STATUS ) );
$label = Plugin::api()->label( $order->get_meta( Booking::BOOKING_ID ) );
$check( 'the label downloads', 200 === $label['status'] && 0 === strpos( $label['body'], '%PDF' ), $label['status'] . ' ' . $label['headers']['content-type'] );

$repriced = static function ( WC_Order $made ) {
	foreach ( wc_get_order_notes( array( 'order_id' => $made->get_id() ) ) as $note ) {
		if ( false !== strpos( $note->content, 'priced the order again' ) ) {
			return true;
		}
	}
	return false;
};

// A second order carrying the quote the first one booked is priced again:
// a quote is booked once.
$twin = $make_order();
Booking::book( $twin );
$check( 'a quote another order booked is priced again', $repriced( $twin ) );

// A quote whose collection date has passed is priced again, same service.
$stale = $make_order();
foreach ( $stale->get_shipping_methods() as $line ) {
	$line->update_meta_data( '_logillo_pickup_date', '2020-01-01' );
	$line->save();
}
$stale = wc_get_order( $stale->get_id() );
Booking::book( $stale );
$check( 'a stale quote is priced again before booking', $repriced( $stale ) );

// What the plugin sent: one booking per order, the repeated call sent none.
$sent = array();
foreach ( preg_split( '/\n/', (string) wp_remote_retrieve_body( wp_remote_get( $mock . '/__requests' ) ), -1, PREG_SPLIT_NO_EMPTY ) as $row ) {
	$entry = json_decode( $row, true );
	if ( 'POST' === $entry['method'] && false !== strpos( $entry['uri'], '/shipment-bookings' ) ) {
		$sent[] = $entry['body'];
	}
}
list( $first, $second, $third ) = array_pad( $sent, 3, array() );
$field = static function ( array $body, $key ) {
	return isset( $body[ $key ] ) ? (string) $body[ $key ] : '';
};
$check( 'three orders send three bookings', 3 === count( $sent ), count( $sent ) . ' sent' );
$check( 'the booking names the quote and the order, keyed by the order', $chosen->get_meta_data()['_logillo_quote_id'] === $field( $first, 'shipmentQuoteId' ) && $order->get_order_key() === $field( $first, 'idempotencyKey' ) && (string) $order->get_order_number() === $field( $first, 'reference' ), wp_json_encode( $first ) );
$check( 'an on-demand service orders the courier with a window', ! empty( $first['registerPickup'] ) && '' !== $field( $first, 'pickupReadyAt' ) && '' !== $field( $first, 'pickupCloseAt' ), $field( $first, 'pickupReadyAt' ) . ' – ' . $field( $first, 'pickupCloseAt' ) );
$quotes = array( $field( $first, 'shipmentQuoteId' ), $field( $second, 'shipmentQuoteId' ), $field( $third, 'shipmentQuoteId' ) );
$check( 'each order books a quote of its own', 3 === count( array_unique( array_filter( $quotes ) ) ), implode( ' ', $quotes ) );
$check( 'the orders priced again keep the same service', 'e2' === substr( $quotes[1], -2 ) && 'e2' === substr( $quotes[2], -2 ) );
$check( 'each order books under its own key', $twin->get_order_key() === $field( $second, 'idempotencyKey' ) && $stale->get_order_key() === $field( $third, 'idempotencyKey' ) );
$earliest = Logillo\Shipping\Quoter::collection_date( Settings::get() )->format( 'Y-m-d' );
$check( 'the re-priced courier comes on the next collection date', 0 === strpos( $field( $third, 'pickupReadyAt' ), $earliest ), $earliest . ' / ' . $field( $third, 'pickupReadyAt' ) );

// The hourly status run takes the bookings whose check is due, the longest
// waiting first; a check that fails waits its turn again.
$due = static function ( WC_Order $made ) {
	return (int) wc_get_order( $made->get_id() )->get_meta( Booking::TRACKING_DUE );
};
$check( 'a booking waits an hour for its first status check', abs( $due( $twin ) - ( time() + HOUR_IN_SECONDS ) ) < 120 );
$twin->update_meta_data( Booking::TRACKING_DUE, time() - 60 );
$twin->save();
$stale->update_meta_data( Booking::TRACKING_DUE, time() - 120 );
$stale->update_meta_data( Booking::BOOKING_ID, '01900000-0000-7000-8000-00000000dead' ); // unknown to the mock
$stale->save();
Tracking::sync();
$check( 'the hourly run checks the bookings that are due', 'in_transit' === wc_get_order( $twin->get_id() )->get_meta( Booking::STATUS ) && $due( $twin ) > time() );
$check( 'a check that fails waits its turn again', $due( $stale ) > time() );

// The bookings' own price searches stay out of the checkout's cache.
$again = new ShippingMethod( $instance_id );
$again->calculate_shipping( $package );
$shown = array();
foreach ( $again->rates as $rate ) {
	$shown[] = $rate->get_meta_data()['_logillo_quote_id'];
}
$check( "checkout keeps showing its own search's quotes", in_array( $chosen->get_meta_data()['_logillo_quote_id'], $shown, true ) && ! array_intersect( array_slice( $quotes, 1 ), $shown ) );

// ---- Parcel terminals ---------------------------------------------------------
$sent_since = static function ( $mark ) use ( $mock ) {
	$rows = preg_split( '/\n/', (string) wp_remote_retrieve_body( wp_remote_get( $mock . '/__requests' ) ), -1, PREG_SPLIT_NO_EMPTY );
	return array_map(
		static function ( $row ) {
			return json_decode( $row, true );
		},
		array_slice( $rows, $mark )
	);
};
$mark = count( $sent_since( 0 ) );

$terminal_id     = $zone->add_shipping_method( Logillo\Shipping\TerminalMethod::ID );
$terminal_option = 'woocommerce_' . Logillo\Shipping\TerminalMethod::ID . '_' . $terminal_id . '_settings';
$terminal_set    = array( 'title' => 'Example parcel terminal', 'network' => 'example-lockers', 'cost' => '2.50', 'free_from' => '', 'tax_status' => 'taxable' );
update_option( $terminal_option, $terminal_set );
$terminal = new Logillo\Shipping\TerminalMethod( $terminal_id );
$terminal->calculate_shipping( $package );
$t_rates = array_values( $terminal->rates );
$check( 'a parcel terminal method offers its own price', 1 === count( $t_rates ) && '2.5' === (string) $t_rates[0]->get_cost() && 'example-lockers' === $t_rates[0]->get_meta_data()['_logillo_network'] && 'EE' === $t_rates[0]->get_meta_data()['_logillo_country'], isset( $t_rates[0] ) ? $t_rates[0]->get_label() . ' = ' . $t_rates[0]->get_cost() : 'no rate' );
$check( "the network's list is read from the published files", array( 'example-lockers' => 'Example Lockers', 'unserved-lockers' => 'Unserved Lockers' ) === Logillo\Shipping\Terminals::networks( 'EE' ) );

// ---- Network sync -------------------------------------------------------------
// The site's own zones and sync are put back at the end.
$sync_before = get_option( Logillo\Shipping\NetworkSync::STATE, false );
$sync_zone   = new WC_Shipping_Zone();
$sync_zone->set_zone_name( 'Logillo smoke sync' );
$sync_zone->add_location( 'EE', 'country' );
$sync_zone->save();
// A sync covers every zone of the site: options it makes in the site's own
// zones are removed again.
$smoke_zones = array( $zone->get_id(), $sync_zone->get_id() );
$run_sync    = static function () use ( &$smoke_zones ) {
	for ( $i = 0; $i < 50 && 'running' === ( Logillo\Shipping\NetworkSync::state()['status'] ?? '' ); $i++ ) {
		Logillo\Shipping\NetworkSync::step();
	}
	$state = Logillo\Shipping\NetworkSync::state();
	foreach ( $state['tasks'] as $task ) {
		if ( 'created' === $task['outcome'] && ! in_array( $task['zone_id'], $smoke_zones, true ) ) {
			( new WC_Shipping_Zone( $task['zone_id'] ) )->delete_shipping_method( $task['instance_id'] );
			delete_option( 'woocommerce_' . ( 'courier' === $task['kind'] ? Logillo\Shipping\Plugin::METHOD_ID : Logillo\Shipping\TerminalMethod::ID ) . '_' . $task['instance_id'] . '_settings' );
		}
	}
	return $state;
};
$outcome = static function ( $state, $zone_id, $key ) {
	foreach ( $state['tasks'] as $task ) {
		if ( (int) $zone_id === $task['zone_id'] && $key === $task['key'] && ( '' === $key ) === ( 'courier' === $task['kind'] ) ) {
			return $task;
		}
	}
	return null;
};
$terminal_methods = static function ( $zone_id ) {
	$found = array();
	foreach ( ( new WC_Shipping_Zone( $zone_id ) )->get_shipping_methods( false ) as $method ) {
		if ( $method instanceof Logillo\Shipping\TerminalMethod ) {
			$found[] = $method;
		}
	}
	return $found;
};
Settings::update( array( 'terminal_default_price' => '3.40' ) );

// A key for another company starts the first sync on saving the settings.
global $current_section;
$current_section = Logillo\Shipping\SettingsPage::SECTION;
Settings::update( array( 'party_id' => '' ) );
delete_option( Logillo\Shipping\NetworkSync::STATE );
Logillo\Shipping\SettingsPage::saved();
$check( 'saving a key of another company starts a sync', 'running' === ( Logillo\Shipping\NetworkSync::state()['status'] ?? '' ) );
$state = $run_sync();
$made  = $outcome( $state, $sync_zone->get_id(), 'example-lockers' );
$check( 'the sync ends', 'done' === $state['status'] && $state['finished'] > 0 );
$check( 'a network the contract delivers to gets an option in the zone', $made && 'created' === $made['outcome'], wp_json_encode( $made ) );
$added = $terminal_methods( $sync_zone->get_id() );
$check(
	'the option is named after the network, at the default price, switched off',
	1 === count( $added ) && 'Example Lockers parcel terminal' === $added[0]->get_option( 'title' ) && '3.40' === $added[0]->get_option( 'cost' ) && 'example-lockers' === $added[0]->get_option( 'network' ) && ! $added[0]->is_enabled(),
	isset( $added[0] ) ? $added[0]->get_option( 'title' ) . ' ' . $added[0]->get_option( 'cost' ) . ' ' . $added[0]->enabled : 'none'
);
$check( 'a switched-off option offers nothing at checkout', ! in_array( $added[0]->get_instance_id(), array_map( static function ( $m ) { return $m->get_instance_id(); }, ( new WC_Shipping_Zone( $sync_zone->get_id() ) )->get_shipping_methods( true ) ), true ) );
$check( "the option's settings say the contract delivers", 'available' === ( get_option( 'woocommerce_logillo_terminal_' . $added[0]->get_instance_id() . '_settings' )['contract']['EE']['status'] ?? '' ) );
$check( 'a network the contract does not deliver to gets none, and is reported', 'unavailable' === ( $outcome( $state, $sync_zone->get_id(), 'unserved-lockers' )['outcome'] ?? '' ) );
$couriers = static function ( $zone_id ) {
	$found = array();
	foreach ( ( new WC_Shipping_Zone( $zone_id ) )->get_shipping_methods( false ) as $method ) {
		if ( $method instanceof Logillo\Shipping\ShippingMethod ) {
			$found[] = $method;
		}
	}
	return $found;
};
$courier = $couriers( $sync_zone->get_id() );
$check( 'a zone without a courier option gets one', 'created' === ( $outcome( $state, $sync_zone->get_id(), '' )['outcome'] ?? '' ) && 1 === count( $courier ) );
$check(
	'the courier option is "Courier" at the live price, the cheapest of each speed, no markup or fallback, switched off',
	isset( $courier[0] ) && 'Courier' === $courier[0]->get_option( 'title' ) && 'live' === $courier[0]->get_option( 'price_mode' ) && 'tiers' === $courier[0]->get_option( 'display' ) && '0' === (string) $courier[0]->get_option( 'markup_percent' ) && '' === (string) $courier[0]->get_option( 'fallback_cost' ) && ! $courier[0]->is_enabled(),
	isset( $courier[0] ) ? wp_json_encode( array( $courier[0]->get_option( 'title' ), $courier[0]->get_option( 'price_mode' ), $courier[0]->get_option( 'display' ), $courier[0]->enabled ) ) : 'none'
);
$check( "a zone's own courier option is left as it is", 'exists' === ( $outcome( $state, $zone->get_id(), '' )['outcome'] ?? '' ) && 1 === count( $couriers( $zone->get_id() ) ) );
$check( "a zone's own option is left as it is", 'exists' === ( $outcome( $state, $zone->get_id(), 'example-lockers' )['outcome'] ?? '' ) && '2.50' === get_option( $terminal_option )['cost'] && 'Example parcel terminal' === get_option( $terminal_option )['title'] );

// Pressed again: nothing is added twice, nothing switched.
update_option( 'woocommerce_logillo_terminal_' . $added[0]->get_instance_id() . '_settings', array_merge( get_option( 'woocommerce_logillo_terminal_' . $added[0]->get_instance_id() . '_settings' ), array( 'cost' => '4.10' ) ) );
Logillo\Shipping\NetworkSync::start();
$state = $run_sync();
$again = $terminal_methods( $sync_zone->get_id() );
$check( 'syncing again adds no second courier', 'exists' === ( $outcome( $state, $sync_zone->get_id(), '' )['outcome'] ?? '' ) && 1 === count( $couriers( $sync_zone->get_id() ) ) );
$check( 'syncing again adds nothing twice and changes nothing', 'exists' === ( $outcome( $state, $sync_zone->get_id(), 'example-lockers' )['outcome'] ?? '' ) && 1 === count( $again ) && '4.10' === $again[0]->get_option( 'cost' ) && ! $again[0]->is_enabled() );

// Logillo unreachable: reported, nothing made.
$second = new WC_Shipping_Zone();
$second->set_zone_name( 'Logillo smoke sync offline' );
$second->add_location( 'EE', 'country' );
$second->save();
$smoke_zones[] = $second->get_id();
Logillo\Shipping\NetworkSync::start();
$offline = static function ( $pre, $args, $url ) {
	return false !== strpos( $url, '/api/v1/' ) ? new WP_Error( 'http_request_failed', 'Logillo unreachable (smoke test)' ) : $pre;
};
add_filter( 'pre_http_request', $offline, 10, 3 );
$state = $run_sync();
remove_filter( 'pre_http_request', $offline, 10 );
$check( 'Logillo unreachable: reported as no answer, no option made', 'no_answer' === ( $outcome( $state, $second->get_id(), 'example-lockers' )['outcome'] ?? '' ) && ! $terminal_methods( $second->get_id() ) );
$second->delete();
$sync_zone->delete();
if ( false === $sync_before ) {
	delete_option( Logillo\Shipping\NetworkSync::STATE );
} else {
	update_option( Logillo\Shipping\NetworkSync::STATE, $sync_before, false );
}

$heavy = new WC_Product_Simple();
$heavy->set_name( 'Logillo smoke test anvil' );
$heavy->set_regular_price( '50.00' );
$heavy->set_weight( '12' );
$heavy->save();
$weighed = static function ( $kg ) use ( $heavy, $package ) {
	$heavy->set_weight( (string) $kg );
	$heavy->save();
	$cart = $package;
	$cart['contents'] = array( array( 'data' => wc_get_product( $heavy->get_id() ), 'quantity' => 1, 'line_total' => 50 ) );
	return $cart;
};
$fitting = static function ( $cart ) {
	return array_map(
		static function ( $point ) {
			return $point['id'];
		},
		Logillo\Shipping\Terminals::fitting( 'EE', 'example-lockers', Logillo\Shipping\Quoter::packages_for_package( $cart, Settings::get() ) )
	);
};
$check( 'a terminal is offered only for parcels within its limits', array( 'pt-tln-1', 'pt-nrv-1' ) === $fitting( $weighed( 12 ) ), implode( ' ', $fitting( $weighed( 12 ) ) ) );
$too_heavy = new Logillo\Shipping\TerminalMethod( $terminal_id );
$too_heavy->calculate_shipping( $weighed( 40 ) );
$check( 'parcels no terminal takes get no terminal option', 0 === count( $too_heavy->rates ) );

$to_place = Logillo\Shipping\Quoter::request_for_default_parcel( Settings::get(), 'place-tln-1' );
$check( 'a delivery to a terminal names its place, not an address', 'place-tln-1' === $to_place['deliveryPickupPointPlaceId'] && ! isset( $to_place['deliveryPostalCode'] ) && false === $to_place['deliveryResidential'] );
$available = Logillo\Marketplace\TerminalCheck::run( Logillo\Shipping\Quoter::search(), $to_place, 'pt-tln-1', 'EUR', 10 );
$check( 'a terminal Logillo delivers to checks available, at its cheapest quote', 'available' === $available['status'] && 't1' === substr( $available['quote']['id'], -2 ), $available['status'] );
$unavailable = Logillo\Marketplace\TerminalCheck::run( Logillo\Shipping\Quoter::search(), Logillo\Shipping\Quoter::request_for_default_parcel( Settings::get(), 'place-none' ), 'pt-nrv-1', 'EUR', 10 );
$check( 'a terminal no service reaches checks unavailable', 'unavailable' === $unavailable['status'] );

$line_order = static function ( $method_id, $instance, array $meta ) use ( $product ) {
	$made = wc_create_order();
	$made->add_product( $product, 1 );
	$address = array( 'first_name' => 'Example', 'last_name' => 'Customer', 'company' => 'Example Company', 'address_1' => 'Näidise 2', 'city' => 'Tartu', 'postcode' => '50101', 'country' => 'EE', 'phone' => '+3725xxxxxxx' );
	$made->set_address( $address, 'shipping' );
	$made->set_address( $address + array( 'email' => 'customer@example.com' ), 'billing' );
	$line = new WC_Order_Item_Shipping();
	$line->set_method_title( 'Example delivery' );
	$line->set_method_id( $method_id );
	$line->set_instance_id( $instance );
	foreach ( $meta as $key => $value ) {
		$line->add_meta_data( $key, $value, true );
	}
	$made->add_item( $line );
	$made->calculate_totals();
	$made->save();
	return $made;
};
$to_terminal = $line_order( Logillo\Shipping\TerminalMethod::ID, $terminal_id, array( '_logillo_point_id' => 'pt-tln-1', '_logillo_place_id' => 'place-tln-1', '_logillo_network' => 'example-lockers' ) );
Booking::book( $to_terminal );
$sent = $sent_since( $mark );
$priced = $booked = array();
foreach ( $sent as $entry ) {
	if ( 'POST' === $entry['method'] && preg_match( '#/shipment-pricings$#', $entry['uri'] ) ) {
		$priced[] = $entry['body'];
	}
	if ( 'POST' === $entry['method'] && false !== strpos( $entry['uri'], '/shipment-bookings' ) ) {
		$booked[] = $entry['body'];
	}
}
$last_priced = end( $priced );
$last_booked = end( $booked );
$check( 'booking a terminal order prices the delivery to its terminal', 'place-tln-1' === $last_priced['deliveryPickupPointPlaceId'] && ! isset( $last_priced['deliveryStreetLine1'] ) );
$check( "booking a terminal order books the cheapest quote for that terminal, to the customer by name", 't1' === substr( $last_booked['shipmentQuoteId'], -2 ) && 'Example Customer' === $last_booked['recipientName'], wp_json_encode( array( $last_booked['shipmentQuoteId'], $last_booked['recipientName'] ) ) );

$unreachable = $line_order( Logillo\Shipping\TerminalMethod::ID, $terminal_id, array( '_logillo_point_id' => 'pt-nrv-1', '_logillo_place_id' => 'place-none', '_logillo_network' => 'example-lockers' ) );
$refused = '';
try {
	Booking::book( $unreachable );
} catch ( RuntimeException $e ) {
	$refused = $e->getMessage();
}
$check( 'a terminal no service reaches is not booked', false !== strpos( $refused, 'no service' ) && ! Booking::is_booked( wc_get_order( $unreachable->get_id() ) ), $refused );

$mark  = count( $sent_since( 0 ) );
$fixed = $line_order( Plugin::METHOD_ID, $instance_id, array( '_logillo_tier' => 'express' ) );
Booking::book( $fixed );
$fixed_booked = array_values(
	array_filter(
		$sent_since( $mark ),
		static function ( $entry ) {
			return 'POST' === $entry['method'] && false !== strpos( $entry['uri'], '/shipment-bookings' );
		}
	)
);
$check( 'a fixed-price courier order books the speed the shop chose', isset( $fixed_booked[0] ) && 'e3' === substr( $fixed_booked[0]['body']['shipmentQuoteId'], -2 ), isset( $fixed_booked[0] ) ? $fixed_booked[0]['body']['shipmentQuoteId'] : 'none' );

// ---- Updates --------------------------------------------------------------
// WordPress's own update check offers the newest release; nothing installs.
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
$plugin_file = plugin_basename( LOGILLO_SHIPPING_FILE );
delete_transient( Logillo\Shipping\Updater::CACHE );
delete_site_transient( 'update_plugins' );
wp_update_plugins();
$updates = get_site_transient( 'update_plugins' );
$offered = isset( $updates->response[ $plugin_file ] ) ? $updates->response[ $plugin_file ] : null;
$check( 'WordPress lists the newer release as an update, with its package', $offered && '9.9.9' === $offered->new_version && false !== strpos( $offered->package, '/v9.9.9/logillo-shipping.zip' ), $offered ? $offered->new_version . ' ' . $offered->package : 'no update listed' );
$check( 'the update is the plugin by its Update URI, not one of the same name elsewhere', $offered && 'https://github.com/logillo/logillo-integration-marketplace-woocommerce' === $offered->id, $offered ? $offered->id : '' );
$details = plugins_api( 'plugin_information', array( 'slug' => 'logillo-shipping' ) );
$check( 'View details shows the release and its changelog, escaped', ! is_wp_error( $details ) && '9.9.9' === $details->version && false !== strpos( $details->sections['changelog'], 'Example change &lt;one&gt;.' ), is_wp_error( $details ) ? $details->get_error_message() : '' );
delete_transient( Logillo\Shipping\Updater::CACHE );
delete_site_transient( 'update_plugins' );

// Leave the site as it was.
foreach ( array( $to_terminal, $unreachable, $fixed ) as $made ) {
	$made->delete( true );
}
$heavy->delete( true );
foreach ( array( $order, $twin, $stale ) as $made ) {
	$made->delete( true );
}
$product->delete( true );
$zone->delete();
if ( false === $previous ) {
	delete_option( Settings::OPTION );
} else {
	update_option( Settings::OPTION, $previous );
}
// The mock's terminal lists go.
delete_transient( Logillo\Marketplace\TerminalLists::INDEX_CACHE . $mock_scope );
delete_option( Logillo\Marketplace\TerminalLists::INDEX_KEPT . $mock_scope );
delete_transient( Logillo\Marketplace\TerminalLists::LIST_CACHE . md5( $mock_lists . 'EE/example-lockers-0123456789ab.json' ) );
delete_transient( Logillo\Marketplace\TerminalLists::LIST_CACHE . md5( $mock_lists . 'EE/unserved-lockers-0123456789ab.json' ) );
WP_CLI::log( $failures ? "{$failures} failed" : 'all passed' );
