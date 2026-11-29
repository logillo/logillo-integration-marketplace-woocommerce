<?php
namespace Logillo\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * The Logillo public API (https://logillo.com/docs), called with the shop's
 * integration key.
 */
final class ApiClient {
	/** @var string */
	private $base;
	/** @var string */
	private $key;

	public function __construct( $base, $key ) {
		$this->base = rtrim( (string) $base, '/' );
		$this->key  = trim( (string) $key );
	}

	public function configured() {
		return '' !== $this->key && '' !== $this->base;
	}

	/** The company the key acts for. */
	public function own_company() {
		$parties = $this->get( '/tenancy/parties', array( 'asMember' => 'true' ) );
		return is_array( $parties ) && isset( $parties[0] ) ? $parties[0] : null;
	}

	/** Creates a price inquiry and returns its id. */
	public function create_pricing( array $request ) {
		$created = $this->post( '/shipments/shipment-pricings', $request );
		return isset( $created['id'] ) ? (string) $created['id'] : '';
	}

	/** Prices an inquiry, waiting up to $timeout seconds for the result. */
	public function price( $pricing_id, $timeout ) {
		return $this->post( '/shipments/shipment-pricings/' . rawurlencode( $pricing_id ) . '/quotes', new \stdClass(), array( 'wait' => 'true' ), $timeout );
	}

	public function quote( $quote_id ) {
		return $this->get( '/shipments/shipment-quotes/' . rawurlencode( $quote_id ) );
	}

	/** Books a quote; the answer is the booking outcome. */
	public function book( array $request ) {
		return $this->post( '/shipments/shipment-bookings', $request, array(), 90 );
	}

	public function latest_status( $booking_id ) {
		return $this->get( '/shipments/shipment-bookings/' . rawurlencode( $booking_id ) . '/statuses/latest' );
	}

	/**
	 * The booking's label document as the API streams it: status 200 with the
	 * document, or 202 while the carrier is still producing it.
	 */
	public function label( $booking_id ) {
		return $this->raw( 'GET', '/shipments/shipment-bookings/' . rawurlencode( $booking_id ) . '/label', array(), null, 120 );
	}

	public function get( $path, array $query = array(), $timeout = 20 ) {
		return $this->json( 'GET', $path, $query, null, $timeout );
	}

	public function post( $path, $body, array $query = array(), $timeout = 30 ) {
		return $this->json( 'POST', $path, $query, $body, $timeout );
	}

	private function json( $method, $path, array $query, $body, $timeout ) {
		$response = $this->raw( $method, $path, $query, $body, $timeout );
		$decoded  = json_decode( $response['body'], true );
		if ( $response['status'] >= 400 ) {
			$error = is_array( $decoded ) && isset( $decoded['error'] ) && is_array( $decoded['error'] ) ? $decoded['error'] : array();
			throw new ApiError(
				isset( $error['code'] ) ? $error['code'] : 'HTTP_' . $response['status'],
				isset( $error['message'] ) ? $error['message'] : sprintf( 'Logillo answered HTTP %d.', $response['status'] ),
				$response['status'],
				! empty( $error['retryable'] ),
				isset( $error['requestId'] ) ? $error['requestId'] : '',
				isset( $error['details'] ) && is_array( $error['details'] ) ? $error['details'] : array()
			);
		}
		if ( ! is_array( $decoded ) ) {
			throw new ApiError( 'BAD_RESPONSE', 'Logillo sent an answer that is not JSON.', $response['status'] );
		}
		return array_key_exists( 'data', $decoded ) ? $decoded['data'] : $decoded;
	}

	private function raw( $method, $path, array $query, $body, $timeout ) {
		if ( ! $this->configured() ) {
			throw new ApiError( 'NOT_CONFIGURED', 'Enter the Logillo API key in WooCommerce → Settings → Shipping → Logillo courier.' );
		}
		$url = $this->base . $path;
		if ( $query ) {
			$url .= '?' . http_build_query( $query );
		}
		$args = array(
			'method'  => $method,
			'timeout' => max( 1, (int) $timeout ),
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->key,
				'Accept'        => 'application/json, application/pdf, */*',
				'User-Agent'    => 'LogilloShipping/' . LOGILLO_SHIPPING_VERSION . ' WooCommerce/' . ( defined( 'WC_VERSION' ) ? WC_VERSION : '?' ),
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			$message   = $response->get_error_message();
			$timed_out = false !== stripos( $message, 'timed out' ) || false !== stripos( $message, 'timeout' );
			throw new ApiError( 'NETWORK', 'Logillo could not be reached: ' . $message, 0, true, '', array(), $timed_out );
		}
		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'headers' => wp_remote_retrieve_headers( $response ),
			'body'    => (string) wp_remote_retrieve_body( $response ),
		);
	}
}
