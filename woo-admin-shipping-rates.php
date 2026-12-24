<?php
/**
 * Plugin Name:       WooCommerce Admin Shipping Rates
 * Plugin URI:        https://github.com/abundantdesigns/woo-admin-shipping-rates
 * Description:       Calculate and apply live shipping rates (USPS, FedEx, and all enabled Shipping Zone methods) directly on WooCommerce admin manual and editable orders.
 * Version:           1.0.1
 * Author:            Abundant Designs
 * Author URI:        https://abundantdesigns.com
 * Update URI:        https://manage.abundantdesigns.com/wp-json/update-server/woo-admin-shipping-rates/
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.4
 * Text Domain:       woo-admin-shipping-rates
 * Domain Path:       /languages
 *
 * @package WooAdminShippingRates
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WASR_VERSION', '1.0.1' );
define( 'WASR_FILE', __FILE__ );
define( 'WASR_DIR', plugin_dir_path( __FILE__ ) );
define( 'WASR_URL', plugin_dir_url( __FILE__ ) );

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage (HPOS).
 */
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				WASR_FILE,
				true
			);
		}
	}
);

/**
 * Initialize plugin once all plugins are loaded.
 */
add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					if ( ! current_user_can( 'activate_plugins' ) ) {
						return;
					}
					printf(
						'<div class="notice notice-error"><p>%s</p></div>',
						esc_html__(
							'WooCommerce Admin Shipping Rates requires WooCommerce to be installed and active.',
							'woo-admin-shipping-rates'
						)
					);
				}
			);
			return;
		}

		require_once WASR_DIR . 'includes/class-null-session-handler.php';
		require_once WASR_DIR . 'includes/class-order-cart-proxy.php';
		require_once WASR_DIR . 'includes/class-package-builder.php';
		require_once WASR_DIR . 'includes/class-rate-calculator.php';
		require_once WASR_DIR . 'includes/class-order-ui.php';
		require_once WASR_DIR . 'includes/class-ajax-handler.php';
		require_once WASR_DIR . 'includes/class-plugin.php';

		\WooAdminShippingRates\Plugin::instance()->init();
	},
	20
);
