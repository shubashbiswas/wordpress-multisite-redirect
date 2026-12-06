<?php
namespace GRR\GeoIP;

use GRR\Country_Detector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MaxMind_Provider
 * Detects visitor country from local MaxMind GeoLite2-Country.mmdb (custom, WooCommerce, or bundled fallback).
 */
class MaxMind_Provider implements Provider_Interface {

	/**
	 * MMDB reader instance.
	 *
	 * @var MMDB_Reader
	 */
	private MMDB_Reader $reader;

	/**
	 * Constructor.
	 *
	 * @param MMDB_Reader|null $reader Optional MMDB reader.
	 */
	public function __construct( ?MMDB_Reader $reader = null ) {
		$this->reader = $reader ?? new MMDB_Reader();
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_id(): string {
		return 'maxmind';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label(): string {
		return __( 'MaxMind GeoLite2 Local Database', 'geo-regional-router' );
	}

	/**
	 * Resolve the active MaxMind MMDB database path.
	 *
	 * @param array $options Plugin options.
	 * @return string|null
	 */
	public function resolve_database_path( array $options ): ?string {
		$custom = trim( (string) ( $options['maxmind_db_path'] ?? '' ) );
		if ( '' !== $custom && file_exists( $custom ) && is_readable( $custom ) ) {
			return $custom;
		}

		$wc_path = Country_Detector::get_woocommerce_database_path();
		if ( ! empty( $wc_path ) && file_exists( $wc_path ) && is_readable( $wc_path ) ) {
			return $wc_path;
		}

		// Also check network-wide downloaded DB if saved by cron.
		$network_db = self::get_network_database_path();
		if ( file_exists( $network_db ) && is_readable( $network_db ) ) {
			return $network_db;
		}

		$bundled = dirname( __DIR__, 2 ) . '/assets/GeoLite2/GeoLite2-Country.mmdb';
		if ( file_exists( $bundled ) && is_readable( $bundled ) ) {
			return $bundled;
		}

		return null;
	}

	/**
	 * Return central uploads path for plugin-managed MaxMind DB.
	 *
	 * @return string
	 */
	public static function get_network_database_path(): string {
		$base = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/uploads' : dirname( __DIR__, 2 );
		if ( function_exists( 'wp_upload_dir' ) ) {
			if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'switch_to_blog' ) && function_exists( 'get_main_site_id' ) ) {
				$switched = false;
				$main_id  = (int) get_main_site_id();
				if ( function_exists( 'get_current_blog_id' ) && get_current_blog_id() !== $main_id ) {
					switch_to_blog( $main_id );
					$switched = true;
				}
				$upload_dir = wp_upload_dir();
				if ( $switched && function_exists( 'restore_current_blog' ) ) {
					restore_current_blog();
				}
			} else {
				$upload_dir = wp_upload_dir();
			}
			if ( ! empty( $upload_dir['basedir'] ) ) {
				$base = $upload_dir['basedir'];
			}
		}
		return rtrim( $base, '/\\' ) . '/grr-geoip/GeoLite2-Country.mmdb';
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_available( array $options ): array {
		$path = $this->resolve_database_path( $options );
		if ( null === $path ) {
			return array(
				'available' => false,
				'reason'    => __( 'No readable GeoLite2-Country.mmdb database file found.', 'geo-regional-router' ),
			);
		}

		return array(
			'available' => true,
			'reason'    => sprintf(
				/* translators: %s: Database file name */
				__( 'Using readable MMDB database (%s).', 'geo-regional-router' ),
				basename( $path )
			),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function detect( array $context ): ?array {
		$options   = $context['options'] ?? array();
		$client_ip = (string) ( $context['client_ip'] ?? '' );
		if ( '' === $client_ip || ! filter_var( $client_ip, FILTER_VALIDATE_IP ) ) {
			return null;
		}

		// Skip private/reserved IPs to avoid wasted lookups on localhost/LAN.
		if ( ! filter_var( $client_ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return null;
		}

		$db_path = $this->resolve_database_path( $options );
		if ( null === $db_path ) {
			return null;
		}

		$country = $this->reader->lookup_country( $client_ip, $db_path );
		if ( null === $country ) {
			return null;
		}

		return array(
			'country'  => $country,
			'source'   => 'MaxMind GeoIP Database',
			'provider' => $this->get_id(),
		);
	}
}
