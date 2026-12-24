<?php
/**
 * Admin Order screen UI integration (button, assets, and WCBackboneModal template).
 *
 * Compatible with both HPOS (woocommerce_page_wc-orders) and legacy CPT (shop_order)
 * screens, as well as the Dashify Pro admin reskin.
 *
 * @package WooAdminShippingRates
 */

declare(strict_types=1);

namespace WooAdminShippingRates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles admin order button rendering, script/style enqueueing, and modal markup.
 */
class Order_UI {

	/**
	 * Register WordPress and WooCommerce admin hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'woocommerce_order_item_add_action_buttons', array( $this, 'render_calculate_button' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ), 30 );
		add_action( 'admin_footer', array( $this, 'render_modal_template' ) );
	}

	/**
	 * Render the "Calculate shipping" button in the Order Items action bar.
	 *
	 * @param \WC_Order|mixed $order Order object passed by WooCommerce.
	 * @return void
	 */
	public function render_calculate_button( $order ): void {
		if ( ! $order instanceof \WC_Order || ! $order->is_editable() ) {
			return;
		}

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		printf(
			'<button type="button" class="button wasr-calculate-shipping" data-order-id="%d">%s</button>',
			absint( $order->get_id() ),
			esc_html__( 'Calculate shipping', 'woo-admin-shipping-rates' )
		);
	}

	/**
	 * Enqueue modal JS and Dashify-compatible CSS on WooCommerce order edit/new screens.
	 *
	 * @return void
	 */
	public function enqueue_assets(): void {
		if ( ! $this->is_order_edit_screen() ) {
			return;
		}

		wp_enqueue_style(
			'wasr-admin-shipping-rates',
			WASR_URL . 'assets/css/admin-shipping-rates.css',
			array( 'woocommerce_admin_styles' ),
			WASR_VERSION
		);

		wp_enqueue_script(
			'wasr-admin-shipping-rates',
			WASR_URL . 'assets/js/admin-shipping-rates.js',
			array( 'jquery', 'wc-backbone-modal', 'wc-admin-order-meta-boxes' ),
			WASR_VERSION,
			true
		);

		wp_localize_script(
			'wasr-admin-shipping-rates',
			'wasrAdminShipping',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( Ajax_Handler::NONCE_ACTION ),
				'actions' => array(
					'calculate' => Ajax_Handler::ACTION_CALCULATE,
					'apply'     => Ajax_Handler::ACTION_APPLY,
				),
				'i18n'    => array(
					'calculating'          => __( 'Calculating live shipping rates…', 'woo-admin-shipping-rates' ),
					'applying'             => __( 'Applying shipping rate and recalculating totals…', 'woo-admin-shipping-rates' ),
					'applyButton'          => __( 'Apply shipping', 'woo-admin-shipping-rates' ),
					'applyingButton'       => __( 'Applying…', 'woo-admin-shipping-rates' ),
					'recalculateButton'    => __( 'Recalculate', 'woo-admin-shipping-rates' ),
					'destinationLabel'     => __( 'Destination', 'woo-admin-shipping-rates' ),
					'zoneLabel'            => __( 'Shipping zone', 'woo-admin-shipping-rates' ),
					'packageLabel'         => __( 'Package', 'woo-admin-shipping-rates' ),
					'billingFallbackBadge' => __( 'Using billing address (shipping address is empty)', 'woo-admin-shipping-rates' ),
					'itemsCountSingle'     => __( '%s item', 'woo-admin-shipping-rates' ),
					'itemsCountPlural'     => __( '%s items', 'woo-admin-shipping-rates' ),
					'noRatesOverall'       => __( 'No shipping rates were returned for this order and destination. Check the shipping address, product weights/dimensions, and Shipping Zone configuration.', 'woo-admin-shipping-rates' ),
					'genericError'         => __( 'Unable to calculate shipping rates. Please try again.', 'woo-admin-shipping-rates' ),
					'applyError'           => __( 'Unable to apply the selected shipping rate. Please try again.', 'woo-admin-shipping-rates' ),
					'noOrderId'            => __( 'Could not determine the order ID on this screen.', 'woo-admin-shipping-rates' ),
					'replacingNotice'      => __( 'Existing shipping (%s) will be replaced unless you check "Add as additional shipping line".', 'woo-admin-shipping-rates' ),
				),
			)
		);
	}

	/**
	 * Output the WCBackboneModal Underscore template in the admin footer.
	 *
	 * @return void
	 */
	public function render_modal_template(): void {
		if ( ! $this->is_order_edit_screen() ) {
			return;
		}
		?>
		<script type="text/template" id="tmpl-wasr-modal-shipping-rates">
			<div class="wc-backbone-modal wasr-modal" role="dialog" aria-modal="true" aria-labelledby="wasr-modal-title">
				<div class="wc-backbone-modal-content">
					<section class="wc-backbone-modal-main" role="main">
						<header class="wc-backbone-modal-header">
							<h1 id="wasr-modal-title"><?php esc_html_e( 'Calculate shipping rates', 'woo-admin-shipping-rates' ); ?></h1>
							<button type="button" class="modal-close modal-close-link dashicons dashicons-no-alt">
								<span class="screen-reader-text"><?php esc_html_e( 'Close modal panel', 'woo-admin-shipping-rates' ); ?></span>
							</button>
						</header>
						<article class="wasr-modal-body">
							<div class="wasr-modal-summary" hidden></div>
							<div class="wasr-modal-notices" aria-live="polite"></div>
							<div class="wasr-modal-content-area">
								<div class="wasr-loading-state">
									<span class="spinner is-active"></span>
									<p class="wasr-loading-text"><?php esc_html_e( 'Calculating live shipping rates…', 'woo-admin-shipping-rates' ); ?></p>
								</div>
							</div>
						</article>
						<footer class="wasr-modal-footer">
							<div class="wasr-footer-left">
								<label class="wasr-keep-existing-label" for="wasr-keep-existing-shipping" hidden>
									<input type="checkbox" id="wasr-keep-existing-shipping" value="1" />
									<span><?php esc_html_e( 'Add as additional shipping line', 'woo-admin-shipping-rates' ); ?></span>
								</label>
							</div>
							<div class="wc-backbone-modal-buttons">
								<button type="button" class="button wasr-refresh-rates"><?php esc_html_e( 'Recalculate', 'woo-admin-shipping-rates' ); ?></button>
								<button type="button" id="wasr-btn-apply" class="button button-primary button-large" disabled><?php esc_html_e( 'Apply shipping', 'woo-admin-shipping-rates' ); ?></button>
							</div>
						</footer>
					</section>
				</div>
			</div>
			<div class="wc-backbone-modal-backdrop modal-close"></div>
		</script>
		<?php
	}

	/**
	 * Detect whether the current admin screen is a WooCommerce Order add/edit screen
	 * under either HPOS or legacy CPT storage.
	 *
	 * @return bool
	 */
	private function is_order_edit_screen(): bool {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}

		$screen = get_current_screen();
		if ( ! $screen ) {
			return false;
		}

		// Legacy post-based order edit / add screen.
		if ( 'shop_order' === $screen->id && 'post' === $screen->base ) {
			return true;
		}

		// HPOS order edit / add screen.
		$hpos_screen_id = function_exists( 'wc_get_page_screen_id' )
			? wc_get_page_screen_id( 'shop-order' )
			: 'woocommerce_page_wc-orders';

		if ( $hpos_screen_id === $screen->id ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen detection.
			$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
			return in_array( $action, array( 'edit', 'new' ), true );
		}

		return false;
	}
}
