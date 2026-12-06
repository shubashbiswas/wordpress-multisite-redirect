<?php
namespace GRR;

use GRR\GeoIP\Cloudflare_Provider;
use GRR\GeoIP\MaxMind_Provider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CLI
 * WP-CLI commands (`wp grr ...`) for diagnostics, routing simulation, MaxMind updates, and Cloudflare IP syncing.
 */
class CLI {

	/**
	 * Plugin orchestrator instance.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin instance.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Display current Geo Regional Router status, active markets, and GeoIP provider availability.
	 *
	 * ## EXAMPLES
	 *
	 *     wp grr status
	 *
	 * @when after_wp_load
	 */
	public function status(): void {
		$registry = $this->plugin->get_registry();
		$detector = $this->plugin->get_country_detector();
		$options  = $registry->get_options();

		\WP_CLI::log( 'Geo Regional Router v' . ( defined( 'GRR_VERSION' ) ? GRR_VERSION : '2.1.1' ) );
		\WP_CLI::log( 'Enabled: ' . ( ! empty( $options['enabled'] ) ? 'YES' : 'NO' ) );
		\WP_CLI::log( 'Routing Mode: ' . (string) ( $options['routing_mode'] ?? 'immediate' ) );
		\WP_CLI::log( 'Global Blog ID: ' . $registry->get_global_blog_id() . ' (' . $registry->get_global_url() . ')' );
		\WP_CLI::log( 'Primary Provider: ' . (string) ( $options['primary_provider'] ?? 'hostinger' ) );

		$markets = $registry->get_active_markets();
		\WP_CLI::log( sprintf( 'Active Markets (%d):', count( $markets ) ) );
		foreach ( $markets as $market ) {
			\WP_CLI::log(
				sprintf(
					'  - %s (%s) | Blog ID: %d | Path: %s | Countries: %s',
					$market['code'],
					$market['name'],
					(int) $market['blog_id'],
					$market['path'],
					implode( ',', $market['countries'] )
				)
			);
		}

		\WP_CLI::log( 'Providers:' );
		foreach ( $detector->get_providers_status() as $pid => $stat ) {
			\WP_CLI::log(
				sprintf(
					'  - %s: %s (%s)',
					$pid,
					! empty( $stat['available'] ) ? 'AVAILABLE' : 'UNAVAILABLE',
					$stat['reason']
				)
			);
		}
	}

	/**
	 * Simulate a routing decision non-destructively.
	 *
	 * ## OPTIONS
	 *
	 * [--country=<iso>]
	 * : Simulated 2-letter ISO country code. Default: US.
	 *
	 * [--path=<path>]
	 * : Request path to simulate. Default: /.
	 *
	 * [--cookie=<market>]
	 * : Simulated preferred_market cookie value. Default: empty.
	 *
	 * ## EXAMPLES
	 *
	 *     wp grr simulate --country=BD --path=/
	 *
	 * @when after_wp_load
	 */
	public function simulate( array $args, array $assoc_args ): void {
		$registry = $this->plugin->get_registry();
		$router   = $this->plugin->get_router();

		$country = strtoupper( sanitize_text_field( (string) ( $assoc_args['country'] ?? 'US' ) ) );
		$path    = (string) ( $assoc_args['path'] ?? '/' );
		if ( '' === $path || '/' !== $path[0] ) {
			$path = '/' . ltrim( $path, '/' );
		}
		$cookie = sanitize_text_field( (string) ( $assoc_args['cookie'] ?? '' ) );

		$global_url = $registry->get_global_url();
		$parsed     = wp_parse_url( $global_url );
		$origin     = ( $parsed['scheme'] ?? 'https' ) . '://' . ( $parsed['host'] ?? 'localhost' ) . ( isset( $parsed['port'] ) ? ':' . $parsed['port'] : '' );
		$sim_url    = $origin . $path;
		$blog_id    = $router->resolve_blog_id_for_url( $sim_url );

		$res = $router->evaluate_routing(
			array(
				'request_url'       => $sim_url,
				'blog_id'           => $blog_id,
				'preferred_market'  => $cookie,
				'simulated_country' => $country,
				'is_simulation'     => true,
			)
		);

		\WP_CLI::log( wp_json_encode( $res, JSON_PRETTY_PRINT ) );
	}

	/**
	 * Download and install the latest MaxMind GeoLite2-Country.mmdb database.
	 *
	 * ## EXAMPLES
	 *
	 *     wp grr maxmind-update
	 *
	 * @subcommand maxmind-update
	 * @when after_wp_load
	 */
	public function maxmind_update(): void {
		$res = $this->plugin->update_maxmind_database( true );
		if ( ! empty( $res['success'] ) ) {
			\WP_CLI::success( $res['message'] . ( ! empty( $res['path'] ) ? ' (' . $res['path'] . ')' : '' ) );
		} else {
			\WP_CLI::error( $res['message'] );
		}
	}

	/**
	 * Sync Cloudflare edge IPv4/IPv6 CIDR ranges from Cloudflare API.
	 *
	 * ## EXAMPLES
	 *
	 *     wp grr sync-cloudflare
	 *
	 * @subcommand sync-cloudflare
	 * @when after_wp_load
	 */
	public function sync_cloudflare(): void {
		$res = Cloudflare_Provider::sync_cloudflare_ips();
		if ( ! empty( $res['success'] ) ) {
			\WP_CLI::success( $res['message'] );
		} else {
			\WP_CLI::error( $res['message'] );
		}
	}
}
