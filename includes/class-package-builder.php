<?php
/**
 * Builds a WooCommerce shipping package from an order and live admin form fields.
 *
 * @package WooAdminShippingRates
 */

declare(strict_types=1);

namespace WooAdminShippingRates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Package builder for admin order shipping calculations.
 */
class Package_Builder {

	/**
	 * Address keys supported by WooCommerce shipping destinations.
	 *
	 * @var string[]
	 */
	private const ADDRESS_KEYS = array(
		'company',
		'country',
		'state',
		'postcode',
		'city',
		'address_1',
		'address_2',
	);

	/**
	 * Build a shipping package and metadata summary for the given order.
	 *
	 * @param \WC_Order $order             Target WooCommerce order.
	 * @param array     $raw_shipping      Live shipping address inputs from the admin form.
	 * @param array     $raw_billing       Live billing address inputs from the admin form.
	 * @param array     $item_qty_overrides Optional unsaved quantity overrides keyed by order item ID.
	 * @return array{
	 *     package: array,
	 *     destination: array,
	 *     billing: array,
	 *     used_billing_fallback: bool,
	 *     summary: array,
	 *     warnings: string[],
	 *     errors: string[]
	 * }
	 */
	public function build(
		\WC_Order $order,
		array $raw_shipping = array(),
		array $raw_billing = array(),
		array $item_qty_overrides = array()
	): array {
		$shipping = $this->resolve_address( $raw_shipping, $order, 'shipping' );
		$billing  = $this->resolve_address( $raw_billing, $order, 'billing' );

		$used_billing_fallback = false;
		if ( $this->is_address_empty( $shipping ) && ! $this->is_address_empty( $billing ) ) {
			$destination           = $billing;
			$used_billing_fallback = true;
		} else {
			$destination = $shipping;
		}

		// WooCommerce packages include both `address` (legacy alias) and `address_1`.
		$package_destination = array(
			'country'   => $destination['country'],
			'state'     => $destination['state'],
			'postcode'  => $destination['postcode'],
			'city'      => $destination['city'],
			'address'   => $destination['address_1'],
			'address_1' => $destination['address_1'],
			'address_2' => $destination['address_2'],
		);

		$contents               = array();
		$contents_cost          = 0.0;
		$cart_subtotal          = 0.0;
		$total_shippable_qty    = 0.0;
		$total_weight           = 0.0;
		$skipped_virtual_count  = 0;
		$missing_product_count  = 0;
		$missing_weight_names   = array();
		$warnings               = array();
		$errors                 = array();

		/** @var \WC_Order_Item_Product $item */
		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}

			// Calling $item->get_product() allows extensions like WooCommerce Product Bundles
			// to mark non-individually-shipped children as virtual and aggregate parent weight.
			$product = $item->get_product();
			if ( ! $product instanceof \WC_Product ) {
				++$missing_product_count;
				continue;
			}

			$saved_qty = (float) $item->get_quantity();
			$qty       = $saved_qty;

			if ( array_key_exists( $item_id, $item_qty_overrides ) ) {
				$qty = (float) $item_qty_overrides[ $item_id ];
			}

			if ( $qty <= 0 ) {
				continue;
			}

			// Match WC_Cart integer quantities for whole-number items (avoids strict int checks in carrier packers).
			$package_qty = ( (float) (int) $qty === $qty ) ? (int) $qty : $qty;

			$ratio = ( $saved_qty > 0 ) ? ( $qty / $saved_qty ) : 1.0;

			$line_subtotal     = (float) $item->get_subtotal() * $ratio;
			$line_subtotal_tax = (float) $item->get_subtotal_tax() * $ratio;
			$line_total        = (float) $item->get_total() * $ratio;
			$line_tax          = (float) $item->get_total_tax() * $ratio;

			$cart_subtotal += $line_subtotal;

			if ( ! $product->needs_shipping() ) {
				++$skipped_virtual_count;
				continue;
			}

			$weight = (float) $product->get_weight();
			if ( $weight <= 0.0 ) {
				$missing_weight_names[] = $product->get_name();
			} else {
				$total_weight += $weight * $qty;
			}

			$variation_data = array();
			if ( $product->is_type( 'variation' ) && is_callable( array( $product, 'get_variation_attributes' ) ) ) {
				$variation_data = (array) $product->get_variation_attributes();
			}

			$key = 'order_item_' . $item_id;

			$contents[ $key ] = array(
				'key'               => $key,
				'product_id'        => $item->get_product_id(),
				'variation_id'      => $item->get_variation_id(),
				'variation'         => $variation_data,
				'quantity'          => $package_qty,
				'data'              => $product,
				'data_hash'         => md5( (string) $item_id . ':' . (string) $product->get_id() ),
				'line_subtotal'     => $line_subtotal,
				'line_subtotal_tax' => $line_subtotal_tax,
				'line_total'        => $line_total,
				'line_tax'          => $line_tax,
			);

