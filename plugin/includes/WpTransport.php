<?php
namespace Logillo\Shipping;

use Logillo\Marketplace\ApiError;
use Logillo\Marketplace\Transport;

defined( 'ABSPATH' ) || exit;

/**
 * The library's HTTP requests through WordPress's HTTP API.
 */
final class WpTransport implements Transport {
	public function request( $method, $url, array $headers, $body, $timeout ) {
		$args = array(
			'method'  => $method,
			'timeout' => max( 1, (int) $timeout ),
			'headers' => $headers,
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			$message   = $response->get_error_message();
			$timed_out = false !== stripos( $message, 'timed out' ) || false !== stripos( $message, 'timeout' );
			throw new ApiError( 'NETWORK', 'Logillo could not be reached: ' . $message, 0, true, '', array(), $timed_out );
		}
		$received = array();
		// WordPress answers with a case-insensitive dictionary, iterable but no array.
		$headers = wp_remote_retrieve_headers( $response );
		foreach ( is_array( $headers ) || $headers instanceof \Traversable ? $headers : array() as $name => $value ) {
			$received[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}
		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'headers' => $received,
			'body'    => (string) wp_remote_retrieve_body( $response ),
		);
	}
}
