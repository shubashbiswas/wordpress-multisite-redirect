<?php
declare(strict_types=1);

use GRR\Country_Detector;
use GRR\Diagnostics;
use GRR\Logger;
use GRR\Market_Registry;
use GRR\Market_Switcher;
use GRR\Preference_Manager;
use GRR\Router;
use GRR\SEO_Manager;
use GRR\Settings;
use GRR\WooCommerce_Compat;
use PHPUnit\Framework\TestCase;

class SEOWooCommerceSecurityTest extends TestCase {

	protected function setUp(): void {
		\GRR_Test_State::reset();
		$options                                   = Market_Registry::get_default_options();
		$options['enable_hreflang']                = 1;
		$options['site_global']                    = 1;
		$options['markets']['bd']['blog_id']       = 2;
		$options['markets']['uk']['blog_id']       = 3;
		$options['markets']['us']['blog_id']       = 4;
		$options['markets']['eu']['blog_id']       = 5;
		$options['markets']['eu']['active']        = false; // disabled market must not emit hreflang
		\GRR_Test_State::$site_options['grr_options'] = $options;
	}

	public function test_hreflang_only_outputs_active_valid_markets_and_strips_query_params(): void {
		$registry = new Market_Registry();
		$seo      = new SEO_Manager( $registry, new WooCommerce_Compat() );

		$links = $seo->get_hreflang_links( '/uk/product/linen-shirt/?utm_campaign=spring' );

		$this->assertSame( 'https://www.example.com/product/linen-shirt/', $links['x-default'] );
		$this->assertSame( 'https://www.example.com/bd/product/linen-shirt/', $links['bn-BD'] );
		$this->assertSame( 'https://www.example.com/uk/product/linen-shirt/', $links['en-GB'] );
		$this->assertSame( 'https://www.example.com/us/product/linen-shirt/', $links['en-US'] );
		$this->assertArrayNotHasKey( 'en-150', $links );
	}

	public function test_open_redirect_prevention_blocks_external_hosts_and_wrong_subdirectories(): void {
		$registry = new Market_Registry();
		$switcher = new Market_Switcher( $registry, new Preference_Manager( $registry ), new Logger() );

		$uk_home = 'https://www.example.com/uk/';
		$this->assertSame( $uk_home, $switcher->validate_safe_destination( 'https://evil.com/phish', $uk_home ) );
		$this->assertSame( $uk_home, $switcher->validate_safe_destination( '//evil.com/phish', $uk_home ) );
		$this->assertSame( $uk_home, $switcher->validate_safe_destination( 'javascript:alert(1)', $uk_home ) );
		$this->assertSame( $uk_home, $switcher->validate_safe_destination( 'https://www.example.com/bd/cart/', $uk_home ) );
		$this->assertSame(
			'https://www.example.com/uk/shop/?orderby=price',
			$switcher->validate_safe_destination( 'https://www.example.com/uk/shop/?orderby=price&grr_action=switch_market', $uk_home )
		);
	}

	public function test_logger_redacts_ipv4_and_ipv6_addresses(): void {
		$logger = new Logger();
		$clean  = $logger->sanitize_log_message( 'Visitor 203.0.113.42 and 2001:db8:85a3::8a2e:370:7334 routed' );
		$this->assertStringNotContainsString( '203.0.113.42', $clean );
		$this->assertStringNotContainsString( '2001:db8:85a3', $clean );
		$this->assertStringContainsString( '[REDACTED_IP]', $clean );
	}

	public function test_woocommerce_hpos_compatibility_declared(): void {
		$woo = new WooCommerce_Compat();
		$woo->declare_hpos_compatibility();

		$this->assertArrayHasKey( 'custom_order_tables', \GRR_Test_State::$hpos_declared );
		$this->assertTrue( \GRR_Test_State::$hpos_declared['custom_order_tables']['compatible'] );
	}

