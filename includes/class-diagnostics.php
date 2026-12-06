<?php
namespace GRR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Diagnostics
 * Network Admin GeoIP diagnostics, non-destructive routing test simulator, and debug log manager.
 */
class Diagnostics {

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
	 * Constructor.
	 *
	 * @param Country_Detector        $country_detector Country detector.
	 * @param Router                  $router           Router engine.
	 * @param Market_Registry|null    $registry         Optional Market Registry.
	 * @param Preference_Manager|null $preferences      Optional Preference Manager.
	 */
	public function __construct(
		Country_Detector $country_detector,
		Router $router,
		?Market_Registry $registry = null,
		?Preference_Manager $preferences = null
	) {
		$this->country_detector = $country_detector;
		$this->router           = $router;
		$this->registry         = $registry ?? new Market_Registry();
		$this->preferences      = $preferences ?? new Preference_Manager( $this->registry );
	}

	/**
	 * Register diagnostic AJAX hooks.
	 */
	public function init(): void {
		add_action( 'wp_ajax_grr_run_diagnostic', array( $this, 'ajax_run_diagnostic' ) );
		add_action( 'wp_ajax_grr_clear_log', array( $this, 'ajax_clear_log' ) );
		add_action( 'wp_ajax_grr_update_maxmind', array( $this, 'ajax_update_maxmind' ) );
		add_action( 'wp_ajax_grr_sync_cloudflare', array( $this, 'ajax_sync_cloudflare' ) );
	}

	/**
	 * Render Diagnostic & Test Mode Panel in Network Admin.
	 */
	public function render_diagnostics_panel(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			return;
		}

		$options          = $this->registry->get_options();
		$providers_status = $this->country_detector->get_providers_status();
		$priority_order   = $this->country_detector->get_provider_priority_order( $options );
		$detected         = $this->country_detector->detect_country( array(), false );
		$matched_market   = $this->registry->get_market_by_country( $detected['country'] );
		$saved_pref       = $this->preferences->get_preferred_market();
		$raw_cookie       = $this->preferences->get_raw_cookie();
		$global_url       = $this->registry->get_global_url();

		// Evaluate what would happen if this visitor opened the global root homepage `/`.
		$root_eval = $this->router->evaluate_routing(
			array(
				'request_url'       => $global_url,
				'blog_id'           => $this->registry->get_global_blog_id(),
				'simulated_country' => $detected['country'],
				'is_simulation'     => true,
			)
		);
		?>
		<div class="grr-diagnostics-container">
			<div class="grr-kpi-grid">
				<div class="grr-kpi-card">
					<div class="grr-kpi-label"><?php esc_html_e( 'Detected Country', 'geo-regional-router' ); ?></div>
					<div class="grr-kpi-value"><span class="grr-badge"><?php echo esc_html( $detected['country'] ); ?></span></div>
					<div class="grr-kpi-sub"><?php echo esc_html( $detected['source'] ); ?></div>
				</div>
				<div class="grr-kpi-card">
					<div class="grr-kpi-label"><?php esc_html_e( 'Matched Market', 'geo-regional-router' ); ?></div>
					<div class="grr-kpi-value">
						<?php echo null !== $matched_market ? esc_html( $matched_market['name'] ) : esc_html__( 'Global (/)', 'geo-regional-router' ); ?>
					</div>
					<div class="grr-kpi-sub">
						<?php echo null !== $matched_market ? esc_html( strtoupper( $matched_market['code'] ) . ' • ' . $matched_market['path'] ) : esc_html__( 'Default Global Storefront', 'geo-regional-router' ); ?>
					</div>
				</div>
				<div class="grr-kpi-card">
					<div class="grr-kpi-label"><?php esc_html_e( 'Saved Preference', 'geo-regional-router' ); ?></div>
					<div class="grr-kpi-value">
						<?php if ( null !== $saved_pref ) : ?>
							<span class="grr-badge"><?php echo esc_html( strtoupper( $saved_pref ) ); ?></span>
						<?php elseif ( null !== $raw_cookie ) : ?>
							<span class="grr-status-badge grr-status-redirect"><?php esc_html_e( 'Invalid Ignored', 'geo-regional-router' ); ?></span>
						<?php else : ?>
							<?php esc_html_e( 'None', 'geo-regional-router' ); ?>
						<?php endif; ?>
					</div>
					<div class="grr-kpi-sub"><?php esc_html_e( 'Cookie: preferred_market', 'geo-regional-router' ); ?></div>
				</div>
				<div class="grr-kpi-card">
					<div class="grr-kpi-label"><?php esc_html_e( 'Root (/) Decision', 'geo-regional-router' ); ?></div>
					<div class="grr-kpi-value">
						<?php if ( ! empty( $root_eval['should_redirect'] ) ) : ?>
							<span class="grr-status-badge grr-status-redirect"><?php esc_html_e( 'Would Redirect (302)', 'geo-regional-router' ); ?></span>
						<?php else : ?>
							<span class="grr-status-badge grr-status-noredirect"><?php esc_html_e( 'Stay on /', 'geo-regional-router' ); ?></span>
						<?php endif; ?>
					</div>
					<div class="grr-kpi-sub">
						<?php echo ! empty( $root_eval['should_redirect'] ) ? esc_html( $root_eval['target_url'] ) : esc_html( $root_eval['reason'] ); ?>
					</div>
				</div>
			</div>

