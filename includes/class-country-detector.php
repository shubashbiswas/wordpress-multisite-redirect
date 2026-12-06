<?php
namespace GRR;

use GRR\GeoIP\Cloudflare_Provider;
use GRR\GeoIP\Custom_Provider;
use GRR\GeoIP\Hostinger_Provider;
use GRR\GeoIP\MaxMind_Provider;
use GRR\GeoIP\Provider_Interface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Country_Detector
 * Orchestrates modular GeoIP providers with trusted-proxy verification and request/object caching.
 */
class Country_Detector {

	/**
	 * Logger instance.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Market Registry instance.
	 *
	 * @var Market_Registry
	 */
	private Market_Registry $registry;

	/**
	 * Registered GeoIP providers keyed by ID.
	 *
	 * @var array<string, Provider_Interface>|null
	 */
	private ?array $providers = null;

	/**
	 * Constructor.
	 *
	 * @param Logger               $logger   Logger instance.
	 * @param Market_Registry|null $registry Optional Market Registry.
	 */
	public function __construct( Logger $logger, ?Market_Registry $registry = null ) {
		$this->logger   = $logger;
		$this->registry = $registry ?? new Market_Registry();
	}

	/**
	 * Register early hooks (kept for backward compatibility; test cookie only for Network Admins).
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'process_admin_test_cookie' ), 1 );
	}

	/**
	 * Handle optional Network Admin quick-test bar cookie (?grr_test_country=XX) securely.
	 */
	public function process_admin_test_cookie(): void {
		if ( headers_sent() || ! isset( $_GET['grr_test_country'] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_network_options' ) ) {
			return;
		}

		// Require valid nonce if submitted from admin bar link; otherwise ignore safely.
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'grr_admin_test_country' ) ) {
			return;
		}

		$raw_val = sanitize_text_field( wp_unslash( $_GET['grr_test_country'] ) );
		$cookie_opts = array(
			'path'     => '/',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		);

		if ( 'reset' === strtolower( $raw_val ) ) {
			$cookie_opts['expires'] = time() - 3600;
			setcookie( 'grr_admin_test_country', '', $cookie_opts );
			unset( $_COOKIE['grr_admin_test_country'] );
			return;
		}

