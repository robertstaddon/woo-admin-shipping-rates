<?php
/**
 * AJAX endpoints for calculating and applying admin order shipping rates.
 *
 * @package WooAdminShippingRates
 */

declare(strict_types=1);

namespace WooAdminShippingRates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles admin AJAX requests for shipping rate calculation and application.
 */
class Ajax_Handler {

	/**
	 * Nonce action name.
	 */
	public const NONCE_ACTION = 'wasr_admin_shipping';

	/**
	 * AJAX action for calculating rates.
	 */
	public const ACTION_CALCULATE = 'wasr_calculate_shipping';

	/**
	 * AJAX action for applying a selected rate.
	 */
	public const ACTION_APPLY = 'wasr_apply_shipping';

	/**
	 * Transient prefix for server-side cached rate quotes.
	 */
	private const TRANSIENT_PREFIX = 'wasr_rates_';

	/**
	 * Transient TTL in seconds (15 minutes).
	 */
	private const TRANSIENT_TTL = 900;

	/**
	 * Package builder.
	 *
	 * @var Package_Builder
	 */
	private Package_Builder $package_builder;

	/**
	 * Rate calculator.
	 *
	 * @var Rate_Calculator
	 */
	private Rate_Calculator $rate_calculator;

	/**
	 * Constructor.
	 *
	 * @param Package_Builder $package_builder Package builder instance.
	 * @param Rate_Calculator $rate_calculator Rate calculator instance.
	 */
	public function __construct( Package_Builder $package_builder, Rate_Calculator $rate_calculator ) {
		$this->package_builder = $package_builder;
		$this->rate_calculator = $rate_calculator;
	}

	/**
	 * Register WordPress admin AJAX hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'wp_ajax_' . self::ACTION_CALCULATE, array( $this, 'handle_calculate' ) );
		add_action( 'wp_ajax_' . self::ACTION_APPLY, array( $this, 'handle_apply' ) );
	}

	/**
	 * Handle AJAX rate calculation request.
	 *
	 * @return void
	 */
	public function handle_calculate(): void {
		check_ajax_referer( self::NONCE_ACTION, 'security' );

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You do not have permission to edit orders.', 'woo-admin-shipping-rates' ) ),
				403
			);
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order    = $order_id > 0 ? wc_get_order( $order_id ) : false;

		if ( ! $order instanceof \WC_Order ) {
			wp_send_json_error(
				array( 'message' => __( 'Invalid order.', 'woo-admin-shipping-rates' ) ),
				400
			);
		}

