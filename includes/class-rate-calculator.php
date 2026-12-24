<?php
/**
 * Calculates live WooCommerce shipping rates in an isolated admin context.
 *
 * @package WooAdminShippingRates
 */

declare(strict_types=1);

namespace WooAdminShippingRates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Isolated shipping rate calculator for WooCommerce admin orders.
 */
class Rate_Calculator {

	/**
	 * Calculate all available shipping rates for an order's package.
	 *
	 * Temporarily swaps WC()->session, WC()->customer, and WC()->cart with isolated
	 * in-memory instances inside try/finally so every WooCommerce shipping method
	 * (USPS, FedEx, Free Shipping, Flat Rate, Local Pickup, and third-party methods)
	 * can run accurately during admin-ajax without side effects.
	 *
	 * @param \WC_Order $order        Order being quoted.
	 * @param array     $package      Shipping package array.
	 * @param array     $destination  Normalized destination address.
	 * @param array     $billing      Normalized billing address.
	 * @return array{
	 *     zone_name: string,
	 *     groups: array<int,array>,
	 *     rates_map: array<string,array>,
	 *     warnings: string[]
	 * }
	 */
	public function calculate(
		\WC_Order $order,
		array $package,
		array $destination,
		array $billing = array()
	): array {
		$logger   = wc_get_logger();
		$warnings = array();
		$currency = $order->get_currency();

		$prev_session  = WC()->session;
		$prev_customer = WC()->customer;
		$prev_cart     = WC()->cart;

		// Carriers such as WooCommerce FedEx Shipping (WC_Shipping_Fedex::is_cart_or_shipping())
		// bail out of calculate_shipping() unless is_cart() or is_checkout() is true.
		$force_checkout_context = static function (): bool {
			return true;
		};

		try {
			WC()->session  = new Null_Session_Handler( $order->get_customer_id() ?: 'wasr_' . $order->get_id() );
			WC()->customer = $this->create_temp_customer( $order, $destination, $billing );
			WC()->cart     = new Order_Cart_Proxy( $order, $package );

			add_filter( 'woocommerce_is_checkout', $force_checkout_context, 999 );

			$shipping = WC()->shipping();
			if ( ! $shipping ) {
				return array(
					'zone_name' => '',
					'groups'    => array(),
					'rates_map' => array(),
					'warnings'  => array(
						__( 'WooCommerce shipping is not available.', 'woo-admin-shipping-rates' ),
					),
				);
			}

			$zone      = \WC_Shipping_Zones::get_zone_matching_package( $package );
			$zone_name = $zone ? $zone->get_zone_name() : __( 'Locations not covered by your other zones', 'woocommerce' );

			$is_shippable = $shipping->is_package_shippable( $package );
			if ( ! $is_shippable ) {
				$warnings[] = __( 'The destination country is not enabled in WooCommerce shipping locations. Only local pickup methods (if configured) can be offered.', 'woo-admin-shipping-rates' );
			}

			$methods          = $shipping->load_shipping_methods( $package );
			$method_meta      = array();
			$method_errors    = array();
			$raw_method_count = array();
			$all_rates        = array();
			$rate_groups      = array();

			foreach ( $methods as $shipping_method ) {
				if ( ! $shipping_method instanceof \WC_Shipping_Method ) {
					continue;
				}

				if ( ! $shipping_method->is_enabled() ) {
					continue;
				}

				if ( $shipping_method->supports( 'shipping-zones' ) && ! $shipping_method->get_instance_id() ) {
					continue;
				}

				if ( ! $is_shippable && ! $this->is_local_pickup( $shipping_method ) ) {
					continue;
				}

				$group_key = $this->build_group_key( $shipping_method->id, (int) $shipping_method->get_instance_id() );

				$method_meta[ $group_key ] = array(
					'group_key'    => $group_key,
					'method_id'    => $shipping_method->id,
					'instance_id'  => (int) $shipping_method->get_instance_id(),
					'title'        => $this->get_method_display_title( $shipping_method ),
					'method_title' => $shipping_method->get_method_title(),
				);

				try {
					WC()->session->set( 'wc_notices', array() );

					$is_available = (bool) $shipping_method->is_available( $package );
					$method_rates = array();

					if ( $is_available ) {
						do_action( 'woocommerce_before_get_rates_for_package', $package, $shipping_method );
						$method_rates = $shipping_method->get_rates_for_package( $package );
						do_action( 'woocommerce_after_get_rates_for_package', $package, $shipping_method );
					}

					$raw_count                      = is_array( $method_rates ) ? count( $method_rates ) : 0;
					$raw_method_count[ $group_key ] = $raw_count;

					if ( $raw_count > 0 ) {
						foreach ( $method_rates as $rate_id => $rate ) {
							if ( $rate instanceof \WC_Shipping_Rate ) {
								$all_rates[ (string) $rate_id ]   = $rate;
								$rate_groups[ (string) $rate_id ] = $group_key;
							}
						}
					} else {
						$captured_notices = $this->extract_error_notices( WC()->session->get( 'wc_notices', array() ) );

						if ( 'free_shipping' !== $shipping_method->id ) {
							$logger->info(
								sprintf(
									'Order #%d: shipping method %s (instance #%d) returned 0 rates [is_available=%s, destination=%s/%s/%s, items=%d, notices=%s]',
									$order->get_id(),
									$shipping_method->id,
									(int) $shipping_method->get_instance_id(),
									$is_available ? 'true' : 'false',
									$destination['country'] ?? '',
									$destination['state'] ?? '',
									$destination['postcode'] ?? '',
									count( $package['contents'] ?? array() ),
									! empty( $captured_notices ) ? implode( ' | ', $captured_notices ) : 'none'
								),
								array( 'source' => 'woo-admin-shipping-rates' )
							);
						}

						if ( ! empty( $captured_notices ) ) {
							$method_errors[ $group_key ] = $captured_notices[0];
						} elseif ( ! $is_available ) {
							$method_errors[ $group_key ] = $this->get_unavailable_method_message( $shipping_method );
						} else {
							$method_errors[ $group_key ] = $this->get_empty_method_message( $shipping_method );
						}
					}
				} catch ( \Throwable $e ) {
					$logger->error(
						sprintf(
							'Admin shipping rate calculation failed for method %s (instance #%d) on order #%d: %s',
							$shipping_method->id,
							(int) $shipping_method->get_instance_id(),
							$order->get_id(),
							$e->getMessage()
						),
						array( 'source' => 'woo-admin-shipping-rates' )
					);

					$method_errors[ $group_key ] = sprintf(
						/* translators: %s: error message from shipping method */
						__( 'Error calculating rates: %s', 'woo-admin-shipping-rates' ),
						$e->getMessage()
					);
				}
			}

			// Apply standard WooCommerce rate filters (e.g., WPML Multicurrency, custom surcharges),
			// intentionally keeping paid carrier rates visible alongside Free Shipping in admin.
			$filtered_rates = apply_filters( 'woocommerce_package_rates', $all_rates, $package );
			if ( ! is_array( $filtered_rates ) ) {
				$filtered_rates = array();
			}

			/**
			 * Allow filtering the final admin shipping rates before returning them to the modal.
			 *
			 * @param array     $filtered_rates Calculated WC_Shipping_Rate objects keyed by rate ID.
			 * @param array     $package        Shipping package array.
			 * @param \WC_Order $order          Order being quoted.
			 */
			$filtered_rates = (array) apply_filters( 'wasr_calculated_rates', $filtered_rates, $package, $order );

			$grouped_rates = array();
			$rates_map     = array();

			foreach ( $filtered_rates as $rate_id => $rate ) {
				if ( ! $rate instanceof \WC_Shipping_Rate ) {
					continue;
				}

				$rate_id_str = (string) $rate->get_id();
				if ( '' === $rate_id_str ) {
					$rate_id_str = (string) $rate_id;
				}

				$group_key = $rate_groups[ $rate_id_str ] ?? $this->build_group_key(
					(string) $rate->get_method_id(),
					(int) $rate->get_instance_id()
				);

				if ( ! isset( $method_meta[ $group_key ] ) ) {
					$method_meta[ $group_key ] = array(
						'group_key'    => $group_key,
						'method_id'    => (string) $rate->get_method_id(),
						'instance_id'  => (int) $rate->get_instance_id(),
						'title'        => ucwords( str_replace( array( '_', '-' ), ' ', (string) $rate->get_method_id() ) ),
						'method_title' => '',
					);
				}

				$cost          = (float) $rate->get_cost();
				$taxes         = $rate->get_taxes();
				$meta          = $rate->get_meta_data();
				$decoded_label = $this->decode_label( (string) $rate->get_label() );

				$rates_map[ $rate_id_str ] = array(
					'id'          => $rate_id_str,
					'method_id'   => (string) $rate->get_method_id(),
					'instance_id' => (int) $rate->get_instance_id(),
					'label'       => $decoded_label,
					'cost'        => wc_format_decimal( $cost ),
					'taxes'       => is_array( $taxes ) ? $taxes : array(),
					'tax_status'  => method_exists( $rate, 'get_tax_status' ) ? (string) $rate->get_tax_status() : 'taxable',
					'meta_data'   => is_array( $meta ) ? $meta : array(),
				);

				$grouped_rates[ $group_key ][] = array(
					'rate_id'        => $rate_id_str,
					'method_id'      => (string) $rate->get_method_id(),
					'instance_id'    => (int) $rate->get_instance_id(),
					'label'          => $decoded_label,
					'cost'           => $cost,
					'formatted_cost' => wp_strip_all_tags( wc_price( $cost, array( 'currency' => $currency ) ) ),
					'cost_html'      => wc_price( $cost, array( 'currency' => $currency ) ),
					'meta_summary'   => $this->format_meta_summary( is_array( $meta ) ? $meta : array() ),
				);
			}

			$groups = array();
			foreach ( $method_meta as $group_key => $meta ) {
				$rates = $grouped_rates[ $group_key ] ?? array();

				// Omit ineligible Free Shipping from the modal so it does not clutter available carrier options.
				if ( 'free_shipping' === $meta['method_id'] && empty( $rates ) ) {
					continue;
				}

				$note = '';
				if ( empty( $rates ) ) {
					if ( ( $raw_method_count[ $group_key ] ?? 0 ) > 0 ) {
						$note = __( 'Rates were calculated by this carrier but hidden by a store shipping filter.', 'woo-admin-shipping-rates' );
						$logger->info(
							sprintf(
								'Order #%d: shipping method %s (instance #%d) produced %d raw rate(s) that were subsequently filtered out by woocommerce_package_rates.',
								$order->get_id(),
								$meta['method_id'],
								$meta['instance_id'],
								$raw_method_count[ $group_key ]
							),
							array( 'source' => 'woo-admin-shipping-rates' )
						);
					} else {
						$note = $method_errors[ $group_key ] ?? '';
					}
				}

				$groups[] = array(
					'group_key'    => $group_key,
					'method_id'    => $meta['method_id'],
					'instance_id'  => $meta['instance_id'],
					'title'        => $meta['title'],
					'method_title' => $meta['method_title'],
					'rates'        => $rates,
					'notice'       => $note,
				);
			}

			return array(
				'zone_name' => $zone_name,
				'groups'    => $groups,
				'rates_map' => $rates_map,
				'warnings'  => $warnings,
			);
		} finally {
			remove_filter( 'woocommerce_is_checkout', $force_checkout_context, 999 );
			WC()->session  = $prev_session;
			WC()->customer = $prev_customer;
			WC()->cart     = $prev_cart;
		}
	}

