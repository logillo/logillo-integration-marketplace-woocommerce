<?php
namespace Logillo\Marketplace;

defined( 'ABSPATH' ) || exit;

/**
 * How a shop platform makes an HTTP request: WordPress through its HTTP API,
 * PrestaShop through curl (CurlTransport).
 */
interface Transport {
	/**
	 * @param string      $method  GET or POST.
	 * @param string      $url     The full address.
	 * @param array       $headers Name => value.
	 * @param string|null $body    The request body, or null.
	 * @param int         $timeout Seconds.
	 * @return array status (int), headers (name => value, lower-case names), body (string).
	 * @throws ApiError NETWORK when no answer came; its timed_out says whether time ran out.
	 */
	public function request( $method, $url, array $headers, $body, $timeout );
}
