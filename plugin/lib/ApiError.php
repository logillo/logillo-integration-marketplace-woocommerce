<?php
namespace Logillo\Marketplace;

defined( 'ABSPATH' ) || exit;

/**
 * A refused or failed Logillo API call: the API's error code and message, or
 * NETWORK when no answer came.
 */
final class ApiError extends \Exception {
	/** @var string */
	public $error_code;
	/** @var int */
	public $http_status;
	/** @var bool */
	public $retryable;
	/** @var string */
	public $request_id;
	/** @var array */
	public $details;
	/** @var bool */
	public $timed_out;

	public function __construct( $error_code, $message, $http_status = 0, $retryable = false, $request_id = '', array $details = array(), $timed_out = false ) {
		parent::__construct( $message );
		$this->error_code  = (string) $error_code;
		$this->http_status = (int) $http_status;
		$this->retryable   = (bool) $retryable;
		$this->request_id  = (string) $request_id;
		$this->details     = $details;
		$this->timed_out   = (bool) $timed_out;
	}

	/**
	 * The message with the fields a validation failure names, for an order
	 * note or an admin notice.
	 */
	public function describe() {
		$text = $this->getMessage();
		$parts = array();
		foreach ( $this->details as $detail ) {
			if ( is_array( $detail ) && ! empty( $detail['field'] ) ) {
				$parts[] = $detail['field'] . ( empty( $detail['reason'] ) ? '' : ': ' . $detail['reason'] );
			}
		}
		if ( $parts ) {
			$text .= ' (' . implode( '; ', $parts ) . ')';
		}
		if ( '' !== $this->error_code ) {
			$text .= ' [' . $this->error_code . ']';
		}
		return $text;
	}
}
