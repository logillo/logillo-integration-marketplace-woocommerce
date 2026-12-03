<?php
namespace Logillo\Marketplace;

defined( 'ABSPATH' ) || exit;

/**
 * Runs a price inquiry with Logillo. A search runs once per inquiry: its
 * final result is kept for half an hour, and a search still running when the
 * shop stopped waiting is rejoined by its id rather than priced again.
 */
final class PriceSearch {
	const RESULT_TTL     = 1800;
	const PENDING_TTL    = 600;
	const FINAL_STATUSES = array( 'completed', 'completed_with_errors', 'failed', 'invalid' );

	/** @var ApiClient */
	private $api;
	/** @var Store */
	private $store;
	/** @var callable|null */
	private $log;
	/** @var bool */
	private $pending = false;

	/**
	 * @param callable|null $log Called with a message and a level (info, error).
	 */
	public function __construct( ApiClient $api, Store $store, $log = null ) {
		$this->api   = $api;
		$this->store = $store;
		$this->log   = $log;
	}

	/**
	 * Prices an inquiry. Returns the quote result with `pricingId` and
	 * `pickupDate` added, partial while `status` is `running`; null when no
	 * answer came in $timeout seconds — the search goes on, and the next call
	 * for the same inquiry picks it up. Without $use_cache the search is the
	 * caller's own: a booking's quote never reaches another checkout.
	 *
	 * @throws ApiError When Logillo refuses the inquiry.
	 */
	public function run( array $request, $timeout, $use_cache = true ) {
		$signature = md5( (string) json_encode( $request ) );
		$final_key = 'logillo_q_' . $signature;
		$wait_key  = 'logillo_p_' . $signature;
		if ( $use_cache ) {
			$final = $this->store->get( $final_key );
			if ( is_array( $final ) ) {
				$this->pending = false;
				return $final;
			}
		}

		$pricing_id = $use_cache ? (string) $this->store->get( $wait_key ) : '';
		try {
			if ( '' === $pricing_id ) {
				$pricing_id = $this->api->create_pricing( $request );
				if ( $use_cache ) {
					$this->store->set( $wait_key, $pricing_id, self::PENDING_TTL );
				}
			}
			$result = $this->api->price( $pricing_id, $timeout );
		} catch ( ApiError $e ) {
			if ( $e->timed_out ) {
				$this->log( sprintf( 'Price search %s still running after %ds; rejoined on the next calculation.', $pricing_id, $timeout ) );
				$this->pending = true;
				return null;
			}
			$this->store->delete( $wait_key );
			throw $e;
		}

		$result               = is_array( $result ) ? $result : array();
		$result['pricingId']  = $pricing_id;
		$result['pickupDate'] = $request['pickupDate'];
		$result['quotes']     = isset( $result['quotes'] ) && is_array( $result['quotes'] ) ? $result['quotes'] : array();
		if ( self::is_final( $result ) ) {
			if ( $use_cache ) {
				$this->store->set( $final_key, $result, self::RESULT_TTL );
				$this->store->delete( $wait_key );
			}
			$this->pending = false;
		} else {
			$this->pending = true;
		}
		return $result;
	}

	/** Whether the last search left a search running, to be rejoined. */
	public function pending() {
		return $this->pending;
	}

	public static function is_final( array $result ) {
		return in_array( isset( $result['status'] ) ? $result['status'] : '', self::FINAL_STATUSES, true );
	}

	public function log( $message, $level = 'info' ) {
		if ( $this->log ) {
			call_user_func( $this->log, $message, $level );
		}
	}
}
