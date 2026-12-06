<?php
namespace GRR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Market_Registry
 * Central single source of truth for regional markets, Multisite blog validation, and option caching.
 */
class Market_Registry {

	/**
	 * Option name in sitemeta.
	 */
	public const OPTION_NAME = 'grr_options';

	/**
	 * Object cache group.
	 */
	public const CACHE_GROUP = 'grr_registry';

	/**
	 * Memoized options array for the current request.
	 *
	 * @var array|null
	 */
	private ?array $options_cache = null;

	/**
	 * Memoized markets keyed by lowercase code.
	 *
	 * @var array|null
	 */
	private ?array $markets_cache = null;

	/**
	 * Memoized blog validity checks.
	 *
	 * @var array<int, bool>
	 */
	private array $blog_validity_cache = array();

	/**
	 * Memoized site home URLs.
	 *
	 * @var array<int, string>
	 */
	private array $site_url_cache = array();

	/**
	 * Default EU-27 ISO 3166-1 alpha-2 country codes.
	 * Excludes non-EU European countries such as GB, CH, NO, IS, LI, UA, etc.
	 *
	 * @return string[]
	 */
	public static function get_default_eu_countries(): array {
		return array(
			'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI',
			'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU',
			'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE',
		);
	}

	/**
	 * Default initial market definitions.
	 *
	 * @return array<string, array>
	 */
	public static function get_default_markets(): array {
		return array(
			'bd' => array(
				'code'        => 'bd',
				'name'        => 'Bangladesh',
				'store_label' => 'Bangladesh Store',
				'meta'        => 'Local Delivery • BDT (৳) • বাংলা',
				'flag'        => '🇧🇩',
				'countries'   => array( 'BD' ),
				'blog_id'     => 0,
				'path'        => '/bd/',
				'hreflang'    => 'bn-BD',
				'active'      => true,
			),
			'uk' => array(
				'code'        => 'uk',
				'name'        => 'United Kingdom',
				'store_label' => 'United Kingdom Store',
				'meta'        => 'Local Delivery • GBP (£) • English',
				'flag'        => '🇬🇧',
				'countries'   => array( 'GB' ),
				'blog_id'     => 0,
				'path'        => '/uk/',
				'hreflang'    => 'en-GB',
				'active'      => true,
			),
			'us' => array(
				'code'        => 'us',
				'name'        => 'United States',
				'store_label' => 'United States Store',
				'meta'        => 'Local Delivery • USD ($) • English',
				'flag'        => '🇺🇸',
				'countries'   => array( 'US' ),
				'blog_id'     => 0,
				'path'        => '/us/',
				'hreflang'    => 'en-US',
				'active'      => true,
			),
			'eu' => array(
				'code'        => 'eu',
				'name'        => 'European Union',
				'store_label' => 'European Union Store',
				'meta'        => 'EU Shipping • EUR (€)',
				'flag'        => '🇪🇺',
				'countries'   => self::get_default_eu_countries(),
				'blog_id'     => 0,
				'path'        => '/eu/',
				'hreflang'    => 'en-150',
				'active'      => true,
			),
		);
	}

	/**
	 * Default options schema for new installations.
	 *
	 * @return array
	 */
	public static function get_default_options(): array {
		return array(
			'schema_version'             => 2,
			'enabled'                    => 0,
			'routing_mode'               => 'immediate',
			'redirect_status'            => 302,
			'default_market'             => 'global',
			'site_global'                => function_exists( 'get_main_site_id' ) ? (int) get_main_site_id() : 1,
			'markets'                    => self::get_default_markets(),
			'allow_duplicate_countries'  => 0,
			'enable_preference_cookie'   => 1,
			'preference_cookie_ttl_days' => 365,
			'cookie_persistence'         => '365d',
			'primary_provider'           => 'hostinger',
			'fallback_providers'         => array( 'cloudflare', 'maxmind', 'custom' ),
			'country_source_hostinger'   => 1,
			'country_source_cf'          => 0,
			'trust_cloudflare_ips'       => 0,
			'country_source_header'      => 0,
			'country_custom_header_name' => 'HTTP_X_GEOIP_COUNTRY',
			'trusted_proxies'            => '',
			'maxmind_db_path'            => '',
			'maxmind_account_id'         => '',
			'maxmind_license_key'        => '',
			'skip_logged_in_admins'      => 1,
			'skip_logged_in_users'       => 0,
			'skip_bots'                  => 1,
			'verify_crawler_dns'         => 0,
			'skip_rest'                  => 1,
			'skip_ajax'                  => 1,
			'skip_cron'                  => 1,
			'skip_admin_urls'            => 1,
			'skip_xmlrpc'                => 1,
			'skip_feeds'                 => 1,
			'skip_sitemaps'              => 1,
			'skip_previews'              => 1,
			'enable_hreflang'            => 1,
			'hreflang_scope'             => 'all',
			'enable_edge_headers'        => 1,
			'enable_admin_bar'           => 1,
			'enable_frontend_switcher'   => 1,
			'prompt_style'               => 'card',
			'prompt_delay'               => 1.5,
			'prompt_auto_hide'           => 7,
			'prompt_dismiss_days'        => 7,
			'auto_redirect_countdown'    => 0,
			'debug_mode'                 => 0,
			'log_retention_days'         => 14,
			'delete_data_on_uninstall'   => 0,
		);
	}

