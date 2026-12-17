<?php
namespace Logillo\Shipping;

use Logillo\Marketplace\ApiError;
use Logillo\Marketplace\SettingsRules;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's shop-wide settings as their own section, WooCommerce →
 * Settings → Shipping → Logillo, laid out in the order a shop owner sets the
 * plugin up: a checklist of where the shop stands, then Connection; once
 * Logillo accepts the key, the collection address, shipping options (Sync
 * networks), parcels and behaviour. A value that fails its check
 * (SettingsRules) is not saved; the page says why at the field. The first
 * sync runs by itself once the key and the collection address are both in.
 * Every field is stored in one option, Settings::OPTION.
 *
 * The section's id differs from the courier method's: WooCommerce saves a
 * section named after a shipping method as that method's own settings.
 */
final class SettingsPage {
	const SECTION = 'logillo-settings';

	public static function register() {
		add_filter( 'woocommerce_get_sections_shipping', array( self::class, 'sections' ) );
		add_filter( 'woocommerce_get_settings_shipping', array( self::class, 'settings' ), 10, 2 );
		add_action( 'woocommerce_admin_field_logillo_test', array( self::class, 'test_button' ) );
		add_action( 'woocommerce_admin_field_logillo_setup', array( self::class, 'checklist' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Settings::OPTION, array( self::class, 'sanitize' ), 10, 3 );
		add_action( 'woocommerce_settings_save_shipping', array( self::class, 'before_save' ) );
		add_action( 'woocommerce_update_options_shipping', array( self::class, 'saved' ) );
		add_action( 'wp_ajax_logillo_test_connection', array( self::class, 'ajax_test_connection' ) );
	}

	/** The section's address in the admin. */
	public static function url() {
		return admin_url( 'admin.php?page=wc-settings&tab=shipping&section=' . self::SECTION );
	}

	public static function sections( $sections ) {
		$sections[ self::SECTION ] = __( 'Logillo', 'logillo-shipping' );
		return $sections;
	}

	public static function settings( $settings, $section ) {
		return self::SECTION === $section ? self::fields() : $settings;
	}

	/** @var array|null The settings before this save, while it runs. */
	private static $before = null;
	/** @var array|null This save's values so far, as the page sent them: field => value. */
	private static $raw = null;
	/** @var array This save's errors: field => message. */
	private static $errors = array();

	/** Before the section is saved: what the settings were, for saved() to compare. */
	public static function before_save() {
		global $current_section;
		if ( self::SECTION === $current_section ) {
			self::$before = Settings::get();
			self::$raw    = array();
			self::$errors = array();
		}
	}

	/**
	 * Each of the section's values as WooCommerce saves it, field by field in
	 * the page's order: as the rules leave it, or null — not saved, the
	 * earlier value kept — when it breaks them. A rule comparing two fields
	 * (collect by after ready from; the postcode of the country) is checked
	 * at the second, so the page lists them in that order.
	 */
	public static function sanitize( $value, $option, $raw ) {
		if ( ! preg_match( '/\[([a-z0-9_]+)\]$/', (string) $option['id'], $m ) || 'checkbox' === $option['type'] ) {
			return $value;
		}
		$key = $m[1];
		if ( null === self::$raw ) {
			self::before_save();
		}
		self::$raw[ $key ] = sanitize_text_field( (string) $raw );
		list( $values, $errors ) = self::check( self::$raw );
		if ( isset( $errors[ $key ] ) ) {
			self::$errors[ $key ] = $errors[ $key ];
			return null;
		}
		return array_key_exists( $key, $values ) ? $values[ $key ] : $value;
	}

	/** Values checked against the rules: array( values, errors as field => message ). */
	private static function check( array $fields ) {
		list( $values, $codes ) = SettingsRules::check(
			$fields,
			array_keys( WC()->countries->get_countries() ),
			array( 'region' => array_keys( Regions::options() ) )
		);
		$errors = array();
		foreach ( $codes as $key => $error ) {
			$errors[ $key ] = self::message( $key, $error[0], $error[1] );
		}
		if ( ! isset( $errors['pickup_postcode'] ) && ! empty( $values['pickup_postcode'] ) && ! empty( $values['pickup_country'] ) && ! \WC_Validation::is_postcode( $values['pickup_postcode'], $values['pickup_country'] ) ) {
			/* translators: %s: a country */
			$errors['pickup_postcode'] = sprintf( __( 'Not a postcode of %s.', 'logillo-shipping' ), WC()->countries->get_countries()[ $values['pickup_country'] ] );
			unset( $values['pickup_postcode'] );
		}
		return array( $values, $errors );
	}

	/** A rule's error in the shop owner's words. */
	private static function message( $key, $code, array $params ) {
		switch ( $code ) {
			case 'required':
				return 'api_key' === $key ? __( 'Paste the API key of your Logillo integration.', 'logillo-shipping' ) : __( 'Required.', 'logillo-shipping' );
			case 'phone':
				return __( 'Enter a phone number, such as +372 5555 5555.', 'logillo-shipping' );
			case 'email':
				return __( 'Enter an email address.', 'logillo-shipping' );
			case 'country':
				return __( 'Choose a country.', 'logillo-shipping' );
			case 'time':
				return __( 'Enter a time as HH:MM, such as 14:00.', 'logillo-shipping' );
			case 'later':
				/* translators: %s: a time, such as 09:00 */
				return sprintf( __( 'Must be later than %s.', 'logillo-shipping' ), $params['time'] );
			case 'whole':
				return __( 'Enter a whole number.', 'logillo-shipping' );
			case 'number':
				return __( 'Enter a number.', 'logillo-shipping' );
			case 'range':
				/* translators: 1: the lowest number allowed, 2: the highest */
				return sprintf( __( 'Enter a number from %1$s to %2$s.', 'logillo-shipping' ), $params['low'], $params['high'] );
		}
		return __( 'Choose one of the options.', 'logillo-shipping' );
	}

	/**
	 * After the section is saved: what was not saved and why; the key checked
	 * with Logillo when it or the region changed; the first sync started once
	 * the key and the collection address are both in.
	 */
	public static function saved() {
		global $current_section;
		if ( self::SECTION !== $current_section ) {
			return;
		}
		$before       = self::$before ?: Settings::get();
		$errors       = self::$errors;
		self::$raw    = null;
		self::$before = null;
		if ( $errors ) {
			$labels = Setup::labels();
			\WC_Admin_Settings::add_error( __( 'These were not saved; see the fields marked below:', 'logillo-shipping' ) );
			foreach ( $errors as $key => $message ) {
				\WC_Admin_Settings::add_error( ( isset( $labels[ $key ] ) ? $labels[ $key ] : $key ) . ': ' . $message );
			}
			set_transient( 'logillo_settings_errors_' . get_current_user_id(), $errors, MINUTE_IN_SECONDS );
		}
		$after = Settings::get();
		if ( $before['api_key'] !== $after['api_key'] || $before['region'] !== $after['region'] || ! Setup::connected( $before ) ) {
			self::connect();
			$after = Settings::get();
		}
		$was_ready = Setup::connected( $before ) && ! Setup::missing( $before );
		if ( Setup::ready() && ( ! $was_ready || $before['party_id'] !== $after['party_id'] ) ) {
			NetworkSync::start();
		}
	}

	private static function field( $key ) {
		return Settings::OPTION . '[' . $key . ']';
	}

	private static function fields() {
		$settings  = Settings::get();
		$connected = Setup::connected( $settings );
		$labels    = Setup::labels();
		$status    = $connected
			/* translators: %s: the company the API key belongs to */
			? sprintf( __( 'Connected to %s.', 'logillo-shipping' ), $settings['party_name'] )
			: __( 'Not connected yet: paste the key and save.', 'logillo-shipping' );
		$text      = static function ( $key, $type = 'text', $desc = '', array $more = array() ) use ( $labels ) {
			return array(
				'id'    => self::field( $key ),
				'title' => $labels[ $key ],
				'type'  => $type,
				'desc'  => $desc,
			) + $more;
		};
		$required  = static function ( array $field ) {
			$field['title'] .= ' *';
			return $field;
		};
		$check     = static function ( $key, $title, $label, $tip = '' ) {
			return array(
				'id'       => self::field( $key ),
				'title'    => $title,
				'type'     => 'checkbox',
				'desc'     => $label,
				'desc_tip' => $tip,
			);
		};
		$fields = array(
			array(
				'id'        => 'logillo_setup',
				'title'     => __( 'Setup', 'logillo-shipping' ),
				'type'      => 'logillo_setup',
				'is_option' => false,
			),
			array(
				'id'    => 'logillo_connection',
				'title' => __( 'Connection', 'logillo-shipping' ),
				'type'  => 'title',
				'desc'  => __( 'Create an integration under My Company → Integrations in the Logillo portal, give it the role Logistician and an API key, and paste the key here.', 'logillo-shipping' ),
			),
			$required( $text( 'api_key', 'password', $status ) ),
			$text( 'region', 'select', __( 'The Logillo region your company is in. Logillo tells you which.', 'logillo-shipping' ), array( 'options' => Regions::options(), 'default' => Regions::DEFAULT_REGION ) ),
			array(
				'id'        => 'logillo_test',
				'title'     => __( 'Check the key', 'logillo-shipping' ),
				'type'      => 'logillo_test',
				'is_option' => false,
			),
			array( 'id' => 'logillo_connection', 'type' => 'sectionend' ),
		);
		if ( ! $connected ) {
			return $fields;
		}
		return array_merge(
			$fields,
			array(
				array(
					'id'    => 'logillo_collection',
					'title' => __( 'Collection', 'logillo-shipping' ),
					'type'  => 'title',
					'desc'  => __( 'Where and when carriers collect your parcels. Logillo needs every field marked * to price and book; the fields start from your store address (WooCommerce → Settings → General).', 'logillo-shipping' ),
				),
				$required( $text( 'pickup_company' ) ),
				$required( $text( 'pickup_contact_name' ) ),
				$required( $text( 'pickup_phone', 'text', __( 'Carriers call this number on collection.', 'logillo-shipping' ) ) ),
				$text( 'pickup_email', 'email' ),
				$required( $text( 'pickup_country', 'select', '', array( 'options' => array( '' => '—' ) + WC()->countries->get_countries(), 'class' => 'wc-enhanced-select' ) ) ),
				$required( $text( 'pickup_street1' ) ),
				$text( 'pickup_street2' ),
				$required( $text( 'pickup_postcode' ) ),
				$required( $text( 'pickup_city' ) ),
				$text( 'handling_days', 'number', __( 'Working days between the order and its collection.', 'logillo-shipping' ), array( 'default' => '0' ) ),
				$text( 'cutoff_time', 'text', __( 'Orders after this time (HH:MM) are collected on the next working day.', 'logillo-shipping' ), array( 'default' => '14:00' ) ),
				$check( 'register_pickup', __( 'Courier pickup', 'logillo-shipping' ), __( 'Order the courier with the booking', 'logillo-shipping' ), __( 'For services the courier collects on request. Leave it off when you hand parcels in yourself or have a regular pickup.', 'logillo-shipping' ) ) + array( 'default' => 'yes' ),
				$text( 'pickup_from', 'text', __( 'HH:MM', 'logillo-shipping' ), array( 'default' => '09:00' ) ),
				$text( 'pickup_to', 'text', __( 'HH:MM', 'logillo-shipping' ), array( 'default' => '17:00' ) ),
				array( 'id' => 'logillo_collection', 'type' => 'sectionend' ),

				array(
					'id'    => 'logillo_networks',
					'title' => __( 'Shipping options', 'logillo-shipping' ),
					'type'  => 'title',
					'desc'  => __( 'Your shipping zones offer Logillo as a "Logillo courier" option, at Logillo\'s live price, and a "Logillo parcel terminal" option per network, at a price you fix. Sync networks adds them for you, switched off, for you to review in the zones.', 'logillo-shipping' ),
				),
				$text( 'terminal_default_price', 'text', __( 'The price of an option the sync adds, until you change it there.', 'logillo-shipping' ), array( 'default' => '0' ) ),
				array(
					'id'        => 'logillo_sync',
					'title'     => __( 'Sync with your contract', 'logillo-shipping' ),
					'type'      => 'logillo_sync',
					'is_option' => false,
				),
				array( 'id' => 'logillo_networks', 'type' => 'sectionend' ),

				array(
					'id'    => 'logillo_parcels',
					'title' => __( 'Parcels', 'logillo-shipping' ),
					'type'  => 'title',
					'desc'  => __( 'An order ships as one box, grown to fit its largest product, split into more boxes when it is heavier than the limit. Give your products weights and sizes for the best prices.', 'logillo-shipping' ),
				),
				$text( 'box_length', 'text', '', array( 'default' => '30' ) ),
				$text( 'box_width', 'text', '', array( 'default' => '20' ) ),
				$text( 'box_height', 'text', '', array( 'default' => '15' ) ),
				$text( 'packaging_weight', 'text', '', array( 'default' => '0.2' ) ),
				$text( 'default_weight', 'text', '', array( 'default' => '0.5' ) ),
				$text( 'max_parcel_weight', 'text', '', array( 'default' => '25' ) ),
				array( 'id' => 'logillo_parcels', 'type' => 'sectionend' ),

				array(
					'id'    => 'logillo_behaviour',
					'title' => __( 'Behaviour', 'logillo-shipping' ),
					'type'  => 'title',
				),
				$text( 'quote_timeout', 'text', __( 'How long checkout waits for the carriers. Most answer within 10 seconds.', 'logillo-shipping' ), array( 'default' => '20' ) ),
				$check( 'complete_on_delivery', __( 'Delivered orders', 'logillo-shipping' ), __( 'Mark the order completed when the carrier delivers it', 'logillo-shipping' ) ) + array( 'default' => 'no' ),
				$check( 'debug', __( 'Debug log', 'logillo-shipping' ), __( 'Log price searches and bookings', 'logillo-shipping' ), __( 'In WooCommerce → Status → Logs, source "logillo". Errors are always logged.', 'logillo-shipping' ) ) + array( 'default' => 'no' ),
				array( 'id' => 'logillo_behaviour', 'type' => 'sectionend' ),
			)
		);
	}

	/** Where the shop stands: connected, collection address, shipping options; and the fields not saved, marked. */
	public static function checklist() {
		$settings  = Settings::get();
		$connected = Setup::connected( $settings );
		$missing   = Setup::missing( $settings );
		$labels    = Setup::labels();
		$options   = Setup::options();
		$sync      = NetworkSync::state();
		$field     = static function ( $key ) use ( $labels ) {
			return '<a href="#" data-logillo-field="' . esc_attr( self::field( $key ) ) . '">' . esc_html( $labels[ $key ] ) . '</a>';
		};
		$zones     = '<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipping' ) ) . '">' . esc_html__( 'Shipping zones', 'logillo-shipping' ) . '</a>';
		$steps     = array();