		if ( ! $order->is_editable() ) {
			wp_send_json_error(
				array( 'message' => __( 'This order is no longer editable.', 'woo-admin-shipping-rates' ) ),
				400
			);
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized inside Package_Builder.
		$raw_shipping = isset( $_POST['shipping'] ) && is_array( $_POST['shipping'] ) ? wp_unslash( $_POST['shipping'] ) : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized inside Package_Builder.
		$raw_billing = isset( $_POST['billing'] ) && is_array( $_POST['billing'] ) ? wp_unslash( $_POST['billing'] ) : array();

		$item_qty_overrides = array();
		if ( isset( $_POST['item_quantities'] ) && is_array( $_POST['item_quantities'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast strictly below.
			foreach ( wp_unslash( $_POST['item_quantities'] ) as $item_id => $qty ) {
				$clean_id = absint( $item_id );
				if ( $clean_id > 0 && is_numeric( $qty ) ) {
					$item_qty_overrides[ $clean_id ] = (float) $qty;
				}
			}
		}

		$existing_shipping_items  = $order->get_items( 'shipping' );
		$existing_shipping_titles = array();
		foreach ( $existing_shipping_items as $shipping_item ) {
			if ( $shipping_item instanceof \WC_Order_Item_Shipping ) {
				$existing_shipping_titles[] = $shipping_item->get_name();
			}
		}

		$built = $this->package_builder->build( $order, $raw_shipping, $raw_billing, $item_qty_overrides );

		if ( ! empty( $built['errors'] ) ) {
			wp_send_json_success(
				array(
					'can_calculate'            => false,
					'errors'                   => $built['errors'],
					'warnings'                 => $built['warnings'],
					'summary'                  => $built['summary'],
					'used_billing_fallback'    => $built['used_billing_fallback'],
					'existing_shipping_count'  => count( $existing_shipping_items ),
					'existing_shipping_titles' => $existing_shipping_titles,
				)
			);
		}

		$calculated = $this->rate_calculator->calculate(
			$order,
			$built['package'],
			$built['destination'],
			$built['billing']
		);

		$token = wp_generate_password( 24, false, false );

		set_transient(
			self::TRANSIENT_PREFIX . $token,
			array(
				'user_id'     => get_current_user_id(),
				'order_id'    => $order->get_id(),
				'rates'       => $calculated['rates_map'],
				'destination' => $built['destination'],
				'billing'     => $built['billing'],
			),
			self::TRANSIENT_TTL
		);

		$total_rate_count = 0;
		foreach ( $calculated['groups'] as $group ) {
			$total_rate_count += count( $group['rates'] );
		}

		wp_send_json_success(
			array(
				'can_calculate'            => true,
				'token'                    => $token,
				'zone_name'                => $calculated['zone_name'],
				'groups'                   => $calculated['groups'],
				'total_rate_count'         => $total_rate_count,
				'summary'                  => $built['summary'],
				'used_billing_fallback'    => $built['used_billing_fallback'],
				'warnings'                 => array_values( array_unique( array_merge( $built['warnings'], $calculated['warnings'] ) ) ),
				'errors'                   => array(),
				'existing_shipping_count'  => count( $existing_shipping_items ),
				'existing_shipping_titles' => $existing_shipping_titles,
			)
		);
	}

	/**
	 * Handle AJAX request to apply a selected calculated rate to the order
	 * and automatically recalculate taxes and totals.
	 *
	 * @return void
	 */
	public function handle_apply(): void {
		check_ajax_referer( self::NONCE_ACTION, 'security' );

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You do not have permission to edit orders.', 'woo-admin-shipping-rates' ) ),
				403
			);
		}

		$order_id      = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$token         = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		$rate_id       = isset( $_POST['rate_id'] ) ? sanitize_text_field( wp_unslash( $_POST['rate_id'] ) ) : '';
		$keep_existing = ! empty( $_POST['keep_existing'] ) && '1' === (string) wp_unslash( $_POST['keep_existing'] );

		$order = $order_id > 0 ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof \WC_Order ) {
			wp_send_json_error(
				array( 'message' => __( 'Invalid order.', 'woo-admin-shipping-rates' ) ),
				400
			);
		}

		if ( ! $order->is_editable() ) {
			wp_send_json_error(
				array( 'message' => __( 'This order is no longer editable.', 'woo-admin-shipping-rates' ) ),
				400
			);
		}

		if ( '' === $token || '' === $rate_id ) {
			wp_send_json_error(
				array( 'message' => __( 'Missing rate selection or calculation token. Please recalculate rates and try again.', 'woo-admin-shipping-rates' ) ),
				400
			);
		}

		$cached = get_transient( self::TRANSIENT_PREFIX . $token );
		if (
			! is_array( $cached )
			|| (int) ( $cached['user_id'] ?? 0 ) !== get_current_user_id()
			|| (int) ( $cached['order_id'] ?? 0 ) !== $order->get_id()
			|| ! isset( $cached['rates'][ $rate_id ] )
			|| ! is_array( $cached['rates'][ $rate_id ] )
		) {
			wp_send_json_error(
				array( 'message' => __( 'Your calculated shipping quotes have expired. Please click Recalculate to fetch fresh rates.', 'woo-admin-shipping-rates' ) ),
				410
			);
		}

		// Save any pending line-item edits submitted from the Order Items table before updating shipping.
		if ( isset( $_POST['items'] ) && is_string( $_POST['items'] ) && '' !== trim( $_POST['items'] ) ) {
			$items = array();
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Handled by wc_save_order_items().
			parse_str( wp_unslash( $_POST['items'] ), $items );
			if ( ! empty( $items ) ) {
				wc_save_order_items( $order_id, $items );
				$order = wc_get_order( $order_id );
				if ( ! $order instanceof \WC_Order ) {
					wp_send_json_error(
						array( 'message' => __( 'Unable to reload order after saving items.', 'woo-admin-shipping-rates' ) ),
						500
					);
				}
			}
		}

		$rate_data = $cached['rates'][ $rate_id ];

