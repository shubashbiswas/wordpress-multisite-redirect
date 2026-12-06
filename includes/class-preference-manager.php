<?php
namespace GRR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Preference_Manager
 * Manages the explicit visitor market preference cookie (`preferred_market`).
 */
class Preference_Manager {

	/**
	 * Cookie name for explicit visitor market preference.
	 */
	public const COOKIE_NAME = 'preferred_market';

	/**
	 * Default cookie lifetime in seconds (1 year).
	 */
	public const DEFAULT_TTL_SECONDS = 31536000;

	/**
	 * Market registry instance.
	 *
	 * @var Market_Registry
	 */
	private Market_Registry $registry;

	/**
	 * Constructor.
	 *
	 * @param Market_Registry $registry Central market registry.
	 */
	public function __construct( Market_Registry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * Check whether market preference cookies are enabled in network settings.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		$options = $this->registry->get_options();
		return ! isset( $options['enable_preference_cookie'] ) || ! empty( $options['enable_preference_cookie'] );
	}

	/**
	 * Calculate configured cookie lifetime in seconds.
	 *
	 * @return int 0 for session cookie, >0 for persistent TTL in seconds.
	 */
	public function get_ttl_seconds(): int {
		$options = $this->registry->get_options();
		if ( isset( $options['preference_cookie_ttl_days'] ) ) {
			$days = max( 0, (int) $options['preference_cookie_ttl_days'] );
			return $days > 0 ? $days * DAY_IN_SECONDS : 0;
		}

		return self::DEFAULT_TTL_SECONDS;
	}

	/**
	 * Get the raw `preferred_market` cookie value if present.
	 *
	 * @return string|null
	 */
	public function get_raw_cookie(): ?string {
		if ( empty( $_COOKIE[ self::COOKIE_NAME ] ) || ! is_string( $_COOKIE[ self::COOKIE_NAME ] ) ) {
			return null;
		}
		return sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE_NAME ] ) );
	}

	/**
	 * Retrieve and validate the saved visitor market preference.
	 * Returns 'global', a valid active market code (e.g. 'bd', 'uk', 'us', 'eu'), or null if absent/invalid/disabled.
	 *
	 * @param string|null $override_value Optional simulated cookie value for diagnostics/testing.
	 * @return string|null
	 */
	public function get_preferred_market( ?string $override_value = null ): ?string {
		if ( ! $this->is_enabled() ) {
			return null;
		}

		$raw = null !== $override_value ? $override_value : $this->get_raw_cookie();
		if ( null === $raw || '' === $raw ) {
			return null;
		}

		$code = $this->registry->sanitize_market_code( $raw );
		if ( '' === $code ) {
			return null;
		}

		if ( 'global' === $code ) {
			$global_id = $this->registry->get_global_blog_id();
			return $this->registry->is_valid_blog( $global_id ) ? 'global' : null;
		}

		$market = $this->registry->get_active_market( $code );
		if ( null === $market ) {
			return null;
		}

		return $market['code'];
	}

	/**
	 * Persist an explicit visitor market selection in the `preferred_market` cookie.
	 * Never call this automatically from GeoIP detection.
	 *
	 * @param string $market_code Validated market code or 'global'.
	 * @return bool True if valid and set/updated, false if invalid or disabled.
	 */
	public function set_preferred_market( string $market_code ): bool {
		if ( ! $this->is_enabled() ) {
			return false;
		}

		$code = $this->registry->sanitize_market_code( $market_code );
		if ( '' === $code ) {
			return false;
		}

		if ( 'global' === $code ) {
			if ( ! $this->registry->is_valid_blog( $this->registry->get_global_blog_id() ) ) {
				return false;
			}
		} elseif ( null === $this->registry->get_active_market( $code ) ) {
			return false;
		}

		$ttl     = $this->get_ttl_seconds();
		$expires = $ttl > 0 ? time() + $ttl : 0;

		$_COOKIE[ self::COOKIE_NAME ] = $code;

		return $this->dispatch_cookie( self::COOKIE_NAME, $code, $expires );
	}

	/**
	 * Clear the visitor's saved `preferred_market` cookie so routing returns to GeoIP detection.
	 *
	 * @return bool
	 */
	public function clear_preferred_market(): bool {
		unset( $_COOKIE[ self::COOKIE_NAME ] );
		return $this->dispatch_cookie( self::COOKIE_NAME, '', time() - 3600 );
	}

	/**
	 * Build standard secure cookie attributes for single-domain subdirectory Multisite.
	 *
	 * @param int $expires Unix timestamp or 0 for session cookie.
	 * @return array
	 */
	public function build_cookie_options( int $expires ): array {
		return array(
			'expires'  => $expires,
			'path'     => '/',
			'secure'   => function_exists( 'is_ssl' ) ? is_ssl() : false,
			'httponly' => true,
			'samesite' => 'Lax',
		);
	}

	/**
	 * Send cookie via PHP setcookie() when headers have not yet been sent.
	 *
	 * @param string $name    Cookie name.
	 * @param string $value   Cookie value.
	 * @param int    $expires Expiry timestamp.
	 * @return bool
	 */
	protected function dispatch_cookie( string $name, string $value, int $expires ): bool {
		if ( headers_sent() ) {
			return false;
		}

		return setcookie( $name, $value, $this->build_cookie_options( $expires ) );
	}
}
