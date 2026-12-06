<?php
namespace GRR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Settings
 * Network Admin Settings interface for global e-commerce markets, GeoIP providers, preferences, SEO, and caching.
 */
class Settings {

	/**
	 * Market Registry instance.
	 *
	 * @var Market_Registry
	 */
	private Market_Registry $registry;

	/**
	 * Constructor.
	 *
	 * @param Market_Registry|null $registry Optional Market Registry.
	 */
	public function __construct( ?Market_Registry $registry = null ) {
		$this->registry = $registry ?? new Market_Registry();
	}

	/**
	 * Initialize settings hooks.
	 */
	public function init(): void {
		add_action( 'network_admin_menu', array( $this, 'add_network_menu' ) );
		add_action( 'network_admin_edit_grr_save_settings', array( $this, 'save_network_settings' ) );
		add_action( 'network_admin_edit_grr_export_settings', array( $this, 'export_network_settings' ) );
		add_action( 'network_admin_edit_grr_import_settings', array( $this, 'import_network_settings' ) );
	}

	/**
	 * Register Network Admin menu entry.
	 */
	public function add_network_menu(): void {
		add_submenu_page(
			'settings.php',
			esc_html__( 'Geo Regional Router Settings', 'geo-regional-router' ),
			esc_html__( 'Geo Regional Router', 'geo-regional-router' ),
			'manage_network_options',
			'geo-regional-router',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Render Network Settings Admin Page.
	 */
	public function render_settings_page(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'geo-regional-router' ) );
		}

		$options        = $this->registry->get_options();
		$markets        = $this->registry->get_all_markets();
		$active_markets = $this->registry->get_active_markets();
		$sites          = get_sites( array( 'number' => 500 ) );
		$active_tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general';
		$is_enabled     = ! empty( $options['enabled'] );
		$routing_mode   = (string) ( $options['routing_mode'] ?? 'immediate' );
		$primary_prov   = (string) ( $options['primary_provider'] ?? 'hostinger' );
		$plugin_ver     = defined( 'GRR_VERSION' ) ? GRR_VERSION : '2.1.1';

		if ( isset( $_GET['updated'] ) && '1' === $_GET['updated'] ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Network settings saved successfully.', 'geo-regional-router' ) . '</p></div>';
		}

		$transient_errors = get_site_transient( 'grr_settings_errors_' . get_current_user_id() );
		if ( is_array( $transient_errors ) && ! empty( $transient_errors ) ) {
			delete_site_transient( 'grr_settings_errors_' . get_current_user_id() );
			echo '<div class="notice notice-error is-dismissible"><ul>';
			foreach ( $transient_errors as $err ) {
				echo '<li>' . esc_html( $err ) . '</li>';
			}
			echo '</ul></div>';
		}

		$tabs = array(
			'general'     => array(
				'label' => __( 'General & Preferences', 'geo-regional-router' ),
				'icon'  => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.604.852.997 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>',
			),
			'markets'     => array(
				'label' => __( 'Regional Markets', 'geo-regional-router' ),
				'icon'  => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>',
			),
			'detection'   => array(
				'label' => __( 'Country Detection', 'geo-regional-router' ),
				'icon'  => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>',
			),
			'features'    => array(
				'label' => __( 'Exclusions, SEO & Cache', 'geo-regional-router' ),
				'icon'  => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>',
			),
			'diagnostics' => array(
				'label' => __( 'Diagnostics & Tools', 'geo-regional-router' ),
				'icon'  => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>',
			),
		);
		?>
		<div class="wrap grr-settings-wrap">
			<div class="grr-admin-hero">
				<div class="grr-admin-hero-brand">
					<div class="grr-admin-hero-icon" aria-hidden="true">
						<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
							<circle cx="12" cy="12" r="10"></circle>
							<line x1="2" y1="12" x2="22" y2="12"></line>
							<path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"></path>
						</svg>
					</div>
					<div>
						<h1>
							<?php esc_html_e( 'Geo Regional Router', 'geo-regional-router' ); ?>
							<span class="grr-version-pill">v<?php echo esc_html( $plugin_ver ); ?></span>
						</h1>
						<p class="grr-admin-hero-desc">
							<?php esc_html_e( 'Country-based regional routing for WordPress Multisite & WooCommerce — root-homepage scoped, preference-first, cache-safe, and SEO-compliant.', 'geo-regional-router' ); ?>
						</p>
					</div>
				</div>
				<div class="grr-hero-pills">
					<span class="grr-hero-pill <?php echo $is_enabled ? 'is-live' : 'is-paused'; ?>">
						<span class="grr-hero-pill-dot" aria-hidden="true"></span>
						<?php
						if ( $is_enabled ) {
							echo 'prompt' === $routing_mode
								? esc_html__( 'Active: Geo-Prompt', 'geo-regional-router' )
								: esc_html__( 'Active: Immediate 302', 'geo-regional-router' );
						} else {
							esc_html_e( 'Routing Paused', 'geo-regional-router' );
						}
						?>
					</span>
					<span class="grr-hero-pill">
						<?php
						printf(
							/* translators: %d: Active market count */
							esc_html__( '%d Active Markets', 'geo-regional-router' ),
							count( $active_markets )
						);
						?>
					</span>
					<span class="grr-hero-pill">
						<?php
						printf(
							/* translators: %s: Primary GeoIP provider */
							esc_html__( 'GeoIP: %s', 'geo-regional-router' ),
							esc_html( strtoupper( $primary_prov ) )
						);
						?>
					</span>
				</div>
			</div>

			<nav class="grr-nav-tabs" aria-label="<?php esc_attr_e( 'Geo Regional Router Sections', 'geo-regional-router' ); ?>">
				<?php foreach ( $tabs as $tab_key => $tab_meta ) : ?>
					<a href="<?php echo esc_url( '?page=geo-regional-router&tab=' . $tab_key ); ?>" class="grr-nav-tab <?php echo $tab_key === $active_tab ? 'is-active' : ''; ?>">
						<?php echo $tab_meta['icon']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<span><?php echo esc_html( $tab_meta['label'] ); ?></span>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php if ( 'diagnostics' === $active_tab ) : ?>
				<?php Plugin::get_instance()->get_diagnostics()->render_diagnostics_panel(); ?>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( network_admin_url( 'edit.php?action=grr_save_settings' ) ); ?>">
					<?php wp_nonce_field( 'grr_save_settings_nonce', 'grr_nonce' ); ?>
					<input type="hidden" name="tab" value="<?php echo esc_attr( $active_tab ); ?>" />

					<?php if ( 'general' === $active_tab ) : ?>
						<?php $this->render_general_tab( $options, $markets, $sites ); ?>
					<?php elseif ( 'markets' === $active_tab ) : ?>
						<?php $this->render_markets_tab( $options, $markets, $sites ); ?>
					<?php elseif ( 'detection' === $active_tab ) : ?>
						<?php $this->render_detection_tab( $options ); ?>
					<?php elseif ( 'features' === $active_tab ) : ?>
						<?php $this->render_features_tab( $options ); ?>
					<?php endif; ?>

					<div class="grr-save-bar">
						<span class="grr-save-bar-hint"><?php esc_html_e( 'Changes apply network-wide across all Multisite storefronts immediately after saving.', 'geo-regional-router' ); ?></span>
						<?php submit_button( esc_html__( 'Save Network Settings', 'geo-regional-router' ), 'primary', 'submit', false ); ?>
					</div>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render an accessible toggle switch wrapping a standard WordPress checkbox input.
	 *
	 * @param string $name    Form input name.
	 * @param bool   $checked Whether checked.
	 * @param string $label   Primary label text.
	 * @param string $hint    Optional helper text.
	 */
	private function render_toggle( string $name, bool $checked, string $label, string $hint = '' ): void {
		?>
		<label class="grr-toggle-row">
			<span class="grr-toggle">
				<input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( true, $checked ); ?> />
				<span class="grr-toggle-track" aria-hidden="true"></span>
			</span>
			<span>
				<span class="grr-toggle-label"><?php echo esc_html( $label ); ?></span>
				<?php if ( '' !== $hint ) : ?>
					<span class="grr-toggle-hint"><?php echo esc_html( $hint ); ?></span>
				<?php endif; ?>
			</span>
		</label>
		<?php
	}

