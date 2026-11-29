<?php
namespace Logillo\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * The Logillo courier: delivery to the customer's address, at Logillo's live
 * prices with the shop's markup, or at a price the shop fixes. The shop-wide
 * settings it uses are SettingsPage's.
 */
class ShippingMethod extends \WC_Shipping_Method {
	public function __construct( $instance_id = 0 ) {
		$this->id                 = Plugin::METHOD_ID;
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = __( 'Logillo courier', 'logillo-shipping' );
		$this->method_description = __( "Delivery to the customer's address by a Logillo carrier, at Logillo's live price or at your own. Book the order with Logillo from the order page, print the carrier label and follow the delivery.", 'logillo-shipping' );
		$this->supports           = array( 'shipping-zones', 'instance-settings', 'instance-settings-modal' );
		$this->init();
	}

	public function init() {
		$this->init_instance_form_fields();
		$this->title      = $this->get_option( 'title', __( 'Delivery', 'logillo-shipping' ) );
		$this->tax_status = $this->get_option( 'tax_status', 'taxable' );
	}

	/** Each zone's own settings: what customers are offered and at what price. */
	public function init_instance_form_fields() {
		$this->instance_form_fields = array(
			'title'          => array(
				'title'       => __( 'Name', 'logillo-shipping' ),
				'type'        => 'text',
				'description' => __( "Shown for a service whose carrier Logillo doesn't name to your account.", 'logillo-shipping' ),
				'default'     => __( 'Delivery', 'logillo-shipping' ),
			),
			'price_mode'     => array(
				'title'   => __( 'Price', 'logillo-shipping' ),
				'type'    => 'select',
				'default' => 'live',
				'options' => array(
					'live'  => __( "Logillo's live price, with your markup", 'logillo-shipping' ),
					'fixed' => __( 'A price you fix', 'logillo-shipping' ),
				),
			),
			'fixed_cost'     => array(
				'title'       => __( 'Fixed price', 'logillo-shipping' ),
				'type'        => 'price',
				'description' => __( 'With a fixed price, booking takes the cheapest courier service, or the cheapest of the speed below.', 'logillo-shipping' ),
				'default'     => '',
			),
			'fixed_tier'     => array(
				'title'   => __( 'Speed booked at a fixed price', 'logillo-shipping' ),
				'type'    => 'select',
				'default' => '',
				'options' => array(
					''         => __( 'Any — the cheapest', 'logillo-shipping' ),
					'economy'  => __( 'Economy', 'logillo-shipping' ),
					'standard' => __( 'Standard', 'logillo-shipping' ),
					'express'  => __( 'Express', 'logillo-shipping' ),
				),
			),
			'display'        => array(
				'title'   => __( 'Offer at live prices', 'logillo-shipping' ),
				'type'    => 'select',
				'default' => 'tiers',
				'options' => array(
					'tiers'    => __( 'The cheapest of each speed (economy, standard, express)', 'logillo-shipping' ),
					'cheapest' => __( 'Only the cheapest', 'logillo-shipping' ),
					'all'      => __( 'Every service', 'logillo-shipping' ),
				),
			),
			'markup_percent' => array(
				'title'       => __( 'Markup, %', 'logillo-shipping' ),
				'type'        => 'text',
				'description' => __( "Added to Logillo's price, which excludes VAT.", 'logillo-shipping' ),
				'default'     => '0',
			),
			'markup_fixed'   => array(
				'title'   => __( 'Markup, fixed amount', 'logillo-shipping' ),
				'type'    => 'price',
				'default' => '0',
			),
			'round_to'       => array(
				'title'   => __( 'Round up to', 'logillo-shipping' ),
				'type'    => 'select',
				'default' => '0',
				'options' => array(
					'0'   => __( 'No rounding', 'logillo-shipping' ),
					'0.1' => '0.10',
					'0.5' => '0.50',
					'1'   => '1.00',
				),
			),
			'free_from'      => array(
				'title'       => __( 'Free from', 'logillo-shipping' ),
				'type'        => 'price',
				'description' => __( 'Cart subtotal from which the cheapest service is free. Blank: never.', 'logillo-shipping' ),
				'default'     => '',
			),
			'fallback_cost'  => array(
				'title'       => __( 'Price when Logillo has none', 'logillo-shipping' ),
				'type'        => 'price',
				'description' => __( 'Offered when no price arrives in time. Blank: offer nothing.', 'logillo-shipping' ),
				'default'     => '',
			),
			'tax_status'     => array(
				'title'   => __( 'Tax status', 'logillo-shipping' ),
				'type'    => 'select',
				'default' => 'taxable',
				'options' => array(
					'taxable' => __( 'Taxable', 'logillo-shipping' ),
					'none'    => _x( 'None', 'Tax status', 'logillo-shipping' ),
				),
			),
		);
	}

