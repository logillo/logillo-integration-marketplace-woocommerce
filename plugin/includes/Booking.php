<?php
namespace Logillo\Shipping;

use Logillo\Marketplace\ApiError;
use Logillo\Marketplace\BookingRequest;
use Logillo\Marketplace\Quote;
use Logillo\Marketplace\RateBook;
use Logillo\Marketplace\TerminalCheck;

defined( 'ABSPATH' ) || exit;

/**
 * Books an order's shipment with Logillo: the quote the customer chose at
 * checkout while it still holds for a collection date to come, else the same
 * service priced again for the next collection date.
 */
final class Booking {
	const BOOKING_ID      = '_logillo_booking_id';
	const SHIPMENT_ID     = '_logillo_shipment_id';
	const BOOKING_NUMBER  = '_logillo_booking_number';
	const CARRIER_REF     = '_logillo_carrier_reference';
	const TRACKING_URL    = '_logillo_tracking_url';
	const STATUS          = '_logillo_status';
	const LABEL_AVAILABLE = '_logillo_label_available';
	const PICKUP_WARNING  = '_logillo_pickup_warning';
	const PICKUP_DATE     = '_logillo_booked_pickup_date';
	const BOOKED_PRICE    = '_logillo_booked_price';
	const BOOKED_QUOTE    = '_logillo_booked_quote_id';
	const TRACKING_DUE    = '_logillo_tracking_due';

	public static function is_booked( \WC_Order $order ) {
		return '' !== (string) $order->get_meta( self::BOOKING_ID );
	}

	/**
	 * What the customer chose at checkout, from the order's Logillo shipping
	 * line: the quote, with its id '' when checkout priced none (a fixed
	 * price), and the parcel terminal for a delivery to one. Null when the
	 * order shipped with another method.
	 */
	public static function chosen_quote( \WC_Order $order ) {
		foreach ( $order->get_shipping_methods() as $line ) {
			if ( ! in_array( $line->get_method_id(), array( Plugin::METHOD_ID, TerminalMethod::ID ), true ) ) {
				continue;
			}
			return array(
				'id'               => (string) $line->get_meta( '_logillo_quote_id' ),
				'pointId'          => (string) $line->get_meta( '_logillo_point_id' ),
				'placeId'          => (string) $line->get_meta( '_logillo_place_id' ),
				'terminal'         => TerminalMethod::ID === $line->get_method_id(),
				'pickupDate'       => (string) $line->get_meta( '_logillo_pickup_date' ),
				'validUntil'       => (string) $line->get_meta( '_logillo_valid_until' ),
				'pickupMode'       => (string) $line->get_meta( '_logillo_pickup_mode' ),
				'carrierServiceId' => (string) $line->get_meta( '_logillo_service_id' ),
				'tier'             => (string) $line->get_meta( '_logillo_tier' ),
				'sellPrice'        => (int) $line->get_meta( '_logillo_sell_price' ),
				'currency'         => (string) $line->get_meta( '_logillo_currency' ),
				'name'             => $line->get_method_title(),
			);
		}
		return null;
	}

	/**
	 * Logillo's refusals of the price booked rather than of the order: the
	 * service was switched off, or the carrier replaced, refused or let run
	 * out the offer. Another price for the order can be booked.
	 */
	const PRICE_REFUSED = array( 'SERVICE_NOT_ACTIVE', 'QUOTE_SUPERSEDED', 'QUOTE_REFUSED', 'QUOTE_EXPIRED' );