	/**
	 * Flush request caches.
	 */
	public function flush_cache(): void {
		$this->options_cache       = null;
		$this->markets_cache       = null;
		$this->blog_validity_cache = array();
		$this->site_url_cache      = array();
	}

	/**
	 * Retrieve centralized plugin options with v1-to-v2 migration in memory.
	 *
	 * @return array
	 */
	public function get_options(): array {
		if ( null !== $this->options_cache ) {
			return $this->options_cache;
		}

		$raw = get_site_option( self::OPTION_NAME, array() );
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		$options = $this->migrate_legacy_options( $raw );
		$this->options_cache = $options;

		return $this->options_cache;
	}

	/**
	 * Migrate legacy v1 options to the v2 central registry schema without losing user settings.
	 *
	 * @param array $raw Stored options.
	 * @return array
	 */
	public function migrate_legacy_options( array $raw ): array {
		$defaults = self::get_default_options();

		// If legacy options exist without 'markets', preserve legacy settings and migrate sites.
		if ( ! isset( $raw['markets'] ) || ! is_array( $raw['markets'] ) ) {
			$markets = self::get_default_markets();

			if ( ! empty( $raw['site_bd'] ) ) {
				$markets['bd']['blog_id'] = (int) $raw['site_bd'];
			}

			// Preserve India store if configured in v1.x.
			if ( ! empty( $raw['site_in'] ) ) {
				$markets['in'] = array(
					'code'        => 'in',
					'name'        => 'India',
					'store_label' => 'India Store',
					'meta'        => 'Local Delivery • INR (₹) • English',
					'flag'        => '🇮🇳',
					'countries'   => array( 'IN' ),
					'blog_id'     => (int) $raw['site_in'],
					'path'        => '/in/',
					'hreflang'    => 'hi-IN',
					'active'      => true,
				);
			}

			$raw['markets'] = $markets;

			// Map legacy cookie_persistence to preference_cookie_ttl_days if not set.
			if ( ! isset( $raw['preference_cookie_ttl_days'] ) && isset( $raw['cookie_persistence'] ) ) {
				$raw['preference_cookie_ttl_days'] = match ( $raw['cookie_persistence'] ) {
					'24h'      => 1,
					'7d'       => 7,
					'30d'      => 30,
					'session'  => 0,
					'disabled' => 365,
					default    => 365,
				};
			}

			// Map legacy Cloudflare setting if present on upgrade.
			if ( ! isset( $raw['primary_provider'] ) && ! empty( $raw['country_source_cf'] ) ) {
				$raw['primary_provider'] = 'hostinger';
			}
		}

		$merged = array_merge( $defaults, $raw );

		// Ensure fallback_providers is always a clean array of strings.
		if ( ! is_array( $merged['fallback_providers'] ) ) {
			$merged['fallback_providers'] = $defaults['fallback_providers'];
		}

		// Ensure site_global has a fallback.
		if ( empty( $merged['site_global'] ) ) {
			$merged['site_global'] = function_exists( 'get_main_site_id' ) ? (int) get_main_site_id() : 1;
		} else {
			$merged['site_global'] = (int) $merged['site_global'];
		}

		return $merged;
	}