	public function test_crawler_dns_verification_rejects_spoofed_user_agent(): void {
		\GRR_Test_State::$site_options['grr_options']['verify_crawler_dns'] = 1;
		$seo = new SEO_Manager( new Market_Registry(), new WooCommerce_Compat() );

		// 127.0.0.1 does not reverse-resolve to *.googlebot.com -> spoofed Googlebot UA rejected!
		$this->assertFalse( $seo->is_search_crawler( 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', '127.0.0.1' ) );
	}

	public function test_logger_preserves_timestamps_while_redacting_ipv6_loopback(): void {
		$logger = new Logger();
		$clean  = $logger->sanitize_log_message( '[2026-12-06 19:19:04 UTC] Client ::1 and 2001:db8::1 connected at 12:34:56' );
		$this->assertStringContainsString( '19:19:04', $clean );
		$this->assertStringContainsString( '12:34:56', $clean );
		$this->assertStringNotContainsString( '::1', $clean );
		$this->assertStringNotContainsString( '2001:db8::1', $clean );
	}

	public function test_hreflang_scope_homepage_only_and_verified_modes(): void {
		\GRR_Test_State::$site_options['grr_options']['hreflang_scope'] = 'homepage_only';
		$registry = new Market_Registry();
		$seo      = new SEO_Manager( $registry, new WooCommerce_Compat() );

		$this->assertEmpty( $seo->get_hreflang_links( '/uk/product/linen-shirt/' ) );
		$this->assertNotEmpty( $seo->get_hreflang_links( '/uk/' ) );

		// Verified mode respects grr_hreflang_target_exists filter per blog ID.
		\GRR_Test_State::$site_options['grr_options']['hreflang_scope'] = 'verified';
		$registry->flush_cache();
		add_filter(
			'grr_hreflang_target_exists',
			static fn( bool $exists, int $blog_id ): bool => ( 2 !== $blog_id )
		);

		$verified = $seo->get_hreflang_links( '/uk/product/uk-only-item/' );
		$this->assertArrayHasKey( 'en-GB', $verified );
		$this->assertArrayNotHasKey( 'bn-BD', $verified );
	}

	public function test_crawler_fcrdns_uses_trusted_client_ip_and_supports_ipv6(): void {
		\GRR_Test_State::$site_options['grr_options']['verify_crawler_dns'] = 1;
		\GRR_Test_State::$site_options['grr_options']['trust_cloudflare_ips'] = 1;
		$_SERVER['REMOTE_ADDR']           = '104.16.0.10'; // Cloudflare edge IP
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '2001:4860:4801:10::1';

		$registry = new Market_Registry();
		$detector = new Country_Detector( new Logger(), $registry );

		$seo = new class( $registry, new WooCommerce_Compat(), $detector ) extends SEO_Manager {
			public string $last_checked_ip = '';
			protected function lookup_reverse_dns( string $ip ) {
				$this->last_checked_ip = $ip;
				return 'crawl-2001-4860-4801-10--1.googlebot.com';
			}
			protected function resolve_hostname_ips( string $hostname ): array {
				// Non-canonical IPv6 formatting to verify binary inet_pton() equality.
				return array( '2001:4860:4801:0010:0000:0000:0000:0001' );
			}
		};

		$this->assertTrue( $seo->is_search_crawler( 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' ) );
		$this->assertSame( '2001:4860:4801:10::1', $seo->last_checked_ip );
	}

	public function test_htaccess_generator_and_settings_import_preserve_secret_license_key(): void {
		\GRR_Test_State::$site_options['grr_options']['maxmind_license_key'] = 'secret_key_123';
		$registry = new Market_Registry();
		$logger   = new Logger();
		$woo      = new WooCommerce_Compat();
		$detector = new Country_Detector( $logger, $registry );
		$seo      = new SEO_Manager( $registry, $woo, $detector );
		$prefs    = new Preference_Manager( $registry );
		$router   = new Router( $detector, $logger, $registry, $prefs, $seo, $woo );

		$diag  = new Diagnostics( $detector, $router, $registry, $prefs );
		$rules = $diag->generate_htaccess_rules();
		$this->assertStringContainsString( 'preferred_market=bd', $rules );
		$this->assertStringContainsString( 'RewriteRule ^$ /uk/', $rules );
		$this->assertStringNotContainsString( 'RewriteRule ^$ /eu/', $rules ); // eu is disabled in setUp()

		$settings = new Settings( $registry );
		$import   = $settings->apply_imported_options(
			array(
				'enabled'             => 1,
				'hreflang_scope'      => 'verified',
				'maxmind_license_key' => 'attacker_override',
			)
		);
		$this->assertTrue( $import['success'] );
		$updated = $registry->get_options();
		$this->assertSame( 1, $updated['enabled'] );
		$this->assertSame( 'verified', $updated['hreflang_scope'] );
		$this->assertSame( 'secret_key_123', $updated['maxmind_license_key'] );
	}
}
