# WooCommerce Admin Shipping Rates

Calculate and apply live WooCommerce shipping rates (USPS, FedEx, and all enabled methods in the matching Shipping Zone) directly inside the WordPress Admin **Add New Order** and **Edit Order** screens.

## Features

- **One-click rate calculation in Order Items:** Adds a **Calculate shipping** button right in the Order Items action bar on any editable order (works on brand-new unsaved `auto-draft` orders as well as existing editable orders).
- **Live carrier & zone rates:** Runs WooCommerce's shipping zone matching and calculates rates for all enabled methods in the matching zone — including **WooCommerce USPS Shipping**, **WooCommerce FedEx Shipping**, **Flat Rate**, **Free Shipping**, and **Local Pickup** — grouped clearly by carrier/method.
- **Works before saving the order:** Reads live shipping address inputs directly from the Order Details form, automatically falling back to the billing address when shipping fields are blank.
- **Product Bundles & Multicurrency aware:** Resolves products through `$item->get_product()` so WooCommerce Product Bundles' virtual child handling and aggregated bundle weights are respected, and runs `woocommerce_package_rates` filters for WPML Multicurrency compatibility.
- **Safe isolated admin context:** Bootstraps an ephemeral in-memory `WC_Session`, temporary `WC_Customer`, and read-only `WC_Cart` proxy inside `try/finally` so shipping methods never fatal in `admin-ajax.php` and never touch the admin's real frontend cart or session.
- **Replace or append + auto-recalculate:** Replaces existing shipping line(s) by default (with an opt-in checkbox to add as an additional shipping line), preserves full USPS/FedEx rate metadata, and automatically recalculates order taxes and totals.
- **HPOS & Dashify Pro compatible:** Declares `custom_order_tables` (HPOS) compatibility, works on both HPOS and legacy `shop_order` screens, and explicitly handles Dashify Pro's order-screen CSS and keyboard shortcuts.

## Hooks

- `wasr_shipping_package` (filter): `apply_filters( 'wasr_shipping_package', array $package, \WC_Order $order )`
- `wasr_calculated_rates` (filter): `apply_filters( 'wasr_calculated_rates', array $rates, array $package, \WC_Order $order )`
- `wasr_before_add_order_shipping_item` (action): `do_action( 'wasr_before_add_order_shipping_item', \WC_Order_Item_Shipping $shipping_item, array $rate_data, \WC_Order $order )`
- `wasr_shipping_applied` (JS event on `document.body`): triggered after a shipping rate is applied and Order Items are refreshed.

## Requirements

- WordPress 6.0+
- WooCommerce 8.0+
- PHP 7.4+
