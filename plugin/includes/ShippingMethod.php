<?php
namespace Logillo\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * The Logillo shipping method: live Logillo prices at checkout, in the
 * shipping zones the shop adds it to.
 */
class ShippingMethod extends \WC_Shipping_Method {
	public function __construct( $instance_id = 0 ) {
		$this->id                 = Plugin::METHOD_ID;
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = __( 'Logillo', 'logillo-shipping' );
		$this->method_description = __( 'Live transport prices from Logillo at checkout. Book the order with Logillo from the order page, print the carrier label and follow the delivery.', 'logillo-shipping' );
		$this->supports           = array( 'shipping-zones', 'instance-settings', 'instance-settings-modal', 'settings' );
		$this->init();
	}

	public function init() {
		$this->init_form_fields();
		$this->init_instance_form_fields();
		$this->init_settings();
		$this->title      = $this->get_option( 'title', __( 'Delivery', 'logillo-shipping' ) );
		$this->tax_status = $this->get_option( 'tax_status', 'taxable' );
		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/** The shop-wide settings: the connection, the collection address and parcels. */
	public function init_form_fields() {
		$settings          = Settings::get();
		$connected         = '' !== $settings['party_name']
			/* translators: %s: the company the API key belongs to */
			? sprintf( __( 'Connected to %s.', 'logillo-shipping' ), $settings['party_name'] )
			: __( 'Not connected yet: save a key to connect.', 'logillo-shipping' );
		$this->form_fields = array(
			'connection'           => array(
				'title'       => __( 'Connection', 'logillo-shipping' ),
				'type'        => 'title',
				'description' => __( 'Create an integration under Company → Integrations in the Logillo portal, give it an API key, and paste the key here.', 'logillo-shipping' ),
			),
			'api_key'              => array(
				'title'       => __( 'API key', 'logillo-shipping' ),
				'type'        => 'password',
				'description' => $connected,
				'default'     => '',
			),
			'api_base'             => array(
				'title'       => __( 'API address', 'logillo-shipping' ),
				'type'        => 'text',
				'description' => __( 'Leave as it is unless Logillo tells you otherwise.', 'logillo-shipping' ),
				'default'     => 'https://api.logillo.com/api/v1',
			),
			'collection'           => array(
				'title'       => __( 'Collection', 'logillo-shipping' ),
				'type'        => 'title',
				'description' => __( 'Where carriers collect your parcels. Blank address fields take the store address from WooCommerce → Settings → General. Carriers need a contact phone to book.', 'logillo-shipping' ),
			),
			'pickup_company'       => array(
				'title'   => __( 'Company', 'logillo-shipping' ),
				'type'    => 'text',
				'default' => '',
			),
			'pickup_contact_name'  => array(
				'title'   => __( 'Contact person', 'logillo-shipping' ),
				'type'    => 'text',
				'default' => '',
			),
			'pickup_phone'         => array(
				'title'   => __( 'Contact phone', 'logillo-shipping' ),
				'type'    => 'text',
				'default' => '',
			),
			'pickup_email'         => array(
				'title'   => __( 'Contact email', 'logillo-shipping' ),
				'type'    => 'email',
				'default' => '',
			),
			'pickup_street1'       => array(
				'title'   => __( 'Street', 'logillo-shipping' ),
				'type'    => 'text',
				'default' => '',
			),
			'pickup_street2'       => array(
				'title'   => __( 'Street, second line', 'logillo-shipping' ),
				'type'    => 'text',
				'default' => '',
			),
			'pickup_city'          => array(
				'title'   => __( 'City', 'logillo-shipping' ),
				'type'    => 'text',
				'default' => '',
			),
			'pickup_postcode'      => array(
				'title'   => __( 'Postcode', 'logillo-shipping' ),
				'type'    => 'text',
				'default' => '',
			),
			'pickup_country'       => array(
				'title'       => __( 'Country code', 'logillo-shipping' ),
				'type'        => 'text',
				'description' => __( 'Two letters, such as EE.', 'logillo-shipping' ),
				'default'     => '',
			),
			'handling_days'        => array(
				'title'       => __( 'Days to prepare an order', 'logillo-shipping' ),
				'type'        => 'number',
				'description' => __( 'Working days between the order and its collection.', 'logillo-shipping' ),
				'default'     => '0',
			),
			'cutoff_time'          => array(
				'title'       => __( 'Same-day cut-off', 'logillo-shipping' ),
				'type'        => 'text',
				'description' => __( 'Orders after this time (HH:MM) are collected on the next working day.', 'logillo-shipping' ),
				'default'     => '14:00',
			),
			'register_pickup'      => array(
				'title'       => __( 'Courier pickup', 'logillo-shipping' ),
				'type'        => 'checkbox',
				'label'       => __( 'Order the courier with the booking', 'logillo-shipping' ),
				'description' => __( 'For services the courier collects on request. Leave it off when you hand parcels in yourself or have a regular pickup.', 'logillo-shipping' ),
				'default'     => 'yes',
			),
			'pickup_from'          => array(
				'title'   => __( 'Parcels ready from', 'logillo-shipping' ),
				'type'    => 'text',
				'default' => '09:00',
			),
			'pickup_to'            => array(
				'title'   => __( 'Collect by', 'logillo-shipping' ),
				'type'    => 'text',
				'default' => '17:00',
			),
			'parcels'              => array(
				'title'       => __( 'Parcels', 'logillo-shipping' ),
				'type'        => 'title',
				'description' => __( 'An order ships as one box, grown to fit its largest product, split into more boxes when it is heavier than the limit. Give your products weights and sizes for the best prices.', 'logillo-shipping' ),
			),
			'box_length'           => array(
				'title'   => __( 'Box length, cm', 'logillo-shipping' ),
				'type'    => 'number',
				'default' => '30',
			),
			'box_width'            => array(
				'title'   => __( 'Box width, cm', 'logillo-shipping' ),
				'type'    => 'number',
				'default' => '20',
			),
			'box_height'           => array(
				'title'   => __( 'Box height, cm', 'logillo-shipping' ),
				'type'    => 'number',
				'default' => '15',
			),
			'packaging_weight'     => array(
				'title'   => __( 'Packaging weight per box, kg', 'logillo-shipping' ),
				'type'    => 'text',
				'default' => '0.2',
			),
			'default_weight'       => array(
				'title'       => __( 'Weight of a product without one, kg', 'logillo-shipping' ),
				'type'        => 'text',
				'default'     => '0.5',
			),
			'max_parcel_weight'    => array(
				'title'   => __( 'Heaviest box, kg', 'logillo-shipping' ),
				'type'    => 'text',
				'default' => '25',
			),
			'behaviour'            => array(
				'title' => __( 'Behaviour', 'logillo-shipping' ),
				'type'  => 'title',
			),
			'quote_timeout'        => array(
				'title'       => __( 'Wait for prices, seconds', 'logillo-shipping' ),
				'type'        => 'number',
				'description' => __( 'How long checkout waits for the carriers. Most answer within 10 seconds.', 'logillo-shipping' ),
				'default'     => '20',
			),
			'complete_on_delivery' => array(
				'title'   => __( 'Delivered orders', 'logillo-shipping' ),
				'type'    => 'checkbox',
				'label'   => __( 'Mark the order completed when the carrier delivers it', 'logillo-shipping' ),
				'default' => 'no',
			),
			'debug'                => array(
				'title'       => __( 'Debug log', 'logillo-shipping' ),
				'type'        => 'checkbox',
				'label'       => __( 'Log price searches and bookings', 'logillo-shipping' ),
				'description' => __( 'In WooCommerce → Status → Logs, source "logillo". Errors are always logged.', 'logillo-shipping' ),
				'default'     => 'no',
			),
		);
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
			'display'        => array(
				'title'   => __( 'Offer', 'logillo-shipping' ),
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

	/**
	 * Saves the settings; the shop-wide save also connects the key, keeping
	 * the company it acts for.
	 */
	public function process_admin_options() {
		$saved = parent::process_admin_options();
		if ( ! $this->instance_id ) {
			self::connect();
		}
		return $saved;
	}

	public static function connect() {
		$settings = Settings::get();
		if ( '' === trim( $settings['api_key'] ) ) {
			Settings::update( array( 'party_id' => '', 'party_name' => '' ) );
			return;
		}
		try {
			$company = Plugin::api()->own_company();
			if ( ! is_array( $company ) || empty( $company['id'] ) ) {
				throw new ApiError( 'NO_COMPANY', __( 'The key belongs to no company in Logillo.', 'logillo-shipping' ) );
			}
			$name = isset( $company['legalEntity']['name'] ) ? (string) $company['legalEntity']['name'] : (string) $company['id'];
			Settings::update( array( 'party_id' => (string) $company['id'], 'party_name' => $name ) );
			if ( class_exists( 'WC_Admin_Settings' ) ) {
				/* translators: %s: the company the API key belongs to */
				\WC_Admin_Settings::add_message( sprintf( __( 'Connected to Logillo as %s.', 'logillo-shipping' ), $name ) );
			}
		} catch ( ApiError $e ) {
			Settings::update( array( 'party_id' => '', 'party_name' => '' ) );
			Plugin::log( 'Connecting the key failed: ' . $e->describe(), 'error' );
			if ( class_exists( 'WC_Admin_Settings' ) ) {
				/* translators: %s: what Logillo answered */
				\WC_Admin_Settings::add_error( sprintf( __( 'Logillo did not accept the key: %s', 'logillo-shipping' ), $e->describe() ) );
			}
		}
	}

	public function calculate_shipping( $package = array() ) {
		$settings = Settings::get();
		if ( '' === $settings['party_id'] || '' === trim( $settings['api_key'] ) ) {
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