		$steps[] = $connected
			/* translators: 1: the company the key belongs to, 2: a Logillo region */
			? array( 'done', __( 'Connected to Logillo', 'logillo-shipping' ), esc_html( sprintf( __( '%1$s, %2$s.', 'logillo-shipping' ), $settings['party_name'], Regions::options()[ $settings['region'] ] ?? $settings['region'] ) ) )
			: array( 'todo', __( 'Connect to Logillo', 'logillo-shipping' ), esc_html__( 'Paste the API key of your Logillo integration below and save. The other settings open once Logillo accepts it.', 'logillo-shipping' ) );

		if ( ! $connected ) {
			$steps[] = array( 'later', __( 'Collection address', 'logillo-shipping' ), esc_html__( 'Opens once connected.', 'logillo-shipping' ) );
		} elseif ( $missing ) {
			$steps[] = array( 'todo', __( 'Collection address', 'logillo-shipping' ), esc_html__( 'Fill in:', 'logillo-shipping' ) . ' ' . implode( ', ', array_map( $field, $missing ) ) );
		} else {
			$steps[] = array( 'done', __( 'Collection address', 'logillo-shipping' ), esc_html( implode( ', ', array_filter( array( $settings['pickup_street1'], trim( $settings['pickup_postcode'] . ' ' . $settings['pickup_city'] ), $settings['pickup_country'] ) ) ) ) );
		}

