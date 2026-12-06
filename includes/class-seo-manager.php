<?php
namespace GRR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SEO_Manager
 * Generates valid, non-conflicting hreflang alternate links and handles verified search engine crawler checks.
 */
class SEO_Manager {

	/**
	 * Market Registry instance.
	 *
	 * @var Market_Registry
	 */
	private Market_Registry $registry;

	/**
	 * WooCommerce compatibility helper.
	 *
	 * @var WooCommerce_Compat
	 */
	private WooCommerce_Compat $woo_compat;

	/**
	 * Country Detector instance (optional, for trusted-proxy client IP resolution).
	 *
	 * @var Country_Detector|null
	 */
	private ?Country_Detector $country_detector;

	/**
	 * Known search engine crawler UA fragments paired with expected reverse-DNS domain suffixes.
	 */
	private const CRAWLER_DNS_MAP = array(
		'googlebot'       => array( '.googlebot.com', '.google.com' ),
		'google-inspectiontool' => array( '.googlebot.com', '.google.com' ),
		'adsbot-google'   => array( '.googlebot.com', '.google.com' ),
		'bingbot'         => array( '.search.msn.com' ),
		'adidxbot'        => array( '.search.msn.com' ),
		'slurp'           => array( '.crawl.yahoo.net' ),
		'duckduckbot'     => array( '.duckduckgo.com' ),
		'yandexbot'       => array( '.yandex.ru', '.yandex.com', '.yandex.net' ),
		'baiduspider'     => array( '.baidu.com', '.baidu.jp' ),
		'applebot'        => array( '.applebot.apple.com' ),
	);

	/**
	 * Constructor.
	 *
	 * @param Market_Registry       $registry         Market registry.
	 * @param WooCommerce_Compat    $woo_compat       WooCommerce compatibility layer.
	 * @param Country_Detector|null $country_detector Optional Country Detector for proxy-aware IP lookup.
	 */
	public function __construct( Market_Registry $registry, WooCommerce_Compat $woo_compat, ?Country_Detector $country_detector = null ) {
		$this->registry         = $registry;
		$this->woo_compat       = $woo_compat;
		$this->country_detector = $country_detector;
	}

	/**
	 * Register SEO hooks.
	 */
	public function init(): void {
		add_action( 'wp_head', array( $this, 'output_hreflang_tags' ), 2 );
	}

	/**
	 * Build hreflang alternate URL map for active markets and x-default.
	 *
	 * @param string|null $request_uri Optional request URI override.
	 * @return array<string, string> Map of hreflang code => absolute URL.
	 */
	public function get_hreflang_links( ?string $request_uri = null ): array {
		$options = $this->registry->get_options();
		if ( empty( $options['enable_hreflang'] ) ) {
			return array();
		}

		if ( ! apply_filters( 'grr_enable_hreflang', true ) ) {
			return array();
		}

		// Do not output hreflang on non-indexable or transactional pages.
		if ( $this->should_skip_hreflang( $request_uri ) ) {
			return array();
		}

		$global_blog_id = $this->registry->get_global_blog_id();
		$active_markets = $this->registry->get_active_markets();

		if ( empty( $active_markets ) && ! $this->registry->is_valid_blog( $global_blog_id ) ) {
			return array();
		}

		$raw_uri    = $request_uri ?? ( is_string( $_SERVER['REQUEST_URI'] ?? null ) ? $_SERVER['REQUEST_URI'] : '/' );
		$parsed_uri = wp_parse_url( $raw_uri );
		$path       = is_array( $parsed_uri ) && isset( $parsed_uri['path'] ) ? (string) $parsed_uri['path'] : '/';
		$clean_path = $this->extract_relative_path( $path );

		$hreflang_scope = (string) ( $options['hreflang_scope'] ?? 'all' );
		if ( 'homepage_only' === $hreflang_scope && '/' !== $clean_path ) {
			return array();
		}

		$links = array();

		if ( $this->registry->is_valid_blog( $global_blog_id ) ) {
			$global_url = $this->registry->get_site_home_url( $global_blog_id );
			if ( '' !== $global_url ) {
				if ( 'verified' !== $hreflang_scope || '/' === $clean_path || $this->target_path_exists_on_blog( $global_blog_id, $clean_path ) ) {
					$links['x-default'] = rtrim( $global_url, '/' ) . $clean_path;
				}
			}
		}

		foreach ( $active_markets as $market ) {
			$hreflang = trim( (string) ( $market['hreflang'] ?? '' ) );
			if ( '' === $hreflang || isset( $links[ $hreflang ] ) ) {
				continue;
			}

			$market_blog_id = (int) $market['blog_id'];
			$market_url     = $this->registry->get_site_home_url( $market_blog_id );
			if ( '' === $market_url ) {
				continue;
			}

			if ( 'verified' === $hreflang_scope && '/' !== $clean_path && ! $this->target_path_exists_on_blog( $market_blog_id, $clean_path ) ) {
				continue;
			}

			$links[ $hreflang ] = rtrim( $market_url, '/' ) . $clean_path;
		}

		/**
		 * Filter generated hreflang links before output.
		 *
		 * @param array<string, string> $links      Map of hreflang => URL.
		 * @param string                $clean_path Normalized relative path.
		 */
		$links = apply_filters( 'grr_hreflang_links', $links, $clean_path );

		return is_array( $links ) ? $links : array();
	}

