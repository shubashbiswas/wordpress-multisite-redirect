<?php
/**
 * Lightweight WordPress Multisite & WooCommerce test stubs for isolated PHPUnit execution.
 */

namespace {
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'YEAR_IN_SECONDS' ) ) {
	define( 'YEAR_IN_SECONDS', 365 * 86400 );
}
if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/grr_test_wp_content' );
}
if ( ! defined( 'GRR_PLUGIN_FILE' ) ) {
	define( 'GRR_PLUGIN_FILE', dirname( __DIR__ ) . '/geo-regional-router.php' );
}
if ( ! defined( 'GRR_PLUGIN_DIR' ) ) {
	define( 'GRR_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'GRR_PLUGIN_URL' ) ) {
	define( 'GRR_PLUGIN_URL', 'https://www.example.com/wp-content/plugins/wordpress-multisite-redirect/' );
}
if ( ! defined( 'GRR_VERSION' ) ) {
	define( 'GRR_VERSION', '2.1.1' );
}

/**
 * Global mutable test state container.
 */
class GRR_Test_State {
	public static array $site_options = array();
	public static array $options      = array();
	public static array $sites        = array();
	public static array $filters      = array();
	public static array $actions      = array();
	public static array $cache        = array();
	public static array $wc_flags     = array();
	public static int   $current_blog = 1;
	public static bool  $is_ssl       = true;
	public static bool  $is_admin     = false;
	public static bool  $is_user_logged_in = false;
	public static array $user_caps    = array();
	public static bool  $nonce_valid  = true;
	public static array $hpos_declared = array();

	public static function reset(): void {
		self::$site_options = array();
		self::$options      = array();
		self::$filters      = array();
		self::$actions      = array();
		self::$cache        = array();
		self::$wc_flags     = array();
		self::$current_blog = 1;
		self::$is_ssl       = true;
		self::$is_admin     = false;
		self::$is_user_logged_in = false;
		self::$user_caps    = array();
		self::$nonce_valid  = true;
		self::$hpos_declared = array();

		self::$sites = array(
			1 => (object) array( 'blog_id' => 1, 'domain' => 'www.example.com', 'path' => '/', 'deleted' => 0, 'archived' => 0, 'spam' => 0 ),
			2 => (object) array( 'blog_id' => 2, 'domain' => 'www.example.com', 'path' => '/bd/', 'deleted' => 0, 'archived' => 0, 'spam' => 0 ),
			3 => (object) array( 'blog_id' => 3, 'domain' => 'www.example.com', 'path' => '/uk/', 'deleted' => 0, 'archived' => 0, 'spam' => 0 ),
			4 => (object) array( 'blog_id' => 4, 'domain' => 'www.example.com', 'path' => '/us/', 'deleted' => 0, 'archived' => 0, 'spam' => 0 ),
			5 => (object) array( 'blog_id' => 5, 'domain' => 'www.example.com', 'path' => '/eu/', 'deleted' => 0, 'archived' => 0, 'spam' => 0 ),
		);
	}
}

GRR_Test_State::reset();

function is_multisite(): bool { return true; }
function get_main_site_id(): int { return 1; }
function get_current_blog_id(): int { return GRR_Test_State::$current_blog; }
function switch_to_blog( int $blog_id ): bool { GRR_Test_State::$current_blog = $blog_id; return true; }
function restore_current_blog(): bool { GRR_Test_State::$current_blog = 1; return true; }
function is_ssl(): bool { return GRR_Test_State::$is_ssl; }
function is_admin(): bool { return GRR_Test_State::$is_admin; }
function is_user_logged_in(): bool { return GRR_Test_State::$is_user_logged_in; }
function current_user_can( string $cap ): bool { return ! empty( GRR_Test_State::$user_caps[ $cap ] ); }
function wp_doing_ajax(): bool { return false; }
function wp_doing_cron(): bool { return false; }
function is_feed(): bool { return false; }
function is_sitemap(): bool { return false; }
function is_preview(): bool { return false; }
function is_404(): bool { return false; }
function is_search(): bool { return false; }
function is_cart(): bool { return ! empty( GRR_Test_State::$wc_flags['is_cart'] ); }
function is_checkout(): bool { return ! empty( GRR_Test_State::$wc_flags['is_checkout'] ); }
function is_checkout_pay_page(): bool { return ! empty( GRR_Test_State::$wc_flags['is_checkout_pay_page'] ); }
function is_order_received_page(): bool { return ! empty( GRR_Test_State::$wc_flags['is_order_received_page'] ); }
function is_account_page(): bool { return ! empty( GRR_Test_State::$wc_flags['is_account_page'] ); }
function is_wc_endpoint_url(): bool { return ! empty( GRR_Test_State::$wc_flags['is_wc_endpoint_url'] ); }

function get_site( int $blog_id ) {
	return GRR_Test_State::$sites[ $blog_id ] ?? null;
}

function get_sites( array $args = array() ): array {
	return array_values( GRR_Test_State::$sites );
}

function get_home_url( ?int $blog_id = null, string $path = '/' ): string {
	$id   = $blog_id ?: get_current_blog_id();
	$site = get_site( $id );
	if ( ! $site ) {
		return '';
	}
	$scheme = GRR_Test_State::$is_ssl ? 'https' : 'http';
	$base   = $scheme . '://' . $site->domain . rtrim( $site->path, '/' );
	return $base . '/' . ltrim( $path, '/' );
}

function get_site_url( ?int $blog_id = null, string $path = '' ): string {
	return get_home_url( $blog_id, $path );
}

function home_url( string $path = '/' ): string {
	return get_home_url( get_current_blog_id(), $path );
}

function get_site_option( string $key, $default = false ) {
	return array_key_exists( $key, GRR_Test_State::$site_options ) ? GRR_Test_State::$site_options[ $key ] : $default;
}

function update_site_option( string $key, $value ): bool {
	GRR_Test_State::$site_options[ $key ] = $value;
	return true;
}

function delete_site_option( string $key ): bool {
	unset( GRR_Test_State::$site_options[ $key ] );
	return true;
}

function get_option( string $key, $default = false ) {
	return array_key_exists( $key, GRR_Test_State::$options ) ? GRR_Test_State::$options[ $key ] : $default;
}

function wp_cache_get( string $key, string $group = '' ) {
	return GRR_Test_State::$cache[ $group ][ $key ] ?? false;
}

function wp_cache_set( string $key, $data, string $group = '', int $expire = 0 ): bool {
	GRR_Test_State::$cache[ $group ][ $key ] = $data;
	return true;
}

function wp_cache_delete( string $key, string $group = '' ): bool {
	unset( GRR_Test_State::$cache[ $group ][ $key ] );
	return true;
}

function add_filter( string $tag, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	GRR_Test_State::$filters[ $tag ][ $priority ][] = $callback;
	return true;
}

function add_action( string $tag, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	return add_filter( $tag, $callback, $priority, $accepted_args );
}

function has_filter( string $tag ): bool {
	return ! empty( GRR_Test_State::$filters[ $tag ] );
}

function apply_filters( string $tag, $value, ...$args ) {
	if ( empty( GRR_Test_State::$filters[ $tag ] ) ) {
		return $value;
	}
	ksort( GRR_Test_State::$filters[ $tag ] );
	foreach ( GRR_Test_State::$filters[ $tag ] as $callbacks ) {
		foreach ( $callbacks as $cb ) {
			$value = $cb( $value, ...$args );
		}
	}
	return $value;
}

function sanitize_text_field( $str ): string {
	return trim( strip_tags( (string) $str ) );
}

function sanitize_key( $key ): string {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function wp_unslash( $value ) {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function wp_parse_url( string $url, int $component = -1 ) {
	return parse_url( $url, $component );
}

function add_query_arg( $args, string $url = '' ): string {
	$parsed = parse_url( $url );
	$query  = array();
	if ( ! empty( $parsed['query'] ) ) {
		parse_str( $parsed['query'], $query );
	}
	$query = array_merge( $query, $args );
	$base  = strtok( $url, '?' );
	return $base . ( ! empty( $query ) ? '?' . http_build_query( $query ) : '' );
}

function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_url( string $url ): string { return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ); }
function esc_url_raw( string $url ): string { return filter_var( $url, FILTER_SANITIZE_URL ) ?: ''; }
function __( string $text, string $domain = '' ): string { return $text; }
function esc_html__( string $text, string $domain = '' ): string { return esc_html( $text ); }
function esc_attr__( string $text, string $domain = '' ): string { return esc_attr( $text ); }
function esc_html_e( string $text, string $domain = '' ): void { echo esc_html( $text ); }
function esc_attr_e( string $text, string $domain = '' ): void { echo esc_attr( $text ); }

function wp_create_nonce( string $action = '-1' ): string {
	return 'nonce_' . md5( $action );
}

function wp_verify_nonce( string $nonce, string $action = '-1' ) {
	if ( ! GRR_Test_State::$nonce_valid ) {
		return false;
	}
	return $nonce === wp_create_nonce( $action ) ? 1 : false;
}

function wp_upload_dir(): array {
	$dir = WP_CONTENT_DIR . '/uploads';
	if ( ! is_dir( $dir ) ) {
		@mkdir( $dir, 0777, true );
	}
	return array( 'basedir' => $dir, 'baseurl' => 'https://www.example.com/wp-content/uploads' );
}

function wp_mkdir_p( string $target ): bool {
	return is_dir( $target ) || @mkdir( $target, 0777, true );
}

function trailingslashit( string $value ): string {
	return rtrim( $value, '/\\' ) . '/';
}

function current_time( string $type ): string {
	return gmdate( 'Y-m-d H:i:s' );
}

function add_shortcode( string $tag, callable $callback ): void {}
function shortcode_atts( array $pairs, array $atts, string $shortcode = '' ): array {
	$out = array();
	foreach ( $pairs as $name => $default ) {
		$out[ $name ] = array_key_exists( $name, $atts ) ? $atts[ $name ] : $default;
	}
	return $out;
}
function selected( $selected, $current = true, bool $display = true ): string {
	$res = ( (string) $selected === (string) $current ) ? ' selected="selected"' : '';
	if ( $display ) { echo $res; }
	return $res;
}
function checked( $checked, $current = true, bool $display = true ): string {
	$res = ( (string) $checked === (string) $current ) ? ' checked="checked"' : '';
	if ( $display ) { echo $res; }
	return $res;
}
class WP_Error {
	private string $message;
	public function __construct( string $code = '', string $message = '' ) { $this->message = $message; }
	public function get_error_message(): string { return $this->message; }
}
function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }
function wp_remote_retrieve_response_code( $response ): int {
	return is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : 0;
}
function wp_remote_retrieve_header( $response, string $header ): string {
	if ( ! is_array( $response ) || empty( $response['headers'] ) || ! is_array( $response['headers'] ) ) {
		return '';
	}
	$lower = strtolower( $header );
	foreach ( $response['headers'] as $k => $v ) {
		if ( strtolower( (string) $k ) === $lower ) {
			return (string) $v;
		}
	}
	return '';
}
class WP_Widget {
	public function __construct( $id_base = '', $name = '', $widget_options = array() ) {}
}
}

namespace Automattic\WooCommerce\Utilities {
	class FeaturesUtil {
		public static function declare_compatibility( string $feature_id, string $plugin_file, bool $positive_compatibility = true ): bool {
			\GRR_Test_State::$hpos_declared[ $feature_id ] = array(
				'plugin_file' => $plugin_file,
				'compatible'  => $positive_compatibility,
			);
			return true;
		}
	}
}
