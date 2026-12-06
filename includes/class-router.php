<?php
namespace GRR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Router
 * Country-based regional routing engine. Enforces strict root-homepage-only automatic routing,
 * saved preference precedence, loop prevention, and cache-safe headers.
 */
class Router {

	/**
	 * Country Detector instance.
	 *
	 * @var Country_Detector
	 */
	private Country_Detector $country_detector;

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
	 * Preference Manager instance.
	 *
	 * @var Preference_Manager
	 */
	private Preference_Manager $preferences;

	/**
	 * SEO Manager instance.
	 *
	 * @var SEO_Manager
	 */
	private SEO_Manager $seo_manager;

	/**
	 * WooCommerce compatibility instance.
	 *
	 * @var WooCommerce_Compat
	 */
	private WooCommerce_Compat $woo_compat;

	/**
	 * Flag to prevent multiple routing runs in a single request.
	 *
	 * @var bool
	 */
	private bool $has_executed = false;

	/**
	 * Constructor.
	 *
	 * @param Country_Detector        $country_detector Country detector.
	 * @param Logger                  $logger           Logger.
	 * @param Market_Registry|null    $registry         Optional Market Registry.
	 * @param Preference_Manager|null $preferences      Optional Preference Manager.
	 * @param SEO_Manager|null        $seo_manager      Optional SEO Manager.
	 * @param WooCommerce_Compat|null $woo_compat       Optional WooCommerce Compat.
	 */
	public function __construct(
		Country_Detector $country_detector,
		Logger $logger,
		?Market_Registry $registry = null,
		?Preference_Manager $preferences = null,
		?SEO_Manager $seo_manager = null,
		?WooCommerce_Compat $woo_compat = null
	) {
		$this->country_detector = $country_detector;
		$this->logger           = $logger;
		$this->registry         = $registry ?? new Market_Registry();
		$this->preferences      = $preferences ?? new Preference_Manager( $this->registry );
		$this->woo_compat       = $woo_compat ?? new WooCommerce_Compat();
		$this->seo_manager      = $seo_manager ?? new SEO_Manager( $this->registry, $this->woo_compat );
	}

	/**
	 * Register router hooks.
	 */
	public function init(): void {
		add_action( 'template_redirect', array( $this, 'process_routing' ), 1 );
		add_action( 'send_headers', array( $this, 'output_edge_cache_headers' ) );
	}

