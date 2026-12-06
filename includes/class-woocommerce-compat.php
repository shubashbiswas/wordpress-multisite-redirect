<?php
namespace GRR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WooCommerce_Compat
 * Ensures regional WooCommerce stores, carts, checkouts, webhooks, and HPOS operate independently without interference.
 */
class WooCommerce_Compat {

	/**
	 * Register WooCommerce compatibility hooks.
	 */
	public function init(): void {
		add_action( 'before_woocommerce_init', array( $this, 'declare_hpos_compatibility' ) );
	}

	/**
	 * Declare compatibility with WooCommerce High-Performance Order Storage (HPOS).
	 */
	public function declare_hpos_compatibility(): void {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) && defined( 'GRR_PLUGIN_FILE' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				GRR_PLUGIN_FILE,
				true
			);
		}
	}

	/**
	 * Determine whether the current request is a WooCommerce transactional, API, webhook, or customer endpoint
	 * that must NEVER be redirected.
	 *
	 * @param string|null $request_uri Optional URI override for testing.
	 * @return bool
	 */
	public function is_woocommerce_protected_request( ?string $request_uri = null ): bool {
		// WooCommerce AJAX endpoints (?wc-ajax=...)
		if ( isset( $_GET['wc-ajax'] ) || ( defined( 'WC_DOING_AJAX' ) && WC_DOING_AJAX ) ) {
			return true;
		}

		// Explicit add-to-cart or WooCommerce API query params
		if ( isset( $_GET['add-to-cart'] ) || isset( $_GET['wc-api'] ) ) {
			return true;
		}

		$uri = $request_uri ?? ( is_string( $_SERVER['REQUEST_URI'] ?? null ) ? $_SERVER['REQUEST_URI'] : '/' );
		$lower_uri = strtolower( $uri );

		// WooCommerce API, webhook, and REST endpoints
		if (
			false !== strpos( $lower_uri, '/wc-api/' ) ||
			false !== strpos( $lower_uri, '/wp-json/wc/' ) ||
			false !== strpos( $lower_uri, '/wp-json/wc-analytics/' ) ||
			false !== strpos( $lower_uri, '/wp-json/wc-admin/' ) ||
			false !== strpos( $lower_uri, 'wc-api=' )
		) {
			return true;
		}

		// WooCommerce conditional tags (when WooCommerce is active)
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			return true;
		}
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			return true;
		}
		if ( function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() ) {
			return true;
		}
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			return true;
		}
		if ( function_exists( 'is_account_page' ) && is_account_page() ) {
			return true;
		}
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url() ) {
			return true;
		}

		return (bool) apply_filters( 'grr_is_woocommerce_protected_request', false, $uri );
	}
}