	/**
	 * Build an isolated WC_Customer hydrated with the order's addresses.
	 *
	 * @param \WC_Order $order       Order being quoted.
	 * @param array     $destination Shipping destination address.
	 * @param array     $billing     Billing address.
	 * @return \WC_Customer
	 */
	private function create_temp_customer( \WC_Order $order, array $destination, array $billing ): \WC_Customer {
		$customer = new \WC_Customer( 0, false );

		$customer->set_shipping_company( $destination['company'] ?? '' );
		$customer->set_shipping_country( $destination['country'] ?? '' );
		$customer->set_shipping_state( $destination['state'] ?? '' );
		$customer->set_shipping_postcode( $destination['postcode'] ?? '' );
		$customer->set_shipping_city( $destination['city'] ?? '' );
		$customer->set_shipping_address_1( $destination['address_1'] ?? '' );
		$customer->set_shipping_address_2( $destination['address_2'] ?? '' );

		$customer->set_billing_company( ( $billing['company'] ?? '' ) ?: ( $destination['company'] ?? '' ) );
		$customer->set_billing_country( ( $billing['country'] ?? '' ) ?: ( $destination['country'] ?? '' ) );
		$customer->set_billing_state( ( $billing['state'] ?? '' ) ?: ( $destination['state'] ?? '' ) );
		$customer->set_billing_postcode( ( $billing['postcode'] ?? '' ) ?: ( $destination['postcode'] ?? '' ) );
		$customer->set_billing_city( ( $billing['city'] ?? '' ) ?: ( $destination['city'] ?? '' ) );
		$customer->set_billing_address_1( ( $billing['address_1'] ?? '' ) ?: ( $destination['address_1'] ?? '' ) );
		$customer->set_billing_address_2( ( $billing['address_2'] ?? '' ) ?: ( $destination['address_2'] ?? '' ) );

		$customer->set_is_vat_exempt( 'yes' === $order->get_meta( 'is_vat_exempt', true ) );

		return $customer;
	}

