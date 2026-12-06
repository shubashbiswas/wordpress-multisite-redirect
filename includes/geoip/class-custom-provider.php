<?php
namespace GRR\GeoIP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Custom_Provider
 * Supports developer-defined custom country detection via filters and optional trusted HTTP header.
 */
class Custom_Provider implements Provider_Interface {

	/**
	 * {@inheritdoc}
	 */
	public function get_id(): string {
		return 'custom';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label(): string {
		return __( 'Custom Provider (Filter / Trusted Proxy Header)', 'geo-regional-router' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_available( array $options ): array {
		$has_filter = function_exists( 'has_filter' ) && has_filter( 'grr_custom_country_provider' );
		$has_header = ! empty( $options['country_source_header'] ) && ! empty( trim( (string) ( $options['trusted_proxies'] ?? '' ) ) );

		if ( $has_filter || $has_header ) {
			return array(
				'available' => true,
				'reason'    => $has_filter
					? __( 'Custom grr_custom_country_provider filter registered.', 'geo-regional-router' )
					: __( 'Trusted custom HTTP header enabled.', 'geo-regional-router' ),
			);
		}

		return array(
			'available' => false,
			'reason'    => __( 'No custom filter registered and custom trusted header disabled.', 'geo-regional-router' ),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function detect( array $context ): ?array {
		$options = $context['options'] ?? array();

		/**
		 * Filter custom country detection result.
		 * Return a 2-letter ISO-3166-1 alpha-2 country code (e.g. 'BD', 'GB', 'US', 'DE') or null.
		 *
		 * @param string|null $country Detected country code or null.
		 * @param array       $context Detection context.
		 */
		$filtered = apply_filters( 'grr_custom_country_provider', null, $context );
		if ( is_string( $filtered ) ) {
			$filtered = strtoupper( trim( $filtered ) );
			if ( preg_match( '/^[A-Z]{2}$/', $filtered ) && ! in_array( $filtered, array( 'XX', 'T1' ), true ) ) {
				return array(
					'country'  => $filtered,
					'source'   => 'Custom Provider Filter (grr_custom_country_provider)',
					'provider' => $this->get_id(),
				);
			}
		}

		// Optional trusted proxy HTTP header fallback (only when REMOTE_ADDR is explicitly trusted).
		if ( ! empty( $options['country_source_header'] ) && ! empty( $context['is_trusted_proxy'] ) ) {
			$header_name = trim( (string) ( $options['country_custom_header_name'] ?? 'HTTP_X_GEOIP_COUNTRY' ) );
			$server_key  = strtoupper( str_replace( '-', '_', $header_name ) );
			if ( 0 !== strpos( $server_key, 'HTTP_' ) && 'GEOIP_COUNTRY_CODE' !== $server_key ) {
				$server_key = 'HTTP_' . $server_key;
			}

			if ( ! empty( $_SERVER[ $server_key ] ) && is_string( $_SERVER[ $server_key ] ) ) {
				$header_country = strtoupper( trim( sanitize_text_field( wp_unslash( $_SERVER[ $server_key ] ) ) ) );
				if ( preg_match( '/^[A-Z]{2}$/', $header_country ) && ! in_array( $header_country, array( 'XX', 'T1' ), true ) ) {
					return array(
						'country'  => $header_country,
						'source'   => 'Trusted Proxy Header (' . $header_name . ')',
						'provider' => $this->get_id(),
					);
				}
			}
		}

		return null;
	}
}