	/**
	 * Books the order. Booking twice returns the first booking.
	 *
	 * @throws ApiError|\RuntimeException When the order cannot be booked.
	 */
	public static function book( \WC_Order $order ) {
		if ( self::is_booked( $order ) ) {
			return array( 'bookingNumber' => (string) $order->get_meta( self::BOOKING_NUMBER ) );
		}
		$settings = Settings::get();
		$todo     = Setup::todo();
		if ( $todo ) {
			/* translators: %s: what is left to set up */
			throw new \RuntimeException( sprintf( __( 'Finish setting up Logillo first (WooCommerce → Settings → Shipping → Logillo): %s', 'logillo-shipping' ), implode( ' ', $todo ) ) );
		}

		$quote = self::quote_to_book( $order, $settings );
		try {
			$outcome = self::send( $order, $quote, $settings );
		} catch ( ApiError $e ) {
			if ( ! in_array( $e->error_code, self::PRICE_REFUSED, true ) ) {
				self::failed( $order, $e );
			}
			// Logillo refused the price itself: the order is priced again and
			// booked once more.
			Plugin::log( sprintf( 'Booking order %s: %s; pricing it again.', $order->get_order_number(), $e->describe() ) );
			$quote = self::quote_to_book( $order, $settings, true );
			try {
				$outcome = self::send( $order, $quote, $settings );
			} catch ( ApiError $again ) {
				self::failed( $order, $again );
			}
		}
		$booked = BookingRequest::outcome( $outcome );
		if ( ! $booked ) {
			throw new \RuntimeException( __( 'Logillo answered without a booking.', 'logillo-shipping' ) );
		}

		$status = $booked['status'];
		$order->update_meta_data( self::BOOKING_ID, $booked['booking_id'] );
		$order->update_meta_data( self::SHIPMENT_ID, $booked['shipment_id'] );
		$order->update_meta_data( self::BOOKING_NUMBER, $booked['booking_number'] );
		$order->update_meta_data( self::CARRIER_REF, $booked['carrier_reference'] );
		$order->update_meta_data( self::TRACKING_URL, $booked['tracking_url'] );
		$order->update_meta_data( self::STATUS, $status );
		$order->update_meta_data( self::LABEL_AVAILABLE, $booked['label_available'] ? 'yes' : 'no' );
		$order->update_meta_data( self::PICKUP_WARNING, $booked['pickup_warning'] );
		$order->update_meta_data( self::PICKUP_DATE, $quote['pickupDate'] );
		$order->update_meta_data( self::BOOKED_PRICE, wp_json_encode( array( 'sellPrice' => (int) $quote['sellPrice'], 'currency' => $quote['currency'] ) ) );
		$order->update_meta_data( self::BOOKED_QUOTE, $quote['id'] );
		Tracking::schedule( $order, $status );
		$order->save();

		$note = sprintf(
			/* translators: 1: Logillo's booking number, 2: the collection date */
			__( 'Booked with Logillo: %1$s, collection on %2$s.', 'logillo-shipping' ),
			$booked['booking_number'],
			$quote['pickupDate']
		);
		if ( '' !== $booked['carrier_reference'] ) {
			/* translators: %s: the carrier's own shipment number */
			$note .= ' ' . sprintf( __( 'Carrier number %s.', 'logillo-shipping' ), $booked['carrier_reference'] );
		}
		if ( '' !== $booked['pickup_warning'] ) {
			/* translators: %s: why the courier pickup was not ordered */
			$note .= ' ' . sprintf( __( 'Courier pickup not ordered: %s', 'logillo-shipping' ), $booked['pickup_warning'] );
		}
		$order->add_order_note( $note );
		return $outcome['success'];
	}

	private static function send( \WC_Order $order, array $quote, array $settings ) {
		Plugin::log( sprintf( 'Booking order %s on quote %s.', $order->get_order_number(), $quote['id'] ) );
		return Plugin::api()->book( self::request( $order, $quote, $settings ) );
	}

	/** Notes and logs a refused booking, and throws it on. */
	private static function failed( \WC_Order $order, ApiError $e ) {
		/* translators: %s: what Logillo answered */
		$order->add_order_note( sprintf( __( 'Logillo booking failed: %s', 'logillo-shipping' ), ErrorText::of( $e, true ) ) );
		Plugin::log( sprintf( 'Booking order %s failed: %s', $order->get_order_number(), $e->describe() ), 'error' );
		throw $e;
	}

