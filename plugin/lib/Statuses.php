<?php
namespace Logillo\Marketplace;

defined( 'ABSPATH' ) || exit;

/**
 * A booking's statuses as Logillo reports them, in the order a shipment
 * passes them. A plugin words each in its own language.
 */
final class Statuses {
	const ALL   = array( 'pending', 'submitted', 'confirmed', 'pickup_scheduled', 'picked_up', 'in_transit', 'out_for_delivery', 'ready_for_pickup', 'delivered', 'returned', 'cancelled', 'failed' );
	const FINAL = array( 'delivered', 'returned', 'cancelled', 'failed' );

	public static function is_final( $status ) {
		return in_array( (string) $status, self::FINAL, true );
	}

	/**
	 * A latest-status answer's fields: status, tracking_url,
	 * carrier_reference, reason; status '' when the answer names none.
	 */
	public static function read( $entry ) {
		$get = static function ( $key ) use ( $entry ) {
			return is_array( $entry ) && isset( $entry[ $key ] ) ? (string) $entry[ $key ] : '';
		};
		return array(
			'status'            => $get( 'status' ),
			'tracking_url'      => $get( 'trackingUrl' ),
			'carrier_reference' => $get( 'carrierConfirmationReference' ),
			'reason'            => $get( 'reason' ),
		);
	}
}