			<div class="grr-grid-2">
				<div class="grr-card">
					<div class="grr-card-header">
						<div>
							<h3><?php esc_html_e( 'Non-Destructive Routing Test Mode Simulator', 'geo-regional-router' ); ?></h3>
							<p class="grr-card-subtitle">
								<?php esc_html_e( 'Simulate visitor scenarios without altering real visitor cookies or triggering actual redirects.', 'geo-regional-router' ); ?>
							</p>
						</div>
						<span class="grr-meta-chip"><?php esc_html_e( 'Read-Only', 'geo-regional-router' ); ?></span>
					</div>

					<div class="grr-preset-buttons">
						<button type="button" class="button grr-sim-preset" data-country="BD" data-path="/" data-cookie=""><?php esc_html_e( 'Bangladesh', 'geo-regional-router' ); ?></button>
						<button type="button" class="button grr-sim-preset" data-country="GB" data-path="/" data-cookie=""><?php esc_html_e( 'UK', 'geo-regional-router' ); ?></button>
						<button type="button" class="button grr-sim-preset" data-country="US" data-path="/" data-cookie=""><?php esc_html_e( 'US', 'geo-regional-router' ); ?></button>
						<button type="button" class="button grr-sim-preset" data-country="DE" data-path="/" data-cookie=""><?php esc_html_e( 'EU (DE)', 'geo-regional-router' ); ?></button>
						<button type="button" class="button grr-sim-preset" data-country="JP" data-path="/" data-cookie=""><?php esc_html_e( 'Unsupported (JP)', 'geo-regional-router' ); ?></button>
						<button type="button" class="button grr-sim-preset" data-country="BD" data-path="/" data-cookie="uk"><?php esc_html_e( 'UK Pref + BD GeoIP', 'geo-regional-router' ); ?></button>
						<button type="button" class="button grr-sim-preset" data-country="BD" data-path="/" data-cookie="invalid_xx"><?php esc_html_e( 'Invalid Cookie', 'geo-regional-router' ); ?></button>
						<button type="button" class="button grr-sim-preset" data-country="UNKNOWN" data-path="/" data-cookie=""><?php esc_html_e( 'No GeoIP', 'geo-regional-router' ); ?></button>
					</div>

					<form id="grr-simulator-form" style="margin-top: 14px;">
						<div class="grr-field-grid-2">
							<div class="grr-field-stack">
								<label class="grr-field-label" for="grr_sim_country"><?php esc_html_e( 'Simulated GeoIP Country', 'geo-regional-router' ); ?></label>
								<select id="grr_sim_country" name="sim_country">
									<option value="BD">Bangladesh (BD)</option>
									<option value="GB">United Kingdom (GB)</option>
									<option value="US">United States (US)</option>
									<option value="DE">Germany - EU (DE)</option>
									<option value="FR">France - EU (FR)</option>
									<option value="CH">Switzerland - Non-EU Europe (CH)</option>
									<option value="JP">Japan - Unsupported (JP)</option>
									<option value="UNKNOWN">Unavailable / Unknown (UNKNOWN)</option>
								</select>
							</div>
							<div class="grr-field-stack" style="margin-top:0;padding-top:0;border-top:none;">
								<label class="grr-field-label" for="grr_sim_cookie"><?php esc_html_e( 'Simulated preferred_market', 'geo-regional-router' ); ?></label>
								<select id="grr_sim_cookie" name="sim_cookie">
									<option value=""><?php esc_html_e( '(No saved preference)', 'geo-regional-router' ); ?></option>
									<option value="global">global</option>
									<?php foreach ( $this->registry->get_all_markets() as $m ) : ?>
										<option value="<?php echo esc_attr( $m['code'] ); ?>"><?php echo esc_html( $m['code'] . ' (' . $m['name'] . ')' ); ?></option>
									<?php endforeach; ?>
									<option value="invalid_xx"><?php esc_html_e( 'invalid_xx (Invalid Cookie Test)', 'geo-regional-router' ); ?></option>
								</select>
							</div>
						</div>
						<div class="grr-field-stack">
							<label class="grr-field-label" for="grr_sim_path"><?php esc_html_e( 'Simulated Request Path / Query', 'geo-regional-router' ); ?></label>
							<div class="grr-inline-pair">
								<input type="text" id="grr_sim_path" name="sim_path" value="/" class="large-text" placeholder="/, /uk/, /bd/cart/, /checkout/" />
								<button type="button" id="grr-run-sim-btn" class="button button-primary" style="flex-shrink:0;"><?php esc_html_e( 'Run Simulation', 'geo-regional-router' ); ?></button>
							</div>
						</div>
					</form>