	public function calculate_shipping( $package = array() ) {
		$settings = Settings::get();
		if ( '' === $settings['party_id'] || '' === trim( $settings['api_key'] ) ) {
			return;
		}
		if ( 'fixed' === $this->get_option( 'price_mode', 'live' ) ) {
			$this->add_fixed_rate( $package );
			return;
		}
		$request = Quoter::request_for_package( $package, $settings );
		if ( ! $request ) {
			return;
		}
		try {
			$result = Quoter::price( $request, max( 3, (int) $settings['quote_timeout'] ) );
		} catch ( ApiError $e ) {
			Plugin::log( 'Pricing the cart failed: ' . $e->describe(), 'error' );
			$result = null;
		}
		$quotes = $result ? RateBook::select( $result['quotes'], $this->get_option( 'display', 'tiers' ), get_woocommerce_currency() ) : array();
		if ( ! $quotes ) {
			$this->add_fallback_rate( $package );
			return;
		}

		$free_from = (string) $this->get_option( 'free_from', '' );
		$subtotal  = isset( $package['cart_subtotal'] ) ? (float) $package['cart_subtotal'] : 0.0;
		$free      = '' !== trim( $free_from ) && $subtotal >= (float) wc_format_decimal( $free_from );
		foreach ( $quotes as $index => $quote ) {
			$cost = RateBook::shopper_cost(
				$quote['sellPrice'],
				(float) wc_format_decimal( $this->get_option( 'markup_percent', '0' ) ),
				(float) wc_format_decimal( $this->get_option( 'markup_fixed', '0' ) ),
				(float) $this->get_option( 'round_to', '0' )
			);
			$this->add_rate(
				array(
					'id'        => $this->get_rate_id( $quote['id'] ),
					'label'     => $this->rate_label( $quote ),
					'cost'      => $free && 0 === $index ? 0 : $cost,
					'package'   => $package,
					'meta_data' => array(
						'_logillo_quote_id'    => $quote['id'],
						'_logillo_pricing_id'  => $result['pricingId'],
						'_logillo_pickup_date' => $result['pickupDate'],
						'_logillo_valid_until' => isset( $quote['validUntil'] ) ? $quote['validUntil'] : '',
						'_logillo_pickup_mode' => isset( $quote['pickupMode'] ) ? $quote['pickupMode'] : '',
						'_logillo_service_id'  => isset( $quote['carrierServiceId'] ) ? $quote['carrierServiceId'] : '',
						'_logillo_tier'        => RateBook::tier_of( $quote ),
						'_logillo_sell_price'  => (int) $quote['sellPrice'],
						'_logillo_currency'    => isset( $quote['currency'] ) ? $quote['currency'] : '',
					),
				)
			);
		}
	}