		try {
			if ( ! $keep_existing ) {
				foreach ( $order->get_items( 'shipping' ) as $existing_item_id => $existing_item ) {
					$order->remove_item( $existing_item_id );
				}
			}

			$shipping_item = new \WC_Order_Item_Shipping();
			$shipping_item->set_props(
				array(
					'method_title' => (string) ( $rate_data['label'] ?? __( 'Shipping', 'woocommerce' ) ),
					'method_id'    => (string) ( $rate_data['method_id'] ?? '' ),
					'instance_id'  => absint( $rate_data['instance_id'] ?? 0 ),
					'total'        => wc_format_decimal( $rate_data['cost'] ?? 0 ),
					'taxes'        => array(
						'total' => is_array( $rate_data['taxes'] ?? null ) ? $rate_data['taxes'] : array(),
					),
				)
			);

			if ( ! empty( $rate_data['meta_data'] ) && is_array( $rate_data['meta_data'] ) ) {
				foreach ( $rate_data['meta_data'] as $meta_key => $meta_value ) {
					if ( is_string( $meta_key ) && '' !== $meta_key ) {
						$shipping_item->add_meta_data( $meta_key, $meta_value, true );
					}
				}
			}

			/**
			 * Fires before adding the calculated shipping line item to the admin order.
			 *
			 * @param \WC_Order_Item_Shipping $shipping_item Shipping order item.
			 * @param array                   $rate_data     Calculated rate payload.
			 * @param \WC_Order               $order         Target order.
			 */
			do_action( 'wasr_before_add_order_shipping_item', $shipping_item, $rate_data, $order );

			$order->add_item( $shipping_item );
			$order->save();

			// Recalculate order taxes and totals using the live taxable address (matching WC TaxesController).
			$tax_address = $this->resolve_tax_address( $cached );
			$order->calculate_taxes( $tax_address );
			$order->calculate_totals( false );
			$order->save();

			delete_transient( self::TRANSIENT_PREFIX . $token );

			// Reload fresh order instance so html-order-items.php reflects persisted shipping + taxes + totals.
			$order = wc_get_order( $order_id );

			ob_start();
			include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-items.php';
			$items_html = (string) ob_get_clean();

			wp_send_json_success(
				array(
					'html'          => $items_html,
					'applied_label' => (string) ( $rate_data['label'] ?? '' ),
					'applied_total' => (string) ( $rate_data['cost'] ?? '0' ),
				)
			);
		} catch ( \Throwable $e ) {
			wc_get_logger()->error(
				sprintf(
					'Failed to apply admin shipping rate "%s" to order #%d: %s',
					$rate_id,
					$order_id,
					$e->getMessage()
				),
				array( 'source' => 'woo-admin-shipping-rates' )
			);

			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %s: error details */
						__( 'Could not apply shipping rate: %s', 'woo-admin-shipping-rates' ),
						$e->getMessage()
					),
				),
				500
			);
		}
	}

	/**
	 * Build the taxable address array for $order->calculate_taxes().
	 *
	 * Prefers the live taxable address posted by JS (mirroring WooCommerce's own
	 * wc_meta_boxes_order_items.get_taxable_address()), falling back to the cached
	 * quote destination.
	 *
	 * @param array $cached Cached calculation payload.
	 * @return array{country:string,state:string,postcode:string,city:string}
	 */
	private function resolve_tax_address( array $cached ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_apply().
		$posted_tax = isset( $_POST['tax_address'] ) && is_array( $_POST['tax_address'] ) ? wp_unslash( $_POST['tax_address'] ) : array();
		$fallback   = isset( $cached['destination'] ) && is_array( $cached['destination'] ) ? $cached['destination'] : array();

		$country  = isset( $posted_tax['country'] ) && '' !== (string) $posted_tax['country'] ? (string) $posted_tax['country'] : (string) ( $fallback['country'] ?? '' );
		$state    = isset( $posted_tax['state'] ) && '' !== (string) $posted_tax['state'] ? (string) $posted_tax['state'] : (string) ( $fallback['state'] ?? '' );
		$postcode = isset( $posted_tax['postcode'] ) && '' !== (string) $posted_tax['postcode'] ? (string) $posted_tax['postcode'] : (string) ( $fallback['postcode'] ?? '' );
		$city     = isset( $posted_tax['city'] ) && '' !== (string) $posted_tax['city'] ? (string) $posted_tax['city'] : (string) ( $fallback['city'] ?? '' );

		return array(
			'country'  => wc_strtoupper( sanitize_text_field( $country ) ),
			'state'    => wc_strtoupper( sanitize_text_field( $state ) ),
			'postcode' => wc_strtoupper( sanitize_text_field( $postcode ) ),
			'city'     => wc_strtoupper( sanitize_text_field( $city ) ),
		);
	}
}
