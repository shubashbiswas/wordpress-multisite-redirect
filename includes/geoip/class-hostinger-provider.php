<?php
namespace GRR\GeoIP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Hostinger_Provider
 * Detects visitor country from Hostinger / Apache / LiteSpeed server GeoIP environment variables.
 */
class Hostinger_Provider implements Provider_Interface {

	/**
	 * Invalid / placeholder GeoIP country codes to ignore.
	 */
	private const INVALID_CODES = array( 'XX', 'T1', 'A1', 'A2', 'O1', '--' );

	/**
	 * {@inheritdoc}
	 */
	public function get_id(): string {
		return 'hostinger';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label(): string {
		return __( 'Hostinger GeoIP (GEOIP_COUNTRY_CODE)', 'geo-regional-router' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_available( array $options ): array {
		if ( isset( $options['country_source_hostinger'] ) && empty( $options['country_source_hostinger'] ) ) {
			return array(
				'available' => false,
				'reason'    => __( 'Disabled in plugin settings.', 'geo-regional-router' ),
			);
		}

		$raw = $this->read_raw_server_country();
		if ( null === $raw ) {
			return array(
				'available' => false,
				'reason'    => __( '$_SERVER[\'GEOIP_COUNTRY_CODE\'] is not set or empty. Ensure GeoIPEnable On is active on Hostinger.', 'geo-regional-router' ),
			);
		}

		$valid = $this->validate_country_code( $raw );
		if ( null === $valid ) {
			return array(
				'available' => false,
				'reason'    => sprintf(
					/* translators: %s: Raw GeoIP value */
					__( 'GEOIP_COUNTRY_CODE is present but contains an invalid/unknown code (%s).', 'geo-regional-router' ),
					$raw
				),
			);
		}

		return array(
			'available' => true,
			'reason'    => __( 'GEOIP_COUNTRY_CODE server variable is active and valid.', 'geo-regional-router' ),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function detect( array $context ): ?array {
		$options = $context['options'] ?? array();
		if ( isset( $options['country_source_hostinger'] ) && empty( $options['country_source_hostinger'] ) ) {
			return null;
		}

		$raw = $this->read_raw_server_country();
		if ( null === $raw ) {
			return null;
		}

		$country = $this->validate_country_code( $raw );
		if ( null === $country ) {
			return null;
		}

		return array(
			'country'  => $country,
			'source'   => 'Hostinger GeoIP (GEOIP_COUNTRY_CODE)',
			'provider' => $this->get_id(),
		);
	}

	/**
	 * Read server-populated GeoIP country variable safely (never HTTP_* headers).
	 *
	 * @return string|null
	 */
	public function read_raw_server_country(): ?string {
		$candidates = array(
			$_SERVER['GEOIP_COUNTRY_CODE'] ?? null,
			$_SERVER['REDIRECT_GEOIP_COUNTRY_CODE'] ?? null,
		);

		$env_val = getenv( 'GEOIP_COUNTRY_CODE' );
		if ( false !== $env_val && '' !== $env_val ) {
			$candidates[] = $env_val;
		}

		if ( function_exists( 'apache_getenv' ) ) {
			$apache_val = @apache_getenv( 'GEOIP_COUNTRY_CODE', true );
			if ( false !== $apache_val && '' !== $apache_val ) {
				$candidates[] = $apache_val;
			}
		}

		foreach ( $candidates as $candidate ) {
			if ( is_string( $candidate ) && '' !== trim( $candidate ) ) {
				return trim( $candidate );
			}
		}

		return null;
	}

	/**
	 * Validate 2-letter ISO country code.
	 *
	 * @param string $code Raw code.
	 * @return string|null Uppercase ISO code or null.
	 */
	private function validate_country_code( string $code ): ?string {
		$code = strtoupper( trim( $code ) );
		if ( in_array( $code, self::INVALID_CODES, true ) ) {
			return null;
		}
		if ( preg_match( '/^[A-Z]{2}$/', $code ) ) {
			return $code;
		}
		return null;
	}
}
