<?php
namespace GRR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Market_Switcher
 * Handles visitor market selection, preference clearing, shortcode/modal rendering, and open-redirect protection.
 */
class Market_Switcher {

	/**
	 * Nonce action name for visitor market switching.
	 */
	public const NONCE_ACTION = 'grr_switch_market';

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
	 * Logger instance.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param Market_Registry    $registry    Market registry.
	 * @param Preference_Manager $preferences Preference manager.
	 * @param Logger             $logger      Logger instance.
	 */
	public function __construct( Market_Registry $registry, Preference_Manager $preferences, Logger $logger ) {
		$this->registry    = $registry;
		$this->preferences = $preferences;
		$this->logger      = $logger;
	}

	/**
	 * Register switcher hooks.
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'handle_switch_request' ), 2 );
		add_action( 'wp_ajax_grr_switch_market', array( $this, 'ajax_switch_market' ) );
		add_action( 'wp_ajax_nopriv_grr_switch_market', array( $this, 'ajax_switch_market' ) );
		add_action( 'wp_footer', array( $this, 'render_region_modal' ), 25 );
		add_shortcode( 'geo_regional_switcher', array( $this, 'render_shortcode' ) );
		add_filter( 'nav_menu_link_attributes', array( $this, 'filter_nav_menu_link_attributes' ), 10, 3 );
		add_filter( 'nav_menu_item_title', array( $this, 'filter_nav_menu_title' ), 10, 4 );
		add_action( 'grr_region_switcher', array( $this, 'render_header_cart_element' ) );
	}

	/**
	 * Process explicit market switch or clear preference requests with WordPress nonce verification.
	 */
	public function handle_switch_request(): void {
		if ( ! isset( $_REQUEST['grr_action'] ) ) {
			return;
		}

		$action = sanitize_key( wp_unslash( $_REQUEST['grr_action'] ) );
		if ( ! in_array( $action, array( 'switch_market', 'clear_market' ), true ) ) {
			return;
		}

		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_die(
				esc_html__( 'Your security token has expired. Please refresh the page and try selecting your region again.', 'geo-regional-router' ),
				esc_html__( 'Invalid Security Token', 'geo-regional-router' ),
				array( 'response' => 403, 'back_link' => true )
			);
		}

