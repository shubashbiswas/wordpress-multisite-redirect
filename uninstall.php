<?php
/**
 * Uninstall Handler for Geo Regional Router.
 *
 * Safe cleanup script executed only when plugin is deleted via WordPress Admin.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$options = get_site_option( 'grr_options', array() );

if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
	wp_clear_scheduled_hook( 'grr_weekly_maxmind_update' );
}

// Only delete plugin options and downloaded GeoIP database if explicitly requested by network administrator.
if ( ! empty( $options['delete_data_on_uninstall'] ) ) {
	delete_site_option( 'grr_options' );
	delete_site_option( 'grr_cloudflare_ips' );
	delete_site_option( 'grr_maxmind_last_updated' );
	delete_site_option( 'grr_maxmind_last_modified' );
}

// Clean up central/legacy debug log files and downloaded MaxMind DB if present.
$upload_dir = wp_upload_dir();
$candidates = array(
	trailingslashit( $upload_dir['basedir'] ) . 'grr-logs/geo-regional-router-debug.log',
	trailingslashit( $upload_dir['basedir'] ) . 'geo-regional-router-debug.log',
);

if ( ! empty( $options['delete_data_on_uninstall'] ) ) {
	$candidates[] = trailingslashit( $upload_dir['basedir'] ) . 'grr-geoip/GeoLite2-Country.mmdb';
}

foreach ( $candidates as $file_to_remove ) {
	if ( file_exists( $file_to_remove ) ) {
		@unlink( $file_to_remove );
	}
}
