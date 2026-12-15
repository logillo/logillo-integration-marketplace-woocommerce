<?php
namespace Logillo\Shipping;

use Logillo\Marketplace\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * The order screen's Logillo box — book, download the label, refresh the
 * status — and the orders list's "Book with Logillo" bulk action.
 */
final class OrderAdmin {
	public static function register() {
		add_action( 'add_meta_boxes', array( self::class, 'add_meta_box' ) );
		add_action( 'admin_post_logillo_book', array( self::class, 'handle_book' ) );
		add_action( 'admin_post_logillo_label', array( self::class, 'handle_label' ) );
		add_action( 'admin_post_logillo_refresh', array( self::class, 'handle_refresh' ) );
		add_action( 'admin_notices', array( self::class, 'show_notices' ) );
		foreach ( array( 'edit-shop_order', 'woocommerce_page_wc-orders' ) as $screen ) {
			add_filter( 'bulk_actions-' . $screen, array( self::class, 'bulk_actions' ) );
			add_filter( 'handle_bulk_actions-' . $screen, array( self::class, 'handle_bulk_action' ), 10, 3 );
		}
	}

	public static function add_meta_box() {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( 'logillo-shipping', __( 'Logillo', 'logillo-shipping' ), array( self::class, 'render_meta_box' ), $screen, 'side', 'high' );
	}

	public static function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( isset( $post_or_order->ID ) ? $post_or_order->ID : 0 );
		if ( ! $order ) {
			return;
		}
		if ( ! Booking::is_booked( $order ) && Setup::todo() ) {
			echo '<p>' . esc_html__( 'Finish setting up Logillo to book orders:', 'logillo-shipping' ) . '</p><ul>';
			foreach ( Setup::todo() as $step ) {
				echo '<li>' . esc_html( $step ) . '</li>';
			}
			echo '</ul><p><a class="button" href="' . esc_url( SettingsPage::url() ) . '">' . esc_html__( 'Logillo settings', 'logillo-shipping' ) . '</a></p>';
			return;
		}
		if ( ! Booking::is_booked( $order ) ) {
			$chosen = Booking::chosen_quote( $order );
			if ( $chosen ) {
				echo '<p>' . esc_html__( 'Chosen at checkout:', 'logillo-shipping' ) . ' ' . esc_html( $chosen['name'] );
				if ( '' !== $chosen['id'] ) {
					/* translators: %s: Logillo's price for the shipment */
					echo '<br>' . esc_html( sprintf( __( "Logillo's price: %s", 'logillo-shipping' ), wp_strip_all_tags( wc_price( $chosen['sellPrice'] / 100, array( 'currency' => $chosen['currency'] ) ) ) ) );
				} else {
					echo '<br>' . esc_html__( 'Booking prices it.', 'logillo-shipping' );
				}
				echo '</p>';
			} else {
				echo '<p>' . esc_html__( 'This order did not choose Logillo at checkout. Booking prices it now and takes the cheapest service.', 'logillo-shipping' ) . '</p>';
			}
			echo '<p><a class="button button-primary" href="' . esc_url( self::action_url( 'logillo_book', $order ) ) . '">' . esc_html__( 'Book with Logillo', 'logillo-shipping' ) . '</a></p>';
			return;
		}

