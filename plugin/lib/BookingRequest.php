<?php
namespace Logillo\Marketplace;

defined( 'ABSPATH' ) || exit;

/**
 * The booking request a shop sends Logillo for an order on a quote.
 *
 * Settings read: the pickup_* contact, register_pickup ('yes' to order a
 * courier for services collected on request), pickup_from and pickup_to.
 */
final class BookingRequest {
	/**
	 * @param array         $quote    id, pickup_date (Y-m-d), pickup_mode.
	 * @param array         $order    reference, idempotency_key (one per order,
	 *                                random, so two shops' orders never share
	 *                                one), company, person, phone, email,
	 *                                terminal (whether it goes to a parcel terminal).
	 * @param \DateTimeZone $timezone The shop's, for the pickup window.
	 */
	public static function build( array $quote, array $order, array $settings, \DateTimeZone $timezone ) {
		$company = trim( (string) $order['company'] );
		$body    = array(
			'shipmentQuoteId'      => (string) $quote['id'],
			'idempotencyKey'       => (string) $order['idempotency_key'],
			'reference'            => (string) $order['reference'],
			'recipientName'        => '' !== $company && empty( $order['terminal'] ) ? $company : (string) $order['person'],
			'deliveryContactName'  => (string) $order['person'],
			'deliveryContactPhone' => (string) $order['phone'],
			'deliveryContactEmail' => (string) $order['email'],
			'pickupContactName'    => $settings['pickup_contact_name'],
			'pickupContactPhone'   => $settings['pickup_phone'],
			'pickupContactEmail'   => $settings['pickup_email'],
		);

		// A courier collects on request (on_demand, or a service stating no
		// mode) only when the shop orders one; pickup_first always needs the
		// window. drop_off and scheduled need nothing.
		$mode = (string) $quote['pickup_mode'];
		$asks = 'yes' === $settings['register_pickup'] && in_array( $mode, array( 'on_demand', '' ), true );
		if ( $asks || 'pickup_first' === $mode ) {
			$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $quote['pickup_date'], $timezone );
			if ( $date ) {
				list( $ready, $close )  = Schedule::window( $date, $settings['pickup_from'], $settings['pickup_to'] );
				$body['pickupReadyAt'] = $ready->format( DATE_RFC3339 );
				$body['pickupCloseAt'] = $close->format( DATE_RFC3339 );
				if ( $asks ) {
					$body['registerPickup'] = true;
				}
			}
		}

		return array_filter(
			$body,
			static function ( $value ) {
				return ! ( is_string( $value ) && '' === trim( $value ) );
			}
		);
	}

	/**
	 * What a booking outcome says, for the shop to keep with the order:
	 * booking_id, shipment_id, booking_number, carrier_reference,
	 * tracking_url, status, label_available, pickup_warning. Null when
	 * Logillo answered without a booking.
	 */
	public static function outcome( $answer ) {
		$success = is_array( $answer ) && isset( $answer['success'] ) && is_array( $answer['success'] ) ? $answer['success'] : array();
		if ( empty( $success['shipmentBookingId'] ) ) {
			return null;
		}
		$get = static function ( $key ) use ( $success ) {
			return isset( $success[ $key ] ) ? (string) $success[ $key ] : '';
		};
		return array(
			'booking_id'        => $get( 'shipmentBookingId' ),
			'shipment_id'       => $get( 'shipmentId' ),
			'booking_number'    => '' !== $get( 'bookingNumber' ) ? $get( 'bookingNumber' ) : $get( 'shipmentBookingId' ),
			'carrier_reference' => $get( 'carrierBookingReference' ),
			'tracking_url'      => $get( 'trackingUrl' ),
			'status'            => $get( 'bookingStatus' ),
			'label_available'   => ! empty( $success['labelAvailable'] ),
			'pickup_warning'    => $get( 'pickupWarning' ),
		);
	}
}