	/**
	 * Check whether a shipping method is a local pickup method.
	 *
	 * @param \WC_Shipping_Method $method Shipping method instance.
	 * @return bool
	 */
	private function is_local_pickup( \WC_Shipping_Method $method ): bool {
		return 'local_pickup' === $method->id || $method->supports( 'local-pickup' );
	}

	/**
	 * Create a stable group key for a shipping method instance.
	 *
	 * @param string $method_id   Shipping method ID.
	 * @param int    $instance_id Shipping method instance ID.
	 * @return string
	 */
	private function build_group_key( string $method_id, int $instance_id ): string {
		return $method_id . ':' . $instance_id;
	}

	/**
	 * Determine a clear carrier/method group heading.
	 *
	 * @param \WC_Shipping_Method $method Shipping method instance.
	 * @return string
	 */
	private function get_method_display_title( \WC_Shipping_Method $method ): string {
		$title = trim( (string) $method->get_title() );
		if ( '' !== $title ) {
			return $title;
		}

		$method_title = trim( (string) $method->get_method_title() );
		if ( '' !== $method_title ) {
			return $method_title;
		}

		return ucwords( str_replace( array( '_', '-' ), ' ', $method->id ) );
	}

	/**
	 * Provide an informative message when a shipping method reports is_available() = false.
	 *
	 * @param \WC_Shipping_Method $method Shipping method instance.
	 * @return string
	 */
	private function get_unavailable_method_message( \WC_Shipping_Method $method ): string {
		if ( 'free_shipping' === $method->id ) {
			return __( 'Not eligible for this order (minimum amount or coupon condition not met).', 'woo-admin-shipping-rates' );
		}

		return __( 'Not available for this destination or package.', 'woo-admin-shipping-rates' );
	}

