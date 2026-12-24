<?php
/**
 * Main plugin coordinator.
 *
 * @package WooAdminShippingRates
 */

declare(strict_types=1);

namespace WooAdminShippingRates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin singleton.
 */
class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Admin order UI handler.
	 *
	 * @var Order_UI
	 */
	private Order_UI $order_ui;

	/**
	 * AJAX request handler.
	 *
	 * @var Ajax_Handler
	 */
	private Ajax_Handler $ajax_handler;

	/**
	 * Retrieve singleton instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$package_builder    = new Package_Builder();
		$rate_calculator    = new Rate_Calculator();
		$this->order_ui     = new Order_UI();
		$this->ajax_handler = new Ajax_Handler( $package_builder, $rate_calculator );
	}

	/**
	 * Register WordPress and WooCommerce hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		load_plugin_textdomain(
			'woo-admin-shipping-rates',
			false,
			dirname( plugin_basename( WASR_FILE ) ) . '/languages'
		);

		if ( is_admin() ) {
			$this->order_ui->init();
			$this->ajax_handler->init();
		}
	}
}