			$contents_cost       += $line_total;
			$total_shippable_qty += $qty;
		}

		if ( empty( $contents ) ) {
			if ( $skipped_virtual_count > 0 ) {
				$errors[] = __( 'This order only contains virtual or non-shippable items. Add at least one physical product to calculate shipping rates.', 'woo-admin-shipping-rates' );
			} else {
				$errors[] = __( 'Add at least one shippable product to the order before calculating shipping rates.', 'woo-admin-shipping-rates' );
			}
		}

		if ( '' === $package_destination['country'] ) {
			$errors[] = __( 'Enter a shipping (or billing) country in Order Details before calculating shipping rates.', 'woo-admin-shipping-rates' );
		} elseif ( '' === $package_destination['postcode'] && $this->country_requires_postcode( $package_destination['country'] ) ) {
			$warnings[] = __( 'No destination postal/ZIP code was entered. Live carrier rates (USPS / FedEx) typically require a postal code.', 'woo-admin-shipping-rates' );
		}

		if ( $missing_product_count > 0 ) {
			$warnings[] = sprintf(
				/* translators: %d: number of deleted/missing product line items */
				_n(
					'%d line item references a deleted product and was excluded from shipping calculation.',
					'%d line items reference deleted products and were excluded from shipping calculation.',
					$missing_product_count,
					'woo-admin-shipping-rates'
				),
				$missing_product_count
			);
		}

		if ( ! empty( $missing_weight_names ) ) {
			$unique_names = array_unique( $missing_weight_names );
			$warnings[]   = sprintf(
				/* translators: %s: comma-separated list of product names */
				__( 'Missing weight on: %s. Carrier rates may be inaccurate or unavailable unless default dimensions/weights are configured.', 'woo-admin-shipping-rates' ),
				implode( ', ', array_slice( $unique_names, 0, 5 ) )
			);
		}

		$package = array(
			'contents'        => $contents,
			'contents_cost'   => $contents_cost,
			'applied_coupons' => $order->get_coupon_codes(),
			'user'            => array(
				'ID' => $order->get_customer_id(),
			),
			'destination'     => $package_destination,
			'cart_subtotal'   => $cart_subtotal > 0 ? $cart_subtotal : (float) $order->get_subtotal(),
			'package_id'      => 0,
			'package_name'    => __( 'Shipping', 'woocommerce' ),
		);

		/**
		 * Filter the shipping package before calculating admin shipping rates.
		 *
		 * @param array     $package Shipping package array.
		 * @param \WC_Order $order   Order being quoted.
		 */
		$package = (array) apply_filters( 'wasr_shipping_package', $package, $order );

		$weight_unit = (string) get_option( 'woocommerce_weight_unit', 'lbs' );

		return array(
			'package'               => $package,
			'destination'           => $destination,
			'billing'               => $billing,
			'used_billing_fallback' => $used_billing_fallback,
			'summary'               => array(
				'shippable_qty'         => $total_shippable_qty,
				'shippable_lines'       => count( $contents ),
				'skipped_virtual_count' => $skipped_virtual_count,
				'total_weight'          => round( $total_weight, 3 ),
				'weight_unit'           => $weight_unit,
				'destination_formatted' => $this->format_destination( $destination ),
			),
			'warnings'              => $warnings,
			'errors'                => $errors,
		);
	}

	/**
	 * Merge sanitized form address inputs with saved order address values.
	 *
	 * Form inputs win whenever provided (even on unsaved auto-draft orders). If an entire
	 * address section was omitted from the request, fall back to saved order properties.
	 *
	 * @param array     $raw   Raw address values from POST.
	 * @param \WC_Order $order Order instance.
	 * @param string    $type  'shipping' or 'billing'.
	 * @return array<string,string>
	 */
	private function resolve_address( array $raw, \WC_Order $order, string $type ): array {
		$has_raw_keys = ! empty( $raw );
		$address      = array();

		foreach ( self::ADDRESS_KEYS as $key ) {
			if ( $has_raw_keys && array_key_exists( $key, $raw ) ) {
				$value = is_scalar( $raw[ $key ] ) ? trim( sanitize_text_field( (string) $raw[ $key ] ) ) : '';
			} else {
				$getter = 'get_' . $type . '_' . $key;
				$value  = is_callable( array( $order, $getter ) ) ? trim( (string) $order->{$getter}() ) : '';
			}

			if ( 'country' === $key ) {
				$value = strtoupper( $value );
			}

			$address[ $key ] = $value;
		}

		return $address;
	}

	/**
	 * Check whether an address array has no meaningful destination data.
	 *
	 * @param array<string,string> $address Address array.
	 * @return bool
	 */
	private function is_address_empty( array $address ): bool {
		return '' === ( $address['country'] ?? '' )
			&& '' === ( $address['postcode'] ?? '' )
			&& '' === ( $address['city'] ?? '' )
			&& '' === ( $address['address_1'] ?? '' );
	}

	/**
	 * Check whether WooCommerce locale rules require a postcode for a country.
	 *
	 * @param string $country ISO 3166-1 alpha-2 country code.
	 * @return bool
	 */
	private function country_requires_postcode( string $country ): bool {
		if ( ! WC()->countries ) {
			return true;
		}

		$locales = WC()->countries->get_country_locale();
		if ( isset( $locales[ $country ]['postcode']['required'] ) ) {
			return (bool) $locales[ $country ]['postcode']['required'];
		}

		return true;
	}

	/**
	 * Produce a concise single-line destination display string.
	 *
	 * @param array<string,string> $destination Normalized destination address.
	 * @return string
	 */
	private function format_destination( array $destination ): string {
		$parts = array();

		if ( '' !== $destination['address_1'] ) {
			$parts[] = $destination['address_1'];
		}

		$city_state_zip = trim(
			implode(
				' ',
				array_filter(
					array(
						'' !== $destination['city'] ? $destination['city'] . ( '' !== $destination['state'] ? ',' : '' ) : '',
						$destination['state'],
						$destination['postcode'],
					)
				)
			)
		);

		if ( '' !== $city_state_zip ) {
			$parts[] = $city_state_zip;
		}

		if ( '' !== $destination['country'] ) {
			$countries = WC()->countries ? WC()->countries->get_countries() : array();
			$parts[]   = $countries[ $destination['country'] ] ?? $destination['country'];
		}

		return implode( ', ', $parts );
	}
}