					<div id="grr-sim-results" style="margin-top: 16px; display: none;"></div>
				</div>

				<div class="grr-card">
					<div class="grr-card-header">
						<div>
							<h3><?php esc_html_e( 'GeoIP Provider Availability & Chain', 'geo-regional-router' ); ?></h3>
							<p class="grr-card-subtitle">
								<?php esc_html_e( 'Active Fallback Chain:', 'geo-regional-router' ); ?>
								<code><?php echo esc_html( implode( ' → ', $priority_order ) ); ?></code>
							</p>
						</div>
						<span class="grr-meta-chip"><?php echo esc_html( strtoupper( (string) ( $options['primary_provider'] ?? 'hostinger' ) ) ); ?></span>
					</div>
					<table class="widefat striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Provider', 'geo-regional-router' ); ?></th>
								<th><?php esc_html_e( 'Status', 'geo-regional-router' ); ?></th>
								<th><?php esc_html_e( 'Details', 'geo-regional-router' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $providers_status as $p_stat ) : ?>
								<tr>
									<td><strong><?php echo esc_html( $p_stat['label'] ); ?></strong></td>
									<td>
										<?php if ( $p_stat['available'] ) : ?>
											<span class="grr-status-badge grr-status-noredirect"><?php esc_html_e( 'AVAILABLE', 'geo-regional-router' ); ?></span>
										<?php else : ?>
											<span class="grr-status-badge grr-status-redirect"><?php esc_html_e( 'UNAVAILABLE', 'geo-regional-router' ); ?></span>
										<?php endif; ?>
									</td>
									<td><?php echo esc_html( $p_stat['reason'] ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</div>

			<div class="grr-grid-2">
				<div class="grr-card">
					<div class="grr-card-header">
						<div>
							<h3><?php esc_html_e( 'Debug Log Manager', 'geo-regional-router' ); ?></h3>
							<p class="grr-card-subtitle">
								<?php
								$logger   = Plugin::get_instance()->get_logger();
								$log_file = $logger->get_log_filepath();
								$exists   = file_exists( $log_file );
								$size     = $exists ? size_format( (int) filesize( $log_file ) ) : '0 B';
								$recent   = $logger->get_recent_entries( 30 );
								echo esc_html( basename( $log_file ) ) . ' • ' . esc_html( $size );
								?>
							</p>
						</div>
						<span class="grr-meta-chip"><?php esc_html_e( 'IPs Redacted', 'geo-regional-router' ); ?></span>
					</div>
					<?php if ( ! empty( $recent ) ) : ?>
						<pre class="grr-log-preview"><?php echo esc_html( implode( "\n", $recent ) ); ?></pre>
					<?php else : ?>
						<p class="description"><?php esc_html_e( 'No debug log entries recorded yet.', 'geo-regional-router' ); ?></p>
					<?php endif; ?>
					<p style="margin-top:auto;padding-top:12px;margin-bottom:0;">
						<button type="button" id="grr-clear-log-btn" class="button button-secondary" <?php disabled( ! $exists ); ?>>
							<?php esc_html_e( 'Clear Debug Log File', 'geo-regional-router' ); ?>
						</button>
						<span id="grr-log-status" style="margin-left: 10px;"></span>
					</p>
				</div>

				<div class="grr-card">
					<div class="grr-card-header">
						<div>
							<h3><?php esc_html_e( 'Dynamic Server-Level .htaccess Rules (Optional)', 'geo-regional-router' ); ?></h3>
							<p class="grr-card-subtitle">
								<?php esc_html_e( 'Synced automatically from your active Regional Markets. Place above # BEGIN WordPress if using server-level redirects.', 'geo-regional-router' ); ?>
							</p>
						</div>
						<button type="button" id="grr-copy-htaccess-btn" class="button button-secondary"><?php esc_html_e( 'Copy Rules', 'geo-regional-router' ); ?></button>
					</div>
					<textarea id="grr-htaccess-preview" rows="12" class="large-text code grr-code-area" readonly><?php echo esc_textarea( $this->generate_htaccess_rules() ); ?></textarea>
					<p style="margin: 8px 0 0 0;"><span id="grr-copy-htaccess-status"></span></p>
				</div>
			</div>

			<div class="grr-card">
				<div class="grr-split-bar">
					<div>
						<h3><?php esc_html_e( 'Configuration Export / Import (JSON)', 'geo-regional-router' ); ?></h3>
						<p class="grr-card-subtitle"><?php esc_html_e( 'Migrate settings between staging and production safely (secret license keys are never exported or overwritten).', 'geo-regional-router' ); ?></p>
					</div>
					<div class="grr-split-bar-form">
						<a href="<?php echo esc_url( wp_nonce_url( network_admin_url( 'edit.php?action=grr_export_settings' ), 'grr_export_settings_nonce' ) ); ?>" class="button button-secondary">
							<?php esc_html_e( 'Export Settings JSON', 'geo-regional-router' ); ?>
						</a>
						<form method="post" action="<?php echo esc_url( network_admin_url( 'edit.php?action=grr_import_settings' ) ); ?>" enctype="multipart/form-data" class="grr-split-bar-form">
							<?php wp_nonce_field( 'grr_import_settings_nonce', 'grr_import_nonce' ); ?>
							<input type="file" name="grr_import_file" accept="application/json,.json" required />
							<button type="submit" class="button button-secondary"><?php esc_html_e( 'Import Settings JSON', 'geo-regional-router' ); ?></button>
						</form>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Generate dynamic Apache/LiteSpeed .htaccess root-routing rules from active Market_Registry entries.
	 *
	 * @return string
	 */
	public function generate_htaccess_rules(): string {
		$markets     = $this->registry->get_active_markets();
		$global_url  = $this->registry->get_global_url();
		$parsed_glob = wp_parse_url( $global_url );
		$global_path = '/' . trim( (string) ( $parsed_glob['path'] ?? '/' ), '/' );
		if ( '/' !== $global_path ) {
			$global_path .= '/';
		}
		$escaped_root = preg_quote( $global_path, '/' );

		$lines   = array();
		$lines[] = '# BEGIN Geo Regional Router Server-Level Root Routing (Optional External Config)';
		$lines[] = '<IfModule mod_rewrite.c>';
		$lines[] = '    RewriteEngine On';
		$lines[] = '';

		$common_conds = array(
			'    RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$',
			'    RewriteCond %{REQUEST_URI} ^' . $escaped_root . '$',
			'    RewriteCond %{QUERY_STRING} !(^|&)skipredirect(=|&|$)',
			'    RewriteCond %{QUERY_STRING} !(^|&)grr_action=',
			'    RewriteCond %{QUERY_STRING} !(^|&)wc-ajax=',
			'    RewriteCond %{QUERY_STRING} !(^|&)wc-api=',
		);

		$lines[] = '    # 1. Respect explicit saved preference cookie (preferred_market) first';
		foreach ( $markets as $market ) {
			$code = $market['code'];
			$dest = '/' . trim( (string) $market['path'], '/' ) . '/';
			foreach ( $common_conds as $c ) {
				$lines[] = $c;
			}
			$lines[] = '    RewriteCond %{HTTP_COOKIE} preferred_market=' . $code . '(;|$) [NC]';
			$lines[] = '    RewriteRule ^$ ' . $dest . ' [R=302,L,NE,E=GRR_NOCACHE:1]';
			$lines[] = '';
		}

		$lines[] = '    # 2. If preferred_market is NOT set, route using Hostinger GEOIP_COUNTRY_CODE';
		foreach ( $markets as $market ) {
			$countries = array_filter( (array) ( $market['countries'] ?? array() ) );
			if ( empty( $countries ) ) {
				continue;
			}
			$dest    = '/' . trim( (string) $market['path'], '/' ) . '/';
			$pattern = implode( '|', array_map( 'strtoupper', $countries ) );
			foreach ( $common_conds as $c ) {
				$lines[] = $c;
			}
			$lines[] = '    RewriteCond %{HTTP_COOKIE} !preferred_market= [NC]';
			$lines[] = '    RewriteCond %{ENV:GEOIP_COUNTRY_CODE} ^(' . $pattern . ')$';
			$lines[] = '    RewriteRule ^$ ' . $dest . ' [R=302,L,NE,E=GRR_NOCACHE:1]';
			$lines[] = '';
		}

		$lines[] = '</IfModule>';
		$lines[] = '<IfModule mod_headers.c>';
		$lines[] = '    Header always set Cache-Control "no-store, no-cache, must-revalidate, max-age=0" env=GRR_NOCACHE';
		$lines[] = '    Header always set Pragma "no-cache" env=GRR_NOCACHE';
		$lines[] = '    Header always set X-LiteSpeed-Cache-Control "no-cache" env=GRR_NOCACHE';
		$lines[] = '</IfModule>';
		$lines[] = '# END Geo Regional Router Server-Level Root Routing';

		return implode( "\n", $lines );
	}

	/**
	 * AJAX endpoint for non-destructive routing simulation.
	 */
	public function ajax_run_diagnostic(): void {
		check_ajax_referer( 'grr_diagnostics_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'geo-regional-router' ) ), 403 );
		}

		$sim_country = strtoupper( sanitize_text_field( wp_unslash( $_POST['sim_country'] ?? 'US' ) ) );
		$sim_cookie  = sanitize_text_field( wp_unslash( $_POST['sim_cookie'] ?? '' ) );
		$sim_path    = sanitize_text_field( wp_unslash( $_POST['sim_path'] ?? '/' ) );

		if ( '' === $sim_path || 0 !== strpos( $sim_path, '/' ) ) {
			$sim_path = '/' . ltrim( $sim_path, '/' );
		}

		$global_url = $this->registry->get_global_url();
		if ( '' === $global_url ) {
			wp_send_json_error( array( 'message' => __( 'Global site URL is not configured.', 'geo-regional-router' ) ) );
		}

		$parsed  = wp_parse_url( $global_url );
		$scheme  = $parsed['scheme'] ?? 'https';
		$host    = $parsed['host'] ?? 'localhost';
		$port    = isset( $parsed['port'] ) ? ':' . $parsed['port'] : '';
		$sim_url = $scheme . '://' . $host . $port . $sim_path;
		$blog_id = $this->router->resolve_blog_id_for_url( $sim_url );

		$result = $this->router->evaluate_routing(
			array(
				'request_url'       => $sim_url,
				'blog_id'           => $blog_id,
				'preferred_market'  => $sim_cookie,
				'simulated_country' => $sim_country,
				'is_simulation'     => true,
			)
		);

		wp_send_json_success(
			array(
				'country'          => $result['country'],
				'preferred_market' => $result['preferred_market'] ?? '(none / ignored)',
				'decision_source'  => $result['decision_source'],
				'input_path'       => $sim_path,
				'target_site_id'   => $result['target_site_id'],
				'target_market'    => $result['target_market'],
				'target_url'       => $result['target_url'],
				'current_url'      => $result['current_url'],
				'should_redirect'  => (bool) $result['should_redirect'],
				'reason'           => $result['reason'],
			)
		);
	}

	/**
	 * AJAX endpoint to clear debug log file.
	 */
	public function ajax_clear_log(): void {
		check_ajax_referer( 'grr_diagnostics_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'geo-regional-router' ) ), 403 );
		}

		$logger  = Plugin::get_instance()->get_logger();
		$cleared = $logger->clear_log();

		if ( $cleared ) {
			wp_send_json_success( array( 'message' => __( 'Log file cleared successfully.', 'geo-regional-router' ) ) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Failed to clear log file or log file does not exist.', 'geo-regional-router' ) ) );
		}
	}

	/**
	 * AJAX endpoint to manually trigger a MaxMind GeoLite2 database update.
	 */
	public function ajax_update_maxmind(): void {
		check_ajax_referer( 'grr_diagnostics_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'geo-regional-router' ) ), 403 );
		}

		$result = Plugin::get_instance()->update_maxmind_database( true );
		if ( ! empty( $result['success'] ) ) {
			wp_send_json_success( $result );
		}
		wp_send_json_error( $result );
	}

	/**
	 * AJAX endpoint to manually sync Cloudflare IPv4/IPv6 CIDR ranges.
	 */
	public function ajax_sync_cloudflare(): void {
		check_ajax_referer( 'grr_diagnostics_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'geo-regional-router' ) ), 403 );
		}

		$result = GeoIP\Cloudflare_Provider::sync_cloudflare_ips();
		if ( ! empty( $result['success'] ) ) {
			wp_send_json_success( $result );
		}
		wp_send_json_error( $result );
	}
}