	/**
	 * Provide an informative message when an enabled shipping method returns zero rates.
	 *
	 * @param \WC_Shipping_Method $method Shipping method instance.
	 * @return string
	 */
	private function get_empty_method_message( \WC_Shipping_Method $method ): string {
		if ( 'free_shipping' === $method->id ) {
			return __( 'Not eligible for this order (minimum amount or coupon condition not met).', 'woo-admin-shipping-rates' );
		}

		return __( 'No rates returned for this destination and package. Check WooCommerce → Status → Logs for carrier API details.', 'woo-admin-shipping-rates' );
	}

	/**
	 * Decode HTML entities in carrier rate labels (e.g., &#8482; / &#0174; from USPS)
	 * so plain-text rendering displays ™ and ® cleanly without double-escaping.
	 *
	 * @param string $label Raw shipping rate label.
	 * @return string
	 */
	private function decode_label( string $label ): string {
		return html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Extract readable error messages from ephemeral WooCommerce session notices.
	 *
	 * @param mixed $notices Raw wc_notices array from session.
	 * @return string[]
	 */
	private function extract_error_notices( $notices ): array {
		$messages = array();
		if ( ! is_array( $notices ) || empty( $notices['error'] ) || ! is_array( $notices['error'] ) ) {
			return $messages;
		}

		foreach ( $notices['error'] as $notice ) {
			$text = is_array( $notice ) ? ( $notice['notice'] ?? '' ) : (string) $notice;
			$text = trim( $this->decode_label( (string) $text ) );
			if ( '' !== $text ) {
				$messages[] = $text;
			}
		}

		return array_values( array_unique( $messages ) );
	}

	/**
	 * Extract concise human-readable package/service details from rate meta data.
	 *
	 * Skips hidden underscore-prefixed keys (like _package_weight) and verbose item lists.
	 *
	 * @param array $meta Rate metadata key/value pairs.
	 * @return string
	 */
	private function format_meta_summary( array $meta ): string {
		$parts = array();

		foreach ( $meta as $key => $value ) {
			if ( ! is_string( $key ) || '' === $key || '_' === $key[0] ) {
				continue;
			}

			if ( in_array( $key, array( 'Items', 'Packing method', 'rate_description', 'rate_mail_class' ), true ) ) {
				continue;
			}

			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$clean_value = trim( $this->decode_label( (string) $value ) );
			if ( '' === $clean_value ) {
				continue;
			}

			$parts[] = $key . ': ' . $clean_value;

			if ( count( $parts ) >= 2 ) {
				break;
			}
		}

		return implode( ' · ', $parts );
	}
}
