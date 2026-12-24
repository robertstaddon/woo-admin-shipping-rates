<?php
/**
 * Isolated read-only WC_Cart proxy hydrated from a WC_Order and shipping package.
 *
 * Allows shipping methods like Free Shipping (min_amount, coupons, ignore_discounts)
 * and WC_Shipping_Method::get_taxes_per_item() to inspect cart state during admin AJAX
 * without initializing WC_Cart_Session or registering frontend cart hooks.
 *
 * @package WooAdminShippingRates
 */

declare(strict_types=1);

namespace WooAdminShippingRates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WC_Cart' ) && defined( 'WC_ABSPATH' ) ) {
	include_once WC_ABSPATH . 'includes/class-wc-cart.php';
}

/**
 * Ephemeral cart proxy for order-based rate calculations.
 */
class Order_Cart_Proxy extends \WC_Cart {

	/**
	 * Whether prices include tax for displayed subtotal checks.
	 *
	 * @var bool
	 */
	private bool $prices_include_tax = false;

	/**
	 * Constructor — intentionally skips parent::__construct() to avoid session/hook side effects.
	 *
	 * @param \WC_Order $order   Order being quoted.
	 * @param array     $package Shipping package built from the order.
	 */
	public function __construct( \WC_Order $order, array $package ) {
		$this->cart_contents       = isset( $package['contents'] ) && is_array( $package['contents'] ) ? $package['contents'] : array();
		$this->removed_cart_contents = array();
		$this->applied_coupons     = $order->get_coupon_codes();
		$this->coupons             = array();
		$this->prices_include_tax  = (bool) $order->get_prices_include_tax();

		foreach ( $this->applied_coupons as $code ) {
			if ( is_string( $code ) && '' !== $code ) {
				$this->coupons[ $code ] = new \WC_Coupon( $code );
			}
		}

		$subtotal     = (float) ( $package['cart_subtotal'] ?? $order->get_subtotal() );
		$subtotal_tax = 0.0;
		$contents_total = 0.0;
		$contents_tax   = 0.0;

		foreach ( $this->cart_contents as $item ) {
			$subtotal_tax   += (float) ( $item['line_subtotal_tax'] ?? 0.0 );
			$contents_total += (float) ( $item['line_total'] ?? 0.0 );
			$contents_tax   += (float) ( $item['line_tax'] ?? 0.0 );
		}

		$discount_total = (float) $order->get_discount_total();
		$discount_tax   = (float) $order->get_discount_tax();

		$this->totals = array(
			'subtotal'            => $subtotal,
			'subtotal_tax'        => $subtotal_tax,
			'shipping_total'      => 0.0,
			'shipping_tax'        => 0.0,
			'shipping_taxes'      => array(),
			'discount_total'      => $discount_total,
			'discount_tax'        => $discount_tax,
			'cart_contents_total' => $contents_total,
			'cart_contents_tax'   => $contents_tax,
			'cart_contents_taxes' => array(),
			'fee_total'           => (float) $order->get_total_fees(),
			'fee_tax'             => 0.0,
			'fee_taxes'           => array(),
			'total'               => max( 0.0, $contents_total + $contents_tax ),
			'total_tax'           => $contents_tax,
		);
	}

	/**
	 * Return cart contents without touching session.
	 *
	 * @return array
	 */
	public function get_cart() {
		return $this->cart_contents;
	}

	/**
	 * Return cart contents.
	 *
	 * @return array
	 */
	public function get_cart_contents() {
		return $this->cart_contents;
	}

	/**
	 * Return whether the cart is empty.
	 *
	 * @return bool
	 */
	public function is_empty() {
		return empty( $this->cart_contents );
	}

	/**
	 * Return whether the cart needs shipping.
	 *
	 * @return bool
	 */
	public function needs_shipping() {
		return ! empty( $this->cart_contents );
	}

	/**
	 * Return applied coupon codes.
	 *
	 * @return array
	 */
	public function get_applied_coupons() {
		return $this->applied_coupons;
	}

	/**
	 * Return loaded WC_Coupon objects.
	 *
	 * @param mixed $deprecated Deprecated parameter matching WC_Cart::get_coupons().
	 * @return array
	 */
	public function get_coupons( $deprecated = null ) {
		return $this->coupons;
	}

	/**
	 * Whether prices are displayed including tax.
	 *
	 * @return bool
	 */
	public function display_prices_including_tax() {
		return $this->prices_include_tax || 'incl' === get_option( 'woocommerce_tax_display_cart' );
	}

	/**
	 * Return displayed subtotal used by Free Shipping minimum order threshold checks.
	 *
	 * @return float
	 */
	public function get_displayed_subtotal() {
		if ( $this->display_prices_including_tax() ) {
			return (float) $this->totals['subtotal'] + (float) $this->totals['subtotal_tax'];
		}

		return (float) $this->totals['subtotal'];
	}

	/**
	 * Return raw subtotal.
	 *
	 * @return float
	 */
	public function get_subtotal() {
		return (float) $this->totals['subtotal'];
	}

	/**
	 * Return subtotal tax.
	 *
	 * @return float
	 */
	public function get_subtotal_tax() {
		return (float) $this->totals['subtotal_tax'];
	}

	/**
	 * Return total discount excluding tax.
	 *
	 * @return float
	 */
	public function get_discount_total() {
		return (float) $this->totals['discount_total'];
	}

	/**
	 * Return discount tax.
	 *
	 * @return float
	 */
	public function get_discount_tax() {
		return (float) $this->totals['discount_tax'];
	}

	/**
	 * Return cart contents total.
	 *
	 * @return float
	 */
	public function get_cart_contents_total() {
		return (float) $this->totals['cart_contents_total'];
	}

	/**
	 * Return cart contents count.
	 *
	 * @return int|float
	 */
	public function get_cart_contents_count() {
		return array_sum( wp_list_pluck( $this->cart_contents, 'quantity' ) );
	}

	/**
	 * Return total weight of cart contents.
	 *
	 * @return float
	 */
	public function get_cart_contents_weight() {
		$weight = 0.0;
		foreach ( $this->cart_contents as $item ) {
			if ( isset( $item['data'] ) && $item['data'] instanceof \WC_Product && $item['data']->has_weight() ) {
				$weight += (float) $item['data']->get_weight() * (float) $item['quantity'];
			}
		}
		return $weight;
	}
}