	/**
	 * Persist migrated options if v1 options are upgraded during activation or admin save.
	 */
	public function persist_migration_if_needed(): void {
		$raw = get_site_option( self::OPTION_NAME, false );
		if ( false === $raw ) {
			update_site_option( self::OPTION_NAME, self::get_default_options() );
			$this->flush_cache();
			return;
		}

		if ( is_array( $raw ) && ( ! isset( $raw['schema_version'] ) || (int) $raw['schema_version'] < 2 ) ) {
			$migrated                   = $this->migrate_legacy_options( $raw );
			$migrated['schema_version'] = 2;
			update_site_option( self::OPTION_NAME, $migrated );
			$this->flush_cache();
		}
	}

	/**
	 * Return global / default Multisite blog ID.
	 *
	 * @return int
	 */
	public function get_global_blog_id(): int {
		$options = $this->get_options();
		return (int) ( $options['site_global'] ?? 1 );
	}

	/**
	 * Return global store home URL.
	 *
	 * @return string
	 */
	public function get_global_url(): string {
		$blog_id = $this->get_global_blog_id();
		return $this->get_site_home_url( $blog_id );
	}

	/**
	 * Return all normalized market entries keyed by lowercase market code.
	 *
	 * @return array<string, array>
	 */
	public function get_all_markets(): array {
		if ( null !== $this->markets_cache ) {
			return $this->markets_cache;
		}

		$options     = $this->get_options();
		$raw_markets = $options['markets'] ?? array();
		$normalized  = array();

		if ( is_array( $raw_markets ) ) {
			foreach ( $raw_markets as $key => $market ) {
				if ( ! is_array( $market ) ) {
					continue;
				}
				$entry = $this->normalize_market_entry( $market, is_string( $key ) ? $key : '' );
				if ( '' !== $entry['code'] ) {
					$normalized[ $entry['code'] ] = $entry;
				}
			}
		}

		$this->markets_cache = $normalized;
		return $this->markets_cache;
	}

	/**
	 * Return active markets whose Multisite blog ID exists and is active.
	 *
	 * @return array<string, array>
	 */
	public function get_active_markets(): array {
		$active = array();
		foreach ( $this->get_all_markets() as $code => $market ) {
			if ( empty( $market['active'] ) ) {
				continue;
			}
			$blog_id = (int) ( $market['blog_id'] ?? 0 );
			if ( ! $this->is_valid_blog( $blog_id ) ) {
				continue;
			}
			$active[ $code ] = $market;
		}

		return apply_filters( 'grr_active_markets', $active );
	}

	/**
	 * Get a market entry by code (regardless of active/blog status).
	 *
	 * @param string $code Market code (e.g. 'bd', 'uk', 'us', 'eu').
	 * @return array|null
	 */
	public function get_market( string $code ): ?array {
		$code    = $this->sanitize_market_code( $code );
		$markets = $this->get_all_markets();
		return $markets[ $code ] ?? null;
	}

	/**
	 * Get an active market entry with a validated active blog ID.
	 *
	 * @param string $code Market code.
	 * @return array|null
	 */
	public function get_active_market( string $code ): ?array {
		$code   = $this->sanitize_market_code( $code );
		$active = $this->get_active_markets();
		return $active[ $code ] ?? null;
	}

	/**
	 * Find the active market matching a 2-letter ISO country code.
	 *
	 * @param string $country_code 2-letter ISO country code.
	 * @return array|null
	 */
	public function get_market_by_country( string $country_code ): ?array {
		$country_code = strtoupper( trim( $country_code ) );
		if ( ! preg_match( '/^[A-Z]{2}$/', $country_code ) ) {
			return null;
		}

		foreach ( $this->get_active_markets() as $market ) {
			if ( in_array( $country_code, $market['countries'], true ) ) {
				return $market;
			}
		}

		return null;
	}

	/**
	 * Find a market matching a Multisite blog ID.
	 *
	 * @param int $blog_id Blog ID.
	 * @return array|null
	 */
	public function get_market_by_blog_id( int $blog_id ): ?array {
		if ( $blog_id <= 0 ) {
			return null;
		}

		foreach ( $this->get_all_markets() as $market ) {
			if ( (int) $market['blog_id'] === $blog_id ) {
				return $market;
			}
		}

		return null;
	}