	/**
	 * Output SEO hreflang alternate links into `<head>`.
	 */
	public function output_hreflang_tags(): void {
		// Avoid interfering if another multilingual SEO plugin explicitly declares suppression.
		if ( apply_filters( 'grr_suppress_hreflang', false ) ) {
			return;
		}

		$links = $this->get_hreflang_links();
		if ( empty( $links ) ) {
			return;
		}

		echo "\n<!-- Geo Regional Router SEO Hreflang Tags -->\n";
		foreach ( $links as $lang => $url ) {
			echo '<link rel="alternate" hreflang="' . esc_attr( $lang ) . '" href="' . esc_url( $url ) . '" />' . "\n";
		}
	}

	/**
	 * Determine whether hreflang tags should be omitted on the current request.
	 *
	 * @param string|null $request_uri Optional URI.
	 * @return bool
	 */
	private function should_skip_hreflang( ?string $request_uri = null ): bool {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return true;
		}
		if ( function_exists( 'is_feed' ) && is_feed() ) {
			return true;
		}
		if ( function_exists( 'is_404' ) && is_404() ) {
			return true;
		}
		if ( function_exists( 'is_search' ) && is_search() ) {
			return true;
		}
		if ( function_exists( 'is_preview' ) && is_preview() ) {
			return true;
		}
		if ( function_exists( 'is_paged' ) && is_paged() ) {
			return true;
		}
		if ( $this->woo_compat->is_woocommerce_protected_request( $request_uri ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Verify whether a non-homepage relative path exists as a published page/post/product on a target Multisite blog.
	 *
	 * @param int    $blog_id    Target blog ID.
	 * @param string $clean_path Relative path starting with '/'.
	 * @return bool
	 */
	protected function target_path_exists_on_blog( int $blog_id, string $clean_path ): bool {
		$slug_path = trim( $clean_path, '/' );
		if ( '' === $slug_path ) {
			return true;
		}

		$cache_key = 'grr_hreflang_exists_' . $blog_id . '_' . md5( $slug_path );
		if ( function_exists( 'wp_cache_get' ) ) {
			$cached = wp_cache_get( $cache_key, 'grr_seo' );
			if ( 'yes' === $cached || 'no' === $cached ) {
				return 'yes' === $cached;
			}
		}

		$exists = true;
		if ( function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' ) && function_exists( 'get_page_by_path' ) ) {
			$switched = false;
			if ( function_exists( 'get_current_blog_id' ) && (int) get_current_blog_id() !== $blog_id ) {
				switch_to_blog( $blog_id );
				$switched = true;
			}

			$found = get_page_by_path( $slug_path, OBJECT, array( 'page', 'post', 'product' ) );
			if ( ! $found && function_exists( 'url_to_postid' ) ) {
				$home  = $this->registry->get_site_home_url( $blog_id );
				$found = '' !== $home && url_to_postid( rtrim( $home, '/' ) . '/' . $slug_path . '/' ) > 0;
			}
			$exists = ! empty( $found );

			if ( $switched ) {
				restore_current_blog();
			}
		}

		$exists = (bool) apply_filters( 'grr_hreflang_target_exists', $exists, $blog_id, $clean_path );

		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( $cache_key, $exists ? 'yes' : 'no', 'grr_seo', 300 );
		}

		return $exists;
	}

	/**
	 * Strip any active/configured market path prefix from a URI path.
	 *
	 * @param string $path Raw URI path.
	 * @return string Clean path starting with '/'.
	 */
	public function extract_relative_path( string $path ): string {
		$clean_path = '/' . ltrim( $path, '/' );
		$prefixes   = array();

		$global_url = $this->registry->get_global_url();
		if ( '' !== $global_url ) {
			$g_parsed = wp_parse_url( $global_url );
			if ( ! empty( $g_parsed['path'] ) && '/' !== $g_parsed['path'] ) {
				$prefixes[] = '/' . trim( $g_parsed['path'], '/' ) . '/';
			}
		}

		foreach ( $this->registry->get_all_markets() as $market ) {
			if ( ! empty( $market['path'] ) && '/' !== $market['path'] ) {
				$prefixes[] = '/' . trim( (string) $market['path'], '/' ) . '/';
			}
			if ( ! empty( $market['blog_id'] ) ) {
				$site_url = $this->registry->get_site_home_url( (int) $market['blog_id'] );
				if ( '' !== $site_url ) {
					$parsed = wp_parse_url( $site_url );
					if ( ! empty( $parsed['path'] ) && '/' !== $parsed['path'] ) {
						$prefixes[] = '/' . trim( $parsed['path'], '/' ) . '/';
					}
				}
			}
		}

		$prefixes = array_values( array_unique( $prefixes ) );
		// Sort longest prefixes first so nested paths strip cleanly.
		usort( $prefixes, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );

		$lower_path = strtolower( $clean_path );
		foreach ( $prefixes as $prefix ) {
			$lower_prefix     = strtolower( $prefix );
			$trimmed_prefix   = rtrim( $lower_prefix, '/' );
			if ( $lower_path === $trimmed_prefix || 0 === strpos( $lower_path, $lower_prefix ) ) {
				$clean_path = '/' . ltrim( substr( $clean_path, strlen( $trimmed_prefix ) ), '/' );
				break;
			}
		}

		return '/' . ltrim( $clean_path, '/' );
	}

	/**
	 * Detect search engine crawlers without relying exclusively on spoofable User-Agent matching.
	 *
	 * @param string|null $user_agent Optional UA override for tests.
	 * @param string|null $remote_ip  Optional IP override for tests.
	 * @return bool
	 */
	public function is_search_crawler( ?string $user_agent = null, ?string $remote_ip = null ): bool {
		$ua = $user_agent ?? ( is_string( $_SERVER['HTTP_USER_AGENT'] ?? null ) ? $_SERVER['HTTP_USER_AGENT'] : '' );
		if ( '' === trim( $ua ) ) {
			return false;
		}

		$lower_ua       = strtolower( $ua );
		$matched_key    = null;
		$expected_hosts = array();

		foreach ( self::CRAWLER_DNS_MAP as $bot_key => $suffixes ) {
			if ( false !== strpos( $lower_ua, $bot_key ) ) {
				$matched_key    = $bot_key;
				$expected_hosts = $suffixes;
				break;
			}
		}

		if ( null === $matched_key ) {
			return (bool) apply_filters( 'grr_is_search_crawler', false, $ua, $remote_ip );
		}

		$options = $this->registry->get_options();
		if ( null !== $remote_ip ) {
			$ip = $remote_ip;
		} elseif ( null !== $this->country_detector ) {
			$ip = $this->country_detector->get_client_ip();
		} else {
			$ip = is_string( $_SERVER['REMOTE_ADDR'] ?? null ) ? $_SERVER['REMOTE_ADDR'] : '';
		}

		// When reverse-DNS verification is enabled, require FCrDNS confirmation so spoofed UAs are rejected.
		if ( ! empty( $options['verify_crawler_dns'] ) && '' !== $ip && filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			$verified = $this->verify_crawler_fcrdns( $ip, $expected_hosts );
			return (bool) apply_filters( 'grr_is_search_crawler', $verified, $ua, $ip );
		}

		// Secondary signal check when DNS verification is disabled:
		// Real search engine crawlers generally do not carry browser-interactive session/preference cookies
		// or fake browser Accept-Language headers, though we preserve explicit filter overrides.
		$has_browser_cookie = ! empty( $_COOKIE[ Preference_Manager::COOKIE_NAME ] );
		if ( $has_browser_cookie ) {
			return (bool) apply_filters( 'grr_is_search_crawler', false, $ua, $ip );
		}

		return (bool) apply_filters( 'grr_is_search_crawler', true, $ua, $ip );
	}

	/**
	 * Forward-Confirmed Reverse DNS (FCrDNS) check for known search engine crawlers, cached in object cache.
	 *
	 * @param string   $ip             Visitor IP.
	 * @param string[] $valid_suffixes Allowed hostname suffixes.
	 * @return bool
	 */
	protected function verify_crawler_fcrdns( string $ip, array $valid_suffixes ): bool {
		$cache_key = 'grr_fcrdns_' . md5( $ip . '|' . implode( ',', $valid_suffixes ) );
		if ( function_exists( 'wp_cache_get' ) ) {
			$cached = wp_cache_get( $cache_key, 'grr_geoip' );
			if ( 'yes' === $cached || 'no' === $cached ) {
				return 'yes' === $cached;
			}
		}

		$result   = false;
		$hostname = $this->lookup_reverse_dns( $ip );
		if ( is_string( $hostname ) && '' !== $hostname && $hostname !== $ip ) {
			$lower_host = strtolower( rtrim( $hostname, '.' ) );
			$matches    = false;
			foreach ( $valid_suffixes as $suffix ) {
				if ( str_ends_with( $lower_host, $suffix ) ) {
					$matches = true;
					break;
				}
			}

			if ( $matches ) {
				$ip_binary = @inet_pton( $ip );
				if ( false !== $ip_binary ) {
					$resolved_ips = $this->resolve_hostname_ips( $lower_host );
					foreach ( $resolved_ips as $resolved ) {
						$resolved_bin = @inet_pton( $resolved );
						if ( false !== $resolved_bin && $resolved_bin === $ip_binary ) {
							$result = true;
							break;
						}
					}
				}
			}
		}

		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( $cache_key, $result ? 'yes' : 'no', 'grr_geoip', 3600 );
		}

		return $result;
	}

	/**
	 * Perform reverse DNS PTR lookup for an IP address.
	 *
	 * @param string $ip Visitor IP.
	 * @return string|false
	 */
	protected function lookup_reverse_dns( string $ip ) {
		return @gethostbyaddr( $ip );
	}

	/**
	 * Resolve both IPv4 (A) and IPv6 (AAAA) addresses for a verified crawler hostname.
	 *
	 * @param string $hostname Lowercase FQDN.
	 * @return string[]
	 */
	protected function resolve_hostname_ips( string $hostname ): array {
		$ips = array();
		if ( function_exists( 'dns_get_record' ) ) {
			$records = @dns_get_record( $hostname, DNS_A | DNS_AAAA );
			if ( is_array( $records ) ) {
				foreach ( $records as $rec ) {
					if ( ! empty( $rec['ip'] ) ) {
						$ips[] = (string) $rec['ip'];
					} elseif ( ! empty( $rec['ipv6'] ) ) {
						$ips[] = (string) $rec['ipv6'];
					}
				}
			}
		}

		if ( empty( $ips ) ) {
			$v4_list = @gethostbynamel( $hostname );
			if ( is_array( $v4_list ) ) {
				$ips = $v4_list;
			}
		}

		return $ips;
	}
}