	/**
	 * The checkout quote while it holds, its collection date is still to come
	 * and no other order booked it; otherwise the order priced again for the
	 * next collection date. A quote is booked once, and two carts alike share
	 * one price search, so two orders can carry the same quote. An order to a
	 * parcel terminal is priced to that terminal and books a quote for it.
	 * $again prices the order again whatever its checkout quote.
	 */
	private static function quote_to_book( \WC_Order $order, array $settings, $again = false ) {
		$chosen   = self::chosen_quote( $order );
		$earliest = Quoter::collection_date( $settings )->format( 'Y-m-d' );
		if ( $chosen && $chosen['terminal'] && ( '' === $chosen['pointId'] || '' === $chosen['placeId'] ) ) {
			throw new \RuntimeException( __( 'The order names no parcel terminal.', 'logillo-shipping' ) );
		}
		$kept = $chosen ? array( 'quote_id' => $chosen['id'], 'pickup_date' => $chosen['pickupDate'], 'valid_until' => $chosen['validUntil'] ) : null;
		if ( ! $again && $kept && Quote::still_bookable( $kept, $earliest, time() ) && ! self::booked_by_another_order( $chosen['id'], $order ) ) {
			return $chosen;
		}

		$terminal = $chosen && $chosen['terminal'];
		$request  = Quoter::request_for_order( $order, $settings, $terminal ? $chosen['placeId'] : '' );
		if ( ! $request ) {
			throw new \RuntimeException( __( 'The order has no shipping address with a country and postcode, or nothing in it ships.', 'logillo-shipping' ) );
		}
		$result = Quoter::price( $request, 60, false );
		$quotes = $result ? $result['quotes'] : array();
		if ( $terminal ) {
			$quotes = TerminalCheck::quotes_for( $quotes, $chosen['pointId'] );
		}
		$quote = $result ? RateBook::replacement(
			$quotes,
			$chosen ? $chosen['carrierServiceId'] : '',
			$chosen ? $chosen['tier'] : '',
			$order->get_currency()
		) : null;
		if ( ! $quote && $terminal ) {
			throw new \RuntimeException( __( 'Logillo has no service delivering this order to its parcel terminal. Book it in the Logillo portal, or ask the customer for another terminal.', 'logillo-shipping' ) );
		}
		if ( ! $quote ) {
			throw new \RuntimeException( __( "No carrier priced this order's parcel. Check the products' weights and sizes and the shipping address.", 'logillo-shipping' ) );
		}
		$order->add_order_note(
			sprintf(
				/* translators: 1: the collection date, 2: the price */
				__( 'Logillo priced the order again for collection on %1$s: %2$s.', 'logillo-shipping' ),
				$result['pickupDate'],
				wc_price( (int) $quote['sellPrice'] / 100, array( 'currency' => (string) $quote['currency'] ) )
			)
		);
		return array(
			'id'         => (string) $quote['id'],
			'pickupDate' => $result['pickupDate'],
			'pickupMode' => isset( $quote['pickupMode'] ) ? (string) $quote['pickupMode'] : '',
			'sellPrice'  => (int) $quote['sellPrice'],
			'currency'   => (string) $quote['currency'],
		);
	}

	private static function booked_by_another_order( $quote_id, \WC_Order $order ) {
		// meta_key/meta_value, not meta_query: the posts order store drops a
		// meta_query, and both stores read these two.
		$ids = wc_get_orders(
			array(
				'limit'      => 2,
				'return'     => 'ids',
				'meta_key'   => self::BOOKED_QUOTE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only booked orders carry it.
				'meta_value' => $quote_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return (bool) array_diff( array_map( 'intval', $ids ), array( $order->get_id() ) );
	}

	/** The booking request for the order on the quote. */
	private static function request( \WC_Order $order, array $quote, array $settings ) {
		$chosen   = self::chosen_quote( $order );
		$shipping = $order->has_shipping_address();
		$first    = $shipping ? $order->get_shipping_first_name() : $order->get_billing_first_name();
		$last     = $shipping ? $order->get_shipping_last_name() : $order->get_billing_last_name();
		$phone    = method_exists( $order, 'get_shipping_phone' ) ? (string) $order->get_shipping_phone() : '';
		if ( '' === trim( $phone ) ) {
			$phone = (string) $order->get_billing_phone();
		}
		return BookingRequest::build(
			array(
				'id'          => $quote['id'],
				'pickup_date' => $quote['pickupDate'],
				'pickup_mode' => $quote['pickupMode'],
			),
			array(
				// The order key is random: a retry returns the order's booking.
				'idempotency_key' => $order->get_order_key(),
				'reference'       => (string) $order->get_order_number(),
				'company'         => (string) ( $shipping ? $order->get_shipping_company() : $order->get_billing_company() ),
				'person'          => trim( $first . ' ' . $last ),
				'phone'           => $phone,
				'email'           => (string) $order->get_billing_email(),
				'terminal'        => $chosen && $chosen['terminal'],
			),
			$settings,
			wp_timezone()
		);
	}
}
