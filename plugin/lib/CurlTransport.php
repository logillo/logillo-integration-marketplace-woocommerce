<?php
namespace Logillo\Marketplace;

defined( 'ABSPATH' ) || exit;

/**
 * HTTP requests through PHP's curl extension, for platforms without an HTTP
 * client of their own.
 */
final class CurlTransport implements Transport {
	public function request( $method, $url, array $headers, $body, $timeout ) {
		$lines = array();
		foreach ( $headers as $name => $value ) {
			$lines[] = $name . ': ' . $value;
		}
		$received = array();
		$curl     = curl_init( $url );
		curl_setopt_array(
			$curl,
			array(
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_HTTPHEADER     => $lines,
				CURLOPT_TIMEOUT        => max( 1, (int) $timeout ),
				CURLOPT_CONNECTTIMEOUT => min( 10, max( 1, (int) $timeout ) ),
				CURLOPT_FOLLOWLOCATION => true,
				CURLOPT_MAXREDIRS      => 3,
				CURLOPT_HEADERFUNCTION => static function ( $handle, $line ) use ( &$received ) {
					$parts = explode( ':', $line, 2 );
					if ( 2 === count( $parts ) ) {
						$received[ strtolower( trim( $parts[0] ) ) ] = trim( $parts[1] );
					}
					return strlen( $line );
				},
			)
		);
		if ( null !== $body ) {
			curl_setopt( $curl, CURLOPT_POSTFIELDS, (string) $body );
		}
		$answer = curl_exec( $curl );
		if ( false === $answer ) {
			$message   = curl_error( $curl );
			$timed_out = CURLE_OPERATION_TIMEDOUT === curl_errno( $curl );
			curl_close( $curl );
			throw new ApiError( 'NETWORK', 'Logillo could not be reached: ' . $message, 0, true, '', array(), $timed_out );
		}
		$status = (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
		curl_close( $curl );
		return array(
			'status'  => $status,
			'headers' => $received,
			'body'    => (string) $answer,
		);
	}
}