		$test_country = strtoupper( $raw_val );
		if ( preg_match( '/^[A-Z]{2}$/', $test_country ) ) {
			$cookie_opts['expires']             = time() + DAY_IN_SECONDS;
			setcookie( 'grr_admin_test_country', $test_country, $cookie_opts );
			$_COOKIE['grr_admin_test_country'] = $test_country;
		}
	}

	/**
	 * Return registered GeoIP providers keyed by ID.
	 *
	 * @return array<string, Provider_Interface>
	 */
	public function get_providers(): array {
		if ( null !== $this->providers ) {
			return $this->providers;
		}

		$defaults = array(
			'hostinger'  => new Hostinger_Provider(),
			'cloudflare' => new Cloudflare_Provider(),
			'maxmind'    => new MaxMind_Provider(),
			'custom'     => new Custom_Provider(),
		);

		/**
		 * Allow developers to register or replace GeoIP provider implementations.
		 *
		 * @param array<string, Provider_Interface> $defaults Default providers.
		 */
		$registered = apply_filters( 'grr_register_country_providers', $defaults );
		$clean      = array();

		if ( is_array( $registered ) ) {
			foreach ( $registered as $provider ) {
				if ( $provider instanceof Provider_Interface ) {
					$clean[ $provider->get_id() ] = $provider;
				}
			}
		}

		$this->providers = $clean;
		return $this->providers;
	}

	/**
	 * Get ordered list of provider IDs based on configured primary provider and fallback order.
	 *
	 * @param array|null $options Optional options override.
	 * @return string[]
	 */
	public function get_provider_priority_order( ?array $options = null ): array {
		$options          = $options ?? $this->registry->get_options();
		$providers        = $this->get_providers();
		$primary          = sanitize_key( (string) ( $options['primary_provider'] ?? 'hostinger' ) );
		$fallback_setting = $options['fallback_providers'] ?? array( 'cloudflare', 'maxmind', 'custom' );

		if ( is_string( $fallback_setting ) ) {
			$fallback_setting = array_filter( array_map( 'trim', explode( ',', $fallback_setting ) ) );
		}

		$order = array();
		if ( isset( $providers[ $primary ] ) ) {
			$order[] = $primary;
		}

		if ( is_array( $fallback_setting ) ) {
			foreach ( $fallback_setting as $pid ) {
				$pid = sanitize_key( (string) $pid );
				if ( isset( $providers[ $pid ] ) && ! in_array( $pid, $order, true ) ) {
					$order[] = $pid;
				}
			}
		}

		return $order;
	}

	/**
	 * Detect visitor country using configured GeoIP providers in priority order.
	 * Note: Saved visitor market preference (`preferred_market`) is evaluated in Router/Preference_Manager
	 * before GeoIP detection.
	 *
	 * @param array $options_override Optional options override (e.g. for diagnostics/tests).
	 * @param bool  $allow_admin_override Whether to honor admin test mode cookie.
	 * @return array{country: string, source: string, provider: string}
	 */
	public function detect_country( array $options_override = array(), bool $allow_admin_override = true ): array {
		$options = ! empty( $options_override ) ? array_merge( $this->registry->get_options(), $options_override ) : $this->registry->get_options();

		// Admin test bar override (strictly restricted to Network Admins).
		if ( $allow_admin_override && ! empty( $_COOKIE['grr_admin_test_country'] ) && function_exists( 'current_user_can' ) && current_user_can( 'manage_network_options' ) ) {
			$test_country = strtoupper( sanitize_text_field( wp_unslash( $_COOKIE['grr_admin_test_country'] ) ) );
			if ( preg_match( '/^[A-Z]{2}$/', $test_country ) ) {
				return array(
					'country'  => $test_country,
					'source'   => 'Admin Test Mode Override',
					'provider' => 'admin_test',
				);
			}
		}

		$remote_addr           = $this->get_remote_addr();
		$trusted_proxies       = trim( (string) ( $options['trusted_proxies'] ?? '' ) );
		$is_trusted_proxy      = $this->is_ip_in_list( $remote_addr, $trusted_proxies );
		$is_trusted_cloudflare = $is_trusted_proxy || ( ! empty( $options['trust_cloudflare_ips'] ) && $this->is_cloudflare_ip( $remote_addr ) );
		$client_ip             = $this->get_client_ip( $is_trusted_proxy, $is_trusted_cloudflare );

		$provider_order = $this->get_provider_priority_order( $options );
		$providers      = $this->get_providers();

		// Check short-lived object cache keyed by client IP + provider order + relevant request headers when using standard options.
		$custom_header_key = strtoupper( str_replace( '-', '_', trim( (string) ( $options['country_custom_header_name'] ?? 'HTTP_X_GEOIP_COUNTRY' ) ) ) );
		if ( 0 !== strpos( $custom_header_key, 'HTTP_' ) && 'GEOIP_COUNTRY_CODE' !== $custom_header_key ) {
			$custom_header_key = 'HTTP_' . $custom_header_key;
		}
		$cache_parts = array(
			$client_ip,
			implode( ',', $provider_order ),
			(string) ( $_SERVER['GEOIP_COUNTRY_CODE'] ?? '' ),
			$is_trusted_cloudflare ? (string) ( $_SERVER['HTTP_CF_IPCOUNTRY'] ?? '' ) : '',
			$is_trusted_proxy ? (string) ( $_SERVER[ $custom_header_key ] ?? '' ) : '',
		);
		$cache_key   = 'grr_geo_' . md5( implode( '|', $cache_parts ) );
		if ( empty( $options_override ) && function_exists( 'wp_cache_get' ) ) {
			$cached = wp_cache_get( $cache_key, 'grr_geoip' );
			if ( is_array( $cached ) && isset( $cached['country'] ) ) {
				return $cached;
			}
		}

		$context = array(
			'options'               => $options,
			'remote_addr'           => $remote_addr,
			'client_ip'             => $client_ip,
			'is_trusted_proxy'      => $is_trusted_proxy,
			'is_trusted_cloudflare' => $is_trusted_cloudflare,
		);

		$detected = null;
		foreach ( $provider_order as $provider_id ) {
			$provider = $providers[ $provider_id ] ?? null;
			if ( null === $provider ) {
				continue;
			}

			$result = $provider->detect( $context );
			if ( is_array( $result ) && ! empty( $result['country'] ) && preg_match( '/^[A-Z]{2}$/', $result['country'] ) ) {
				$detected = array(
					'country'  => strtoupper( $result['country'] ),
					'source'   => (string) ( $result['source'] ?? $provider->get_label() ),
					'provider' => (string) ( $result['provider'] ?? $provider_id ),
				);
				break;
			}
		}

		if ( null === $detected ) {
			$detected = array(
				'country'  => 'UNKNOWN',
				'source'   => 'Unavailable / Fallback',
				'provider' => 'none',
			);
		} elseif ( empty( $options_override ) && function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( $cache_key, $detected, 'grr_geoip', 300 );
		}

		return $detected;
	}

	/**
	 * Return availability diagnostics for all registered providers.
	 *
	 * @return array<string, array{id: string, label: string, available: bool, reason: string}>
	 */
	public function get_providers_status(): array {
		$options = $this->registry->get_options();
		$status  = array();
		foreach ( $this->get_providers() as $id => $provider ) {
			$avail         = $provider->is_available( $options );
			$status[ $id ] = array(
				'id'        => $id,
				'label'     => $provider->get_label(),
				'available' => ! empty( $avail['available'] ),
				'reason'    => (string) ( $avail['reason'] ?? '' ),
			);
		}
		return $status;
	}

	/**
	 * Get the direct socket peer IP address (`REMOTE_ADDR`).
	 *
	 * @return string
	 */
	public function get_remote_addr(): string {
		$raw = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
		$ip  = is_string( $raw ) ? trim( sanitize_text_field( wp_unslash( $raw ) ) ) : '127.0.0.1';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '127.0.0.1';
	}

	/**
	 * Get visitor IP address safely.
	 * Proxy forwarding headers are ONLY honored when `REMOTE_ADDR` belongs to a verified trusted proxy/Cloudflare IP.
	 *
	 * @param bool|null $is_trusted_proxy      Optional precomputed proxy trust flag.
	 * @param bool|null $is_trusted_cloudflare Optional precomputed Cloudflare trust flag.
	 * @return string
	 */
	public function get_client_ip( ?bool $is_trusted_proxy = null, ?bool $is_trusted_cloudflare = null ): string {
		$remote_addr = $this->get_remote_addr();
		$options     = $this->registry->get_options();

		if ( null === $is_trusted_proxy ) {
			$trusted_proxies  = trim( (string) ( $options['trusted_proxies'] ?? '' ) );
			$is_trusted_proxy = $this->is_ip_in_list( $remote_addr, $trusted_proxies );
		}

		if ( null === $is_trusted_cloudflare ) {
			$is_trusted_cloudflare = $is_trusted_proxy || ( ! empty( $options['trust_cloudflare_ips'] ) && $this->is_cloudflare_ip( $remote_addr ) );
		}

		if ( $is_trusted_cloudflare && ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) && is_string( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
			$ip = trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) );
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return $ip;
			}
		}

		if ( $is_trusted_proxy ) {
			$trusted_proxies = trim( (string) ( $options['trusted_proxies'] ?? '' ) );
			if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) && is_string( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
				$ips              = array_reverse( explode( ',', $_SERVER['HTTP_X_FORWARDED_FOR'] ) );
				$fallback_private = null;
				// Walk right-to-left from nearest proxy hop to find the rightmost untrusted public client IP.
				foreach ( $ips as $candidate ) {
					$candidate = trim( sanitize_text_field( wp_unslash( $candidate ) ) );
					if ( ! filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
						continue;
					}
					if ( $this->is_ip_in_list( $candidate, $trusted_proxies ) ) {
						continue;
					}
					if ( filter_var( $candidate, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
						return $candidate;
					}
					if ( null === $fallback_private ) {
						$fallback_private = $candidate;
					}
				}
				if ( null !== $fallback_private ) {
					return $fallback_private;
				}
			}

			if ( ! empty( $_SERVER['HTTP_X_REAL_IP'] ) && is_string( $_SERVER['HTTP_X_REAL_IP'] ) ) {
				$ip = trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REAL_IP'] ) ) );
				if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
					return $ip;
				}
			}
		}

		return $remote_addr;
	}

	/**
	 * Verify if an IP matches an explicit newline/comma-separated list of IPs or CIDR blocks.
	 * Unlike v1.x, an empty list ALWAYS returns false (fail-closed security).
	 *
	 * @param string $ip       IP address to check.
	 * @param string $ip_list  Comma/newline separated IPs or CIDRs.
	 * @return bool
	 */
	public function is_ip_in_list( string $ip, string $ip_list ): bool {
		$ip_list = trim( $ip_list );
		if ( '' === $ip_list || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		$lines = preg_split( '/[\s,]+/', $ip_list ) ?: array();
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}

			if ( false !== strpos( $line, '/' ) ) {
				if ( $this->ip_in_cidr( $ip, $line ) ) {
					return true;
				}
			} elseif ( $ip === $line ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check whether an IP belongs to Cloudflare's published IPv4/IPv6 ranges.
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	public function is_cloudflare_ip( string $ip ): bool {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		$ranges = filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 )
			? Cloudflare_Provider::get_cloudflare_ipv6_ranges()
			: Cloudflare_Provider::get_cloudflare_ipv4_ranges();

		foreach ( $ranges as $cidr ) {
			if ( $this->ip_in_cidr( $ip, $cidr ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check if an IP address falls within a CIDR range (IPv4 or IPv6).
	 *
	 * @param string $ip   IP address.
	 * @param string $cidr CIDR range.
	 * @return bool
	 */
	public function ip_in_cidr( string $ip, string $cidr ): bool {
		list( $subnet, $bits ) = array_pad( explode( '/', $cidr, 2 ), 2, null );
		if ( null === $bits || ! is_numeric( $bits ) ) {
			return $ip === $subnet;
		}

		$ip_binary     = @inet_pton( $ip );
		$subnet_binary = @inet_pton( $subnet );

		if ( false === $ip_binary || false === $subnet_binary ) {
			return false;
		}

		if ( strlen( $ip_binary ) !== strlen( $subnet_binary ) ) {
			return false;
		}

		$bits           = (int) $bits;
		$max_bits       = strlen( $ip_binary ) * 8;
		if ( $bits < 0 || $bits > $max_bits ) {
			return false;
		}

		$bytes          = (int) ( $bits / 8 );
		$remainder_bits = $bits % 8;

		if ( $bytes > 0 && substr( $ip_binary, 0, $bytes ) !== substr( $subnet_binary, 0, $bytes ) ) {
			return false;
		}

		if ( $remainder_bits > 0 ) {
			$mask        = ( 0xFF << ( 8 - $remainder_bits ) ) & 0xFF;
			$ip_byte     = ord( $ip_binary[ $bytes ] );
			$subnet_byte = ord( $subnet_binary[ $bytes ] );
			if ( ( $ip_byte & $mask ) !== ( $subnet_byte & $mask ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Retrieve WooCommerce's MaxMind database path without triggering deprecation notices.
	 *
	 * @return string|null Path to database file if found and readable, null otherwise.
	 */
	public static function get_woocommerce_database_path(): ?string {
		if ( function_exists( 'wc' ) && ! empty( wc()->integrations ) ) {
			$integration = wc()->integrations->get_integration( 'maxmind_geolocation' );
			if ( is_object( $integration ) && method_exists( $integration, 'get_database_service' ) ) {
				$service = $integration->get_database_service();
				if ( is_object( $service ) && method_exists( $service, 'get_database_path' ) ) {
					$candidate = $service->get_database_path();
					if ( ! empty( $candidate ) && file_exists( $candidate ) && is_readable( $candidate ) ) {
						return $candidate;
					}
				}
			}
		}

		$settings = get_option( 'woocommerce_maxmind_geolocation_settings' );
		if ( is_array( $settings ) && ! empty( $settings['database_prefix'] ) ) {
			$upload_dir    = wp_upload_dir();
			$candidate     = trailingslashit( $upload_dir['basedir'] ) . 'woocommerce_uploads/' . $settings['database_prefix'] . '-GeoLite2-Country.mmdb';
			$filtered_path = apply_filters( 'woocommerce_maxmind_geolocation_database_path', $candidate );
			if ( file_exists( $filtered_path ) && is_readable( $filtered_path ) ) {
				return $filtered_path;
			}
		}

		$upload_dir = wp_upload_dir();
		$wc_uploads = trailingslashit( $upload_dir['basedir'] ) . 'woocommerce_uploads/';
		if ( is_dir( $wc_uploads ) ) {
			$glob_matches = glob( $wc_uploads . '*GeoLite2-Country.mmdb' );
			if ( ! empty( $glob_matches ) && file_exists( $glob_matches[0] ) && is_readable( $glob_matches[0] ) ) {
				return $glob_matches[0];
			}
		}

		return null;
	}
}
