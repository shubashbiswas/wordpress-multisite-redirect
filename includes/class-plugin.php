<?php
namespace GRR;

use GRR\GeoIP\MaxMind_Provider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Plugin
 * Main orchestrator for Geo Regional Router.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Market Registry instance.
	 *
	 * @var Market_Registry
	 */
	private Market_Registry $registry;

	/**
	 * Logger instance.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Preference Manager instance.
	 *
	 * @var Preference_Manager
	 */
	private Preference_Manager $preferences;

	/**
	 * WooCommerce compatibility layer.
	 *
	 * @var WooCommerce_Compat
	 */
	private WooCommerce_Compat $woo_compat;

	/**
	 * SEO Manager instance.
	 *
	 * @var SEO_Manager
	 */
	private SEO_Manager $seo_manager;

	/**
	 * Country Detector instance.
	 *
	 * @var Country_Detector
	 */
	private Country_Detector $country_detector;

	/**
	 * Router instance.
	 *
	 * @var Router
	 */
	private Router $router;

	/**
	 * Market Switcher instance.
	 *
	 * @var Market_Switcher
	 */
	private Market_Switcher $switcher;

	/**
	 * Settings instance.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Diagnostics instance.
	 *
	 * @var Diagnostics
	 */
	private Diagnostics $diagnostics;

	/**
	 * Main instance getter.
	 *
	 * @return Plugin
	 */
	public static function get_instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor.
	 */
	private function __construct() {
		$this->registry         = new Market_Registry();
		$this->logger           = new Logger();
		$this->preferences      = new Preference_Manager( $this->registry );
		$this->woo_compat       = new WooCommerce_Compat();
		$this->country_detector = new Country_Detector( $this->logger, $this->registry );
		$this->seo_manager      = new SEO_Manager( $this->registry, $this->woo_compat, $this->country_detector );
		$this->router           = new Router( $this->country_detector, $this->logger, $this->registry, $this->preferences, $this->seo_manager, $this->woo_compat );
		$this->switcher         = new Market_Switcher( $this->registry, $this->preferences, $this->logger );
		$this->settings         = new Settings( $this->registry );
		$this->diagnostics      = new Diagnostics( $this->country_detector, $this->router, $this->registry, $this->preferences );

		$this->init_hooks();
	}

	/**
	 * Initialize plugin hooks.
	 */
	private function init_hooks(): void {
		add_action( 'network_admin_notices', array( $this, 'check_network_configuration_notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ) );

		// Admin Bar Quick Switcher (Network Admins only).
		add_action( 'admin_bar_menu', array( $this, 'register_admin_bar_switcher' ), 100 );

		// Register native Gutenberg Block & Classic Widget.
		add_action( 'init', array( $this, 'register_gutenberg_block' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_editor_assets' ) );
		add_action( 'widgets_init', array( $this, 'register_classic_widget' ) );

		// Initialize modular subsystems.
		$this->woo_compat->init();
		$this->seo_manager->init();
		$this->settings->init();
		$this->diagnostics->init();
		$this->country_detector->init();
		$this->router->init();
		$this->switcher->init();

		// Register REST API routes.
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		// Weekly MaxMind DB updater cron hook.
		add_action( 'grr_weekly_maxmind_update', array( $this, 'run_maxmind_cron_update' ) );

		// Register WP-CLI commands when available.
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'grr', new CLI( $this ) );
		}
	}

	/**
	 * Register Admin Bar Country Switcher dropdown for Network Admins (nonce-protected).
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar WP Admin Bar instance.
	 */
	public function register_admin_bar_switcher( \WP_Admin_Bar $wp_admin_bar ): void {
		$options = $this->registry->get_options();
		if ( empty( $options['enable_admin_bar'] ) || ! current_user_can( 'manage_network_options' ) ) {
			return;
		}

		$detected = $this->country_detector->detect_country();
		$code     = $detected['country'];
		$title    = sprintf( '🌐 Geo: %s', esc_html( $code ) );

		$wp_admin_bar->add_node(
			array(
				'id'    => 'grr_geo_bar',
				'title' => $title,
				'href'  => network_admin_url( 'settings.php?page=geo-regional-router&tab=diagnostics' ),
			)
		);

		$countries = array();
		foreach ( $this->registry->get_active_markets() as $market ) {
			$first_cc = $market['countries'][0] ?? '';
			if ( '' !== $first_cc && ! isset( $countries[ $first_cc ] ) ) {
				$countries[ $first_cc ] = trim( (string) ( $market['flag'] ?? '' ) . ' ' . $market['name'] . ' (' . $first_cc . ')' );
			}
		}
		if ( empty( $countries ) ) {
			$countries = array(
				'BD' => '🇧🇩 Bangladesh (BD)',
				'GB' => '🇬🇧 United Kingdom (GB)',
				'US' => '🇺🇸 United States (US)',
				'DE' => '🇪🇺 Germany / EU (DE)',
			);
		}
		if ( ! isset( $countries['JP'] ) ) {
			$countries['JP'] = '🇯🇵 ' . __( 'Japan / Unsupported (JP)', 'geo-regional-router' );
		}

		$current_url = $this->router->get_current_url();
		$nonce       = wp_create_nonce( 'grr_admin_test_country' );

		foreach ( $countries as $cc => $label ) {
			$wp_admin_bar->add_node(
				array(
					'id'     => 'grr_geo_test_' . strtolower( $cc ),
					'parent' => 'grr_geo_bar',
					'title'  => $label,
					'href'   => add_query_arg(
						array(
							'grr_test_country' => $cc,
							'_wpnonce'         => $nonce,
						),
						$current_url
					),
				)
			);
		}

		$wp_admin_bar->add_node(
			array(
				'id'     => 'grr_geo_test_reset',
				'parent' => 'grr_geo_bar',
				'title'  => '🔄 ' . __( 'Reset Admin Test Override', 'geo-regional-router' ),
				'href'   => add_query_arg(
					array(
						'grr_test_country' => 'reset',
						'_wpnonce'         => $nonce,
					),
					$current_url
				),
			)
		);
	}

	/**
	 * Backward-compatible shortcode delegate.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render_frontend_switcher_shortcode( array $atts = array() ): string {
		return $this->switcher->render_shortcode( $atts );
	}

	/**
	 * Register native Gutenberg Block for Site Editor and Block themes.
	 */
	public function register_gutenberg_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		wp_register_script(
			'grr-block-editor-js',
			GRR_PLUGIN_URL . 'assets/grr-block.js',
			array( 'wp-blocks', 'wp-element', 'wp-editor', 'wp-components', 'wp-i18n' ),
			GRR_VERSION,
			true
		);

		register_block_type(
			'grr/region-switcher',
			array(
				'api_version'     => 2,
				'title'           => __( 'Regional Store Switcher', 'geo-regional-router' ),
				'category'        => 'widgets',
				'icon'            => 'location-alt',
				'description'     => __( 'Displays the Regional Store Switcher button with map icon and active market code.', 'geo-regional-router' ),
				'editor_script'   => 'grr-block-editor-js',
				'render_callback' => array( $this, 'render_block_element' ),
				'attributes'      => array(
					'style' => array(
						'type'    => 'string',
						'default' => 'cart',
					),
				),
			)
		);
	}

	/**
	 * Enqueue Gutenberg block editor assets.
	 */
	public function enqueue_block_editor_assets(): void {
		wp_enqueue_script(
			'grr-block-editor-js',
			GRR_PLUGIN_URL . 'assets/grr-block.js',
			array( 'wp-blocks', 'wp-element', 'wp-editor', 'wp-components', 'wp-i18n' ),
			GRR_VERSION,
			true
		);
	}

	/**
	 * Render Gutenberg Block element.
	 *
	 * @param array $attributes Block attributes.
	 * @return string HTML output.
	 */
	public function render_block_element( array $attributes = array() ): string {
		$style = sanitize_key( $attributes['style'] ?? 'cart' );
		return $this->switcher->render_shortcode( array( 'style' => $style ) );
	}

	/**
	 * Register Classic WordPress Widget for widget areas and sidebars.
	 */
	public function register_classic_widget(): void {
		register_widget( __NAMESPACE__ . '\Switcher_Widget' );
	}

	/**
	 * Enqueue frontend assets only when needed (switcher enabled or prompt mode on global root homepage).
	 */
	public function enqueue_frontend_assets(): void {
		$options        = $this->registry->get_options();
		$is_enabled     = ! empty( $options['enabled'] );
		$routing_mode   = $options['routing_mode'] ?? 'immediate';
		$has_switcher   = ! isset( $options['enable_frontend_switcher'] ) || ! empty( $options['enable_frontend_switcher'] );
		$is_prompt_page = $is_enabled
			&& 'prompt' === $routing_mode
			&& $this->router->is_global_root_homepage_request( $this->router->get_current_url(), (int) get_current_blog_id() );

		if ( ! $has_switcher && ! $is_prompt_page ) {
			return;
		}

		if ( $has_switcher ) {
			wp_enqueue_style( 'grr-frontend-css', GRR_PLUGIN_URL . 'assets/grr-switcher.css', array(), GRR_VERSION );
		}

		if ( $is_prompt_page ) {
			wp_enqueue_style( 'grr-prompt-css', GRR_PLUGIN_URL . 'assets/grr-prompt.css', array(), GRR_VERSION );
		}

		wp_enqueue_script( 'grr-prompt-js', GRR_PLUGIN_URL . 'assets/grr-prompt.js', array(), GRR_VERSION, true );

		$current = $this->switcher->get_current_market_context();

		wp_localize_script(
			'grr-prompt-js',
			'grrPromptConfig',
			array(
				'restUrl'       => esc_url_raw( rest_url( 'grr/v1/detect' ) ),
				'ajaxUrl'       => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
				'switchNonce'   => wp_create_nonce( Market_Switcher::NONCE_ACTION ),
				'style'         => sanitize_key( $options['prompt_style'] ?? 'card' ),
				'delay'         => max( 0, (float) ( $options['prompt_delay'] ?? 1.5 ) ) * 1000,
				'autoHide'      => ! empty( $options['prompt_auto_hide'] ) ? (int) $options['prompt_auto_hide'] : 7,
				'cookieTtl'     => max( 0, (int) ( $options['preference_cookie_ttl_days'] ?? 365 ) ),
				'dismissDays'   => max( 0, (int) ( $options['prompt_dismiss_days'] ?? 7 ) ),
				'countdown'     => max( 0, (int) ( $options['auto_redirect_countdown'] ?? 0 ) ),
				'currentSiteId' => (int) get_current_blog_id(),
				'currentCode'   => $current['display'],
				'promptEnabled' => $is_prompt_page,
				'i18n'          => array(
					'visitingFrom'  => __( 'Visiting from %s?', 'geo-regional-router' ),
					'message'       => __( 'We noticed you are visiting from %1$s. Would you like to switch to our %2$s for local pricing and service?', 'geo-regional-router' ),
					'savedPrefTitle' => __( 'Saved Store Preference', 'geo-regional-router' ),
					'savedPrefMsg'  => __( 'Your saved regional store preference is %s. Would you like to continue to your preferred storefront?', 'geo-regional-router' ),
					'switchBtn'     => __( 'Switch to %s', 'geo-regional-router' ),
					'stayBtn'       => __( 'Stay on this site', 'geo-regional-router' ),
					'redirecting'   => __( 'Redirecting in %d seconds…', 'geo-regional-router' ),
					'cancel'        => __( 'Cancel', 'geo-regional-router' ),
				),
			)
		);
	}

	/**
	 * Display warning notice if routing is enabled but no regional markets have valid active blog IDs.
	 */
	public function check_network_configuration_notice(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			return;
		}

		$options = $this->registry->get_options();
		if ( empty( $options['enabled'] ) ) {
			return;
		}

		$global_valid   = $this->registry->is_valid_blog( $this->registry->get_global_blog_id() );
		$active_markets = $this->registry->get_active_markets();

		if ( ! $global_valid || empty( $active_markets ) ) {
			echo '<div class="notice notice-warning is-dismissible"><p>';
			echo esc_html__( 'Geo Regional Router is enabled, but the Global site or active Regional Markets (Blog IDs) are not yet configured. Please complete configuration under Network Admin > Settings > Geo Regional Router.', 'geo-regional-router' );
			echo '</p></div>';
		}
	}

	/**
	 * Enqueue admin scripts & styles on plugin network settings page.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		if ( false === strpos( $hook_suffix, 'geo-regional-router' ) ) {
			return;
		}

		wp_enqueue_style( 'grr-admin-css', GRR_PLUGIN_URL . 'assets/admin.css', array(), GRR_VERSION );
		wp_enqueue_script( 'grr-admin-js', GRR_PLUGIN_URL . 'assets/admin.js', array( 'jquery' ), GRR_VERSION, true );

		wp_localize_script(
			'grr-admin-js',
			'grrAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'grr_diagnostics_nonce' ),
			)
		);
	}

	/**
	 * Cron job handler for downloading and extracting latest MaxMind GeoLite2-Country database.
	 */
	public function run_maxmind_cron_update(): void {
		$this->update_maxmind_database( false );
	}

	/**
	 * Download and extract the latest MaxMind GeoLite2-Country.mmdb database using
	 * MaxMind Direct Download Permalinks, HTTP Basic Auth (Account ID + License Key),
	 * Cloudflare R2 redirect handling (without leaking credentials), and Last-Modified checks.
	 *
	 * @param bool        $force          Whether to bypass Last-Modified short-circuiting.
	 * @param callable|null $http_handler Optional injectable HTTP handler for unit tests: fn(string $method, string $url, array $args): array|\WP_Error.
	 * @return array{success: bool, message: string, path?: string, skipped?: bool}
	 */
	public function update_maxmind_database( bool $force = true, ?callable $http_handler = null ): array {
		$options     = $this->registry->get_options();
		$account_id  = trim( (string) ( $options['maxmind_account_id'] ?? '' ) );
		$license_key = trim( (string) ( $options['maxmind_license_key'] ?? '' ) );

		if ( '' === $account_id || '' === $license_key ) {
			return array(
				'success' => false,
				'message' => __( 'Both MaxMind Account ID and License Key are required for Direct Download updates.', 'geo-regional-router' ),
			);
		}

		$request_fn = $http_handler ?? static function ( string $method, string $url, array $args ) {
			if ( 'HEAD' === $method ) {
				return function_exists( 'wp_remote_head' ) ? wp_remote_head( $url, $args ) : new \WP_Error( 'missing_fn', 'wp_remote_head unavailable' );
			}
			return function_exists( 'wp_remote_get' ) ? wp_remote_get( $url, $args ) : new \WP_Error( 'missing_fn', 'wp_remote_get unavailable' );
		};

		$target_path = trim( (string) ( $options['maxmind_db_path'] ?? '' ) );
		if ( '' === $target_path ) {
			$target_path = MaxMind_Provider::get_network_database_path();
		}

		$permalink           = 'https://download.maxmind.com/geoip/databases/GeoLite2-Country/download?suffix=tar.gz';
		$auth_hdr            = 'Basic ' . base64_encode( $account_id . ':' . $license_key ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$last_modified       = '';
		$saved_last_modified = function_exists( 'get_site_option' ) ? (string) get_site_option( 'grr_maxmind_last_modified', '' ) : '';

		// Step 1 (Cron / non-forced only): Use HEAD to check Last-Modified without counting against daily download quota.
		if ( ! $force && file_exists( $target_path ) && '' !== $saved_last_modified ) {
			$head_res = $request_fn(
				'HEAD',
				$permalink,
				array(
					'timeout'     => 30,
					'redirection' => 0,
					'headers'     => array(
						'Authorization' => $auth_hdr,
					),
				)
			);

			if ( is_wp_error( $head_res ) ) {
				$msg = $head_res->get_error_message();
				$this->logger->log( 'MaxMind HEAD check failed: ' . $msg );
				return array( 'success' => false, 'message' => $msg );
			}

			$head_code = (int) wp_remote_retrieve_response_code( $head_res );
			if ( in_array( $head_code, array( 401, 403 ), true ) ) {
				$msg = __( 'MaxMind authentication failed. Verify your Account ID and License Key.', 'geo-regional-router' );
				$this->logger->log( 'MaxMind update failed: HTTP ' . $head_code );
				return array( 'success' => false, 'message' => $msg );
			}

			$last_modified = (string) wp_remote_retrieve_header( $head_res, 'last-modified' );
			if ( '' === $last_modified && in_array( $head_code, array( 301, 302, 303, 307, 308 ), true ) ) {
				$head_loc = trim( (string) wp_remote_retrieve_header( $head_res, 'location' ) );
				$parsed_h = '' !== $head_loc ? wp_parse_url( $head_loc ) : false;
				if ( is_array( $parsed_h ) && 'https' === strtolower( (string) ( $parsed_h['scheme'] ?? '' ) ) && ! empty( $parsed_h['host'] ) ) {
					$r2_head = $request_fn( 'HEAD', $head_loc, array( 'timeout' => 20, 'redirection' => 2 ) );
					if ( ! is_wp_error( $r2_head ) && 200 === (int) wp_remote_retrieve_response_code( $r2_head ) ) {
						$last_modified = (string) wp_remote_retrieve_header( $r2_head, 'last-modified' );
					}
				}
			}

			if ( '' !== $last_modified && $last_modified === $saved_last_modified ) {
				return array(
					'success' => true,
					'skipped' => true,
					'message' => __( 'MaxMind GeoLite2 database is already up to date.', 'geo-regional-router' ),
					'path'    => $target_path,
				);
			}
		}

		// Step 2: Issue authenticated GET to MaxMind permalink to obtain a GET-signed R2 presigned redirect URL.
		$tmp_base = function_exists( 'wp_tempnam' ) ? wp_tempnam( 'grr-geolite2' ) : tempnam( sys_get_temp_dir(), 'grr_mm_' );
		if ( ! is_string( $tmp_base ) || '' === $tmp_base ) {
			return array( 'success' => false, 'message' => __( 'Unable to create temporary file for MaxMind download.', 'geo-regional-router' ) );
		}
		$tmp_file = $tmp_base . '.tar.gz';
		@unlink( $tmp_base );

		$init_get = $request_fn(
			'GET',
			$permalink,
			array(
				'timeout'     => 60,
				'redirection' => 0,
				'stream'      => true,
				'filename'    => $tmp_file,
				'headers'     => array(
					'Authorization' => $auth_hdr,
				),
			)
		);

		if ( is_wp_error( $init_get ) ) {
			@unlink( $tmp_file );
			$msg = $init_get->get_error_message();
			$this->logger->log( 'MaxMind download failed: ' . $msg );
			return array( 'success' => false, 'message' => $msg );
		}

		$init_code = (int) wp_remote_retrieve_response_code( $init_get );
		if ( in_array( $init_code, array( 401, 403 ), true ) ) {
			@unlink( $tmp_file );
			$msg = __( 'MaxMind authentication failed. Verify your Account ID and License Key.', 'geo-regional-router' );
			$this->logger->log( 'MaxMind update failed: HTTP ' . $init_code );
			return array( 'success' => false, 'message' => $msg );
		}

		$get_res = $init_get;
		if ( in_array( $init_code, array( 301, 302, 303, 307, 308 ), true ) ) {
			@unlink( $tmp_file );
			$location = trim( (string) wp_remote_retrieve_header( $init_get, 'location' ) );
			$parsed   = '' !== $location ? wp_parse_url( $location ) : false;
			if ( ! is_array( $parsed ) || 'https' !== strtolower( (string) ( $parsed['scheme'] ?? '' ) ) || empty( $parsed['host'] ) ) {
				$msg = __( 'MaxMind returned an invalid redirect location.', 'geo-regional-router' );
				$this->logger->log( 'MaxMind update failed: Invalid redirect URL.' );
				return array( 'success' => false, 'message' => $msg );
			}

			// Follow GET-signed R2/S3 presigned URL WITHOUT Authorization header.
			$get_res = $request_fn(
				'GET',
				$location,
				array(
					'timeout'     => 60,
					'redirection' => 3,
					'stream'      => true,
					'filename'    => $tmp_file,
				)
			);

			if ( is_wp_error( $get_res ) ) {
				@unlink( $tmp_file );
				$msg = $get_res->get_error_message();
				$this->logger->log( 'MaxMind download failed: ' . $msg );
				return array( 'success' => false, 'message' => $msg );
			}
		}

		$get_code = (int) wp_remote_retrieve_response_code( $get_res );
		if ( 200 !== $get_code || ! file_exists( $tmp_file ) || 0 === (int) @filesize( $tmp_file ) ) {
			@unlink( $tmp_file );
			$msg = sprintf(
				/* translators: %d: HTTP status code */
				__( 'MaxMind archive download failed (HTTP %d).', 'geo-regional-router' ),
				$get_code
			);
			$this->logger->log( 'MaxMind download failed: HTTP ' . $get_code );
			return array( 'success' => false, 'message' => $msg );
		}

		$get_last_modified = (string) wp_remote_retrieve_header( $get_res, 'last-modified' );
		if ( '' !== $get_last_modified ) {
			$last_modified = $get_last_modified;
		}

		$target_dir = dirname( $target_path );
		if ( ! file_exists( $target_dir ) && function_exists( 'wp_mkdir_p' ) ) {
			wp_mkdir_p( $target_dir );
		} elseif ( ! file_exists( $target_dir ) ) {
			@mkdir( $target_dir, 0755, true );
		}

		// Protect MaxMind directory from direct HTTP download.
		$htaccess_file = trailingslashit( $target_dir ) . '.htaccess';
		if ( ! file_exists( $htaccess_file ) ) {
			@file_put_contents( $htaccess_file, "Order deny,allow\nDeny from all\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n" );
		}
		$index_file = trailingslashit( $target_dir ) . 'index.html';
		if ( ! file_exists( $index_file ) ) {
			@file_put_contents( $index_file, '' );
		}

		$extracted = false;
		$error_msg = '';
		if ( class_exists( '\PharData' ) ) {
			try {
				$phar = new \PharData( $tmp_file );
				foreach ( new \RecursiveIteratorIterator( $phar ) as $file ) {
					if ( 'GeoLite2-Country.mmdb' === $file->getFilename() ) {
						$tmp_dest = $target_path . '.tmp';
						$src_fp   = @fopen( $file->getPathname(), 'rb' );
						$dst_fp   = @fopen( $tmp_dest, 'wb' );
						if ( $src_fp && $dst_fp ) {
							$copied = stream_copy_to_stream( $src_fp, $dst_fp );
							fclose( $src_fp );
							fclose( $dst_fp );
							if ( false !== $copied && $copied > 0 && @rename( $tmp_dest, $target_path ) ) {
								$extracted = true;
							} else {
								@unlink( $tmp_dest );
							}
						} else {
							if ( $src_fp ) {
								fclose( $src_fp );
							}
							if ( $dst_fp ) {
								fclose( $dst_fp );
							}
						}
						break;
					}
				}
			} catch ( \Throwable $e ) {
				$error_msg = $e->getMessage();
				$this->logger->log( 'MaxMind archive extraction error: ' . $error_msg );
			}
		} else {
			$error_msg = __( 'PHP PharData extension is unavailable.', 'geo-regional-router' );
		}

		@unlink( $tmp_file );

		if ( $extracted ) {
			if ( function_exists( 'update_site_option' ) ) {
				update_site_option( 'grr_maxmind_last_updated', time() );
				if ( '' !== $last_modified ) {
					update_site_option( 'grr_maxmind_last_modified', $last_modified );
				}
			}
			$this->logger->log( 'MaxMind database update completed successfully.' );
			return array(
				'success' => true,
				'message' => __( 'MaxMind GeoLite2 database updated successfully.', 'geo-regional-router' ),
				'path'    => $target_path,
			);
		}

		$fail_msg = '' !== $error_msg ? $error_msg : __( 'Could not extract GeoLite2-Country.mmdb from archive.', 'geo-regional-router' );
		$this->logger->log( 'MaxMind update failed: ' . $fail_msg );
		return array( 'success' => false, 'message' => $fail_msg );
	}

	/**
	 * Register REST API routes for optional prompt detection and nonce refresh.
	 */
	public function register_rest_routes(): void {
		register_rest_route(
			'grr/v1',
			'/detect',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rest_detect_country' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'current_url' => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'esc_url_raw',
					),
				),
			)
		);
	}

	/**
	 * REST API Callback: Safe Country Detection & Route Calculation (never redirects outside active network hosts).
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response
	 */
	public function rest_detect_country( \WP_REST_Request $request ): \WP_REST_Response {
		$raw_url      = (string) $request->get_param( 'current_url' );
		$current_url  = $this->validate_same_network_url( $raw_url ) ?: $this->registry->get_global_url();
		$blog_id      = $this->router->resolve_blog_id_for_url( $current_url );

		$evaluation = $this->router->evaluate_routing(
			array(
				'request_url'             => $current_url,
				'blog_id'                 => $blog_id,
				'is_simulation'           => true,
				'respect_user_exclusions' => true,
			)
		);

		$country      = (string) ( $evaluation['country'] ?? 'UNKNOWN' );
		$target_code  = (string) ( $evaluation['target_market'] ?? 'global' );
		$target_mkt   = 'global' !== $target_code ? $this->registry->get_active_market( $target_code ) : null;
		$country_name = $this->get_country_display_name( $country );
		$flag         = $target_mkt['flag'] ?? '🌐';
		$target_label = $target_mkt['store_label'] ?? __( 'Global Store', 'geo-regional-router' );

		$redirect_dest = ! empty( $evaluation['target_url'] ) ? (string) $evaluation['target_url'] : '';
		$switch_url    = ! empty( $evaluation['should_redirect'] )
			? $this->switcher->get_switch_url( $target_code, $redirect_dest )
			: '';

		$response_data = array(
			'success'         => true,
			'country'         => $country,
			'country_name'    => $country_name,
			'decision_source' => (string) ( $evaluation['decision_source'] ?? 'none' ),
			'flag'            => $flag,
			'should_switch'   => ! empty( $evaluation['should_redirect'] ),
			'current_url'     => $evaluation['current_url'],
			'target_url'      => $evaluation['target_url'],
			'switch_url'      => $switch_url,
			'switch_nonce'    => wp_create_nonce( Market_Switcher::NONCE_ACTION ),
			'target_market'   => $target_code,
			'target_site_id'  => (int) $evaluation['target_site_id'],
			'target_label'    => $target_label,
			'source'          => $evaluation['detection_source'],
		);

		$response = rest_ensure_response( $response_data );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'Expires', '0' );

		return $response;
	}

	/**
	 * Validate that a supplied URL belongs to an active Multisite host (prevents open redirect via REST param).
	 *
	 * @param string $url Candidate URL.
	 * @return string|null Validated URL or null.
	 */
	private function validate_same_network_url( string $url ): ?string {
		$url = trim( $url );
		if ( '' === $url ) {
			return null;
		}

		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			return null;
		}

		$scheme = strtolower( (string) ( $parsed['scheme'] ?? '' ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return null;
		}

		$allowed_hosts = $this->router->allow_multisite_hosts( array() );
		$host          = strtolower( (string) $parsed['host'] );
		foreach ( $allowed_hosts as $allowed ) {
			if ( strtolower( (string) $allowed ) === $host ) {
				return $url;
			}
		}

		return null;
	}

	/**
	 * Resolve human-readable country name for ISO code.
	 *
	 * @param string $country 2-letter ISO code.
	 * @return string
	 */
	private function get_country_display_name( string $country ): string {
		$country = strtoupper( trim( $country ) );
		if ( '' === $country || 'UNKNOWN' === $country ) {
			return 'UNKNOWN';
		}

		if ( function_exists( 'WC' ) && isset( WC()->countries ) && method_exists( WC()->countries, 'get_countries' ) ) {
			$wc_countries = WC()->countries->get_countries();
			if ( isset( $wc_countries[ $country ] ) && is_string( $wc_countries[ $country ] ) ) {
				return html_entity_decode( wp_strip_all_tags( $wc_countries[ $country ] ), ENT_QUOTES, 'UTF-8' );
			}
		}

		if ( class_exists( '\Locale' ) && method_exists( '\Locale', 'getDisplayRegion' ) ) {
			$locale_name = \Locale::getDisplayRegion( '-' . $country, 'en' );
			if ( is_string( $locale_name ) && '' !== $locale_name && strtoupper( $locale_name ) !== $country ) {
				return $locale_name;
			}
		}

		$names = array(
			'BD' => 'Bangladesh',
			'GB' => 'United Kingdom',
			'US' => 'United States',
			'IN' => 'India',
			'DE' => 'Germany',
			'FR' => 'France',
			'IT' => 'Italy',
			'ES' => 'Spain',
			'NL' => 'Netherlands',
			'BE' => 'Belgium',
			'AT' => 'Austria',
			'SE' => 'Sweden',
			'DK' => 'Denmark',
			'FI' => 'Finland',
			'IE' => 'Ireland',
			'PT' => 'Portugal',
			'PL' => 'Poland',
			'CZ' => 'Czechia',
			'GR' => 'Greece',
			'HU' => 'Hungary',
			'RO' => 'Romania',
			'BG' => 'Bulgaria',
			'HR' => 'Croatia',
			'SK' => 'Slovakia',
			'SI' => 'Slovenia',
			'LT' => 'Lithuania',
			'LV' => 'Latvia',
			'EE' => 'Estonia',
			'CY' => 'Cyprus',
			'LU' => 'Luxembourg',
			'MT' => 'Malta',
			'CA' => 'Canada',
			'AU' => 'Australia',
			'JP' => 'Japan',
			'AE' => 'United Arab Emirates',
			'SG' => 'Singapore',
		);

		return $names[ $country ] ?? $country;
	}

	/**
	 * Get Market Registry.
	 *
	 * @return Market_Registry
	 */
	public function get_registry(): Market_Registry {
		return $this->registry;
	}

	/**
	 * Get Preference Manager.
	 *
	 * @return Preference_Manager
	 */
	public function get_preferences(): Preference_Manager {
		return $this->preferences;
	}

	/**
	 * Get Logger.
	 *
	 * @return Logger
	 */
	public function get_logger(): Logger {
		return $this->logger;
	}

	/**
	 * Get Country Detector.
	 *
	 * @return Country_Detector
	 */
	public function get_country_detector(): Country_Detector {
		return $this->country_detector;
	}

	/**
	 * Get Router.
	 *
	 * @return Router
	 */
	public function get_router(): Router {
		return $this->router;
	}

	/**
	 * Get Market Switcher.
	 *
	 * @return Market_Switcher
	 */
	public function get_switcher(): Market_Switcher {
		return $this->switcher;
	}

	/**
	 * Get SEO Manager.
	 *
	 * @return SEO_Manager
	 */
	public function get_seo_manager(): SEO_Manager {
		return $this->seo_manager;
	}

	/**
	 * Get WooCommerce Compat.
	 *
	 * @return WooCommerce_Compat
	 */
	public function get_woo_compat(): WooCommerce_Compat {
		return $this->woo_compat;
	}

	/**
	 * Get Diagnostics.
	 *
	 * @return Diagnostics
	 */
	public function get_diagnostics(): Diagnostics {
		return $this->diagnostics;
	}
}