	/**
	 * Ensure the global root homepage is not wrongly cached across countries in immediate redirect mode,
	 * while keeping regional storefronts (/bd/, /uk/, /us/, /eu/) fully cacheable.
	 */
	public function output_edge_cache_headers(): void {
		$options = $this->registry->get_options();
		if ( empty( $options['enabled'] ) || empty( $options['enable_edge_headers'] ) || headers_sent() ) {
			return;
		}

		$routing_mode = $options['routing_mode'] ?? 'immediate';
		if ( 'immediate' !== $routing_mode ) {
			return;
		}

		$current_blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		$current_url     = $this->get_current_url();

		if ( $this->is_global_root_homepage_request( $current_url, $current_blog_id ) && ! $this->woo_compat->is_woocommerce_protected_request() ) {
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true );
			header( 'Pragma: no-cache', true );
			header( 'Expires: 0', true );
			header( 'X-LiteSpeed-Cache-Control: no-cache', true );
		}
	}

	/**
	 * Backward-compatible wrapper delegating to SEO_Manager.
	 */
	public function output_hreflang_tags(): void {
		$this->seo_manager->output_hreflang_tags();
	}

	/**
	 * Main routing execution callback on `template_redirect`.
	 */
	public function process_routing(): void {
		if ( $this->has_executed ) {
			return;
		}

		$options = $this->registry->get_options();
		if ( empty( $options['enabled'] ) ) {
			return;
		}

		$routing_mode = $options['routing_mode'] ?? 'immediate';
		if ( 'prompt' === $routing_mode ) {
			return;
		}

		if ( headers_sent() ) {
			$this->logger->log( 'Skipping routing: Headers already sent.' );
			return;
		}

		if ( $this->has_bypass_parameter() ) {
			$this->logger->log( 'Skipping routing: Explicit ?skipredirect parameter present.' );
			return;
		}

		$this->has_executed = true;

		$evaluation = $this->evaluate_routing();
		if ( empty( $evaluation['should_redirect'] ) ) {
			$this->logger->log( 'No redirect: ' . ( $evaluation['reason'] ?? 'Not applicable.' ) );
			return;
		}

		$target_url  = $evaluation['target_url'];
		$current_url = $evaluation['current_url'];
		$country     = $evaluation['country'];
		$status_code = $this->sanitize_redirect_status( (int) ( $options['redirect_status'] ?? 302 ) );

		/**
		 * Filter whether routing should occur.
		 *
		 * @param bool   $should_redirect
		 * @param string $current_url
		 * @param string $target_url
		 * @param string $country
		 */
		$should_redirect = apply_filters( 'geo_regional_router_should_redirect', true, $current_url, $target_url, $country );
		if ( ! $should_redirect ) {
			$this->logger->log( 'Skipping routing: Blocked by geo_regional_router_should_redirect filter.' );
			return;
		}

		/**
		 * Filter final redirect URL.
		 *
		 * @param string $target_url
		 * @param string $current_url
		 * @param string $country
		 */
		$target_url = (string) apply_filters( 'geo_regional_router_redirect_url', $target_url, $current_url, $country );
		if ( '' === $target_url ) {
			return;
		}

		$this->logger->log(
			sprintf(
				'Redirecting visitor (reason: %s, country: %s, market: %s) to %s (HTTP %d)',
				$evaluation['decision_source'] ?? 'geoip',
				$country,
				$evaluation['target_market'] ?? '',
				$target_url,
				$status_code
			)
		);

		$this->send_redirect_no_cache_headers();

		add_filter( 'allowed_redirect_hosts', array( $this, 'allow_multisite_hosts' ) );
		wp_safe_redirect( $target_url, $status_code );
		exit;
	}

	/**
	 * Evaluate routing decision for live traffic or non-destructive diagnostics simulation.
	 *
	 * @param array $context {
	 *     Optional simulation overrides.
	 *     @type string      $request_url          Full request URL.
	 *     @type int         $blog_id              Current blog ID.
	 *     @type string      $method               HTTP method (GET/HEAD/POST).
	 *     @type string|null $preferred_market     Simulated `preferred_market` cookie value (pass '' for none).
	 *     @type string|null $simulated_country    Simulated GeoIP country code (pass 'UNKNOWN' for unavailable).
	 *     @type bool        $is_simulation             True in diagnostics simulator (skips WP global checks like is_admin()).
	 *     @type bool        $respect_user_exclusions   True in prompt REST detection to still honor logged-in admin/user skips.
	 *     @type bool        $is_crawler                Optional simulated crawler status.
	 * }
	 * @return array
	 */
	public function evaluate_routing( array $context = array() ): array {
		$options                 = $this->registry->get_options();
		$is_simulation           = ! empty( $context['is_simulation'] );
		$respect_user_exclusions = ! empty( $context['respect_user_exclusions'] );
		$current_url             = ! empty( $context['request_url'] ) ? (string) $context['request_url'] : $this->get_current_url();
		$blog_id                 = isset( $context['blog_id'] ) ? (int) $context['blog_id'] : ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1 );
		$method                  = strtoupper( (string) ( $context['method'] ?? ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) );

		$base_result = array(
			'should_redirect'   => false,
			'reason'            => '',
			'decision_source'   => 'none',
			'country'           => 'UNKNOWN',
			'detection_source'  => 'None',
			'preferred_market'  => null,
			'target_market'     => 'global',
			'target_site_id'    => $blog_id,
			'current_url'       => $current_url,
			'target_url'        => $current_url,
		);

		if ( ! $is_simulation && empty( $options['enabled'] ) ) {
			$base_result['reason'] = 'Automatic routing is disabled.';
			return $base_result;
		}

		// Check system/WordPress/WooCommerce exclusions.
		$skip_reason = $this->get_skip_reason( $options, $current_url, $method, $is_simulation, $respect_user_exclusions );
		if ( false !== $skip_reason ) {
			$base_result['reason'] = $skip_reason;
			return $base_result;
		}

		// Critical scope rule: Automatic redirection applies ONLY to the global root homepage (/).
		if ( ! $this->is_global_root_homepage_request( $current_url, $blog_id ) ) {
			$base_result['reason'] = 'Automatic redirection applies only to the global root homepage.';
			return $base_result;
		}

		// Search engine crawler protection.
		if ( ! empty( $options['skip_bots'] ) ) {
			$is_crawler = isset( $context['is_crawler'] )
				? (bool) $context['is_crawler']
				: $this->seo_manager->is_search_crawler();
			if ( $is_crawler ) {
				$base_result['reason'] = 'Verified search engine crawler detected.';
				return $base_result;
			}
		}

		// Priority 1: Valid saved visitor market preference (`preferred_market` cookie).
		$pref_override    = array_key_exists( 'preferred_market', $context ) ? $context['preferred_market'] : null;
		$preferred_market = $this->preferences->get_preferred_market( $pref_override );
		$base_result['preferred_market'] = $preferred_market;

		if ( null !== $preferred_market ) {
			if ( 'global' === $preferred_market ) {
				$base_result['decision_source'] = 'preferred_market';
				$base_result['target_market']   = 'global';
				$base_result['target_site_id']  = $this->registry->get_global_blog_id();
				$base_result['reason']          = 'Visitor has saved preference for Global store.';
				return $base_result;
			}

			$market = $this->registry->get_active_market( $preferred_market );
			if ( null !== $market ) {
				return $this->build_market_redirect_result(
					$market,
					$current_url,
					$blog_id,
					'UNKNOWN',
					'Saved Preference (preferred_market)',
					'preferred_market',
					$preferred_market
				);
			}
		}

		// Priority 2 & 3: Configured Primary GeoIP provider -> Fallback providers.
		if ( array_key_exists( 'simulated_country', $context ) && null !== $context['simulated_country'] ) {
			$country          = strtoupper( trim( (string) $context['simulated_country'] ) );
			$detection_source = 'Simulated GeoIP';
		} else {
			$detected         = $this->country_detector->detect_country( array(), ! $is_simulation );
			$country          = $detected['country'];
			$detection_source = $detected['source'];
		}

		if ( ! $is_simulation ) {
			/**
			 * Filter detected country code (backward compatible hook).
			 *
			 * @param string $country     2-letter ISO country code.
			 * @param string $current_url Current request URL.
			 */
			$country = (string) apply_filters( 'geo_regional_router_country', $country, $current_url );
		}

		$base_result['country']          = $country ?: 'UNKNOWN';
		$base_result['detection_source'] = $detection_source;

		if ( '' === $country || 'UNKNOWN' === $country || ! preg_match( '/^[A-Z]{2}$/', $country ) ) {
			$base_result['reason'] = 'Country unavailable or unsupported; remaining on global homepage.';
			return $base_result;
		}

		$matched_market = $this->registry->get_market_by_country( $country );
		if ( null === $matched_market ) {
			// Check optional default_market fallback (if configured to something other than 'global').
			$default_market_code = (string) ( $options['default_market'] ?? 'global' );
			if ( 'global' !== $default_market_code ) {
				$fallback_market = $this->registry->get_active_market( $default_market_code );
				if ( null !== $fallback_market ) {
					return $this->build_market_redirect_result(
						$fallback_market,
						$current_url,
						$blog_id,
						$country,
						$detection_source,
						'default_market',
						$preferred_market
					);
				}
			}

			$base_result['reason'] = sprintf( 'Country [%s] has no active regional market; remaining on global homepage.', $country );
			return $base_result;
		}

		return $this->build_market_redirect_result(
			$matched_market,
			$current_url,
			$blog_id,
			$country,
			$detection_source,
			'geoip',
			$preferred_market
		);
	}

	/**
	 * Construct redirect result for a validated active market, with loop prevention and safe query preservation.
	 *
	 * @param array       $market           Active market array.
	 * @param string      $current_url      Current URL.
	 * @param int         $current_blog_id  Current blog ID.
	 * @param string      $country          ISO country code.
	 * @param string      $detection_source Detection source string.
	 * @param string      $decision_source  'preferred_market'|'geoip'|'default_market'.
	 * @param string|null $preferred_market Active preference code if any.
	 * @return array
	 */
	private function build_market_redirect_result(
		array $market,
		string $current_url,
		int $current_blog_id,
		string $country,
		string $detection_source,
		string $decision_source,
		?string $preferred_market
	): array {
		$target_blog_id = (int) $market['blog_id'];
		$target_home    = $this->registry->get_site_home_url( $target_blog_id );

		if ( '' === $target_home ) {
			return array(
				'should_redirect'  => false,
				'reason'           => 'Target market site URL could not be resolved.',
				'decision_source'  => $decision_source,
				'country'          => $country,
				'detection_source' => $detection_source,
				'preferred_market' => $preferred_market,
				'target_market'    => $market['code'],
				'target_site_id'   => $current_blog_id,
				'current_url'      => $current_url,
				'target_url'       => $current_url,
			);
		}

		$safe_query = $this->extract_safe_query_string( $current_url );
		$target_url = rtrim( $target_home, '/' ) . '/' . $safe_query;

		if ( $target_blog_id === $current_blog_id || $this->normalize_url( $current_url ) === $this->normalize_url( $target_url ) ) {
			return array(
				'should_redirect'  => false,
				'reason'           => 'Visitor is already on the target regional homepage.',
				'decision_source'  => $decision_source,
				'country'          => $country,
				'detection_source' => $detection_source,
				'preferred_market' => $preferred_market,
				'target_market'    => $market['code'],
				'target_site_id'   => $target_blog_id,
				'current_url'      => $current_url,
				'target_url'       => $target_url,
			);
		}

		return array(
			'should_redirect'  => true,
			'reason'           => sprintf( 'Routing via %s to %s (%s).', $decision_source, $market['name'], $market['path'] ),
			'decision_source'  => $decision_source,
			'country'          => $country,
			'detection_source' => $detection_source,
			'preferred_market' => $preferred_market,
			'target_market'    => $market['code'],
			'target_site_id'   => $target_blog_id,
			'current_url'      => $current_url,
			'target_url'       => $target_url,
		);
	}

	/**
	 * Determine whether the request strictly targets the Global Root Homepage (`/`).
	 * Regional URLs (/bd/, /uk/, /us/, /eu/), subpages, and WP query routes return false.
	 *
	 * @param string $url     Full request URL.
	 * @param int    $blog_id Current Multisite blog ID.
	 * @return bool
	 */
	public function is_global_root_homepage_request( string $url, int $blog_id ): bool {
		$global_blog_id = $this->registry->get_global_blog_id();
		if ( ! $this->registry->is_valid_blog( $global_blog_id ) || $blog_id !== $global_blog_id ) {
			return false;
		}

		$parsed_req    = wp_parse_url( $url );
		$global_home   = $this->registry->get_global_url();
		$parsed_global = wp_parse_url( $global_home );

		if ( ! is_array( $parsed_req ) || ! is_array( $parsed_global ) ) {
			return false;
		}

		$req_path    = '/' . trim( (string) ( $parsed_req['path'] ?? '/' ), '/' );
		$global_path = '/' . trim( (string) ( $parsed_global['path'] ?? '/' ), '/' );

		if ( strtolower( $req_path ) !== strtolower( $global_path ) ) {
			return false;
		}

		// Do not treat WordPress search/post/archive/API query-string requests on `/` as the homepage.
		if ( ! empty( $parsed_req['query'] ) ) {
			parse_str( $parsed_req['query'], $query_params );
			if ( is_array( $query_params ) ) {
				$non_homepage_keys = array(
					's', 'p', 'page_id', 'post_type', 'preview',
					'cat', 'tag', 'author', 'paged', 'name', 'pagename', 'feed', 'attachment_id', 'm', 'year', 'taxonomy',
					'wc-ajax', 'wc-api', 'rest_route', 'grr_action', 'add-to-cart', 'order-pay', 'wc-auth',
				);
				foreach ( $non_homepage_keys as $key ) {
					if ( array_key_exists( $key, $query_params ) ) {
						return false;
					}
				}
			}
		}

		return true;
	}

	/**
	 * Backward-compatible destination calculation (used by client-side prompt REST API if prompt mode is enabled).
	 * Still enforces root-homepage-only automatic routing and `preferred_market` precedence.
	 *
	 * @param string $country      2-letter ISO country code.
	 * @param array  $options      Options array (unused when registry is authoritative, kept for signature compatibility).
	 * @param string $override_url Optional URL override.
	 * @return array
	 */
	public function calculate_destination( string $country, array $options = array(), string $override_url = '' ): array {
		$url     = '' !== $override_url ? $override_url : $this->get_current_url();
		$blog_id = $this->resolve_blog_id_for_url( $url );

		$result = $this->evaluate_routing(
			array(
				'request_url'       => $url,
				'blog_id'           => $blog_id,
				'simulated_country' => $country,
				'is_simulation'     => true,
			)
		);

		return array(
			'should_redirect' => (bool) $result['should_redirect'],
			'reason'          => (string) $result['reason'],
			'current_url'     => (string) $result['current_url'],
			'target_url'      => (string) $result['target_url'],
			'target_site_id'  => (int) $result['target_site_id'],
			'target_market'   => (string) ( $result['target_market'] ?? 'global' ),
		);
	}

	/**
	 * Resolve which configured Multisite blog ID owns a given URL (used for REST prompt checks).
	 *
	 * @param string $url URL to inspect.
	 * @return int
	 */
	public function resolve_blog_id_for_url( string $url ): int {
		$parsed = wp_parse_url( $url );
		$host   = strtolower( (string) ( $parsed['host'] ?? '' ) );
		$path   = '/' . trim( (string) ( $parsed['path'] ?? '/' ), '/' ) . '/';

		$markets = $this->registry->get_active_markets();
		// Sort longest path first so nested/overlapping paths (e.g. /uk-vip/ vs /uk/) match accurately.
		usort(
			$markets,
			static fn( array $a, array $b ): int => strlen( (string) ( $b['path'] ?? '/' ) ) <=> strlen( (string) ( $a['path'] ?? '/' ) )
		);

		foreach ( $markets as $market ) {
			$m_blog_id = (int) ( $market['blog_id'] ?? 0 );
			$m_home    = $this->registry->get_site_home_url( $m_blog_id );
			$m_parsed  = '' !== $m_home ? wp_parse_url( $m_home ) : array();
			$m_host    = strtolower( (string) ( $m_parsed['host'] ?? '' ) );
			$m_path    = '/' . trim( (string) ( $market['path'] ?? '/' ), '/' ) . '/';

			if ( '' !== $host && '' !== $m_host && $host !== $m_host ) {
				continue;
			}

			if ( '/' !== $m_path && 0 === stripos( $path, $m_path ) ) {
				return $m_blog_id;
			}

			if ( '/' === $m_path && '' !== $host && $host === $m_host ) {
				return $m_blog_id;
			}
		}

		return $this->registry->get_global_blog_id();
	}

	/**
	 * Backward-compatible path cleaner using active/configured registry paths.
	 *
	 * @param string $path      Raw request path.
	 * @param array  $site_urls Optional site URLs.
	 * @return string Clean relative path starting with '/'.
	 */
	public function extract_clean_path( string $path, array $site_urls = array() ): string {
		return $this->seo_manager->extract_relative_path( $path );
	}

	/**
	 * Evaluate system, WordPress, HTTP method, and WooCommerce exclusion rules.
	 *
	 * @param array  $options                 Plugin options.
	 * @param string $url                     Request URL.
	 * @param string $method                  HTTP method.
	 * @param bool   $is_simulation           Whether running inside admin simulator.
	 * @param bool   $respect_user_exclusions Whether to still honor logged-in user/admin exclusions during simulation.
	 * @return string|false
	 */
	private function get_skip_reason( array $options, string $url, string $method, bool $is_simulation, bool $respect_user_exclusions = false ) {
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return sprintf( 'HTTP method %s is never redirected.', $method );
		}

		$parsed = wp_parse_url( $url );
		$path   = strtolower( (string) ( $parsed['path'] ?? '/' ) );

		// Always protect critical WordPress & WooCommerce paths, even in simulations.
		if (
			false !== strpos( $path, '/wp-admin/' ) ||
			false !== strpos( $path, 'wp-login.php' ) ||
			false !== strpos( $path, 'wp-register.php' ) ||
			false !== strpos( $path, 'xmlrpc.php' ) ||
			false !== strpos( $path, 'wp-cron.php' ) ||
			false !== strpos( $path, '/wp-json/' ) ||
			false !== strpos( $path, 'admin-ajax.php' )
		) {
			return 'WordPress system/API/admin endpoint.';
		}

		if ( $this->woo_compat->is_woocommerce_protected_request( $url ) ) {
			return 'WooCommerce protected checkout/cart/account/API/webhook request.';
		}

		if ( ! $is_simulation || $respect_user_exclusions ) {
			if ( ! empty( $options['skip_logged_in_admins'] ) && ( current_user_can( 'manage_options' ) || current_user_can( 'manage_network_options' ) ) ) {
				return 'Logged-in administrator skipping enabled.';
			}

			if ( ! empty( $options['skip_logged_in_users'] ) && is_user_logged_in() ) {
				return 'Logged-in user skipping enabled.';
			}
		}

		if ( $is_simulation ) {
			return false;
		}

		if ( ! empty( $options['skip_rest'] ) && ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || 0 === strpos( $path, '/wp-json/' ) ) ) {
			return 'REST API request.';
		}

		if ( ! empty( $options['skip_ajax'] ) && wp_doing_ajax() ) {
			return 'AJAX request.';
		}

		if ( ! empty( $options['skip_cron'] ) && ( wp_doing_cron() || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) ) {
			return 'WP-Cron execution.';
		}

		if ( ! empty( $options['skip_admin_urls'] ) && is_admin() ) {
			return 'Admin URL request.';
		}

		if ( ! empty( $options['skip_xmlrpc'] ) && defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return 'XML-RPC request.';
		}

		if ( ! empty( $options['skip_feeds'] ) && is_feed() ) {
			return 'Feed request.';
		}

		if ( ! empty( $options['skip_sitemaps'] ) && ( ( function_exists( 'is_sitemap' ) && is_sitemap() ) || false !== strpos( $path, 'sitemap' ) ) ) {
			return 'Sitemap request.';
		}

		if ( ! empty( $options['skip_previews'] ) && ( is_preview() || isset( $_GET['preview'] ) ) ) {
			return 'WordPress preview request.';
		}

		return false;
	}

	/**
	 * Check if `?skipredirect` is present in query parameters.
	 *
	 * @return bool
	 */
	private function has_bypass_parameter(): bool {
		return isset( $_GET['skipredirect'] );
	}

	/**
	 * Extract and sanitize safe query parameters from a URL (strips internal control parameters).
	 *
	 * @param string $url Full URL.
	 * @return string Query string starting with '?' or empty string.
	 */
	public function extract_safe_query_string( string $url ): string {
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['query'] ) ) {
			return '';
		}

		parse_str( $parsed['query'], $params );
		if ( ! is_array( $params ) || empty( $params ) ) {
			return '';
		}

		$blocked_keys = array(
			'grr_action',
			'grr_set_country',
			'grr_test_country',
			'skipredirect',
			'redirect_to',
			'market',
			'_wpnonce',
		);

		foreach ( $blocked_keys as $key ) {
			unset( $params[ $key ] );
		}

		/**
		 * Filter preserved query parameters on regional redirect.
		 *
		 * @param array  $params Filtered query parameters.
		 * @param string $url    Original URL.
		 */
		$params = apply_filters( 'grr_preserved_query_params', $params, $url );
		if ( ! is_array( $params ) || empty( $params ) ) {
			return '';
		}

		return '?' . http_build_query( $params );
	}

	/**
	 * Get current full request URL safely using validated host/scheme.
	 *
	 * @return string
	 */
	public function get_current_url(): string {
		$scheme = ( function_exists( 'is_ssl' ) && is_ssl() ) ? 'https' : 'http';

		$raw_host = is_string( $_SERVER['HTTP_HOST'] ?? null )
			? $_SERVER['HTTP_HOST']
			: ( is_string( $_SERVER['SERVER_NAME'] ?? null ) ? $_SERVER['SERVER_NAME'] : '' );

		$host = preg_replace( '/[^a-zA-Z0-9\.\-\:\[\]]/', '', $raw_host ) ?: '';
		if ( '' === $host && function_exists( 'home_url' ) ) {
			$parsed_home = wp_parse_url( home_url( '/' ) );
			$host        = $parsed_home['host'] ?? 'localhost';
		}

		$raw_uri = is_string( $_SERVER['REQUEST_URI'] ?? null ) ? $_SERVER['REQUEST_URI'] : '/';
		if ( 0 !== strpos( $raw_uri, '/' ) ) {
			$raw_uri = '/' . ltrim( $raw_uri, '/' );
		}

		return $scheme . '://' . $host . $raw_uri;
	}

	/**
	 * Normalize URL for loop-prevention comparison.
	 *
	 * @param string $url URL to normalize.
	 * @return string
	 */
	private function normalize_url( string $url ): string {
		$parsed = wp_parse_url( $url );
		$scheme = strtolower( (string) ( $parsed['scheme'] ?? 'http' ) );
		$host   = strtolower( (string) ( $parsed['host'] ?? '' ) );
		$path   = rtrim( (string) ( $parsed['path'] ?? '/' ), '/' );
		$query  = isset( $parsed['query'] ) ? '?' . $parsed['query'] : '';
		return $scheme . '://' . $host . ( '' === $path ? '' : $path ) . '/' . $query;
	}

	/**
	 * Sanitize redirect status code (defaults to 302; avoids permanent caching pitfalls).
	 *
	 * @param int $status Requested status code.
	 * @return int
	 */
	private function sanitize_redirect_status( int $status ): int {
		if ( in_array( $status, array( 302, 307, 303 ), true ) ) {
			return $status;
		}
		return 302;
	}

	/**
	 * Send strict no-cache headers on dynamic redirect responses.
	 */
	private function send_redirect_no_cache_headers(): void {
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true );
			header( 'Pragma: no-cache', true );
			header( 'Expires: 0', true );
			header( 'X-LiteSpeed-Cache-Control: no-cache', true );
		}
	}

	/**
	 * Allow all configured Multisite hosts in `wp_safe_redirect`.
	 *
	 * @param array $hosts Allowed hosts array.
	 * @return array
	 */
	public function allow_multisite_hosts( array $hosts ): array {
		if ( function_exists( 'get_sites' ) ) {
			$sites = get_sites( array( 'number' => 200 ) );
			foreach ( $sites as $site ) {
				if ( ! empty( $site->domain ) && ! in_array( $site->domain, $hosts, true ) ) {
					$hosts[] = $site->domain;
				}
			}
		}
		return $hosts;
	}
}