		$redirect_to = isset( $_REQUEST['redirect_to'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';

		if ( 'clear_market' === $action ) {
			$result = $this->clear_market_preference( $redirect_to );
		} else {
			$market_code = isset( $_REQUEST['market'] ) ? sanitize_key( wp_unslash( $_REQUEST['market'] ) ) : '';
			$result      = $this->switch_to_market( $market_code, $redirect_to );
		}

		if ( empty( $result['success'] ) ) {
			wp_die(
				esc_html( $result['message'] ?? __( 'Unable to switch regional store.', 'geo-regional-router' ) ),
				esc_html__( 'Regional Store Unavailable', 'geo-regional-router' ),
				array( 'response' => 400, 'back_link' => true )
			);
		}

		$this->send_no_cache_headers();
		add_filter( 'allowed_redirect_hosts', array( $this, 'allow_multisite_hosts' ) );
		wp_safe_redirect( $result['redirect_url'], 302 );
		exit;
	}

	/**
	 * AJAX handler for switching or clearing market preference (supports cached pages cleanly).
	 */
	public function ajax_switch_market(): void {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'geo-regional-router' ) ), 403 );
		}

		$action      = isset( $_POST['switch_action'] ) ? sanitize_key( wp_unslash( $_POST['switch_action'] ) ) : 'switch_market';
		$redirect_to = isset( $_POST['redirect_to'] ) ? sanitize_text_field( wp_unslash( $_POST['redirect_to'] ) ) : '';

		if ( 'clear_market' === $action ) {
			$result = $this->clear_market_preference( $redirect_to );
		} else {
			$market_code = isset( $_POST['market'] ) ? sanitize_key( wp_unslash( $_POST['market'] ) ) : '';
			$result      = $this->switch_to_market( $market_code, $redirect_to );
		}

		if ( empty( $result['success'] ) ) {
			wp_send_json_error( array( 'message' => $result['message'] ?? __( 'Invalid market.', 'geo-regional-router' ) ), 400 );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Validate market, verify Multisite blog existence, save `preferred_market` cookie, and compute safe redirect URL.
	 *
	 * @param string $market_code Target market code ('bd', 'uk', 'us', 'eu', 'global', etc.).
	 * @param string $redirect_to Optional requested destination URL (validated strictly against open redirects).
	 * @return array{success: bool, redirect_url?: string, market?: string, message?: string}
	 */
	public function switch_to_market( string $market_code, string $redirect_to = '' ): array {
		$code = $this->registry->sanitize_market_code( $market_code );
		if ( '' === $code ) {
			return array(
				'success' => false,
				'message' => __( 'Invalid regional market specified.', 'geo-regional-router' ),
			);
		}

		if ( 'global' === $code ) {
			$global_id = $this->registry->get_global_blog_id();
			if ( ! $this->registry->is_valid_blog( $global_id ) ) {
				return array(
					'success' => false,
					'message' => __( 'Global storefront site is not configured or inactive.', 'geo-regional-router' ),
				);
			}
			$target_home = $this->registry->get_global_url();
		} else {
			$market = $this->registry->get_active_market( $code );
			if ( null === $market ) {
				return array(
					'success' => false,
					'message' => __( 'The selected regional store is unavailable or disabled.', 'geo-regional-router' ),
				);
			}
			$target_home = $this->registry->get_market_home_url( $code );
		}

		if ( '' === $target_home ) {
			return array(
				'success' => false,
				'message' => __( 'Could not resolve the selected store URL.', 'geo-regional-router' ),
			);
		}

		$this->preferences->set_preferred_market( $code );
		$safe_destination = $this->validate_safe_destination( $redirect_to, $target_home );

		$this->logger->log( sprintf( 'Visitor switched preferred_market to [%s], redirecting to %s', $code, $safe_destination ) );

		return array(
			'success'      => true,
			'market'       => $code,
			'redirect_url' => $safe_destination,
		);
	}

	/**
	 * Clear saved `preferred_market` cookie and return visitor to global homepage for automatic GeoIP detection.
	 *
	 * @param string $redirect_to Optional safe destination override.
	 * @return array{success: bool, redirect_url: string}
	 */
	public function clear_market_preference( string $redirect_to = '' ): array {
		$this->preferences->clear_preferred_market();
		$global_home      = $this->registry->get_global_url();
		$fallback_url     = '' !== $global_home ? $global_home : home_url( '/' );
		$safe_destination = $this->validate_safe_destination( $redirect_to, $fallback_url );

		$this->logger->log( sprintf( 'Visitor cleared preferred_market cookie, redirecting to %s', $safe_destination ) );

		return array(
			'success'      => true,
			'redirect_url' => $safe_destination,
		);
	}

	/**
	 * Prevent open redirects: ensure destination belongs to the target market site or fall back to target home.
	 *
	 * @param string $candidate    Requested destination URL.
	 * @param string $target_home  Validated regional homepage URL.
	 * @return string Safe URL.
	 */
	public function validate_safe_destination( string $candidate, string $target_home ): string {
		$candidate = trim( $candidate );
		if ( '' === $candidate ) {
			return $target_home;
		}

		$parsed_candidate = wp_parse_url( $candidate );
		$parsed_home      = wp_parse_url( $target_home );

		if ( ! is_array( $parsed_candidate ) || ! is_array( $parsed_home ) ) {
			return $target_home;
		}

		// Reject protocol-relative or non-http(s) schemes (e.g. javascript:, data:, //evil.com).
		if ( isset( $parsed_candidate['scheme'] ) && ! in_array( strtolower( $parsed_candidate['scheme'] ), array( 'http', 'https' ), true ) ) {
			return $target_home;
		}

		$home_host      = strtolower( $parsed_home['host'] ?? '' );
		$candidate_host = strtolower( $parsed_candidate['host'] ?? '' );

		if ( '' !== $candidate_host && $candidate_host !== $home_host ) {
			return $target_home;
		}

		$home_path      = '/' . trim( (string) ( $parsed_home['path'] ?? '/' ), '/' );
		$candidate_path = '/' . ltrim( (string) ( $parsed_candidate['path'] ?? '/' ), '/' );

		// For subdirectory sites (e.g. /uk/), ensure candidate path stays within that regional subdirectory.
		if ( '/' !== $home_path ) {
			if ( 0 !== strpos( strtolower( $candidate_path ), strtolower( $home_path ) ) ) {
				return $target_home;
			}
		}

		$clean_query = '';
		if ( ! empty( $parsed_candidate['query'] ) ) {
			parse_str( $parsed_candidate['query'], $params );
			if ( is_array( $params ) ) {
				unset( $params['grr_action'], $params['market'], $params['redirect_to'], $params['_wpnonce'], $params['grr_set_country'], $params['grr_test_country'] );
				if ( ! empty( $params ) ) {
					$clean_query = '?' . http_build_query( $params );
				}
			}
		}

		$scheme = $parsed_home['scheme'] ?? ( is_ssl() ? 'https' : 'http' );
		$port   = isset( $parsed_home['port'] ) ? ':' . $parsed_home['port'] : '';

		return $scheme . '://' . $home_host . $port . $candidate_path . $clean_query;
	}

	/**
	 * Build a nonce-protected URL for switching to a market.
	 *
	 * @param string $market_code Market code or 'global'.
	 * @param string $redirect_to Optional safe destination URL.
	 * @return string
	 */
	public function get_switch_url( string $market_code, string $redirect_to = '' ): string {
		$base_url = home_url( '/' );
		$args     = array(
			'grr_action' => 'switch_market',
			'market'     => $market_code,
			'_wpnonce'   => wp_create_nonce( self::NONCE_ACTION ),
		);
		if ( '' !== $redirect_to ) {
			$args['redirect_to'] = $redirect_to;
		}
		return add_query_arg( $args, $base_url );
	}

	/**
	 * Build a nonce-protected URL for clearing saved market preference.
	 *
	 * @return string
	 */
	public function get_clear_url(): string {
		return add_query_arg(
			array(
				'grr_action' => 'clear_market',
				'_wpnonce'   => wp_create_nonce( self::NONCE_ACTION ),
			),
			$this->registry->get_global_url() ?: home_url( '/' )
		);
	}

	/**
	 * Determine current market label/code for the active Multisite blog.
	 *
	 * @return array{code: string, display: string, name: string}
	 */
	public function get_current_market_context(): array {
		$current_blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		$market          = $this->registry->get_market_by_blog_id( $current_blog_id );

		if ( null !== $market && ! empty( $market['active'] ) ) {
			return array(
				'code'    => $market['code'],
				'display' => strtoupper( $market['code'] ),
				'name'    => $market['name'],
			);
		}

		return array(
			'code'    => 'global',
			'display' => __( 'Global', 'geo-regional-router' ),
			'name'    => __( 'Global Store', 'geo-regional-router' ),
		);
	}

	/**
	 * Shortcode callback for `[geo_regional_switcher]`.
	 * Supports `style="cart"|"header"|"footer"|"inline"|"buttons"|"dropdown"`.
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string HTML output.
	 */
	public function render_shortcode( $atts = array() ): string {
		$options = $this->registry->get_options();
		$enabled = ! isset( $options['enable_frontend_switcher'] ) || ! empty( $options['enable_frontend_switcher'] );
		if ( ! $enabled ) {
			return '';
		}

		$atts = shortcode_atts(
			array(
				'style' => 'footer',
			),
			is_array( $atts ) ? $atts : array(),
			'geo_regional_switcher'
		);

		$style   = sanitize_key( (string) $atts['style'] );
		$current = $this->get_current_market_context();
		$markets = $this->registry->get_active_markets();

		ob_start();

		if ( 'buttons' === $style || 'inline' === $style ) {
			$global_id   = $this->registry->get_global_blog_id();
			$current_id  = (int) get_current_blog_id();
			?>
			<div class="grr-switcher-buttons" role="navigation" aria-label="<?php esc_attr_e( 'Regional Store Switcher', 'geo-regional-router' ); ?>">
				<a href="<?php echo esc_url( $this->get_switch_url( 'global' ) ); ?>" class="grr-switcher-btn <?php echo $current_id === $global_id ? 'is-active' : ''; ?>" data-grr-market="global">
					🌐 <?php esc_html_e( 'Global', 'geo-regional-router' ); ?>
				</a>
				<?php foreach ( $markets as $market ) : ?>
					<a href="<?php echo esc_url( $this->get_switch_url( $market['code'] ) ); ?>" class="grr-switcher-btn <?php echo $current_id === (int) $market['blog_id'] ? 'is-active' : ''; ?>" data-grr-market="<?php echo esc_attr( $market['code'] ); ?>">
						<?php echo esc_html( $market['flag'] . ' ' . strtoupper( $market['code'] ) ); ?>
					</a>
				<?php endforeach; ?>
			</div>
			<?php
		} elseif ( 'dropdown' === $style ) {
			$current_id = (int) get_current_blog_id();
			$global_id  = $this->registry->get_global_blog_id();
			?>
			<form method="get" action="<?php echo esc_url( home_url( '/' ) ); ?>" class="grr-frontend-switcher">
				<input type="hidden" name="grr_action" value="switch_market" />
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( self::NONCE_ACTION ) ); ?>" />
				<label class="grr-switcher-label" for="grr-switcher-select"><?php esc_html_e( 'Region:', 'geo-regional-router' ); ?></label>
				<select id="grr-switcher-select" name="market" class="grr-switcher-select">
					<option value="global" <?php selected( $current_id, $global_id ); ?>>🌐 <?php esc_html_e( 'Global Store', 'geo-regional-router' ); ?></option>
					<?php foreach ( $markets as $market ) : ?>
						<option value="<?php echo esc_attr( $market['code'] ); ?>" <?php selected( $current_id, (int) $market['blog_id'] ); ?>>
							<?php echo esc_html( $market['flag'] . ' ' . $market['name'] ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<noscript><button type="submit" class="grr-switcher-btn"><?php esc_html_e( 'Go', 'geo-regional-router' ); ?></button></noscript>
			</form>
			<?php
		} elseif ( 'cart' === $style || 'header' === $style ) {
			?>
			<button type="button" class="grr-header-cart-trigger ct-header-item" aria-haspopup="dialog" aria-expanded="false" aria-controls="grrRegionModal" title="<?php echo esc_attr( sprintf( __( 'Select Region (%s)', 'geo-regional-router' ), $current['display'] ) ); ?>">
				<span class="grr-location-icon" aria-hidden="true">
					<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
						<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path>
						<circle cx="12" cy="10" r="3"></circle>
					</svg>
				</span>
				<span class="grr-header-code"><?php echo esc_html( $current['display'] ); ?></span>
			</button>
			<?php
		} else {
			?>
			<button type="button" class="grr-footer-trigger" aria-haspopup="dialog" aria-expanded="false" aria-controls="grrRegionModal">
				<span class="grr-location-icon" aria-hidden="true">
					<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
						<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path>
						<circle cx="12" cy="10" r="3"></circle>
					</svg>
				</span>
				<span class="grr-trigger-text"><?php esc_html_e( 'Region:', 'geo-regional-router' ); ?> <strong><?php echo esc_html( $current['display'] ); ?></strong></span>
				<span class="grr-trigger-chevron" aria-hidden="true">▾</span>
			</button>
			<?php
		}

		return (string) ob_get_clean();
	}

	/**
	 * Render header cart element directly.
	 */
	public function render_header_cart_element(): void {
		echo $this->render_shortcode( array( 'style' => 'cart' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Enhance menu items with `#region-modal` href.
	 *
	 * @param array    $atts Link attributes.
	 * @param \WP_Post $item Menu item.
	 * @param object   $args Menu args.
	 * @return array
	 */
	public function filter_nav_menu_link_attributes( array $atts, $item, $args ): array {
		if ( isset( $item->url ) && false !== strpos( (string) $item->url, '#region-modal' ) ) {
			$atts['class']         = trim( ( $atts['class'] ?? '' ) . ' grr-header-cart-trigger grr-region-trigger' );
			$atts['aria-haspopup'] = 'dialog';
			$atts['aria-expanded'] = 'false';
			$atts['aria-controls'] = 'grrRegionModal';
			$atts['role']          = 'button';
		}
		return $atts;
	}

	/**
	 * Inject active market code into `#region-modal` nav menu items.
	 *
	 * @param string   $title Menu title.
	 * @param \WP_Post $item  Menu item.
	 * @param object   $args  Menu args.
	 * @param int      $depth Menu depth.
	 * @return string
	 */
	public function filter_nav_menu_title( string $title, $item, $args, $depth ): string {
		if ( isset( $item->url ) && false !== strpos( (string) $item->url, '#region-modal' ) ) {
			if ( '' === $title || '#region-modal' === $title || 'Region' === $title ) {
				$current = $this->get_current_market_context();
				return '📍 ' . esc_html( $current['display'] );
			}
		}
		return $title;
	}

	/**
	 * Render Full-Screen Regional Store Selector Modal in `wp_footer`.
	 */
	public function render_region_modal(): void {
		static $rendered = false;
		if ( $rendered ) {
			return;
		}

		$options = $this->registry->get_options();
		$enabled = ! isset( $options['enable_frontend_switcher'] ) || ! empty( $options['enable_frontend_switcher'] );
		if ( ! $enabled ) {
			return;
		}

		$rendered        = true;
		$current_blog_id = (int) get_current_blog_id();
		$global_blog_id  = $this->registry->get_global_blog_id();
		$markets         = $this->registry->get_active_markets();
		$saved_pref      = $this->preferences->get_preferred_market();
		$total_cards     = count( $markets ) + ( $this->registry->is_valid_blog( $global_blog_id ) ? 1 : 0 );
		$grid_class      = $total_cards >= 3 ? 'grr-region-grid grr-region-grid--multi' : 'grr-region-grid';
		?>
		<div id="grrRegionModal" class="grr-region-modal-overlay" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="grrRegionModalTitle">
			<div class="grr-region-modal-backdrop" id="grrRegionModalBackdrop"></div>
			<div class="grr-region-modal-dialog">
				<div class="grr-region-modal-header">
					<div class="grr-region-modal-title-wrap">
						<div class="grr-region-modal-icon" aria-hidden="true">
							<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
								<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path>
								<circle cx="12" cy="10" r="3"></circle>
							</svg>
						</div>
						<div>
							<h2 id="grrRegionModalTitle" class="grr-region-modal-title"><?php esc_html_e( 'Choose your location', 'geo-regional-router' ); ?></h2>
							<p class="grr-region-modal-subtitle"><?php esc_html_e( 'Select your shopping destination to view regional products, local pricing, and delivery options.', 'geo-regional-router' ); ?></p>
						</div>
					</div>
					<button type="button" class="grr-region-modal-close" id="grrCloseRegionModal" aria-label="<?php esc_attr_e( 'Close', 'geo-regional-router' ); ?>">✕</button>
				</div>

				<?php if ( $total_cards >= 4 ) : ?>
					<div class="grr-region-search-wrap">
						<svg class="grr-region-search-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
							<circle cx="11" cy="11" r="8"></circle>
							<line x1="21" y1="21" x2="16.65" y2="16.65"></line>
						</svg>
						<input type="search" id="grrRegionSearch" class="grr-region-search-input" placeholder="<?php esc_attr_e( 'Search country, region, or currency…', 'geo-regional-router' ); ?>" aria-label="<?php esc_attr_e( 'Filter regional stores', 'geo-regional-router' ); ?>" autocomplete="off" />
					</div>
				<?php endif; ?>

				<div class="<?php echo esc_attr( $grid_class ); ?>">
					<?php if ( $this->registry->is_valid_blog( $global_blog_id ) ) : ?>
						<a href="<?php echo esc_url( $this->get_switch_url( 'global' ) ); ?>" class="grr-region-card <?php echo $current_blog_id === $global_blog_id ? 'is-current' : ''; ?>" data-grr-market="global" data-grr-search="<?php echo esc_attr( strtolower( 'global international store usd' ) ); ?>">
							<div class="grr-region-card-flag" aria-hidden="true">🌐</div>
							<div class="grr-region-card-info">
								<div class="grr-region-card-name"><?php esc_html_e( 'Global Store', 'geo-regional-router' ); ?></div>
								<div class="grr-region-card-meta"><?php esc_html_e( 'International Shipping • USD ($)', 'geo-regional-router' ); ?></div>
							</div>
							<?php if ( $current_blog_id === $global_blog_id ) : ?>
								<span class="grr-current-badge"><?php esc_html_e( '✓ Active', 'geo-regional-router' ); ?></span>
							<?php else : ?>
								<span class="grr-select-arrow" aria-hidden="true">→</span>
							<?php endif; ?>
						</a>
					<?php endif; ?>

					<?php foreach ( $markets as $market ) : ?>
						<?php
						$is_current  = ( $current_blog_id === (int) $market['blog_id'] );
						$search_blob = strtolower( trim( $market['code'] . ' ' . $market['name'] . ' ' . ( $market['store_label'] ?? '' ) . ' ' . ( $market['meta'] ?? '' ) ) );
						?>
						<a href="<?php echo esc_url( $this->get_switch_url( $market['code'] ) ); ?>" class="grr-region-card <?php echo $is_current ? 'is-current' : ''; ?>" data-grr-market="<?php echo esc_attr( $market['code'] ); ?>" data-grr-search="<?php echo esc_attr( $search_blob ); ?>">
							<div class="grr-region-card-flag" aria-hidden="true"><?php echo esc_html( $market['flag'] ); ?></div>
							<div class="grr-region-card-info">
								<div class="grr-region-card-name"><?php echo esc_html( $market['store_label'] ?: $market['name'] ); ?></div>
								<?php if ( ! empty( $market['meta'] ) ) : ?>
									<div class="grr-region-card-meta"><?php echo esc_html( $market['meta'] ); ?></div>
								<?php endif; ?>
							</div>
							<?php if ( $is_current ) : ?>
								<span class="grr-current-badge"><?php esc_html_e( '✓ Active', 'geo-regional-router' ); ?></span>
							<?php else : ?>
								<span class="grr-select-arrow" aria-hidden="true">→</span>
							<?php endif; ?>
						</a>
					<?php endforeach; ?>
				</div>
				<p id="grrRegionEmpty" class="grr-region-empty" hidden><?php esc_html_e( 'No matching regional storefront found.', 'geo-regional-router' ); ?></p>

				<?php if ( null !== $saved_pref ) : ?>
					<div class="grr-region-modal-footer">
						<a href="<?php echo esc_url( $this->get_clear_url() ); ?>" class="grr-clear-preference-link" data-grr-clear="1">
							<?php esc_html_e( 'Reset saved preference and detect my region automatically', 'geo-regional-router' ); ?>
						</a>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Allow configured Multisite hosts during safe redirects.
	 *
	 * @param array $hosts Allowed hosts.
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

	/**
	 * Send no-cache headers for dynamic switcher responses.
	 */
	private function send_no_cache_headers(): void {
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true );
			header( 'Pragma: no-cache', true );
			header( 'Expires: 0', true );
		}
	}
}