/**
 * Class Switcher_Widget
 * Universal Classic WordPress Widget for any widget area.
 */
class Switcher_Widget extends \WP_Widget {

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			'grr_switcher_widget',
			__( 'Regional Store Switcher', 'geo-regional-router' ),
			array(
				'description' => __( 'Displays location pin and regional switcher button.', 'geo-regional-router' ),
			)
		);
	}

	/**
	 * Output widget content on frontend.
	 *
	 * @param array $args     Widget display arguments.
	 * @param array $instance Widget instance settings.
	 */
	public function widget( $args, $instance ): void {
		echo $args['before_widget']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$style = ! empty( $instance['style'] ) ? sanitize_key( $instance['style'] ) : 'cart';
		echo do_shortcode( '[geo_regional_switcher style="' . esc_attr( $style ) . '"]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $args['after_widget']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Render widget settings form in WP Admin.
	 *
	 * @param array $instance Current widget instance.
	 */
	public function form( $instance ): void {
		$style = ! empty( $instance['style'] ) ? sanitize_key( $instance['style'] ) : 'cart';
		?>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'style' ) ); ?>"><?php esc_html_e( 'Display Style:', 'geo-regional-router' ); ?></label>
			<select class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'style' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'style' ) ); ?>">
				<option value="cart" <?php selected( 'cart', $style ); ?>><?php esc_html_e( 'Compact Pill (📍 UK)', 'geo-regional-router' ); ?></option>
				<option value="footer" <?php selected( 'footer', $style ); ?>><?php esc_html_e( 'Full Button (📍 Region: UK ▾)', 'geo-regional-router' ); ?></option>
				<option value="buttons" <?php selected( 'buttons', $style ); ?>><?php esc_html_e( 'Inline Market Buttons', 'geo-regional-router' ); ?></option>
				<option value="dropdown" <?php selected( 'dropdown', $style ); ?>><?php esc_html_e( 'Select Dropdown', 'geo-regional-router' ); ?></option>
			</select>
		</p>
		<?php
	}

	/**
	 * Sanitize widget options upon save.
	 *
	 * @param array $new_instance New settings.
	 * @param array $old_instance Previous settings.
	 * @return array Sanitized settings.
	 */
	public function update( $new_instance, $old_instance ): array {
		$instance          = array();
		$instance['style'] = sanitize_key( $new_instance['style'] ?? 'cart' );
		return $instance;
	}
}