	/**
	 * Get the canonical home URL for a given market code.
	 *
	 * @param string $code Market code or 'global'.
	 * @return string
	 */
	public function get_market_home_url( string $code ): string {
		$code = $this->sanitize_market_code( $code );
		if ( 'global' === $code ) {
			return $this->get_global_url();
		}

		$market = $this->get_active_market( $code );
		if ( null === $market ) {
			return '';
		}

		return $this->get_site_home_url( (int) $market['blog_id'] );
	}

	/**
	 * Get the home URL (with trailing slash) for a Multisite blog ID.
	 *
	 * @param int $blog_id Multisite blog ID.
	 * @return string
	 */
	public function get_site_home_url( int $blog_id ): string {
		if ( $blog_id <= 0 ) {
			return '';
		}

		if ( isset( $this->site_url_cache[ $blog_id ] ) ) {
			return $this->site_url_cache[ $blog_id ];
		}

		$url = '';
		if ( function_exists( 'get_home_url' ) ) {
			$url = (string) get_home_url( $blog_id, '/' );
		} elseif ( function_exists( 'get_site_url' ) ) {
			$url = (string) get_site_url( $blog_id, '/' );
		}

		if ( '' !== $url ) {
			$url = rtrim( $url, '/' ) . '/';
		}

		$this->site_url_cache[ $blog_id ] = $url;
		return $url;
	}

	/**
	 * Validate that a Multisite blog ID exists and is active (not deleted/archived/spam).
	 *
	 * @param int $blog_id Multisite blog ID.
	 * @return bool
	 */
	public function is_valid_blog( int $blog_id ): bool {
		if ( $blog_id <= 0 ) {
			return false;
		}

		if ( isset( $this->blog_validity_cache[ $blog_id ] ) ) {
			return $this->blog_validity_cache[ $blog_id ];
		}

		$valid = false;
		if ( function_exists( 'get_site' ) ) {
			$site = get_site( $blog_id );
			if ( is_object( $site ) ) {
				$deleted  = (int) ( $site->deleted ?? 0 );
				$archived = (int) ( $site->archived ?? 0 );
				$spam     = (int) ( $site->spam ?? 0 );
				$valid    = ( 0 === $deleted && 0 === $archived && 0 === $spam );
			}
		}

		$this->blog_validity_cache[ $blog_id ] = $valid;
		return $valid;
	}

	/**
	 * Validate and normalize an array of market submissions from Network Admin.
	 *
	 * @param array $raw_markets      Submitted market rows.
	 * @param bool  $allow_duplicates Whether duplicate country codes across markets are allowed.
	 * @return array{markets: array<string, array>, errors: string[]}
	 */
	public function validate_markets_payload( array $raw_markets, bool $allow_duplicates = false ): array {
		$validated       = array();
		$errors          = array();
		$seen_countries  = array();
		$seen_blog_ids   = array();
		$global_blog_id  = $this->get_global_blog_id();

		foreach ( $raw_markets as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$entry = $this->normalize_market_entry( $row );
			$code  = $entry['code'];

			if ( '' === $code || 'global' === $code ) {
				$errors[] = __( 'Market code must be 2–16 lowercase alphanumeric characters and cannot be "global".', 'geo-regional-router' );
				continue;
			}

			if ( isset( $validated[ $code ] ) ) {
				$errors[] = sprintf(
					/* translators: %s: Market code */
					__( 'Duplicate market code detected: %s.', 'geo-regional-router' ),
					$code
				);
				continue;
			}

			if ( '' === $entry['name'] ) {
				$errors[] = sprintf(
					/* translators: %s: Market code */
					__( 'Market "%s" requires a display name.', 'geo-regional-router' ),
					$code
				);
				continue;
			}

			$blog_id = (int) $entry['blog_id'];
			if ( $blog_id > 0 ) {
				if ( ! $this->is_valid_blog( $blog_id ) ) {
					$errors[] = sprintf(
						/* translators: 1: Market name, 2: Blog ID */
						__( 'Market "%1$s" references blog ID %2$d which does not exist or is inactive.', 'geo-regional-router' ),
						$entry['name'],
						$blog_id
					);
				} elseif ( $blog_id === $global_blog_id ) {
					$errors[] = sprintf(
						/* translators: %s: Market name */
						__( 'Market "%s" cannot share the same blog ID as the Global site.', 'geo-regional-router' ),
						$entry['name']
					);
				} elseif ( isset( $seen_blog_ids[ $blog_id ] ) ) {
					$errors[] = sprintf(
						/* translators: 1: Market name, 2: Other market name */
						__( 'Market "%1$s" cannot use the same blog ID as "%2$s".', 'geo-regional-router' ),
						$entry['name'],
						$seen_blog_ids[ $blog_id ]
					);
				} else {
					$seen_blog_ids[ $blog_id ] = $entry['name'];
				}
			}

			if ( ! $allow_duplicates && ! empty( $entry['active'] ) ) {
				foreach ( $entry['countries'] as $cc ) {
					if ( isset( $seen_countries[ $cc ] ) ) {
						$errors[] = sprintf(
							/* translators: 1: Country code, 2: First market, 3: Second market */
							__( 'Country code %1$s is assigned to multiple active markets (%2$s and %3$s).', 'geo-regional-router' ),
							$cc,
							$seen_countries[ $cc ],
							$entry['name']
						);
					} else {
						$seen_countries[ $cc ] = $entry['name'];
					}
				}
			}

			$validated[ $code ] = $entry;
		}

		return array(
			'markets' => $validated,
			'errors'  => $errors,
		);
	}

