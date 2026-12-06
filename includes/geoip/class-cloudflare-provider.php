<?php
namespace GRR\GeoIP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Cloudflare_Provider
 * Detects visitor country from Cloudflare CF-IPCountry ONLY when the request originates from a trusted Cloudflare/proxy IP.
 */
class Cloudflare_Provider implements Provider_Interface {

	/**
	 * Published Cloudflare IPv4 CIDR ranges (prefers dynamically synced list if present).
	 *
	 * @return string[]
	 */
	public static function get_cloudflare_ipv4_ranges(): array {
		$defaults = array(
			'173.245.48.0/20',
			'103.21.244.0/22',
			'103.22.200.0/22',
			'103.31.4.0/22',
			'141.101.64.0/18',
			'108.162.192.0/18',
			'190.93.240.0/20',
			'188.114.96.0/20',
			'197.234.240.0/22',
			'198.41.128.0/17',
			'162.158.0.0/15',
			'104.16.0.0/13',
			'104.24.0.0/14',
			'172.64.0.0/13',
			'131.0.72.0/22',
		);

		$synced = function_exists( 'get_site_option' ) ? get_site_option( 'grr_cloudflare_ips', array() ) : array();
		$ranges = ( is_array( $synced ) && ! empty( $synced['ipv4'] ) && is_array( $synced['ipv4'] ) )
			? $synced['ipv4']
			: $defaults;

		return apply_filters( 'grr_cloudflare_ipv4_ranges', $ranges );
	}

	/**
	 * Published Cloudflare IPv6 CIDR ranges (prefers dynamically synced list if present).
	 *
	 * @return string[]
	 */
	public static function get_cloudflare_ipv6_ranges(): array {
		$defaults = array(
			'2400:cb00::/32',
			'2606:4700::/32',
			'2803:f800::/32',
			'2405:b500::/32',
			'2405:8100::/32',
			'2a06:98c0::/29',
			'2c0f:f248::/32',
		);

		$synced = function_exists( 'get_site_option' ) ? get_site_option( 'grr_cloudflare_ips', array() ) : array();
		$ranges = ( is_array( $synced ) && ! empty( $synced['ipv6'] ) && is_array( $synced['ipv6'] ) )
			? $synced['ipv6']
			: $defaults;

		return apply_filters( 'grr_cloudflare_ipv6_ranges', $ranges );
	}

	/**
	 * Fetch and validate current Cloudflare edge IPv4/IPv6 CIDR ranges from Cloudflare API.
	 *
	 * @return array{success: bool, ipv4_count?: int, ipv6_count?: int, message: string}
	 */
	public static function sync_cloudflare_ips(): array {
		if ( ! function_exists( 'wp_remote_get' ) || ! function_exists( 'wp_remote_retrieve_body' ) ) {
			return array(
				'success' => false,
				'message' => __( 'WordPress HTTP API is unavailable.', 'geo-regional-router' ),
			);
		}

		$response = wp_remote_get(
			'https://api.cloudflare.com/client/v4/ips',
			array(
				'timeout' => 15,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $data ) || empty( $data['success'] ) || empty( $data['result'] ) ) {
			return array(
				'success' => false,
				'message' => __( 'Unexpected response from Cloudflare IPs API.', 'geo-regional-router' ),
			);
		}

		$ipv4 = self::filter_valid_cidrs( $data['result']['ipv4_cidrs'] ?? array(), FILTER_FLAG_IPV4 );
		$ipv6 = self::filter_valid_cidrs( $data['result']['ipv6_cidrs'] ?? array(), FILTER_FLAG_IPV6 );

		if ( empty( $ipv4 ) ) {
			return array(
				'success' => false,
				'message' => __( 'Cloudflare response contained no valid IPv4 CIDRs.', 'geo-regional-router' ),
			);
		}

		update_site_option(
			'grr_cloudflare_ips',
			array(
				'ipv4'      => $ipv4,
				'ipv6'      => $ipv6,
				'synced_at' => time(),
			)
		);

		return array(
			'success'    => true,
			'ipv4_count' => count( $ipv4 ),
			'ipv6_count' => count( $ipv6 ),
			'message'    => sprintf(
				/* translators: 1: IPv4 count, 2: IPv6 count */
				__( 'Synced %1$d IPv4 and %2$d IPv6 Cloudflare CIDR ranges.', 'geo-regional-router' ),
				count( $ipv4 ),
				count( $ipv6 )
			),
		);
	}

	/**
	 * Validate an array of CIDR strings for IPv4 or IPv6.
	 *
	 * @param mixed $cidrs Raw CIDR list.
	 * @param int   $flag  FILTER_FLAG_IPV4 or FILTER_FLAG_IPV6.
	 * @return string[]
	 */
	private static function filter_valid_cidrs( $cidrs, int $flag ): array {
		if ( ! is_array( $cidrs ) ) {
			return array();
		}

		$max_bits = ( FILTER_FLAG_IPV6 === $flag ) ? 128 : 32;
		$valid    = array();
		foreach ( $cidrs as $cidr ) {
			if ( ! is_string( $cidr ) ) {
				continue;
			}
			$parts = explode( '/', trim( $cidr ), 2 );
			if ( 2 !== count( $parts ) || ! is_numeric( $parts[1] ) ) {
				continue;
			}
			$bits = (int) $parts[1];
			if ( $bits < 0 || $bits > $max_bits ) {
				continue;
			}
			if ( filter_var( $parts[0], FILTER_VALIDATE_IP, $flag ) ) {
				$valid[] = $parts[0] . '/' . $bits;
			}
		}

		return array_values( array_unique( $valid ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_id(): string {
		return 'cloudflare';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label(): string {
		return __( 'Cloudflare (CF-IPCountry)', 'geo-regional-router' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_available( array $options ): array {
		if ( empty( $options['country_source_cf'] ) ) {
			return array(
				'available' => false,
				'reason'    => __( 'Disabled in plugin settings.', 'geo-regional-router' ),
			);
		}

		$has_trusted_list = ! empty( trim( (string) ( $options['trusted_proxies'] ?? '' ) ) ) || ! empty( $options['trust_cloudflare_ips'] );
		if ( ! $has_trusted_list ) {
			return array(
				'available' => false,
				'reason'    => __( 'Enabled, but no trusted proxy CIDRs or Cloudflare IP verification are configured.', 'geo-regional-router' ),
			);
		}

		if ( empty( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) {
			return array(
				'available' => false,
				'reason'    => __( 'Trusted configuration active, but CF-IPCountry header is not present on this request.', 'geo-regional-router' ),
			);
		}

		return array(
			'available' => true,
			'reason'    => __( 'Cloudflare CF-IPCountry header and trust verification active.', 'geo-regional-router' ),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function detect( array $context ): ?array {
		$options = $context['options'] ?? array();
		if ( empty( $options['country_source_cf'] ) ) {
			return null;
		}

		// Security: Only trust CF-IPCountry if the direct peer (REMOTE_ADDR) is verified as a trusted proxy/Cloudflare edge.
		if ( empty( $context['is_trusted_cloudflare'] ) ) {
			return null;
		}

		if ( empty( $_SERVER['HTTP_CF_IPCOUNTRY'] ) || ! is_string( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) {
			return null;
		}

		$cf_country = strtoupper( trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) ) );
		if ( 'XX' === $cf_country || 'T1' === $cf_country || ! preg_match( '/^[A-Z]{2}$/', $cf_country ) ) {
			return null;
		}

		return array(
			'country'  => $cf_country,
			'source'   => 'Cloudflare (CF-IPCountry)',
			'provider' => $this->get_id(),
		);
	}
}
