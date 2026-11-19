<?php
/**
 * A stand-in for the Logillo API, for trying the plugin without booking
 * anything: php -S 0.0.0.0:9099 dev/mock-api.php
 *
 * It answers the calls the plugin makes with placeholder data, and keeps each
 * request so a test can read what the plugin sent: GET /__requests lists them,
 * one JSON line each, and DELETE /__requests forgets them. The key it accepts
 * is "test-key".
 */

$method = $_SERVER['REQUEST_METHOD'];
$path   = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$body   = file_get_contents( 'php://input' );
$auth   = isset( $_SERVER['HTTP_AUTHORIZATION'] ) ? $_SERVER['HTTP_AUTHORIZATION'] : '';
$log    = sys_get_temp_dir() . '/logillo-mock-requests.jsonl';

if ( '/__requests' === $path ) {
	if ( 'DELETE' === $method ) {
		file_put_contents( $log, '' );
		http_response_code( 204 );
		exit;
	}
	header( 'Content-Type: application/x-ndjson' );
	echo is_file( $log ) ? file_get_contents( $log ) : '';
	exit;
}

file_put_contents(
	$log,
	json_encode( array( 'method' => $method, 'uri' => $_SERVER['REQUEST_URI'], 'body' => json_decode( $body, true ) ) ) . "\n",
	FILE_APPEND
);

function answer( $status, $payload ) {
	http_response_code( $status );
	header( 'Content-Type: application/json' );
	echo json_encode( $payload );
	exit;
}

if ( 'Bearer test-key' !== $auth ) {
	answer( 401, array( 'error' => array( 'kind' => 'unauthorized', 'code' => 'UNAUTHORIZED', 'message' => 'The API key is not valid.' ) ) );
}

$prefix = '/api/v1';
$route  = substr( $path, strlen( $prefix ) );
$now    = time();

function quote( $id, $price, $tier, $tier_name, $service, $min, $max, $mode ) {
	return array(
		'id'                 => $id,
		'quoteReference'     => 'QUO-TEST-' . strtoupper( substr( $id, -4 ) ),
		'carrierServiceName' => $service,
		'carrierServiceId'   => 'svc-' . $tier,
		'serviceTier'        => array( 'code' => $tier, 'name' => $tier_name ),
		'sellPrice'          => $price,
		'currency'           => 'EUR',
		'pickupMode'         => $mode,
		'transitTimeMin'     => $min,
		'transitTimeMax'     => $max,
		'transitTimeUnit'    => 'business_days',
		'validFrom'          => gmdate( 'c' ),
		'validUntil'         => gmdate( 'c', time() + 86400 ),
	);
}

if ( 'GET' === $method && '/tenancy/parties' === $route ) {
	answer( 200, array( 'data' => array( array( 'id' => '01900000-0000-7000-8000-00000000c0de', 'legalEntity' => array( 'name' => 'Example Shop OÜ' ) ) ) ) );
}
if ( 'POST' === $method && '/shipments/shipment-pricings' === $route ) {
	$request = json_decode( $body, true );
	if ( empty( $request['packages'] ) || empty( $request['deliveryPostalCode'] ) ) {
		answer( 422, array( 'error' => array( 'kind' => 'validation', 'code' => 'VALIDATION_FAILED', 'message' => 'The request is not valid.', 'details' => array( array( 'field' => 'packages', 'reason' => 'Required.' ) ) ) ) );
	}
	// Every search is a pricing of its own with quotes of its own: ids end
	// in "aa" for the pricing and e1–e4 for its quotes.
	$counter = sys_get_temp_dir() . '/logillo-mock-pricings';
	$number  = (int) ( is_file( $counter ) ? file_get_contents( $counter ) : 0 ) + 1;
	file_put_contents( $counter, (string) $number );
	answer( 201, array( 'data' => array( 'id' => sprintf( '01900000-0000-7000-8000-%010xaa', $number ) ) ) );
}
if ( 'POST' === $method && preg_match( '#^/shipments/shipment-pricings/([^/]+)/quotes$#', $route, $m ) ) {
	$base = substr( $m[1], 0, -2 );
	answer(
		200,
		array(
			'data' => array(
				'shipmentPricingId' => $m[1],
				'status'            => 'completed',
				'quotes'            => array(
					quote( $base . 'e1', 649, 'economy', 'Economy', 'Example Parcel Economy', 2, 4, 'drop_off' ),
					quote( $base . 'e2', 789, 'standard', 'Standard', 'Example Courier Standard', 1, 2, 'on_demand' ),
					quote( $base . 'e3', 1890, 'express', 'Express', 'Example Express', 1, 1, 'on_demand' ),
					quote( $base . 'e4', 990, 'standard', 'Standard', 'Example Courier Plus', 1, 2, 'on_demand' ),
				),
				'errors'            => array(),
			),
		)
	);
}
if ( 'POST' === $method && '/shipments/shipment-bookings' === $route ) {
	$request = json_decode( $body, true );
	answer(
		201,
		array(
			'data' => array(
				'operation'     => 'booking',
				'alreadyExisted' => false,
				'success'       => array(
					'shipmentId'              => '01900000-0000-7000-8000-0000000000b1',
					'shipmentBookingId'       => '01900000-0000-7000-8000-0000000000b2',
					'bookingNumber'           => 'BKG-TEST-0001',
					'carrierBookingReference' => '0000TEST',
					'bookingStatus'           => 'confirmed',
					'labelAvailable'          => true,
					'trackingUrl'             => 'https://tracking.example/0000TEST',
					'pickupId'                => ! empty( $request['registerPickup'] ) ? '01900000-0000-7000-8000-0000000000b3' : null,
				),
			),
		)
	);
}
if ( 'GET' === $method && preg_match( '#^/shipments/shipment-bookings/([^/]+)/label$#', $route ) ) {
	header( 'Content-Type: application/pdf' );
	echo "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj 3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 298 420]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
	exit;
}
if ( 'GET' === $method && preg_match( '#^/shipments/shipment-bookings/([^/]+)/statuses/latest$#', $route, $m ) ) {
	if ( '01900000-0000-7000-8000-00000000dead' === $m[1] ) {
		answer( 404, array( 'error' => array( 'kind' => 'not_found', 'code' => 'NOT_FOUND', 'message' => 'Shipment booking not found.' ) ) );
	}
	answer( 200, array( 'data' => array( 'shipmentBookingId' => $m[1], 'status' => 'in_transit', 'statusAt' => gmdate( 'c' ) ) ) );
}

answer( 404, array( 'error' => array( 'kind' => 'not_found', 'code' => 'NOT_FOUND', 'message' => 'No such route in the mock: ' . $method . ' ' . $path ) ) );