	/**
	 * Normalize a single market definition array.
	 *
	 * @param array  $raw          Raw market array.
	 * @param string $fallback_key Optional fallback code key.
	 * @return array
	 */
	public function normalize_market_entry( array $raw, string $fallback_key = '' ): array {
		$code = $this->sanitize_market_code( (string) ( $raw['code'] ?? $fallback_key ) );

		$raw_countries = $raw['countries'] ?? array();
		if ( is_string( $raw_countries ) ) {
			$raw_countries = preg_split( '/[\s,;]+/', $raw_countries ) ?: array();
		}

		$countries = array();
		if ( is_array( $raw_countries ) ) {
			foreach ( $raw_countries as $cc ) {
				$cc = strtoupper( trim( (string) $cc ) );
				if ( preg_match( '/^[A-Z]{2}$/', $cc ) && ! in_array( $cc, $countries, true ) ) {
					$countries[] = $cc;
				}
			}
		}

		$blog_id = max( 0, (int) ( $raw['blog_id'] ?? 0 ) );
		$path    = trim( (string) ( $raw['path'] ?? '' ) );
		if ( ( '' === $path || '/' === $path ) && $blog_id > 0 && function_exists( 'get_site' ) ) {
			$site = get_site( $blog_id );
			if ( is_object( $site ) && ! empty( $site->path ) && '/' !== $site->path ) {
				$path = '/' . trim( (string) $site->path, '/' ) . '/';
			}
		}
		if ( ( '' === $path || '/' === $path ) && '' !== $code ) {
			$path = '/' . $code . '/';
		} elseif ( '' !== $path ) {
			$path = '/' . trim( $path, '/' ) . '/';
		}

		$hreflang = trim( (string) ( $raw['hreflang'] ?? '' ) );
		if ( '' !== $hreflang ) {
			$hreflang = preg_replace( '/[^a-zA-Z0-9\-]/', '', $hreflang ) ?: '';
		}

		$name = sanitize_text_field( (string) ( $raw['name'] ?? '' ) );
		$label = sanitize_text_field( (string) ( $raw['store_label'] ?? '' ) );
		if ( '' === $label && '' !== $name ) {
			$label = $name . ' Store';
		}

		return array(
			'code'        => $code,
			'name'        => $name,
			'store_label' => $label,
			'meta'        => sanitize_text_field( (string) ( $raw['meta'] ?? '' ) ),
			'flag'        => sanitize_text_field( (string) ( $raw['flag'] ?? '🌐' ) ),
			'countries'   => $countries,
			'blog_id'     => $blog_id,
			'path'        => $path,
			'hreflang'    => $hreflang,
			'active'      => ! empty( $raw['active'] ),
		);
	}

	/**
	 * Sanitize a market code slug.
	 *
	 * @param string $code Raw market code.
	 * @return string Lowercase alphanumeric/hyphen/underscore slug or empty string.
	 */
	public function sanitize_market_code( string $code ): string {
		$code = strtolower( trim( $code ) );
		if ( preg_match( '/^[a-z0-9][a-z0-9_-]{1,15}$/', $code ) ) {
			return $code;
		}
		return '';
	}
}