		$status = (string) $order->get_meta( Booking::STATUS );
		echo '<p><strong>' . esc_html( (string) $order->get_meta( Booking::BOOKING_NUMBER ) ) . '</strong><br>';
		echo esc_html( Tracking::label( $status ) );
		$carrier = (string) $order->get_meta( Booking::CARRIER_REF );
		if ( '' !== $carrier ) {
			/* translators: %s: the carrier's own shipment number */
			echo '<br>' . esc_html( sprintf( __( 'Carrier number: %s', 'logillo-shipping' ), $carrier ) );
		}
		$pickup = (string) $order->get_meta( Booking::PICKUP_DATE );
		if ( '' !== $pickup ) {
			/* translators: %s: the collection date */
			echo '<br>' . esc_html( sprintf( __( 'Collection: %s', 'logillo-shipping' ), $pickup ) );
		}
		echo '</p>';
		$warning = (string) $order->get_meta( Booking::PICKUP_WARNING );
		if ( '' !== $warning ) {
			echo '<p class="description">' . esc_html__( 'Courier pickup not ordered:', 'logillo-shipping' ) . ' ' . esc_html( $warning ) . '</p>';
		}
		echo '<p>';
		if ( ! in_array( $status, array( 'pending', 'failed', 'cancelled' ), true ) ) {
			echo '<a class="button button-primary" target="_blank" href="' . esc_url( self::action_url( 'logillo_label', $order ) ) . '">' . esc_html__( 'Download label', 'logillo-shipping' ) . '</a> ';
		}
		echo '<a class="button" href="' . esc_url( self::action_url( 'logillo_refresh', $order ) ) . '">' . esc_html__( 'Refresh status', 'logillo-shipping' ) . '</a></p>';
		$url = (string) $order->get_meta( Booking::TRACKING_URL );
		if ( '' !== $url ) {
			echo '<p><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( "Carrier's tracking page", 'logillo-shipping' ) . '</a></p>';
		}
	}

	public static function handle_book() {
		$order = self::order_from_request( 'logillo_book' );
		try {
			$booked = Booking::book( $order );
			/* translators: 1: order number, 2: Logillo's booking number */
			self::notice( 'success', sprintf( __( 'Order %1$s booked with Logillo: %2$s.', 'logillo-shipping' ), $order->get_order_number(), isset( $booked['bookingNumber'] ) ? $booked['bookingNumber'] : '' ) );
		} catch ( ApiError $e ) {
			/* translators: %s: what Logillo answered */
			self::notice( 'error', sprintf( __( 'Logillo did not book the order: %s', 'logillo-shipping' ), $e->describe() ) );
		} catch ( \RuntimeException $e ) {
			self::notice( 'error', $e->getMessage() );
		}
		self::back( $order );
	}

	public static function handle_label() {
		$order      = self::order_from_request( 'logillo_label' );
		$booking_id = (string) $order->get_meta( Booking::BOOKING_ID );
		try {
			$response = Plugin::api()->label( $booking_id );
		} catch ( ApiError $e ) {
			/* translators: %s: what Logillo answered */
			self::notice( 'error', sprintf( __( 'The label could not be fetched: %s', 'logillo-shipping' ), $e->describe() ) );
			self::back( $order );
		}
		if ( 202 === $response['status'] ) {
			$retry = (int) ( isset( $response['headers']['retry-after'] ) ? $response['headers']['retry-after'] : 15 );
			/* translators: %d: seconds */
			self::notice( 'warning', sprintf( __( 'The carrier is still producing the label. Try again in %d seconds.', 'logillo-shipping' ), max( 5, $retry ) ) );
			self::back( $order );
		}
		if ( 200 !== $response['status'] ) {
			$error = json_decode( $response['body'], true );
			$text  = isset( $error['error']['message'] ) ? $error['error']['message'] : sprintf( 'HTTP %d', $response['status'] );
			/* translators: %s: what Logillo answered */
			self::notice( 'error', sprintf( __( 'The label could not be fetched: %s', 'logillo-shipping' ), $text ) );
			self::back( $order );
		}
		$type       = isset( $response['headers']['content-type'] ) ? (string) $response['headers']['content-type'] : 'application/pdf';
		$extensions = array(
			'application/pdf' => 'pdf',
			'application/zpl' => 'zpl',
			'image/png'       => 'png',
			'image/jpeg'      => 'jpg',
			'application/zip' => 'zip',
		);
		$base      = strtolower( trim( strtok( $type, ';' ) ) );
		$extension = isset( $extensions[ $base ] ) ? $extensions[ $base ] : 'bin';
		nocache_headers();
		header( 'Content-Type: ' . $base );
		header( 'Content-Disposition: inline; filename="label-' . sanitize_file_name( (string) $order->get_order_number() ) . '.' . $extension . '"' );
		header( 'Content-Length: ' . strlen( $response['body'] ) );
		echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the carrier's label document.
		exit;
	}

	public static function handle_refresh() {
		$order = self::order_from_request( 'logillo_refresh' );
		try {
			$status = Tracking::refresh( $order );
			/* translators: %s: the shipment's status */
			self::notice( 'success', sprintf( __( 'Logillo status: %s.', 'logillo-shipping' ), Tracking::label( $status ) ) );
		} catch ( ApiError $e ) {
			/* translators: %s: what Logillo answered */
			self::notice( 'error', sprintf( __( 'The status could not be read: %s', 'logillo-shipping' ), $e->describe() ) );
		}
		self::back( $order );
	}

	public static function bulk_actions( $actions ) {
		$actions['logillo_book'] = __( 'Book with Logillo', 'logillo-shipping' );
		return $actions;
	}

	public static function handle_bulk_action( $redirect, $action, $ids ) {
		if ( 'logillo_book' !== $action || ! current_user_can( 'edit_shop_orders' ) ) {
			return $redirect;
		}
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 0 );
		}
		$booked = 0;
		$failed = array();
		foreach ( (array) $ids as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order || Booking::is_booked( $order ) ) {
				continue;
			}
			try {
				Booking::book( $order );
				$booked++;
			} catch ( \Exception $e ) {
				$failed[] = $order->get_order_number() . ': ' . ( $e instanceof ApiError ? $e->describe() : $e->getMessage() );
			}
		}
		if ( $booked ) {
			/* translators: %d: number of orders */
			self::notice( 'success', sprintf( _n( '%d order booked with Logillo.', '%d orders booked with Logillo.', $booked, 'logillo-shipping' ), $booked ) );
		}
		if ( $failed ) {
			self::notice( 'error', __( 'Not booked:', 'logillo-shipping' ) . '<br>' . implode( '<br>', array_map( 'esc_html', $failed ) ) );
		}
		return $redirect;
	}

	public static function show_notices() {
		$key     = 'logillo_notices_' . get_current_user_id();
		$notices = get_transient( $key );
		if ( ! is_array( $notices ) || ! $notices ) {
			return;
		}
		delete_transient( $key );
		foreach ( $notices as $notice ) {
			echo '<div class="notice notice-' . esc_attr( $notice[0] ) . ' is-dismissible"><p>' . wp_kses_post( $notice[1] ) . '</p></div>';
		}
	}

	private static function notice( $type, $message ) {
		$key       = 'logillo_notices_' . get_current_user_id();
		$notices   = get_transient( $key );
		$notices   = is_array( $notices ) ? $notices : array();
		$notices[] = array( $type, $message );
		set_transient( $key, $notices, 300 );
	}

	private static function action_url( $action, \WC_Order $order ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . $action . '&order_id=' . $order->get_id() ), $action . '_' . $order->get_id() );
	}

	private static function order_from_request( $action ) {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- checked next.
		check_admin_referer( $action . '_' . $order_id );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You may not manage orders.', 'logillo-shipping' ), 403 );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_die( esc_html__( 'No such order.', 'logillo-shipping' ), 404 );
		}
		return $order;
	}

	private static function back( \WC_Order $order ) {
		wp_safe_redirect( $order->get_edit_order_url() );
		exit;
	}
}