		if ( ! $connected || $missing ) {
			$steps[] = array( 'later', __( 'Shipping options', 'logillo-shipping' ), esc_html__( 'Added by themselves once the two steps above are done.', 'logillo-shipping' ) );
		} elseif ( 'running' === ( $sync['status'] ?? '' ) ) {
			$steps[] = array( 'todo', __( 'Shipping options', 'logillo-shipping' ), esc_html__( 'Adding your shipping options…', 'logillo-shipping' ) );
		} elseif ( ! $options['added'] ) {
			$steps[] = array( 'todo', __( 'Shipping options', 'logillo-shipping' ), esc_html( empty( $sync['finished'] ) ? __( 'Not added yet: press Sync networks under Shipping options.', 'logillo-shipping' ) : __( 'None added: see the results under Shipping options.', 'logillo-shipping' ) ) );
		} elseif ( ! $options['on'] ) {
			/* translators: 1: how many options, 2: a link to the shipping zones */
			$steps[] = array( 'todo', __( 'Shipping options', 'logillo-shipping' ), sprintf( esc_html__( '%1$d added, none switched on yet: set their prices and switch them on in %2$s.', 'logillo-shipping' ), $options['added'], $zones ) );
		} else {
			/* translators: 1: how many are on, 2: how many there are, 3: a link to the shipping zones */
			$steps[] = array( 'done', __( 'Shipping options', 'logillo-shipping' ), sprintf( esc_html__( '%1$d of %2$d switched on, in %3$s.', 'logillo-shipping' ), $options['on'], $options['added'], $zones ) );
		}