	/**
	 * The shop's own price: no price search at checkout. Booking prices the
	 * order and takes the cheapest courier service of the speed chosen.
	 */
	private function add_fixed_rate( array $package ) {
		$cost = trim( (string) $this->get_option( 'fixed_cost', '' ) );
		if ( '' === $cost ) {
			return;
		}
		$free_from = (string) $this->get_option( 'free_from', '' );
		$subtotal  = isset( $package['cart_subtotal'] ) ? (float) $package['cart_subtotal'] : 0.0;
		$free      = '' !== trim( $free_from ) && $subtotal >= (float) wc_format_decimal( $free_from );
		$this->add_rate(
			array(
				'id'        => $this->get_rate_id( 'fixed' ),
				'label'     => $this->title,
				'cost'      => $free ? 0 : (float) wc_format_decimal( $cost ),
				'package'   => $package,
				'meta_data' => array( '_logillo_tier' => (string) $this->get_option( 'fixed_tier', '' ) ),
			)
		);
	}

	private function add_fallback_rate( array $package ) {
		$fallback = trim( (string) $this->get_option( 'fallback_cost', '' ) );
		if ( '' === $fallback ) {
			return;
		}
		$this->add_rate(
			array(
				'id'      => $this->get_rate_id( 'fallback' ),
				'label'   => $this->title,
				'cost'    => (float) wc_format_decimal( $fallback ),
				'package' => $package,
			)
		);
	}

	/** The service's name, else its speed, else the zone's name; with the delivery estimate. */
	private function rate_label( array $quote ) {
		$name = trim( (string) ( isset( $quote['carrierServiceName'] ) ? $quote['carrierServiceName'] : '' ) );
		if ( '' === $name ) {
			$name = trim( (string) ( isset( $quote['carrierName'] ) ? $quote['carrierName'] : '' ) );
		}
		if ( '' === $name && ! empty( $quote['serviceTier']['name'] ) ) {
			/* translators: 1: the zone's name for Logillo delivery, 2: a speed such as Economy */
			$name = sprintf( __( '%1$s, %2$s', 'logillo-shipping' ), $this->title, $quote['serviceTier']['name'] );
		}
		if ( '' === $name ) {
			$name = $this->title;
		}
		$estimate = self::estimate( $quote );
		return '' === $estimate ? $name : sprintf( '%s (%s)', $name, $estimate );
	}

	/** When the carrier says the parcel arrives: a date, a transit time, or nothing. */
	public static function estimate( array $quote ) {
		if ( ! empty( $quote['deliveryEstimateTo'] ) ) {
			$day = substr( (string) $quote['deliveryEstimateTo'], 0, 10 );
			$at  = strtotime( $day . ' 12:00:00 UTC' );
			if ( $at ) {
				/* translators: %s: a date */
				return sprintf( __( 'delivery by %s', 'logillo-shipping' ), date_i18n( get_option( 'date_format' ), $at ) );
			}
		}
		$min  = isset( $quote['transitTimeMin'] ) ? (int) $quote['transitTimeMin'] : 0;
		$max  = isset( $quote['transitTimeMax'] ) ? (int) $quote['transitTimeMax'] : 0;
		$unit = isset( $quote['transitTimeUnit'] ) ? (string) $quote['transitTimeUnit'] : '';
		if ( $max <= 0 || '' === $unit ) {
			return '';
		}
		$span = $min > 0 && $min < $max ? $min . '–' . $max : (string) $max;
		switch ( $unit ) {
			case 'business_days':
				/* translators: %s: a number of days, or a range such as 2–3 */
				return sprintf( _n( '%s business day', '%s business days', $max, 'logillo-shipping' ), $span );
			case 'calendar_days':
				/* translators: %s: a number of days, or a range such as 2–3 */
				return sprintf( _n( '%s day', '%s days', $max, 'logillo-shipping' ), $span );
			case 'hours':
				/* translators: %s: a number of hours, or a range such as 24–48 */
				return sprintf( _n( '%s hour', '%s hours', $max, 'logillo-shipping' ), $span );
		}
		return '';
	}
}
