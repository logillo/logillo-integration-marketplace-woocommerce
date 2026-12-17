<?php
namespace Logillo\Shipping;

use Logillo\Marketplace\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * What a refused Logillo call tells the shop: for a refusal the shop can act
 * on, what to change in WooCommerce; for any other, Logillo's message, the
 * carrier's own reasons and what to quote to Logillo. The API's own wording
 * of the refusals the shop can act on names request fields, for developers.
 */
final class ErrorText {

	/**
	 * @param bool $booking Whether the call booked the order: a booking that
	 *                      got no answer in time may have been made.
	 */
	public static function of( \Exception $e, $booking = false ) {
		if ( ! $e instanceof ApiError ) {
			return $e->getMessage();
		}
		// A 401 from Logillo is always the shop's key; a carrier refusing its
		// own credentials comes as a 502.
		if ( 401 === $e->http_status ) {
			return __( 'Logillo did not accept the API key. Check it in WooCommerce → Settings → Shipping → Logillo.', 'logillo-shipping' );
		}
		switch ( $e->error_code ) {
			case 'PICKUP_POINT_CONTACT_PHONE_REQUIRED':
				return __( 'The order has no phone number, and the parcel terminal sends its pickup code to it. Add the customer\'s phone to the order, then book again.', 'logillo-shipping' );
			case 'PICKUP_POINT_CONTACT_PHONE_INVALID':
				return __( 'The order\'s phone number is not a valid number, and the parcel terminal sends its pickup code to it. Correct the customer\'s phone on the order, then book again.', 'logillo-shipping' );
			case 'PICKUP_POINT_INACTIVE':
				return __( 'The customer\'s parcel terminal no longer operates. Book the order in the Logillo portal, or ask the customer for another terminal.', 'logillo-shipping' );
			case 'PICKUP_POINT_DOES_NOT_TAKE_SHIPMENT':
				return __( 'The parcel is over the limits of the customer\'s parcel terminal. Book the order in the Logillo portal, or ask the customer for another terminal.', 'logillo-shipping' );
			case 'CREDIT_EXCEEDED':
				return __( 'Booking this order would go over your Logillo credit limit. Contact Logillo.', 'logillo-shipping' );
			case 'NO_ACTIVE_CREDIT_LIMIT':
				return __( 'Your Logillo account has no credit limit in this order\'s currency. Contact Logillo.', 'logillo-shipping' );
			case 'CUSTOMS_INVOICE_REQUIRED':
				return __( 'The carrier needs your own commercial or pro-forma invoice for the goods. Book the order in the Logillo portal and attach the invoice there.', 'logillo-shipping' );
			case 'NETWORK':
				if ( ! $e->timed_out ) {
					return __( 'Logillo could not be reached. Try again in a moment.', 'logillo-shipping' );
				}
				if ( $booking ) {
					return __( 'Logillo did not answer in time, and the booking may have been made. Book again: the order gets that booking, never a second one.', 'logillo-shipping' );
				}
				return __( 'Logillo did not answer in time. Try again in a moment.', 'logillo-shipping' );
		}
		$text    = $e->getMessage();
		$reasons = array_diff( $e->carrier_reasons(), array( $text ) );
		if ( $reasons ) {
			/* translators: %s: the carrier's own reasons, as it gave them */
			$text .= ' ' . sprintf( __( 'The carrier says: %s', 'logillo-shipping' ), implode( ' ', $reasons ) );
		}
		$reference = $e->support_reference();
		if ( '' === $reference ) {
			return $text;
		}
		/* translators: 1: what Logillo and the carrier said, 2: the error code and request id, for Logillo support */
		return sprintf( __( '%1$s If this repeats, contact Logillo and quote: %2$s', 'logillo-shipping' ), $text, $reference );
	}
}
