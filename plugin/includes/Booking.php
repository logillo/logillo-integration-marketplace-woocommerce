<?php
namespace Logillo\Shipping;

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
	 * Books the order. Booking twice returns the first booking.
	 *
	 * @throws ApiError|\RuntimeException When the order cannot be booked.
	 */
	public static function book( \WC_Order $order ) {
		if ( self::is_booked( $order ) ) {
			return array( 'bookingNumber' => (string) $order->get_meta( self::BOOKING_NUMBER ) );
		}
		$settings = Settings::get();
		if ( '' === $settings['party_id'] ) {
			throw new \RuntimeException( __( 'Connect Logillo first: WooCommerce → Settings → Shipping → Logillo courier.', 'logillo-shipping' ) );
		}

		$quote = self::quote_to_book( $order, $settings );
		$body  = self::request( $order, $quote, $settings );
		Plugin::log( sprintf( 'Booking order %s on quote %s.', $order->get_order_number(), $quote['id'] ) );
		try {
			$outcome = Plugin::api()->book( $body );
		} catch ( ApiError $e ) {
			/* translators: %s: what Logillo answered */
			$order->add_order_note( sprintf( __( 'Logillo booking failed: %s', 'logillo-shipping' ), $e->describe() ) );
			Plugin::log( sprintf( 'Booking order %s failed: %s', $order->get_order_number(), $e->describe() ), 'error' );
			throw $e;
		}
		$success = isset( $outcome['success'] ) && is_array( $outcome['success'] ) ? $outcome['success'] : array();
		if ( empty( $success['shipmentBookingId'] ) ) {
			throw new \RuntimeException( __( 'Logillo answered without a booking.', 'logillo-shipping' ) );
		}

		$status = isset( $success['bookingStatus'] ) ? (string) $success['bookingStatus'] : '';
		$order->update_meta_data( self::BOOKING_ID, (string) $success['shipmentBookingId'] );
		$order->update_meta_data( self::SHIPMENT_ID, isset( $success['shipmentId'] ) ? (string) $success['shipmentId'] : '' );
		$order->update_meta_data( self::BOOKING_NUMBER, isset( $success['bookingNumber'] ) ? (string) $success['bookingNumber'] : '' );
		$order->update_meta_data( self::CARRIER_REF, isset( $success['carrierBookingReference'] ) ? (string) $success['carrierBookingReference'] : '' );
		$order->update_meta_data( self::TRACKING_URL, isset( $success['trackingUrl'] ) ? (string) $success['trackingUrl'] : '' );
		$order->update_meta_data( self::STATUS, $status );
		$order->update_meta_data( self::LABEL_AVAILABLE, ! empty( $success['labelAvailable'] ) ? 'yes' : 'no' );
		$order->update_meta_data( self::PICKUP_WARNING, isset( $success['pickupWarning'] ) ? (string) $success['pickupWarning'] : '' );
		$order->update_meta_data( self::PICKUP_DATE, $quote['pickupDate'] );
		$order->update_meta_data( self::BOOKED_PRICE, wp_json_encode( array( 'sellPrice' => (int) $quote['sellPrice'], 'currency' => $quote['currency'] ) ) );
		$order->update_meta_data( self::BOOKED_QUOTE, $quote['id'] );
		Tracking::schedule( $order, $status );
		$order->save();

		$note = sprintf(
			/* translators: 1: Logillo's booking number, 2: the collection date */
			__( 'Booked with Logillo: %1$s, collection on %2$s.', 'logillo-shipping' ),
			isset( $success['bookingNumber'] ) ? $success['bookingNumber'] : $success['shipmentBookingId'],
			$quote['pickupDate']
		);
		if ( ! empty( $success['carrierBookingReference'] ) ) {
			/* translators: %s: the carrier's own shipment number */
			$note .= ' ' . sprintf( __( 'Carrier number %s.', 'logillo-shipping' ), $success['carrierBookingReference'] );
		}
		if ( ! empty( $success['pickupWarning'] ) ) {
			/* translators: %s: why the courier pickup was not ordered */
			$note .= ' ' . sprintf( __( 'Courier pickup not ordered: %s', 'logillo-shipping' ), $success['pickupWarning'] );
		}
		$order->add_order_note( $note );
		return $success;
	}

	/**
	 * The checkout quote while it holds, its collection date is still to come
	 * and no other order booked it; otherwise the order priced again for the
	 * next collection date. A quote is booked once, and two carts alike share
	 * one price search, so two orders can carry the same quote. An order to a
	 * parcel terminal is priced to that terminal and books a quote for it.
	 */
	private static function quote_to_book( \WC_Order $order, array $settings ) {
		$chosen   = self::chosen_quote( $order );
		$earliest = Quoter::collection_date( $settings )->format( 'Y-m-d' );
		if ( $chosen && $chosen['terminal'] && ( '' === $chosen['pointId'] || '' === $chosen['placeId'] ) ) {
			throw new \RuntimeException( __( 'The order names no parcel terminal.', 'logillo-shipping' ) );
		}
		if ( $chosen && '' !== $chosen['id'] && '' !== $chosen['pickupDate'] && $chosen['pickupDate'] >= $earliest
			&& '' !== $chosen['validUntil'] && strtotime( $chosen['validUntil'] ) > time() + 600
			&& ! self::booked_by_another_order( $chosen['id'], $order ) ) {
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
		$chosen      = self::chosen_quote( $order );
		$to_terminal = $chosen && $chosen['terminal'];
		$shipping    = $order->has_shipping_address();
		$first    = $shipping ? $order->get_shipping_first_name() : $order->get_billing_first_name();
		$last     = $shipping ? $order->get_shipping_last_name() : $order->get_billing_last_name();
		$company  = $shipping ? $order->get_shipping_company() : $order->get_billing_company();
		$person   = trim( $first . ' ' . $last );
		$phone    = method_exists( $order, 'get_shipping_phone' ) ? (string) $order->get_shipping_phone() : '';
		if ( '' === trim( $phone ) ) {
			$phone = (string) $order->get_billing_phone();
		}

		// One key per order: a retry after a timeout returns the order's
		// booking, also when the retry priced the order again. The order key
		// is random, so two shops' orders never share one.
		$body = array(
			'shipmentQuoteId'      => $quote['id'],
			'idempotencyKey'       => $order->get_order_key(),
			'reference'            => (string) $order->get_order_number(),
			'recipientName'        => '' !== trim( (string) $company ) && ! $to_terminal ? $company : $person,
			'deliveryContactName'  => $person,
			'deliveryContactPhone' => $phone,
			'deliveryContactEmail' => (string) $order->get_billing_email(),
			'pickupContactName'    => $settings['pickup_contact_name'],
			'pickupContactPhone'   => $settings['pickup_phone'],
			'pickupContactEmail'   => $settings['pickup_email'],
		);

		// A courier collects on request (on_demand, or a service stating no
		// mode) only when the shop orders one; pickup_first always needs the
		// window. drop_off and scheduled need nothing.
		$mode = $quote['pickupMode'];
		$asks = 'yes' === $settings['register_pickup'] && in_array( $mode, array( 'on_demand', '' ), true );
		if ( $asks || 'pickup_first' === $mode ) {
			$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $quote['pickupDate'], wp_timezone() );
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
}
