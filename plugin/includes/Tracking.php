<?php
namespace Logillo\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Follows booked orders: their Logillo status every hour, and the carrier's
 * tracking link in the customer's emails and order page.
 */
final class Tracking {
	const FINAL = array( 'delivered', 'returned', 'cancelled', 'failed' );

	public static function register() {
		add_action( Plugin::CRON_HOOK, array( self::class, 'sync' ) );
		add_action( 'woocommerce_email_order_meta', array( self::class, 'email_tracking' ), 20, 3 );
		add_action( 'woocommerce_order_details_after_order_table', array( self::class, 'order_page_tracking' ) );
	}

	public static function is_final( $status ) {
		return in_array( (string) $status, self::FINAL, true );
	}

	public static function label( $status ) {
		$labels = array(
			'pending'          => __( 'Waiting for the carrier', 'logillo-shipping' ),
			'submitted'        => __( 'Sent to the carrier', 'logillo-shipping' ),
			'confirmed'        => __( 'Confirmed by the carrier', 'logillo-shipping' ),
			'pickup_scheduled' => __( 'Pickup scheduled', 'logillo-shipping' ),
			'picked_up'        => __( 'Picked up', 'logillo-shipping' ),
			'in_transit'       => __( 'In transit', 'logillo-shipping' ),
			'out_for_delivery' => __( 'Out for delivery', 'logillo-shipping' ),
			'ready_for_pickup' => __( 'Ready for pickup', 'logillo-shipping' ),
			'delivered'        => __( 'Delivered', 'logillo-shipping' ),
			'returned'         => __( 'Returned', 'logillo-shipping' ),
			'cancelled'        => __( 'Cancelled', 'logillo-shipping' ),
			'failed'           => __( 'Refused by the carrier', 'logillo-shipping' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : (string) $status;
	}

	/**
	 * Brings up to 50 open bookings up to date, the longest waiting first.
	 * Each check, failed or not, sets the order's next one an hour on, so
	 * every open booking takes its turn however many there are.
	 */
	public static function sync() {
		$orders = wc_get_orders(
			array(
				'limit'        => 50,
				'meta_key'     => Booking::TRACKING_DUE, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'   => time(), // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_compare' => '<=',
				'meta_type'    => 'NUMERIC',
				'orderby'      => 'meta_value_num',
				'order'        => 'ASC',
			)
		);
		foreach ( $orders as $order ) {
			try {
				self::refresh( $order );
			} catch ( ApiError $e ) {
				Plugin::log( sprintf( 'Status of order %s: %s', $order->get_order_number(), $e->describe() ), 'error' );
				self::schedule( $order, '' );
				$order->save();
			}
		}
	}

	/** The open booking's next status check, an hour on; none once its status is final. */
	public static function schedule( \WC_Order $order, $status ) {
		if ( self::is_final( $status ) ) {
			$order->delete_meta_data( Booking::TRACKING_DUE );
		} else {
			$order->update_meta_data( Booking::TRACKING_DUE, time() + HOUR_IN_SECONDS );
		}
	}

	/**
	 * Reads the booking's newest status into the order.
	 *
	 * @throws ApiError When Logillo cannot be read.
	 */
	public static function refresh( \WC_Order $order ) {
		$booking_id = (string) $order->get_meta( Booking::BOOKING_ID );
		if ( '' === $booking_id ) {
			return '';
		}
		$entry  = Plugin::api()->latest_status( $booking_id );
		$status = is_array( $entry ) && isset( $entry['status'] ) ? (string) $entry['status'] : '';
		if ( '' === $status ) {
			return '';
		}
		$previous = (string) $order->get_meta( Booking::STATUS );
		$order->update_meta_data( Booking::STATUS, $status );
		if ( ! empty( $entry['trackingUrl'] ) && '' === (string) $order->get_meta( Booking::TRACKING_URL ) ) {
			$order->update_meta_data( Booking::TRACKING_URL, (string) $entry['trackingUrl'] );
		}
		if ( ! empty( $entry['carrierConfirmationReference'] ) && '' === (string) $order->get_meta( Booking::CARRIER_REF ) ) {
			$order->update_meta_data( Booking::CARRIER_REF, (string) $entry['carrierConfirmationReference'] );
		}
		self::schedule( $order, $status );
		$order->save();

		if ( $status !== $previous ) {
			$note = sprintf(
				/* translators: %s: the shipment's status, such as In transit */
				__( 'Logillo: %s.', 'logillo-shipping' ),
				self::label( $status )
			);
			if ( ! empty( $entry['reason'] ) ) {
				$note .= ' ' . $entry['reason'];
			}
			$order->add_order_note( $note );
			if ( 'delivered' === $status && 'yes' === Settings::get()['complete_on_delivery'] && ! $order->has_status( 'completed' ) ) {
				$order->update_status( 'completed', __( 'The carrier delivered the order.', 'logillo-shipping' ) );
			}
		}
		return $status;
	}

	public static function email_tracking( $order, $sent_to_admin, $plain_text = false ) {
		if ( $sent_to_admin || ! $order instanceof \WC_Order ) {
			return;
		}
		$url = (string) $order->get_meta( Booking::TRACKING_URL );
		if ( '' === $url ) {
			return;
		}
		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Track your parcel:', 'logillo-shipping' ) . ' ' . esc_url_raw( $url ) . "\n";
			return;
		}
		echo '<p>' . esc_html__( 'Track your parcel:', 'logillo-shipping' ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( "the carrier's tracking page", 'logillo-shipping' ) . '</a></p>';
	}

	public static function order_page_tracking( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$url = (string) $order->get_meta( Booking::TRACKING_URL );
		if ( '' !== $url ) {
			echo '<p class="logillo-tracking">' . esc_html__( 'Track your parcel:', 'logillo-shipping' ) . ' <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( "the carrier's tracking page", 'logillo-shipping' ) . '</a></p>';
		}
	}
}
