<?php
/**
 * Australia Post shipping method.
 *
 * Integrates with WooCommerce shipping zones and produces live rates from either
 * the PAC API or the Shipping & Tracking (account) API, depending on the rate
 * source chosen on the settings page. Global configuration lives on the
 * dedicated settings page; this method only carries the per-zone title and tax
 * status.
 *
 * @package DSRA
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DSRA_Shipping
 */
class DSRA_Shipping extends WC_Shipping_Method {

	/**
	 * Constructor.
	 *
	 * @param int $instance_id Shipping zone instance ID.
	 */
	public function __construct( $instance_id = 0 ) {
		$this->id                 = 'auspost';
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = __( 'Australia Post', 'demfilz-shipping-rates-for-australia-post' );
		$this->method_description = __( 'Live Australia Post shipping rates. Configure your API credentials and options under WooCommerce &raquo; Settings &raquo; Australia Post.', 'demfilz-shipping-rates-for-australia-post' );
		$this->supports           = array(
			'shipping-zones',
			'instance-settings',
			'instance-settings-modal',
		);

		$this->init();
	}

	/**
	 * Initialise settings.
	 */
	public function init() {
		$this->init_form_fields();
		$this->init_settings();

		$this->title      = $this->get_option( 'title', __( 'Australia Post', 'demfilz-shipping-rates-for-australia-post' ) );
		$this->tax_status = $this->get_option( 'tax_status', 'none' );

		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Per-instance (per shipping zone) settings.
	 */
	public function init_form_fields() {
		$settings_url = admin_url( 'admin.php?page=wc-settings&tab=auspost' );

		$this->instance_form_fields = array(
			'title'       => array(
				'title'       => __( 'Method title', 'demfilz-shipping-rates-for-australia-post' ),
				'type'        => 'text',
				'description' => __( 'Heading shown to customers in this zone.', 'demfilz-shipping-rates-for-australia-post' ),
				'default'     => __( 'Australia Post', 'demfilz-shipping-rates-for-australia-post' ),
				'desc_tip'    => true,
			),
			'tax_status'  => array(
				'title'       => __( 'Tax status', 'demfilz-shipping-rates-for-australia-post' ),
				'type'        => 'select',
				'description' => __( 'Australia Post domestic prices already include GST, so "None" is recommended to avoid double-charging tax.', 'demfilz-shipping-rates-for-australia-post' ),
				'default'     => 'none',
				'options'     => array(
					'taxable' => __( 'Taxable', 'demfilz-shipping-rates-for-australia-post' ),
					'none'    => __( 'None', 'demfilz-shipping-rates-for-australia-post' ),
				),
				'desc_tip'    => true,
			),
			'global_note' => array(
				'title'       => __( 'Credentials &amp; options', 'demfilz-shipping-rates-for-australia-post' ),
				'type'        => 'title',
				'description' => sprintf(
					/* translators: %s: settings page URL */
					__( 'The rate source, API credentials, packaging, fees and other options are configured globally on the <a href="%s">Australia Post settings page</a>.', 'demfilz-shipping-rates-for-australia-post' ),
					esc_url( $settings_url )
				),
			),
		);
	}

	/**
	 * Calculate and register shipping rates for a package.
	 *
	 * @param array $package Shipping package.
	 */
	public function calculate_shipping( $package = array() ) {
		// Test mode: only expose live rates to administrators.
		if ( 'yes' === DSRA_Settings::get( 'test_mode', 'no' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( ! $this->has_credentials() ) {
			$this->maybe_fallback( $package );
			return;
		}

		$destination = isset( $package['destination'] ) ? $package['destination'] : array();
		$country     = isset( $destination['country'] ) ? strtoupper( $destination['country'] ) : '';
		$to_postcode = isset( $destination['postcode'] ) ? preg_replace( '/\s+/', '', $destination['postcode'] ) : '';

		if ( '' === $country ) {
			return;
		}

		$from_postcode = DSRA_Settings::get( 'origin_postcode' );
		if ( empty( $from_postcode ) ) {
			$from_postcode = get_option( 'woocommerce_store_postcode' );
		}

		if ( 'AU' === $country && ( empty( $to_postcode ) || empty( $from_postcode ) ) ) {
			$this->maybe_fallback( $package );
			return;
		}

		$parcels = $this->get_parcels( $package, $country );

		// Guard against an unexpectedly large parcel plan, which would mean one
		// slow API call per shape inside checkout.
		$max_queries = (int) apply_filters( 'dsra_max_parcel_queries', 12 );
		if ( count( $parcels ) > $max_queries ) {
			$this->log( sprintf( 'Parcel plan has %d shapes (limit %d); using fallback.', count( $parcels ), $max_queries ) );
			$this->maybe_fallback( $package );
			return;
		}

		$this->log_parcel_plan( $parcels, $country, $to_postcode );

		$api    = $this->get_api( $from_postcode );
		$totals = null;

		foreach ( $parcels as $parcel ) {
			if ( 'AU' === $country ) {
				$services = $api->domestic_services( $from_postcode, $to_postcode, $parcel['weight'], $parcel['length'], $parcel['width'], $parcel['height'] );
			} else {
				$services = $api->international_services( $country, $parcel['weight'] );
			}

			// If any parcel cannot be quoted, the whole order cannot be, so fall back.
			if ( is_wp_error( $services ) || empty( $services ) ) {
				$this->maybe_fallback( $package );
				return;
			}

			$count = isset( $parcel['count'] ) ? max( 1, (int) $parcel['count'] ) : 1;

			$map = array();
			foreach ( $services as $service ) {
				$map[ $service['code'] ] = $service;
			}

			if ( null === $totals ) {
				$totals = array();
				foreach ( $map as $code => $service ) {
					$totals[ $code ] = array(
						'name' => $service['name'],
						'base' => (float) $service['price'] * $count,
					);
				}
			} else {
				foreach ( $totals as $code => $data ) {
					if ( isset( $map[ $code ] ) ) {
						$totals[ $code ]['base'] += (float) $map[ $code ]['price'] * $count;
					} else {
						// Keep only services that every parcel offers.
						unset( $totals[ $code ] );
					}
				}
			}

			if ( empty( $totals ) ) {
				break;
			}
		}

		if ( empty( $totals ) ) {
			$this->maybe_fallback( $package );
			return;
		}

		// Flatten the aggregated totals back into the service-list shape.
		$services = array();
		foreach ( $totals as $code => $data ) {
			$services[] = array(
				'code'  => $code,
				'name'  => $data['name'],
				'price' => $data['base'],
			);
		}

		$services = $this->filter_services( $services );
		$show_eta = 'yes' === DSRA_Settings::get( 'delivery_time', 'no' );
		$added    = false;

		foreach ( $services as $service ) {
			$cost  = $this->adjust_cost( (float) $service['price'] );
			$label = $this->rate_label( $service['name'] );

			if ( $show_eta ) {
				$eta = $this->delivery_estimate( $service['code'] );
				if ( '' !== $eta ) {
					$label .= ' (' . $eta . ')';
				}
			}

			$this->add_rate(
				array(
					'id'        => $this->get_rate_id( sanitize_title( $service['code'] ) ),
					'label'     => $label,
					'cost'      => $cost,
					'package'   => $package,
					'meta_data' => array( 'auspost_service_code' => $service['code'] ),
				)
			);
			$added = true;
		}

		if ( $added ) {
			$this->maybe_free( $package );
		} else {
			$this->maybe_fallback( $package );
		}
	}

	/**
	 * Build the API client for the configured rate source.
	 *
	 * @param string $from_postcode Origin postcode (used by the account client).
	 * @return DSRA_API|DSRA_Account_API
	 */
	protected function get_api( $from_postcode = '' ) {
		$cache_ttl = (int) DSRA_Settings::get( 'cache_minutes', 720 ) * MINUTE_IN_SECONDS;
		$debug     = 'yes' === DSRA_Settings::get( 'debug', 'no' );

		if ( 'account' === DSRA_Settings::get( 'api_mode', 'pac' ) ) {
			return new DSRA_Account_API(
				DSRA_Settings::get( 'account_number' ),
				DSRA_Settings::get( 'account_api_key' ),
				DSRA_Settings::get( 'account_api_password' ),
				$from_postcode,
				$cache_ttl,
				$debug
			);
		}

		return new DSRA_API( DSRA_Settings::get( 'api_key' ), $cache_ttl, $debug );
	}

	/**
	 * Whether the credentials for the selected rate source are present.
	 *
	 * @return bool
	 */
	protected function has_credentials() {
		if ( 'account' === DSRA_Settings::get( 'api_mode', 'pac' ) ) {
			return '' !== (string) DSRA_Settings::get( 'account_number' )
				&& '' !== (string) DSRA_Settings::get( 'account_api_key' )
				&& '' !== (string) DSRA_Settings::get( 'account_api_password' );
		}

		return '' !== (string) DSRA_Settings::get( 'api_key' );
	}

	/**
	 * Build the parcel plan for a package: the list of parcels to quote.
	 *
	 * Expands the cart into individual units (in AusPost units: kg / cm), then
	 * packs them into parcels that each fit the configured Australia Post limits.
	 * When splitting is disabled the whole cart is returned as a single parcel,
	 * which reproduces the original behaviour.
	 *
	 * @param array  $package Shipping package.
	 * @param string $country Uppercase destination country code.
	 * @return array[] Parcels, each [ 'weight', 'length', 'width', 'height', 'count' ].
	 */
	protected function get_parcels( $package, $country ) {
		$is_domestic      = ( 'AU' === $country );
		$use_product_dims = 'yes' === DSRA_Settings::get( 'use_product_dimensions', 'yes' );
		$split            = 'yes' === DSRA_Settings::get( 'split_parcels', 'yes' );
		$default_weight   = (float) DSRA_Settings::get( 'default_weight', 0.5 );

		$box = array(
			'length' => max( (float) DSRA_Settings::get( 'default_length', 20 ), 1 ),
			'width'  => max( (float) DSRA_Settings::get( 'default_width', 15 ), 1 ),
			'height' => max( (float) DSRA_Settings::get( 'default_height', 10 ), 1 ),
		);

		// Expand the cart into individual units, converted to AusPost units (kg / cm).
		$units    = array();
		$has_dims = true;

		if ( ! empty( $package['contents'] ) ) {
			foreach ( $package['contents'] as $item ) {
				if ( empty( $item['data'] ) || ! is_object( $item['data'] ) ) {
					continue;
				}
				$product = $item['data'];
				if ( ! $product->needs_shipping() ) {
					continue;
				}
				$qty = isset( $item['quantity'] ) ? max( 1, (int) $item['quantity'] ) : 1;

				$uw  = wc_get_weight( (float) $product->get_weight(), 'kg' );
				$ul  = wc_get_dimension( (float) $product->get_length(), 'cm' );
				$uwd = wc_get_dimension( (float) $product->get_width(), 'cm' );
				$uh  = wc_get_dimension( (float) $product->get_height(), 'cm' );

				if ( $ul <= 0 || $uwd <= 0 || $uh <= 0 ) {
					$has_dims = false;
				}

				for ( $i = 0; $i < $qty; $i++ ) {
					$units[] = array(
						'weight' => $uw,
						'length' => $ul,
						'width'  => $uwd,
						'height' => $uh,
					);
				}
			}
		}

		if ( empty( $units ) ) {
			return array(
				array(
					'weight' => $default_weight > 0 ? $default_weight : 0.2,
					'length' => $box['length'],
					'width'  => $box['width'],
					'height' => $box['height'],
					'count'  => 1,
				),
			);
		}

		// Dimensions are only usable domestically and only when every item has them.
		$use_dims = $is_domestic && $use_product_dims && $has_dims;

		if ( ! $split ) {
			// One parcel for the whole cart: effectively unlimited caps.
			return self::pack_units( $units, $use_dims, (float) PHP_INT_MAX, 0.0, 0.0, $box, $default_weight );
		}

		if ( $is_domestic ) {
			$max_weight  = (float) DSRA_Settings::get( 'max_parcel_weight', 22 );
			$max_length  = (float) DSRA_Settings::get( 'max_parcel_length', 105 );
			$max_vol_m3  = (float) DSRA_Settings::get( 'max_parcel_volume', 0.25 );
			$max_vol_cm3 = $max_vol_m3 > 0 ? $max_vol_m3 * 1000000 : 0.0;
		} else {
			// International parcels are capped at 20 kg; dimensions are not sent.
			$configured  = (float) DSRA_Settings::get( 'max_parcel_weight', 22 );
			$max_weight  = ( $configured > 0 && $configured < 20 ) ? $configured : 20.0;
			$max_length  = 0.0;
			$max_vol_cm3 = 0.0;
		}

		return self::pack_units( $units, $use_dims, $max_weight, $max_length, $max_vol_cm3, $box, $default_weight );
	}

	/**
	 * Pack a flat list of units into parcels within the given limits, grouping
	 * identical parcels together.
	 *
	 * This is a pure function (no WordPress calls) so it can be unit-tested
	 * directly. Parcels fill by stacking unit heights: length and width are the
	 * largest unit in the parcel and height is the running sum. A new parcel is
	 * started whenever adding the next unit would exceed the weight, longest-side
	 * or volume limit. A limit of 0 disables that particular check. A single unit
	 * larger than the limits still gets its own parcel (which the API then
	 * rejects, triggering the fallback) rather than being dropped.
	 *
	 * @param array[] $units          Units, each [ 'weight'(kg), 'length', 'width', 'height'(cm) ].
	 * @param bool    $use_dims       Size parcels from unit dimensions (false = default box, weight split only).
	 * @param float   $max_weight     Max parcel weight (kg).
	 * @param float   $max_length     Max parcel longest side (cm); 0 disables.
	 * @param float   $max_volume_cm3 Max parcel volume (cubic cm); 0 disables.
	 * @param array   $box            Default box [ 'length', 'width', 'height' ] (cm).
	 * @param float   $default_weight Weight (kg) used when a parcel totals 0.
	 * @return array[] Parcels, each [ 'weight', 'length', 'width', 'height', 'count' ].
	 */
	public static function pack_units( $units, $use_dims, $max_weight, $max_length, $max_volume_cm3, $box, $default_weight ) {
		$max_weight = $max_weight > 0 ? (float) $max_weight : 22.0;

		$parcels = array();
		$current = null;

		foreach ( $units as $unit ) {
			$uw = isset( $unit['weight'] ) ? (float) $unit['weight'] : 0.0;

			if ( $use_dims ) {
				$ul  = max( (float) $unit['length'], 0.1 );
				$uwd = max( (float) $unit['width'], 0.1 );
				$uh  = max( (float) $unit['height'], 0.1 );
			} else {
				$ul  = (float) $box['length'];
				$uwd = (float) $box['width'];
				$uh  = (float) $box['height'];
			}

			if ( null !== $current ) {
				$fits = ( $current['weight'] + $uw ) <= $max_weight;

				if ( $fits && $use_dims ) {
					$new_length = max( $current['length'], $ul );
					$new_width  = max( $current['width'], $uwd );
					$new_height = $current['height'] + $uh;

					if ( $max_length > 0 && max( $new_length, $new_width, $new_height ) > $max_length ) {
						$fits = false;
					}
					if ( $fits && $max_volume_cm3 > 0 && ( $new_length * $new_width * $new_height ) > $max_volume_cm3 ) {
						$fits = false;
					}
				}

				if ( ! $fits ) {
					$parcels[] = $current;
					$current   = null;
				}
			}

			if ( null === $current ) {
				$current = array(
					'weight' => 0.0,
					'length' => $use_dims ? 0.0 : (float) $box['length'],
					'width'  => $use_dims ? 0.0 : (float) $box['width'],
					'height' => $use_dims ? 0.0 : (float) $box['height'],
				);
			}

			$current['weight'] += $uw;
			if ( $use_dims ) {
				$current['length']  = max( $current['length'], $ul );
				$current['width']   = max( $current['width'], $uwd );
				$current['height'] += $uh;
			}
		}

		if ( null !== $current ) {
			$parcels[] = $current;
		}

		// Normalise each parcel and group identical shapes to minimise API calls.
		$grouped = array();
		foreach ( $parcels as $parcel ) {
			$weight = round( $parcel['weight'], 3 );
			if ( $weight <= 0 ) {
				$weight = $default_weight > 0 ? (float) $default_weight : 0.2;
			}
			$length = max( round( $parcel['length'], 1 ), 1 );
			$width  = max( round( $parcel['width'], 1 ), 1 );
			$height = max( round( $parcel['height'], 1 ), 1 );

			$key = $weight . ':' . $length . ':' . $width . ':' . $height;

			if ( isset( $grouped[ $key ] ) ) {
				++$grouped[ $key ]['count'];
			} else {
				$grouped[ $key ] = array(
					'weight' => $weight,
					'length' => $length,
					'width'  => $width,
					'height' => $height,
					'count'  => 1,
				);
			}
		}

		return array_values( $grouped );
	}

	/**
	 * Log the parcel plan when debug logging is enabled.
	 *
	 * @param array[] $parcels     Parcel plan.
	 * @param string  $country     Destination country code.
	 * @param string  $to_postcode Destination postcode.
	 */
	protected function log_parcel_plan( $parcels, $country, $to_postcode ) {
		if ( 'yes' !== DSRA_Settings::get( 'debug', 'no' ) ) {
			return;
		}
		$lines = array();
		foreach ( $parcels as $i => $parcel ) {
			$lines[] = sprintf(
				'#%d x%d %skg %sx%sx%scm',
				$i + 1,
				isset( $parcel['count'] ) ? (int) $parcel['count'] : 1,
				$parcel['weight'],
				$parcel['length'],
				$parcel['width'],
				$parcel['height']
			);
		}
		$this->log( sprintf( 'Parcel plan (%s %s): %s', $country, $to_postcode, implode( ' | ', $lines ) ) );
	}

	/**
	 * Write a debug message to the WooCommerce logger when debug is enabled.
	 *
	 * @param string $message Message to log.
	 */
	protected function log( $message ) {
		if ( 'yes' !== DSRA_Settings::get( 'debug', 'no' ) || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		wc_get_logger()->debug( $message, array( 'source' => 'demfilz-shipping-rates-for-australia-post' ) );
	}

	/**
	 * Restrict the returned services to the admin's allow-list, if any.
	 *
	 * @param array $services Services from the API.
	 * @return array
	 */
	protected function filter_services( $services ) {
		$enabled = (array) DSRA_Settings::get( 'enabled_services', array() );
		$enabled = array_filter( array_map( 'strval', $enabled ) );

		if ( empty( $enabled ) ) {
			return $services;
		}

		$out = array();
		foreach ( $services as $service ) {
			if ( in_array( $service['code'], $enabled, true ) ) {
				$out[] = $service;
			}
		}

		return $out;
	}

	/**
	 * Apply GST removal, markup and handling fee to a base price.
	 *
	 * @param float $base Base price from the API.
	 * @return float
	 */
	protected function adjust_cost( $base ) {
		if ( 'yes' === DSRA_Settings::get( 'remove_gst', 'no' ) ) {
			$base = $base / 1.1;
		}

		$markup   = (float) DSRA_Settings::get( 'markup_percent', 0 );
		$handling = (float) DSRA_Settings::get( 'handling_fee', 0 );

		$cost = ( $base * ( 1 + $markup / 100 ) ) + $handling;

		return round( max( $cost, 0 ), 2 );
	}

	/**
	 * Build the customer-facing rate label.
	 *
	 * @param string $name Service name.
	 * @return string
	 */
	protected function rate_label( $name ) {
		$prefix = (string) DSRA_Settings::get( 'label_prefix', '' );
		return trim( $prefix . $name );
	}

	/**
	 * A rough estimated delivery time based on the service code.
	 *
	 * Australia Post does not return a guaranteed delivery window in the rate
	 * response, so this is an indicative estimate by service type.
	 *
	 * @param string $code Service code.
	 * @return string
	 */
	protected function delivery_estimate( $code ) {
		$code             = strtoupper( $code );
		$is_international = ( 0 === strpos( $code, 'INT_' ) );

		if ( false !== strpos( $code, 'COURIER' ) || false !== strpos( $code, '_COR_' ) ) {
			return $is_international
				? __( 'Est. 2–4 business days', 'demfilz-shipping-rates-for-australia-post' )
				: __( 'Est. same/next business day (metro)', 'demfilz-shipping-rates-for-australia-post' );
		}

		if ( false !== strpos( $code, 'EXPRESS' ) || false !== strpos( $code, '_EXP_' ) ) {
			return $is_international
				? __( 'Est. 2–4 business days', 'demfilz-shipping-rates-for-australia-post' )
				: __( 'Est. 1–2 business days', 'demfilz-shipping-rates-for-australia-post' );
		}

		if ( false !== strpos( $code, '_SEA_' ) ) {
			return __( 'Est. 30+ business days', 'demfilz-shipping-rates-for-australia-post' );
		}

		if ( $is_international ) {
			return __( 'Est. 6+ business days', 'demfilz-shipping-rates-for-australia-post' );
		}

		return __( 'Est. 2–6 business days', 'demfilz-shipping-rates-for-australia-post' );
	}

	/**
	 * Add a free shipping rate when the cart qualifies.
	 *
	 * @param array $package Shipping package.
	 */
	protected function maybe_free( $package ) {
		if ( 'yes' !== DSRA_Settings::get( 'free_enabled', 'no' ) ) {
			return;
		}

		$min      = (float) DSRA_Settings::get( 'free_min', 0 );
		$subtotal = isset( $package['contents_cost'] ) ? (float) $package['contents_cost'] : 0.0;

		if ( $min > 0 && $subtotal < $min ) {
			return;
		}

		$this->add_rate(
			array(
				'id'      => $this->get_rate_id( 'free' ),
				'label'   => DSRA_Settings::get( 'free_label', __( 'Free Shipping', 'demfilz-shipping-rates-for-australia-post' ) ),
				'cost'    => 0,
				'package' => $package,
			)
		);
	}

	/**
	 * Add the configured fallback rate, if enabled.
	 *
	 * @param array $package Shipping package.
	 */
	protected function maybe_fallback( $package ) {
		if ( 'yes' !== DSRA_Settings::get( 'fallback_enabled', 'no' ) ) {
			return;
		}

		$cost = (float) DSRA_Settings::get( 'fallback_cost', 0 );

		$this->add_rate(
			array(
				'id'      => $this->get_rate_id( 'fallback' ),
				'label'   => DSRA_Settings::get( 'fallback_label', __( 'Shipping', 'demfilz-shipping-rates-for-australia-post' ) ),
				'cost'    => round( $cost, 2 ),
				'package' => $package,
			)
		);
	}
}