	/**
	 * Render General & Preferences tab.
	 *
	 * @param array $options Plugin options.
	 * @param array $markets Configured markets.
	 * @param array $sites   Network sites.
	 */
	private function render_general_tab( array $options, array $markets, array $sites ): void {
		?>
		<div class="grr-grid-2">
			<div class="grr-card">
				<div class="grr-card-header">
					<div>
						<h3><?php esc_html_e( 'Global Routing & Redirect Behavior', 'geo-regional-router' ); ?></h3>
						<p class="grr-card-subtitle"><?php esc_html_e( 'Automatic redirects strictly evaluate the global root homepage (/) only.', 'geo-regional-router' ); ?></p>
					</div>
					<span class="grr-meta-chip"><?php esc_html_e( 'Root Scope Only', 'geo-regional-router' ); ?></span>
				</div>

				<div class="grr-field-stack">
					<?php
					$this->render_toggle(
						'enabled',
						! empty( $options['enabled'] ),
						__( 'Enable automatic country-based routing from the global homepage (/)', 'geo-regional-router' ),
						__( 'Visitors opening /bd/, /uk/, /us/, /eu/, product, cart, or checkout URLs directly are never auto-redirected.', 'geo-regional-router' )
					);
					?>
				</div>

				<div class="grr-field-stack">
					<div class="grr-field-grid-2">
						<div class="grr-field-stack">
							<label class="grr-field-label" for="grr_routing_mode"><?php esc_html_e( 'Routing Mode', 'geo-regional-router' ); ?></label>
							<select id="grr_routing_mode" name="routing_mode">
								<option value="immediate" <?php selected( 'immediate', $options['routing_mode'] ?? 'immediate' ); ?>>
									<?php esc_html_e( 'Immediate Server-Side Redirect on / (Recommended)', 'geo-regional-router' ); ?>
								</option>
								<option value="prompt" <?php selected( 'prompt', $options['routing_mode'] ?? 'immediate' ); ?>>
									<?php esc_html_e( 'Client-Side Geo-Prompt Modal/Banner', 'geo-regional-router' ); ?>
								</option>
							</select>
						</div>
						<div class="grr-field-stack" style="margin-top:0;padding-top:0;border-top:none;">
							<label class="grr-field-label" for="grr_redirect_status"><?php esc_html_e( 'Redirect Status Code', 'geo-regional-router' ); ?></label>
							<select id="grr_redirect_status" name="redirect_status">
								<option value="302" <?php selected( 302, (int) ( $options['redirect_status'] ?? 302 ) ); ?>>302 Found (Temporary — Recommended)</option>
								<option value="307" <?php selected( 307, (int) ( $options['redirect_status'] ?? 302 ) ); ?>>307 Temporary Redirect</option>
								<option value="303" <?php selected( 303, (int) ( $options['redirect_status'] ?? 302 ) ); ?>>303 See Other</option>
							</select>
						</div>
					</div>
					<p class="description">
						<?php esc_html_e( 'Permanent 301/308 codes are intentionally excluded for GeoIP routing so browsers and crawlers do not cache location redirects permanently.', 'geo-regional-router' ); ?>
					</p>
				</div>
			</div>

			<div class="grr-card">
				<div class="grr-card-header">
					<div>
						<h3><?php esc_html_e( 'Network Targets & Fallback', 'geo-regional-router' ); ?></h3>
						<p class="grr-card-subtitle"><?php esc_html_e( 'Define the global storefront root site and fallback behavior for unsupported countries.', 'geo-regional-router' ); ?></p>
					</div>
					<span class="grr-meta-chip"><?php esc_html_e( 'Multisite', 'geo-regional-router' ); ?></span>
				</div>

				<div class="grr-field-stack">
					<label class="grr-field-label" for="grr_site_global"><?php esc_html_e( 'Global Root Site', 'geo-regional-router' ); ?></label>
					<select id="grr_site_global" name="site_global">
						<option value="0"><?php esc_html_e( '-- Select Global Site --', 'geo-regional-router' ); ?></option>
						<?php foreach ( $sites as $site ) : ?>
							<option value="<?php echo esc_attr( $site->blog_id ); ?>" <?php selected( (int) $site->blog_id, (int) ( $options['site_global'] ?? 0 ) ); ?>>
								ID <?php echo esc_html( $site->blog_id ); ?> - <?php echo esc_html( $site->domain . $site->path ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</div>

				<div class="grr-field-stack">
					<label class="grr-field-label" for="grr_default_market"><?php esc_html_e( 'Default / Fallback Market', 'geo-regional-router' ); ?></label>
					<select id="grr_default_market" name="default_market">
						<option value="global" <?php selected( 'global', $options['default_market'] ?? 'global' ); ?>>
							<?php esc_html_e( 'Global Homepage (/) — Stay on Global Store (Recommended)', 'geo-regional-router' ); ?>
						</option>
						<?php foreach ( $markets as $market ) : ?>
							<option value="<?php echo esc_attr( $market['code'] ); ?>" <?php selected( $market['code'], $options['default_market'] ?? 'global' ); ?>>
								<?php echo esc_html( $market['name'] . ' (' . $market['path'] . ')' ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</div>

				<div class="grr-priority-strip">
					<strong><?php esc_html_e( 'Priority:', 'geo-regional-router' ); ?></strong>
					<span class="grr-meta-chip">1. preferred_market</span>
					<span>→</span>
					<span class="grr-meta-chip">2. GeoIP Provider</span>
					<span>→</span>
					<span class="grr-meta-chip">3. Fallback / Global</span>
				</div>
			</div>
		</div>

		<div class="grr-grid-2">
			<div class="grr-card">
				<div class="grr-card-header">
					<div>
						<h3><?php esc_html_e( 'Visitor Preference Cookie', 'geo-regional-router' ); ?></h3>
						<p class="grr-card-subtitle"><?php esc_html_e( 'Honored before GeoIP on future visits to /.', 'geo-regional-router' ); ?></p>
					</div>
					<span class="grr-meta-chip">preferred_market</span>
				</div>
				<div class="grr-field-stack">
					<?php
					$this->render_toggle(
						'enable_preference_cookie',
						! empty( $options['enable_preference_cookie'] ?? 1 ),
						__( 'Save explicit visitor market selections', 'geo-regional-router' ),
						__( 'HttpOnly, SameSite=Lax cookie set only when the visitor clicks a market in the switcher (never auto-set from GeoIP).', 'geo-regional-router' )
					);
					?>
				</div>
				<div class="grr-field-stack">
					<label class="grr-field-label" for="grr_cookie_ttl_days"><?php esc_html_e( 'Cookie Lifetime', 'geo-regional-router' ); ?></label>
					<div class="grr-inline-pair">
						<input id="grr_cookie_ttl_days" type="number" name="preference_cookie_ttl_days" min="0" max="730" value="<?php echo esc_attr( (int) ( $options['preference_cookie_ttl_days'] ?? 365 ) ); ?>" class="small-text" />
						<span class="description" style="margin:0;"><?php esc_html_e( 'days (0 = session-only)', 'geo-regional-router' ); ?></span>
					</div>
				</div>
			</div>

			<div class="grr-card">
				<div class="grr-card-header">
					<div>
						<h3><?php esc_html_e( 'Logging & Uninstall', 'geo-regional-router' ); ?></h3>
						<p class="grr-card-subtitle"><?php esc_html_e( 'Privacy-safe diagnostics with automatic IP redaction.', 'geo-regional-router' ); ?></p>
					</div>
				</div>
				<div class="grr-field-stack">
					<?php
					$this->render_toggle(
						'debug_mode',
						! empty( $options['debug_mode'] ),
						__( 'Log routing decisions', 'geo-regional-router' ),
						__( 'IPv4/IPv6 addresses are automatically redacted before writing.', 'geo-regional-router' )
					);
					?>
				</div>
				<div class="grr-field-stack">
					<div class="grr-field-grid-2">
						<div class="grr-field-stack">
							<label class="grr-field-label" for="grr_log_retention"><?php esc_html_e( 'Log Retention (days)', 'geo-regional-router' ); ?></label>
							<input id="grr_log_retention" type="number" name="log_retention_days" min="1" max="90" value="<?php echo esc_attr( (int) ( $options['log_retention_days'] ?? 14 ) ); ?>" class="small-text" />
						</div>
						<div class="grr-field-stack" style="margin-top:0;padding-top:0;border-top:none;justify-content:center;">
							<?php
							$this->render_toggle(
								'delete_data_on_uninstall',
								! empty( $options['delete_data_on_uninstall'] ),
								__( 'Delete network options on uninstall', 'geo-regional-router' )
							);
							?>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render Regional Markets management tab.
	 *
	 * @param array $options Plugin options.
	 * @param array $markets Configured markets.
	 * @param array $sites   Multisite sites.
	 */
	private function render_markets_tab( array $options, array $markets, array $sites ): void {
		$eu_preset = implode( ', ', Market_Registry::get_default_eu_countries() );
		?>
		<div class="grr-card">
			<div class="grr-card-header">
				<div>
					<h3><?php esc_html_e( 'Regional Market Registry', 'geo-regional-router' ); ?></h3>
					<p class="grr-card-subtitle"><?php esc_html_e( 'Map each regional WooCommerce storefront to its Multisite blog ID, ISO country codes, subdirectory path, and SEO hreflang.', 'geo-regional-router' ); ?></p>
				</div>
				<span class="grr-meta-chip">
					<?php
					printf(
						/* translators: %d: Configured market count */
						esc_html__( '%d Markets Configured', 'geo-regional-router' ),
						count( $markets )
					);
					?>
				</span>
			</div>

			<?php
			$this->render_toggle(
				'allow_duplicate_countries',
				! empty( $options['allow_duplicate_countries'] ),
				__( 'Allow duplicate country code assignments across multiple active markets (not recommended)', 'geo-regional-router' )
			);
			?>

			<div class="grr-markets-table-wrap">
				<table class="widefat striped grr-markets-table" id="grr-markets-table">
					<thead>
						<tr>
							<th style="width:60px;"><?php esc_html_e( 'Active', 'geo-regional-router' ); ?></th>
							<th style="width:140px;"><?php esc_html_e( 'Code & Flag', 'geo-regional-router' ); ?></th>
							<th><?php esc_html_e( 'Market Name & Store Label', 'geo-regional-router' ); ?></th>
							<th><?php esc_html_e( 'Currency / Shipping Note', 'geo-regional-router' ); ?></th>
							<th style="min-width:220px;"><?php esc_html_e( 'Country Codes (CSV)', 'geo-regional-router' ); ?></th>
							<th style="min-width:200px;"><?php esc_html_e( 'Multisite Blog', 'geo-regional-router' ); ?></th>
							<th style="width:185px;"><?php esc_html_e( 'Path & Hreflang', 'geo-regional-router' ); ?></th>
							<th style="width:80px;"><?php esc_html_e( 'Action', 'geo-regional-router' ); ?></th>
						</tr>
					</thead>
					<tbody id="grr-markets-tbody">
						<?php $idx = 0; ?>
						<?php foreach ( $markets as $market ) : ?>
							<?php $this->render_market_row( $idx, $market, $sites ); ?>
							<?php $idx++; ?>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<div class="grr-markets-toolbar">
				<button type="button" class="button button-secondary" id="grr-add-market-btn">
					+ <?php esc_html_e( 'Add Regional Market', 'geo-regional-router' ); ?>
				</button>
				<button type="button" class="button button-link" id="grr-fill-eu-preset" data-eu-preset="<?php echo esc_attr( $eu_preset ); ?>">
					<?php esc_html_e( 'Reset EU Row to Official EU-27 Country Codes', 'geo-regional-router' ); ?>
				</button>
			</div>

			<script type="text/template" id="grr-market-row-template">
				<?php
				$this->render_market_row(
					'__INDEX__',
					array(
						'code'        => '',
						'name'        => '',
						'store_label' => '',
						'meta'        => '',
						'flag'        => '🌐',
						'countries'   => array(),
						'blog_id'     => 0,
						'path'        => '/',
						'hreflang'    => '',
						'active'      => true,
					),
					$sites
				);
				?>
			</script>
		</div>
		<?php
	}

	/**
	 * Render a single editable market row.
	 *
	 * @param int|string $index   Row index.
	 * @param array      $market  Market definition.
	 * @param array      $sites   Multisite sites.
	 */
	private function render_market_row( $index, array $market, array $sites ): void {
		$prefix       = "markets[{$index}]";
		$countries    = is_array( $market['countries'] ?? null ) ? implode( ', ', $market['countries'] ) : '';
		$blog_id      = (int) ( $market['blog_id'] ?? 0 );
		$is_valid     = $blog_id > 0 ? $this->registry->is_valid_blog( $blog_id ) : true;
		?>
		<tr class="grr-market-row" data-market-code="<?php echo esc_attr( $market['code'] ?? '' ); ?>">
			<td>
				<label class="grr-toggle" title="<?php esc_attr_e( 'Enable/Disable Market', 'geo-regional-router' ); ?>">
					<input type="checkbox" name="<?php echo esc_attr( $prefix ); ?>[active]" value="1" <?php checked( true, ! empty( $market['active'] ) ); ?> />
					<span class="grr-toggle-track" aria-hidden="true"></span>
				</label>
			</td>
			<td>
				<div class="grr-inline-pair">
					<input type="text" name="<?php echo esc_attr( $prefix ); ?>[code]" value="<?php echo esc_attr( $market['code'] ?? '' ); ?>" class="small-text" placeholder="uk" pattern="[a-z0-9_-]{2,16}" required />
					<input type="text" name="<?php echo esc_attr( $prefix ); ?>[flag]" value="<?php echo esc_attr( $market['flag'] ?? '🌐' ); ?>" class="small-text" style="width:50px;text-align:center;" placeholder="🌐" title="<?php esc_attr_e( 'Flag Emoji', 'geo-regional-router' ); ?>" />
				</div>
			</td>
			<td>
				<input type="text" name="<?php echo esc_attr( $prefix ); ?>[name]" value="<?php echo esc_attr( $market['name'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Market Name', 'geo-regional-router' ); ?>" required />
				<input type="text" name="<?php echo esc_attr( $prefix ); ?>[store_label]" value="<?php echo esc_attr( $market['store_label'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Store Label', 'geo-regional-router' ); ?>" />
			</td>
			<td>
				<input type="text" name="<?php echo esc_attr( $prefix ); ?>[meta]" value="<?php echo esc_attr( $market['meta'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Local Delivery • Currency', 'geo-regional-router' ); ?>" />
			</td>
			<td>
				<textarea name="<?php echo esc_attr( $prefix ); ?>[countries]" rows="2" class="code grr-countries-input" placeholder="BD or DE, FR, IT"><?php echo esc_textarea( $countries ); ?></textarea>
			</td>
			<td>
				<select name="<?php echo esc_attr( $prefix ); ?>[blog_id]">
					<option value="0"><?php esc_html_e( '-- Unassigned --', 'geo-regional-router' ); ?></option>
					<?php foreach ( $sites as $site ) : ?>
						<option value="<?php echo esc_attr( $site->blog_id ); ?>" <?php selected( (int) $site->blog_id, $blog_id ); ?>>
							ID <?php echo esc_html( $site->blog_id ); ?> - <?php echo esc_html( $site->domain . $site->path ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<?php if ( $blog_id > 0 && ! $is_valid ) : ?>
					<p class="description" style="color:#d63638;"><?php esc_html_e( 'Blog ID is missing or inactive.', 'geo-regional-router' ); ?></p>
				<?php endif; ?>
			</td>
			<td>
				<div class="grr-inline-pair">
					<input type="text" name="<?php echo esc_attr( $prefix ); ?>[path]" value="<?php echo esc_attr( $market['path'] ?? '' ); ?>" class="small-text" placeholder="/uk/" />
					<input type="text" name="<?php echo esc_attr( $prefix ); ?>[hreflang]" value="<?php echo esc_attr( $market['hreflang'] ?? '' ); ?>" class="small-text" placeholder="en-GB" />
				</div>
			</td>
			<td>
				<button type="button" class="button button-link-delete grr-remove-market-btn"><?php esc_html_e( 'Remove', 'geo-regional-router' ); ?></button>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render Country Detection Providers tab.
	 *
	 * @param array $options Plugin options.
	 */
	private function render_detection_tab( array $options ): void {
		$detector         = Plugin::get_instance()->get_country_detector();
		$providers        = $detector->get_providers();
		$provider_status  = $detector->get_providers_status();
		$fallback_csv     = implode( ', ', (array) ( $options['fallback_providers'] ?? array( 'cloudflare', 'maxmind', 'custom' ) ) );
		$wc_detected_db   = Country_Detector::get_woocommerce_database_path() ?? '';
		$maxmind_provider = $providers['maxmind'] ?? null;
		$resolved_mm_db   = $maxmind_provider instanceof GeoIP\MaxMind_Provider ? $maxmind_provider->resolve_database_path( $options ) : null;
		$cf_synced        = get_site_option( 'grr_cloudflare_ips', array() );
		$has_account_id   = '' !== trim( (string) ( $options['maxmind_account_id'] ?? '' ) );
		$has_license_key  = '' !== trim( (string) ( $options['maxmind_license_key'] ?? '' ) );
		$can_auto_update  = $has_account_id && $has_license_key;
		$h_status  = $provider_status['hostinger'] ?? array( 'available' => false, 'reason' => '' );
		$cf_status = $provider_status['cloudflare'] ?? array( 'available' => false, 'reason' => '' );
		$mm_status = $provider_status['maxmind'] ?? array( 'available' => false, 'reason' => '' );
		$cu_status = $provider_status['custom'] ?? array( 'available' => false, 'reason' => '' );
		?>
		<div class="grr-card" style="margin-top:0;">
			<div class="grr-card-header">
				<div>
					<h3><?php esc_html_e( 'GeoIP Provider Priority & Fallback Chain', 'geo-regional-router' ); ?></h3>
					<p class="grr-card-subtitle"><?php esc_html_e( 'Choose the primary detection source and fallback cascade when a provider is unavailable.', 'geo-regional-router' ); ?></p>
				</div>
				<span class="grr-meta-chip"><?php esc_html_e( 'Priority Stack', 'geo-regional-router' ); ?></span>
			</div>
			<div class="grr-field-grid-2">
				<div class="grr-field-stack">
					<label class="grr-field-label" for="grr_primary_provider"><?php esc_html_e( 'Primary Provider', 'geo-regional-router' ); ?></label>
					<select id="grr_primary_provider" name="primary_provider">
						<?php foreach ( $providers as $id => $provider ) : ?>
							<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $id, $options['primary_provider'] ?? 'hostinger' ); ?>>
								<?php echo esc_html( $provider->get_label() ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="grr-field-stack" style="margin-top:0;padding-top:0;border-top:none;">
					<label class="grr-field-label" for="grr_fallback_providers"><?php esc_html_e( 'Fallback Provider Order', 'geo-regional-router' ); ?></label>
					<input id="grr_fallback_providers" type="text" name="fallback_providers" value="<?php echo esc_attr( $fallback_csv ); ?>" class="regular-text code" placeholder="cloudflare, maxmind, custom" />
					<p class="description">
						<?php esc_html_e( 'Comma-separated provider IDs: hostinger, cloudflare, maxmind, custom.', 'geo-regional-router' ); ?>
					</p>
				</div>
			</div>
		</div>

		<div class="grr-grid-2">
			<div class="grr-card">
				<div class="grr-card-header">
					<div>
						<h3><?php esc_html_e( 'Hostinger GeoIP', 'geo-regional-router' ); ?></h3>
						<p class="grr-card-subtitle"><?php esc_html_e( 'Server-level Apache/LiteSpeed GEOIP_COUNTRY_CODE variable.', 'geo-regional-router' ); ?></p>
					</div>
					<span class="grr-status-badge <?php echo ! empty( $h_status['available'] ) ? 'grr-status-noredirect' : 'grr-status-redirect'; ?>">
						<?php echo ! empty( $h_status['available'] ) ? esc_html__( 'Available', 'geo-regional-router' ) : esc_html__( 'Unavailable', 'geo-regional-router' ); ?>
					</span>
				</div>
				<div class="grr-field-stack">
					<?php $this->render_toggle( 'country_source_hostinger', ! empty( $options['country_source_hostinger'] ?? 1 ), __( 'Enable Hostinger GeoIP detection ($_SERVER[\'GEOIP_COUNTRY_CODE\'])', 'geo-regional-router' ), $h_status['reason'] ); ?>
				</div>
				<div class="grr-priority-strip">
					<?php esc_html_e( 'This plugin never edits .htaccess automatically. Enable GeoIPEnable On externally in Hostinger.', 'geo-regional-router' ); ?>
				</div>
			</div>

			<div class="grr-card">
				<div class="grr-card-header">
					<div>
						<h3><?php esc_html_e( 'Cloudflare (CF-IPCountry)', 'geo-regional-router' ); ?></h3>
						<p class="grr-card-subtitle"><?php esc_html_e( 'Trusted only when REMOTE_ADDR matches Cloudflare edge CIDRs or Trusted Proxies.', 'geo-regional-router' ); ?></p>
					</div>
					<span class="grr-status-badge <?php echo ! empty( $cf_status['available'] ) ? 'grr-status-noredirect' : 'grr-status-redirect'; ?>">
						<?php echo ! empty( $cf_status['available'] ) ? esc_html__( 'Available', 'geo-regional-router' ) : esc_html__( 'Unavailable', 'geo-regional-router' ); ?>
					</span>
				</div>
				<div class="grr-field-stack">
					<?php $this->render_toggle( 'country_source_cf', ! empty( $options['country_source_cf'] ), __( 'Enable Cloudflare CF-IPCountry detection', 'geo-regional-router' ) ); ?>
				</div>
				<div class="grr-field-stack">
					<?php $this->render_toggle( 'trust_cloudflare_ips', ! empty( $options['trust_cloudflare_ips'] ), __( 'Verify REMOTE_ADDR against published Cloudflare IPv4/IPv6 CIDR ranges', 'geo-regional-router' ) ); ?>
				</div>
				<div class="grr-field-stack">
					<div class="grr-inline-pair" style="flex-wrap:wrap;">
						<button type="button" id="grr-sync-cloudflare-btn" class="button button-secondary">
							<?php esc_html_e( 'Sync Cloudflare Edge IPs Now', 'geo-regional-router' ); ?>
						</button>
						<span id="grr-sync-cloudflare-status" class="description" style="margin:0;">
							<?php if ( is_array( $cf_synced ) && ! empty( $cf_synced['synced_at'] ) ) : ?>
								<?php
								printf(
									/* translators: %s: Sync date */
									esc_html__( 'Last synced: %s', 'geo-regional-router' ),
									esc_html( gmdate( 'Y-m-d H:i UTC', (int) $cf_synced['synced_at'] ) )
								);
								?>
							<?php endif; ?>
						</span>
					</div>
				</div>
			</div>
		</div>

		<div class="grr-grid-2">
			<div class="grr-card">
				<div class="grr-card-header">
					<div>
						<h3><?php esc_html_e( 'MaxMind GeoLite2 Local Database', 'geo-regional-router' ); ?></h3>
						<p class="grr-card-subtitle"><?php esc_html_e( 'Custom path, WooCommerce auto-discovery, or bundled MMDB fallback.', 'geo-regional-router' ); ?></p>
					</div>
					<span class="grr-status-badge <?php echo ! empty( $mm_status['available'] ) ? 'grr-status-noredirect' : 'grr-status-redirect'; ?>">
						<?php echo ! empty( $mm_status['available'] ) ? esc_html__( 'Available', 'geo-regional-router' ) : esc_html__( 'Unavailable', 'geo-regional-router' ); ?>
					</span>
				</div>
				<div class="grr-field-stack">
					<label class="grr-field-label" for="grr_maxmind_db_path"><?php esc_html_e( 'Custom MMDB Path (Optional)', 'geo-regional-router' ); ?></label>
					<input id="grr_maxmind_db_path" type="text" name="maxmind_db_path" value="<?php echo esc_attr( $options['maxmind_db_path'] ?? '' ); ?>" class="large-text" placeholder="/path/to/GeoLite2-Country.mmdb" />
					<p class="description">
						<?php
						if ( null !== $resolved_mm_db && file_exists( $resolved_mm_db ) ) {
							printf(
								/* translators: 1: File path, 2: Size, 3: Modified date */
								esc_html__( 'Active MMDB: %1$s (%2$s, updated %3$s).', 'geo-regional-router' ),
								'<code>' . esc_html( basename( $resolved_mm_db ) ) . '</code>',
								esc_html( size_format( (int) filesize( $resolved_mm_db ) ) ),
								esc_html( gmdate( 'Y-m-d H:i UTC', (int) filemtime( $resolved_mm_db ) ) )
							);
						} elseif ( '' !== $wc_detected_db ) {
							echo esc_html__( 'WooCommerce MaxMind database auto-detected (if left blank, WooCommerce DB or bundled GeoLite2 DB will be used).', 'geo-regional-router' );
						} else {
							echo esc_html__( 'Leave blank to auto-discover WooCommerce MaxMind DB or use the bundled GeoLite2-Country.mmdb fallback.', 'geo-regional-router' );
						}
						?>
					</p>
				</div>
				<div class="grr-field-stack">
					<div class="grr-field-grid-2">
						<div class="grr-field-stack">
							<label class="grr-field-label" for="grr_maxmind_account_id"><?php esc_html_e( 'MaxMind Account ID', 'geo-regional-router' ); ?></label>
							<input id="grr_maxmind_account_id" type="text" name="maxmind_account_id" value="<?php echo esc_attr( $options['maxmind_account_id'] ?? '' ); ?>" class="regular-text code" placeholder="e.g. 123456" autocomplete="off" />
						</div>
						<div class="grr-field-stack" style="margin-top:0;padding-top:0;border-top:none;">
							<label class="grr-field-label" for="grr_maxmind_license_key"><?php esc_html_e( 'MaxMind License Key', 'geo-regional-router' ); ?></label>
							<input id="grr_maxmind_license_key" type="password" name="maxmind_license_key" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo $has_license_key ? esc_attr__( '•••••••••••• (Saved — enter new key to replace)', 'geo-regional-router' ) : esc_attr__( 'Enter MaxMind license key', 'geo-regional-router' ); ?>" />
						</div>
					</div>
					<p class="description">
						<?php esc_html_e( 'Uses MaxMind Direct Download Permalinks with HTTP Basic Authentication (Account ID + License Key) and Last-Modified checks.', 'geo-regional-router' ); ?>
					</p>
					<div class="grr-inline-pair" style="flex-wrap:wrap;margin-top:6px;">
						<button type="button" id="grr-update-maxmind-btn" class="button button-secondary" <?php disabled( ! $can_auto_update ); ?>>
							<?php esc_html_e( 'Download / Update MaxMind DB Now', 'geo-regional-router' ); ?>
						</button>
						<?php if ( $has_license_key ) : ?>
							<label style="margin-left:6px;">
								<input type="checkbox" name="clear_maxmind_license_key" value="1" />
								<?php esc_html_e( 'Clear saved key', 'geo-regional-router' ); ?>
							</label>
						<?php endif; ?>
						<span id="grr-update-maxmind-status" class="description" style="margin:0;"></span>
					</div>
				</div>
			</div>

			<div class="grr-card">
				<div class="grr-card-header">
					<div>
						<h3><?php esc_html_e( 'Custom Proxy Header & Trusted Proxies', 'geo-regional-router' ); ?></h3>
						<p class="grr-card-subtitle"><?php esc_html_e( 'Fail-closed CIDR verification for reverse proxies and load balancers.', 'geo-regional-router' ); ?></p>
					</div>
					<span class="grr-status-badge <?php echo ! empty( $cu_status['available'] ) ? 'grr-status-noredirect' : 'grr-status-redirect'; ?>">
						<?php echo ! empty( $cu_status['available'] ) ? esc_html__( 'Available', 'geo-regional-router' ) : esc_html__( 'Inactive', 'geo-regional-router' ); ?>
					</span>
				</div>
				<div class="grr-field-stack">
					<?php $this->render_toggle( 'country_source_header', ! empty( $options['country_source_header'] ), __( 'Enable custom proxy HTTP header country detection', 'geo-regional-router' ) ); ?>
					<input type="text" name="country_custom_header_name" value="<?php echo esc_attr( $options['country_custom_header_name'] ?? 'HTTP_X_GEOIP_COUNTRY' ); ?>" class="regular-text code" style="margin-top:6px;" />
				</div>
				<div class="grr-field-stack">
					<label class="grr-field-label" for="grr_trusted_proxies"><?php esc_html_e( 'Trusted Proxy IPs / CIDRs (One per line)', 'geo-regional-router' ); ?></label>
					<textarea id="grr_trusted_proxies" name="trusted_proxies" rows="4" class="large-text code" placeholder="127.0.0.1&#10;10.0.0.0/8"><?php echo esc_textarea( $options['trusted_proxies'] ?? '' ); ?></textarea>
					<p class="description">
						<?php esc_html_e( 'Fail-closed security: If empty (and Cloudflare IP verification is disabled), forwarded client IP and proxy country headers are never trusted.', 'geo-regional-router' ); ?>
					</p>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render Exclusions, SEO, Caching & Switcher UI tab.
	 *
	 * @param array $options Plugin options.
	 */
	private function render_features_tab( array $options ): void {
		?>
		<div class="grr-card">
			<div class="grr-card-header">
				<div>
					<h3><?php esc_html_e( 'Exclusions & Crawler Protection', 'geo-regional-router' ); ?></h3>
					<p class="grr-card-subtitle"><?php esc_html_e( 'Control which WordPress endpoints, user roles, and verified search engine crawlers bypass automatic routing.', 'geo-regional-router' ); ?></p>
				</div>
			</div>
			<div class="grr-toggle-grid">
				<div class="grr-toggle-card"><?php $this->render_toggle( 'skip_logged_in_admins', ! empty( $options['skip_logged_in_admins'] ?? 1 ), __( 'Skip logged-in Administrators', 'geo-regional-router' ) ); ?></div>
				<div class="grr-toggle-card"><?php $this->render_toggle( 'skip_logged_in_users', ! empty( $options['skip_logged_in_users'] ?? 0 ), __( 'Skip all logged-in users', 'geo-regional-router' ) ); ?></div>
				<div class="grr-toggle-card"><?php $this->render_toggle( 'skip_bots', ! empty( $options['skip_bots'] ?? 1 ), __( 'Skip search engine crawlers on /', 'geo-regional-router' ) ); ?></div>
				<div class="grr-toggle-card"><?php $this->render_toggle( 'verify_crawler_dns', ! empty( $options['verify_crawler_dns'] ?? 0 ), __( 'Verify crawlers via FCrDNS (IPv4/IPv6)', 'geo-regional-router' ), __( 'Prevents User-Agent spoofing.', 'geo-regional-router' ) ); ?></div>
				<div class="grr-toggle-card"><?php $this->render_toggle( 'skip_rest', ! empty( $options['skip_rest'] ?? 1 ), __( 'Skip REST API (/wp-json/)', 'geo-regional-router' ) ); ?></div>
				<div class="grr-toggle-card"><?php $this->render_toggle( 'skip_ajax', ! empty( $options['skip_ajax'] ?? 1 ), __( 'Skip AJAX (admin-ajax & wc-ajax)', 'geo-regional-router' ) ); ?></div>
				<div class="grr-toggle-card"><?php $this->render_toggle( 'skip_cron', ! empty( $options['skip_cron'] ?? 1 ), __( 'Skip WP-Cron', 'geo-regional-router' ) ); ?></div>
				<div class="grr-toggle-card"><?php $this->render_toggle( 'skip_admin_urls', ! empty( $options['skip_admin_urls'] ?? 1 ), __( 'Skip Admin URLs (/wp-admin/)', 'geo-regional-router' ) ); ?></div>
				<div class="grr-toggle-card"><?php $this->render_toggle( 'skip_xmlrpc', ! empty( $options['skip_xmlrpc'] ?? 1 ), __( 'Skip XML-RPC', 'geo-regional-router' ) ); ?></div>
				<div class="grr-toggle-card"><?php $this->render_toggle( 'skip_feeds', ! empty( $options['skip_feeds'] ?? 1 ), __( 'Skip RSS/Atom Feeds', 'geo-regional-router' ) ); ?></div>
				<div class="grr-toggle-card"><?php $this->render_toggle( 'skip_sitemaps', ! empty( $options['skip_sitemaps'] ?? 1 ), __( 'Skip XML Sitemaps', 'geo-regional-router' ) ); ?></div>
				<div class="grr-toggle-card"><?php $this->render_toggle( 'skip_previews', ! empty( $options['skip_previews'] ?? 1 ), __( 'Skip Post Previews', 'geo-regional-router' ) ); ?></div>
			</div>
		</div>

		<div class="grr-grid-2">
			<div class="grr-card">
				<div class="grr-card-header">
					<div>
						<h3><?php esc_html_e( 'SEO, Caching & Switcher Controls', 'geo-regional-router' ); ?></h3>
						<p class="grr-card-subtitle"><?php esc_html_e( 'Configure hreflang output, edge no-cache headers, and switcher visibility.', 'geo-regional-router' ); ?></p>
					</div>
				</div>

				<div class="grr-field-stack">
					<?php $this->render_toggle( 'enable_hreflang', ! empty( $options['enable_hreflang'] ?? 1 ), __( 'Output valid hreflang alternate links for active regional markets and x-default', 'geo-regional-router' ) ); ?>
					<label class="grr-field-label" for="grr_hreflang_scope" style="margin-top:8px;"><?php esc_html_e( 'Hreflang Scope', 'geo-regional-router' ); ?></label>
					<select id="grr_hreflang_scope" name="hreflang_scope">
						<option value="all" <?php selected( 'all', $options['hreflang_scope'] ?? 'all' ); ?>><?php esc_html_e( 'All indexable pages (Default)', 'geo-regional-router' ); ?></option>
						<option value="verified" <?php selected( 'verified', $options['hreflang_scope'] ?? 'all' ); ?>><?php esc_html_e( 'Verified URLs only (prevent 404 hreflang)', 'geo-regional-router' ); ?></option>
						<option value="homepage_only" <?php selected( 'homepage_only', $options['hreflang_scope'] ?? 'all' ); ?>><?php esc_html_e( 'Storefront homepages only (/)', 'geo-regional-router' ); ?></option>
					</select>
				</div>

				<div class="grr-field-stack">
					<?php $this->render_toggle( 'enable_edge_headers', ! empty( $options['enable_edge_headers'] ?? 1 ), __( 'Send no-cache headers on the global root homepage (/) in Immediate mode', 'geo-regional-router' ), __( 'Prevents stale redirect caching on / while keeping regional storefronts fully cacheable.', 'geo-regional-router' ) ); ?>
				</div>

				<div class="grr-field-stack">
					<?php $this->render_toggle( 'enable_admin_bar', ! empty( $options['enable_admin_bar'] ?? 1 ), __( 'Show Geo Country test switcher in Admin Bar for Network Admins', 'geo-regional-router' ) ); ?>
				</div>

				<div class="grr-field-stack">
					<?php $this->render_toggle( 'enable_frontend_switcher', ! empty( $options['enable_frontend_switcher'] ?? 1 ), __( 'Enable [geo_regional_switcher], Gutenberg Block, Widget, and Modal', 'geo-regional-router' ) ); ?>
				</div>
			</div>

			<div class="grr-card">
				<div class="grr-card-header">
					<div>
						<h3><?php esc_html_e( 'Client-Side Geo-Prompt & Integrations', 'geo-regional-router' ); ?></h3>
						<p class="grr-card-subtitle"><?php esc_html_e( 'Customize optional prompt behavior when Routing Mode is set to Client-Side Geo-Prompt.', 'geo-regional-router' ); ?></p>
					</div>
				</div>

				<div class="grr-field-stack">
					<label class="grr-field-label" for="grr_prompt_style"><?php esc_html_e( 'Prompt Layout', 'geo-regional-router' ); ?></label>
					<select id="grr_prompt_style" name="prompt_style">
						<option value="card" <?php selected( 'card', $options['prompt_style'] ?? 'card' ); ?>><?php esc_html_e( 'Floating Card', 'geo-regional-router' ); ?></option>
						<option value="banner" <?php selected( 'banner', $options['prompt_style'] ?? 'card' ); ?>><?php esc_html_e( 'Top Notification Bar', 'geo-regional-router' ); ?></option>
						<option value="modal" <?php selected( 'modal', $options['prompt_style'] ?? 'card' ); ?>><?php esc_html_e( 'Center Modal Dialog', 'geo-regional-router' ); ?></option>
					</select>
				</div>

				<div class="grr-field-stack">
					<div class="grr-field-grid-2">
						<div class="grr-field-stack">
							<label class="grr-field-label" for="grr_prompt_delay"><?php esc_html_e( 'Delay (s)', 'geo-regional-router' ); ?></label>
							<input id="grr_prompt_delay" type="number" step="0.5" min="0" max="10" name="prompt_delay" value="<?php echo esc_attr( $options['prompt_delay'] ?? 1.5 ); ?>" class="small-text" />
						</div>
						<div class="grr-field-stack" style="margin-top:0;padding-top:0;border-top:none;">
							<label class="grr-field-label" for="grr_prompt_auto_hide"><?php esc_html_e( 'Auto-Hide (s)', 'geo-regional-router' ); ?></label>
							<input id="grr_prompt_auto_hide" type="number" min="1" max="60" name="prompt_auto_hide" value="<?php echo esc_attr( (int) ( $options['prompt_auto_hide'] ?? 7 ) ); ?>" class="small-text" />
						</div>
						<div class="grr-field-stack" style="margin-top:0;padding-top:0;border-top:none;">
							<label class="grr-field-label" for="grr_auto_redirect_countdown"><?php esc_html_e( 'Countdown (s)', 'geo-regional-router' ); ?></label>
							<input id="grr_auto_redirect_countdown" type="number" min="0" max="30" name="auto_redirect_countdown" value="<?php echo esc_attr( (int) ( $options['auto_redirect_countdown'] ?? 0 ) ); ?>" class="small-text" />
						</div>
						<div class="grr-field-stack" style="margin-top:0;padding-top:0;border-top:none;">
							<label class="grr-field-label" for="grr_prompt_dismiss_days"><?php esc_html_e( 'Dismissal TTL (days)', 'geo-regional-router' ); ?></label>
							<input id="grr_prompt_dismiss_days" type="number" min="0" max="365" name="prompt_dismiss_days" value="<?php echo esc_attr( (int) ( $options['prompt_dismiss_days'] ?? 7 ) ); ?>" class="small-text" />
						</div>
					</div>
				</div>

				<div class="grr-priority-strip">
					<strong><?php esc_html_e( 'Embed:', 'geo-regional-router' ); ?></strong>
					<code>[geo_regional_switcher style="cart"]</code>
					<code>#region-modal</code>
					<code>grr/region-switcher</code>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Save Network Settings POST handler with capability, nonce, and market registry validation.
	 */
	public function save_network_settings(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Unauthorized access.', 'geo-regional-router' ) );
		}

		check_admin_referer( 'grr_save_settings_nonce', 'grr_nonce' );

		$existing = $this->registry->get_options();
		$tab      = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'general';
		$errors   = array();

		if ( 'general' === $tab ) {
			$site_global = isset( $_POST['site_global'] ) ? (int) $_POST['site_global'] : 0;
			if ( $site_global <= 0 || ! $this->registry->is_valid_blog( $site_global ) ) {
				$errors[] = __( 'Selected Global site blog ID does not exist or is inactive.', 'geo-regional-router' );
			} else {
				$existing['site_global'] = $site_global;
			}

			$routing_mode = isset( $_POST['routing_mode'] ) ? sanitize_key( wp_unslash( $_POST['routing_mode'] ) ) : 'immediate';
			$status_code  = isset( $_POST['redirect_status'] ) ? (int) $_POST['redirect_status'] : 302;
			$default_mkt  = isset( $_POST['default_market'] ) ? $this->registry->sanitize_market_code( wp_unslash( $_POST['default_market'] ) ) : 'global';

			$existing['enabled']                    = isset( $_POST['enabled'] ) ? 1 : 0;
			$existing['routing_mode']               = in_array( $routing_mode, array( 'immediate', 'prompt' ), true ) ? $routing_mode : 'immediate';
			$existing['redirect_status']            = in_array( $status_code, array( 302, 307, 303 ), true ) ? $status_code : 302;
			$existing['default_market']             = '' !== $default_mkt ? $default_mkt : 'global';
			$existing['enable_preference_cookie']   = isset( $_POST['enable_preference_cookie'] ) ? 1 : 0;
			$existing['preference_cookie_ttl_days'] = isset( $_POST['preference_cookie_ttl_days'] ) ? min( 730, max( 0, (int) $_POST['preference_cookie_ttl_days'] ) ) : 365;
			$existing['debug_mode']                 = isset( $_POST['debug_mode'] ) ? 1 : 0;
			$existing['log_retention_days']         = isset( $_POST['log_retention_days'] ) ? min( 90, max( 1, (int) $_POST['log_retention_days'] ) ) : 14;
			$existing['delete_data_on_uninstall']   = isset( $_POST['delete_data_on_uninstall'] ) ? 1 : 0;

		} elseif ( 'markets' === $tab ) {
			$allow_dup   = isset( $_POST['allow_duplicate_countries'] ) ? 1 : 0;
			$raw_markets = isset( $_POST['markets'] ) && is_array( $_POST['markets'] ) ? wp_unslash( $_POST['markets'] ) : array();
			$validation  = $this->registry->validate_markets_payload( $raw_markets, ! empty( $allow_dup ) );

			$existing['allow_duplicate_countries'] = $allow_dup;
			if ( ! empty( $validation['errors'] ) ) {
				$errors = $validation['errors'];
			} else {
				$existing['markets'] = $validation['markets'];
				// Keep legacy site_bd/site_in keys synchronized for backward compatibility.
				$existing['site_bd'] = (int) ( $validation['markets']['bd']['blog_id'] ?? 0 );
				$existing['site_in'] = (int) ( $validation['markets']['in']['blog_id'] ?? 0 );
			}
		} elseif ( 'detection' === $tab ) {
			$valid_providers  = array( 'hostinger', 'cloudflare', 'maxmind', 'custom' );
			$primary_provider = isset( $_POST['primary_provider'] ) ? sanitize_key( wp_unslash( $_POST['primary_provider'] ) ) : 'hostinger';
			$fallback_raw     = isset( $_POST['fallback_providers'] ) ? sanitize_text_field( wp_unslash( $_POST['fallback_providers'] ) ) : '';
			$fallback_list    = array();
			foreach ( explode( ',', $fallback_raw ) as $pid ) {
				$pid = sanitize_key( trim( $pid ) );
				if ( in_array( $pid, $valid_providers, true ) && ! in_array( $pid, $fallback_list, true ) ) {
					$fallback_list[] = $pid;
				}
			}

			$raw_header_name = isset( $_POST['country_custom_header_name'] ) ? sanitize_text_field( wp_unslash( $_POST['country_custom_header_name'] ) ) : 'HTTP_X_GEOIP_COUNTRY';
			$clean_header    = preg_replace( '/[^A-Za-z0-9_\-]/', '', $raw_header_name ) ?: 'HTTP_X_GEOIP_COUNTRY';

			$existing['primary_provider']           = in_array( $primary_provider, $valid_providers, true ) ? $primary_provider : 'hostinger';
			$existing['fallback_providers']         = $fallback_list;
			$existing['country_source_hostinger']   = isset( $_POST['country_source_hostinger'] ) ? 1 : 0;
			$existing['country_source_cf']          = isset( $_POST['country_source_cf'] ) ? 1 : 0;
			$existing['trust_cloudflare_ips']       = isset( $_POST['trust_cloudflare_ips'] ) ? 1 : 0;
			$existing['country_source_header']      = isset( $_POST['country_source_header'] ) ? 1 : 0;
			$existing['country_custom_header_name'] = $clean_header;
			$existing['trusted_proxies']            = isset( $_POST['trusted_proxies'] ) ? sanitize_textarea_field( wp_unslash( $_POST['trusted_proxies'] ) ) : '';
			$existing['maxmind_db_path']            = isset( $_POST['maxmind_db_path'] ) ? sanitize_text_field( wp_unslash( $_POST['maxmind_db_path'] ) ) : '';
			$existing['maxmind_account_id']         = isset( $_POST['maxmind_account_id'] ) ? preg_replace( '/[^0-9A-Za-z_-]/', '', sanitize_text_field( wp_unslash( $_POST['maxmind_account_id'] ) ) ) : '';

			if ( ! empty( $_POST['clear_maxmind_license_key'] ) ) {
				$existing['maxmind_license_key'] = '';
			} elseif ( isset( $_POST['maxmind_license_key'] ) ) {
				$new_key = trim( sanitize_text_field( wp_unslash( $_POST['maxmind_license_key'] ) ) );
				if ( '' !== $new_key ) {
					$existing['maxmind_license_key'] = $new_key;
				}
			}
		} elseif ( 'features' === $tab ) {
			$existing['skip_logged_in_admins']    = isset( $_POST['skip_logged_in_admins'] ) ? 1 : 0;
			$existing['skip_logged_in_users']     = isset( $_POST['skip_logged_in_users'] ) ? 1 : 0;
			$existing['skip_bots']                = isset( $_POST['skip_bots'] ) ? 1 : 0;
			$existing['verify_crawler_dns']       = isset( $_POST['verify_crawler_dns'] ) ? 1 : 0;
			$existing['skip_rest']                = isset( $_POST['skip_rest'] ) ? 1 : 0;
			$existing['skip_ajax']                = isset( $_POST['skip_ajax'] ) ? 1 : 0;
			$existing['skip_cron']                = isset( $_POST['skip_cron'] ) ? 1 : 0;
			$existing['skip_admin_urls']          = isset( $_POST['skip_admin_urls'] ) ? 1 : 0;
			$existing['skip_xmlrpc']              = isset( $_POST['skip_xmlrpc'] ) ? 1 : 0;
			$existing['skip_feeds']               = isset( $_POST['skip_feeds'] ) ? 1 : 0;
			$existing['skip_sitemaps']            = isset( $_POST['skip_sitemaps'] ) ? 1 : 0;
			$existing['skip_previews']            = isset( $_POST['skip_previews'] ) ? 1 : 0;
			$existing['enable_hreflang']          = isset( $_POST['enable_hreflang'] ) ? 1 : 0;
			$hreflang_scope                       = isset( $_POST['hreflang_scope'] ) ? sanitize_key( wp_unslash( $_POST['hreflang_scope'] ) ) : 'all';
			$existing['hreflang_scope']           = in_array( $hreflang_scope, array( 'all', 'verified', 'homepage_only' ), true ) ? $hreflang_scope : 'all';
			$existing['enable_edge_headers']      = isset( $_POST['enable_edge_headers'] ) ? 1 : 0;
			$existing['enable_admin_bar']         = isset( $_POST['enable_admin_bar'] ) ? 1 : 0;
			$existing['enable_frontend_switcher'] = isset( $_POST['enable_frontend_switcher'] ) ? 1 : 0;

			$prompt_style                        = isset( $_POST['prompt_style'] ) ? sanitize_key( wp_unslash( $_POST['prompt_style'] ) ) : 'card';
			$existing['prompt_style']            = in_array( $prompt_style, array( 'card', 'banner', 'modal' ), true ) ? $prompt_style : 'card';
			$existing['prompt_delay']            = isset( $_POST['prompt_delay'] ) ? max( 0, (float) $_POST['prompt_delay'] ) : 1.5;
			$existing['prompt_auto_hide']        = isset( $_POST['prompt_auto_hide'] ) ? max( 1, (int) $_POST['prompt_auto_hide'] ) : 7;
			$existing['prompt_dismiss_days']     = isset( $_POST['prompt_dismiss_days'] ) ? min( 365, max( 0, (int) $_POST['prompt_dismiss_days'] ) ) : 7;
			$existing['auto_redirect_countdown'] = isset( $_POST['auto_redirect_countdown'] ) ? max( 0, (int) $_POST['auto_redirect_countdown'] ) : 0;
		}

		$existing['schema_version'] = 2;

		if ( ! empty( $errors ) ) {
			set_site_transient( 'grr_settings_errors_' . get_current_user_id(), $errors, 60 );
			wp_safe_redirect( network_admin_url( 'settings.php?page=geo-regional-router&tab=' . $tab ) );
			exit;
		}

		update_site_option( Market_Registry::OPTION_NAME, $existing );
		$this->registry->flush_cache();

		wp_safe_redirect( network_admin_url( 'settings.php?page=geo-regional-router&tab=' . $tab . '&updated=1' ) );
		exit;
	}

	/**
	 * Export sanitized plugin settings as downloadable JSON (excludes secret MaxMind license key).
	 */
	public function export_network_settings(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Unauthorized access.', 'geo-regional-router' ) );
		}

		check_admin_referer( 'grr_export_settings_nonce' );

		$options = $this->registry->get_options();
		unset( $options['maxmind_license_key'], $options['maxmind_account_id'] );

		$payload = array(
			'plugin'      => 'geo-regional-router',
			'version'     => defined( 'GRR_VERSION' ) ? GRR_VERSION : '2.1.1',
			'exported_at' => gmdate( 'c' ),
			'options'     => $options,
		);

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=geo-regional-router-settings-' . gmdate( 'Ymd-His' ) . '.json' );
		echo wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		exit;
	}

	/**
	 * Import validated JSON plugin configuration (preserving existing secret license key).
	 */
	public function import_network_settings(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Unauthorized access.', 'geo-regional-router' ) );
		}

		check_admin_referer( 'grr_import_settings_nonce', 'grr_import_nonce' );

		$errors = array();
		if ( empty( $_FILES['grr_import_file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['grr_import_file']['tmp_name'] ) ) {
			$errors[] = __( 'Please upload a valid JSON configuration file.', 'geo-regional-router' );
		} else {
			$raw_json = file_get_contents( $_FILES['grr_import_file']['tmp_name'] );
			$decoded  = is_string( $raw_json ) ? json_decode( $raw_json, true ) : null;
			if ( ! is_array( $decoded ) || 'geo-regional-router' !== ( $decoded['plugin'] ?? '' ) || ! is_array( $decoded['options'] ?? null ) ) {
				$errors[] = __( 'Invalid Geo Regional Router export file.', 'geo-regional-router' );
			} else {
				$result = $this->apply_imported_options( $decoded['options'] );
				if ( ! empty( $result['errors'] ) ) {
					$errors = $result['errors'];
				}
			}
		}

		if ( ! empty( $errors ) ) {
			set_site_transient( 'grr_settings_errors_' . get_current_user_id(), $errors, 60 );
			wp_safe_redirect( network_admin_url( 'settings.php?page=geo-regional-router&tab=diagnostics' ) );
			exit;
		}

		wp_safe_redirect( network_admin_url( 'settings.php?page=geo-regional-router&tab=diagnostics&updated=1' ) );
		exit;
	}

	/**
	 * Validate and persist imported options array (testable helper for import).
	 *
	 * @param array $imported Raw imported options array.
	 * @return array{success: bool, errors: string[]}
	 */
	public function apply_imported_options( array $imported ): array {
		$existing = $this->registry->get_options();
		$defaults = Market_Registry::get_default_options();
		$errors   = array();

		$allow_dup = ! empty( $imported['allow_duplicate_countries'] );
		if ( isset( $imported['markets'] ) && is_array( $imported['markets'] ) ) {
			$validation = $this->registry->validate_markets_payload( $imported['markets'], $allow_dup );
			if ( ! empty( $validation['errors'] ) ) {
				return array( 'success' => false, 'errors' => $validation['errors'] );
			}
			$imported['markets'] = $validation['markets'];
		}

		// Preserve existing credentials unless never set; never overwrite secret keys on import.
		$saved_key     = $existing['maxmind_license_key'] ?? '';
		$saved_acct    = $existing['maxmind_account_id'] ?? '';
		$allowed       = array_intersect_key( $imported, $defaults );
		$merged        = array_merge( $existing, $allowed );

		$merged['maxmind_license_key'] = $saved_key;
		$merged['maxmind_account_id']  = $saved_acct;
		$merged['schema_version']      = 2;

		update_site_option( Market_Registry::OPTION_NAME, $merged );
		$this->registry->flush_cache();

		return array( 'success' => true, 'errors' => $errors );
	}
}