		$errors = get_transient( 'logillo_settings_errors_' . get_current_user_id() );
		delete_transient( 'logillo_settings_errors_' . get_current_user_id() );
		$marks = array();
		foreach ( is_array( $errors ) ? $errors : array() as $key => $message ) {
			$marks[ self::field( $key ) ] = $message;
		}
		?>
		<div class="logillo-setup" style="background:#fff;border:1px solid #c3c4c7;padding:12px 16px;margin:16px 0;max-width:900px">
			<h2 style="margin:0 0 8px"><?php esc_html_e( 'Setup', 'logillo-shipping' ); ?></h2>
			<ol style="list-style:none;margin:0;padding:0">
			<?php foreach ( $steps as $i => $step ) : ?>
				<li style="display:flex;gap:12px;padding:8px 0;<?php echo 'later' === $step[0] ? 'opacity:.6;' : ''; ?><?php echo $i ? 'border-top:1px solid #f0f0f1;' : ''; ?>">
					<span style="width:22px;text-align:center;font-weight:700;color:<?php echo 'done' === $step[0] ? '#007017' : ( 'todo' === $step[0] ? '#b26200' : '#646970' ); ?>"><?php echo 'done' === $step[0] ? '✓' : (int) ( $i + 1 ); ?></span>
					<span><strong><?php echo esc_html( $step[1] ); ?></strong><br><?php echo wp_kses_post( $step[2] ); ?></span>
				</li>
			<?php endforeach; ?>
			</ol>
			<?php if ( $connected && ! $missing && $options['on'] ) : ?>
				<p style="margin:8px 0 0;color:#007017"><strong><?php esc_html_e( 'Your checkout offers Logillo.', 'logillo-shipping' ); ?></strong></p>
			<?php endif; ?>
		</div>
		<script>
		document.addEventListener( 'DOMContentLoaded', function () {
			function input( id ) { return document.getElementById( id ); }
			var marks = <?php echo wp_json_encode( (object) $marks ); ?>, first = null;
			Object.keys( marks ).forEach( function ( id ) {
				var el = input( id );
				if ( ! el ) { return; }
				el.style.borderColor = '#d63638';
				var help = document.createElement( 'p' );
				help.className = 'description';
				help.style.color = '#d63638';
				help.textContent = marks[ id ];
				el.parentNode.appendChild( help );
				first = first || el;
			} );
			if ( first ) { first.scrollIntoView( { block: 'center' } ); first.focus(); }
			document.querySelectorAll( '[data-logillo-field]' ).forEach( function ( link ) {
				link.addEventListener( 'click', function ( event ) {
					event.preventDefault();
					var el = input( link.getAttribute( 'data-logillo-field' ) );
					if ( el ) { el.scrollIntoView( { block: 'center' } ); el.focus(); }
				} );
			} );
		} );
		</script>
		<?php
	}

	/** The "Test connection" button: checks the key and region as entered, before they are saved. */
	public static function test_button( $field ) {
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $field['title'] ); ?></th>
			<td class="forminp">
				<button type="button" class="button" id="logillo-test-connection"><?php esc_html_e( 'Test connection', 'logillo-shipping' ); ?></button>
				<span id="logillo-test-result" style="margin-left:8px"></span>
				<script>
				( function ( $ ) {
					// A key or region typed in is not the shop's until saved: the
					// test says so, and Sync networks, which uses the saved key,
					// waits for the save.
					var $key = $( document.getElementById( <?php echo wp_json_encode( self::field( 'api_key' ) ); ?> ) );
					var $region = $( document.getElementById( <?php echo wp_json_encode( self::field( 'region' ) ); ?> ) );
					var savedKey = $key.val(), savedRegion = $region.val();
					var unsaved = function () {
						return $key.val() !== savedKey || $region.val() !== savedRegion;
					};
					$( function () {
						var $sync = $( '#logillo-sync' ), held = false;
						var $hint = $( '<span id="logillo-sync-unsaved" style="margin-left:8px;color:#b32d2e"></span>' ).insertAfter( $sync );
						$key.add( $region ).on( 'input change', function () {
							// Only a button held here is let go here.
							if ( unsaved() && ! $sync.prop( 'disabled' ) ) {
								$sync.prop( 'disabled', true );
								held = true;
							} else if ( ! unsaved() && held ) {
								$sync.prop( 'disabled', false );
								held = false;
							}
							$hint.text( unsaved() ? <?php echo wp_json_encode( __( 'Save the new key first: Sync networks uses the saved one.', 'logillo-shipping' ) ); ?> : '' );
						} );
					} );
					$( '#logillo-test-connection' ).on( 'click', function () {
						var $result = $( '#logillo-test-result' ).text( <?php echo wp_json_encode( __( 'Checking…', 'logillo-shipping' ) ); ?> ).css( 'color', '' );
						$.post( ajaxurl, {
							action: 'logillo_test_connection',
							_wpnonce: <?php echo wp_json_encode( wp_create_nonce( 'logillo_test_connection' ) ); ?>,
							api_key: $key.val(),
							region: $region.val()
						} ).done( function ( response ) {
							var text = response && response.data ? response.data : '';
							if ( response && response.success && unsaved() ) {
								text += ' ' + <?php echo wp_json_encode( __( 'Press Save to connect the shop with it.', 'logillo-shipping' ) ); ?>;
							}
							$result.text( text ).css( 'color', response && response.success ? '#007017' : '#b32d2e' );
						} ).fail( function () {
							$result.text( <?php echo wp_json_encode( __( 'The check could not run.', 'logillo-shipping' ) ); ?> ).css( 'color', '#b32d2e' );
						} );
					} );
				}( jQuery ) );
				</script>
			</td>
		</tr>
		<?php
	}

	/** Answers the "Test connection" button. */
	public static function ajax_test_connection() {
		check_ajax_referer( 'logillo_test_connection' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'You may not manage WooCommerce.', 'logillo-shipping' ), 403 );
		}
		$key    = isset( $_POST['api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) ) : '';
		$region = Regions::key( isset( $_POST['region'] ) ? sanitize_key( wp_unslash( $_POST['region'] ) ) : '' );
		if ( '' === $key ) {
			wp_send_json_error( __( 'Paste the API key first.', 'logillo-shipping' ) );
		}
		$name = Regions::options()[ $region ];
		try {
			$company = Plugin::client( Regions::api_base( $region ), $key )->own_company();
			if ( ! is_array( $company ) || empty( $company['id'] ) ) {
				wp_send_json_error( __( 'The key belongs to no company in Logillo.', 'logillo-shipping' ) );
			}
			$company_name = isset( $company['legalEntity']['name'] ) ? (string) $company['legalEntity']['name'] : (string) $company['id'];
			/* translators: 1: the company the key belongs to, 2: a Logillo region */
			wp_send_json_success( sprintf( __( 'Connected to %1$s in %2$s.', 'logillo-shipping' ), $company_name, $name ) );
		} catch ( ApiError $e ) {
			if ( 401 === $e->http_status || 403 === $e->http_status ) {
				/* translators: %s: a Logillo region */
				wp_send_json_error( sprintf( __( "This key isn't accepted in %s. Check the region and the key.", 'logillo-shipping' ), $name ) );
			}
			wp_send_json_error( ErrorText::of( $e ) );
		}
	}

	/** Connects the saved key, keeping the company it acts for. */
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
				\WC_Admin_Settings::add_error( ErrorText::of( $e ) );
			}
		}
	}
}
