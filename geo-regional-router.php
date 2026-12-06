<?php
/**
 * Plugin Name: Geo Regional Router
 * Plugin URI: https://github.com/shubashbiswas/wordpress-multisite-redirect
 * Description: Production-ready WordPress Multisite country-based URL routing engine for global WooCommerce stores.
 * Version: 2.1.2
 * Author: Antigravity
 * Author URI: https://github.com/shubashbiswas/wordpress-multisite-redirect
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: geo-regional-router
 * Network: true
 * Requires at least: 7.0
 * Requires PHP: 8.3
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

define( 'GRR_VERSION', '2.1.2' );
define( 'GRR_PLUGIN_FILE', __FILE__ );
define( 'GRR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'GRR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'GRR_MIN_PHP_VERSION', '8.3' );
define( 'GRR_MIN_WP_VERSION', '7.0' );

/**
 * PSR-like autoloader for GRR classes and interfaces.
 */
spl_autoload_register( function ( string $class_name ): void {
	$prefix   = 'GRR\\';
	$base_dir = GRR_PLUGIN_DIR . 'includes/';

	$len = strlen( $prefix );
	if ( 0 !== strncmp( $prefix, $class_name, $len ) ) {
		return;
	}

	$relative_class = substr( $class_name, $len );
	$parts          = explode( '\\', $relative_class );
	$leaf           = array_pop( $parts );

	$sub_dir = '';
	if ( ! empty( $parts ) ) {
		$sub_dir = strtolower( implode( '/', $parts ) ) . '/';
	}

	$slug      = strtolower( str_replace( '_', '-', $leaf ) );
	$class_map = $base_dir . $sub_dir . 'class-' . $slug . '.php';
	$iface_map = $base_dir . $sub_dir . 'interface-' . $slug . '.php';

	if ( file_exists( $class_map ) ) {
		require_once $class_map;
	} elseif ( file_exists( $iface_map ) ) {
		require_once $iface_map;
	}
} );

/**
 * Activation check, defaults/migration, and cron scheduling.
 */
register_activation_hook( __FILE__, function (): void {
	if ( ! is_multisite() ) {
		deactivate_plugins( plugin_basename( __FILE__ ) );
		wp_die(
			esc_html__( 'Geo Regional Router requires WordPress Multisite to be enabled.', 'geo-regional-router' ),
			esc_html__( 'Plugin Activation Error', 'geo-regional-router' ),
			array( 'back_link' => true )
		);
	}

	if ( version_compare( PHP_VERSION, GRR_MIN_PHP_VERSION, '<' ) ) {
		deactivate_plugins( plugin_basename( __FILE__ ) );
		wp_die(
			sprintf(
				/* translators: %s: Minimum PHP version requirement */
				esc_html__( 'Geo Regional Router requires PHP version %s or higher.', 'geo-regional-router' ),
				GRR_MIN_PHP_VERSION
			),
			esc_html__( 'Plugin Activation Error', 'geo-regional-router' ),
			array( 'back_link' => true )
		);
	}

	$current_wp_version = function_exists( 'wp_get_wp_version' ) ? wp_get_wp_version() : ( $GLOBALS['wp_version'] ?? '0.0' );
	if ( version_compare( $current_wp_version, GRR_MIN_WP_VERSION, '<' ) ) {
		deactivate_plugins( plugin_basename( __FILE__ ) );
		wp_die(
			sprintf(
				/* translators: %s: Minimum WordPress version requirement */
				esc_html__( 'Geo Regional Router requires WordPress version %s or higher.', 'geo-regional-router' ),
				GRR_MIN_WP_VERSION
			),
			esc_html__( 'Plugin Activation Error', 'geo-regional-router' ),
			array( 'back_link' => true )
		);
	}

	$registry = new \GRR\Market_Registry();
	$registry->persist_migration_if_needed();

	if ( ! wp_next_scheduled( 'grr_weekly_maxmind_update' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', 'grr_weekly_maxmind_update' );
	}
} );

/**
 * Clean up scheduled cron tasks on deactivation.
 */
register_deactivation_hook( __FILE__, function (): void {
	wp_clear_scheduled_hook( 'grr_weekly_maxmind_update' );
} );

/**
 * Bootstrap the plugin once all plugins are loaded.
 */
add_action( 'plugins_loaded', function (): void {
	$current_wp_version = function_exists( 'wp_get_wp_version' ) ? wp_get_wp_version() : ( $GLOBALS['wp_version'] ?? '0.0' );
	if ( is_multisite() && version_compare( PHP_VERSION, GRR_MIN_PHP_VERSION, '>=' ) && version_compare( $current_wp_version, GRR_MIN_WP_VERSION, '>=' ) ) {
		\GRR\Plugin::get_instance();
	}
} );

if ( ! function_exists( 'grr_region_switcher' ) ) {
	/**
	 * Template helper function to render the Region Switcher element.
	 *
	 * @param string $style 'cart', 'header', 'footer', 'buttons', or 'dropdown'.
	 */
	function grr_region_switcher( string $style = 'cart' ): void {
		echo do_shortcode( '[geo_regional_switcher style="' . esc_attr( $style ) . '"]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}
