<?php
declare(strict_types=1);

use GRR\Country_Detector;
use GRR\Logger;
use GRR\Market_Registry;
use GRR\Market_Switcher;
use GRR\Preference_Manager;
use GRR\Router;
use GRR\SEO_Manager;
use GRR\WooCommerce_Compat;
use PHPUnit\Framework\TestCase;

class RouterTest extends TestCase {

	private Market_Registry $registry;
	private Preference_Manager $preferences;
	private Router $router;
	private Market_Switcher $switcher;

	protected function setUp(): void {
		\GRR_Test_State::reset();
		unset( $_COOKIE[ Preference_Manager::COOKIE_NAME ], $_GET['wc-ajax'], $_GET['wc-api'], $_GET['add-to-cart'] );
		$_SERVER['HTTP_HOST'] = 'www.example.com';

		$options                                   = Market_Registry::get_default_options();
		$options['enabled']                        = 1;
		$options['routing_mode']                   = 'immediate';
		$options['site_global']                    = 1;
		$options['markets']['bd']['blog_id']       = 2;
		$options['markets']['uk']['blog_id']       = 3;
		$options['markets']['us']['blog_id']       = 4;
		$options['markets']['eu']['blog_id']       = 5;
		\GRR_Test_State::$site_options['grr_options'] = $options;

		$this->registry    = new Market_Registry();
		$this->preferences = new Testable_Preference_Manager( $this->registry );
		$logger            = new Logger();
		$woo               = new WooCommerce_Compat();
		$seo               = new SEO_Manager( $this->registry, $woo );
		$detector          = new Country_Detector( $logger, $this->registry );
		$this->router      = new Router( $detector, $logger, $this->registry, $this->preferences, $seo, $woo );
		$this->switcher    = new Market_Switcher( $this->registry, $this->preferences, $logger );
	}

	public function test_country_redirects_on_global_root_homepage(): void {
		$cases = array(
			'BD' => 'https://www.example.com/bd/',
			'GB' => 'https://www.example.com/uk/',
			'US' => 'https://www.example.com/us/',
			'DE' => 'https://www.example.com/eu/',
			'FR' => 'https://www.example.com/eu/',
		);

		foreach ( $cases as $country => $expected_url ) {
			$res = $this->router->evaluate_routing(
				array(
					'request_url'       => 'https://www.example.com/',
					'blog_id'           => 1,
					'simulated_country' => $country,
					'is_simulation'     => true,
				)
			);
			$this->assertTrue( $res['should_redirect'], "Expected redirect for {$country}" );
			$this->assertSame( $expected_url, $res['target_url'] );
		}
	}

	public function test_unsupported_non_eu_and_unavailable_geoip_stay_on_global_root(): void {
		foreach ( array( 'JP', 'CH', 'NO', 'UNKNOWN', '' ) as $country ) {
			$res = $this->router->evaluate_routing(
				array(
					'request_url'       => 'https://www.example.com/',
					'blog_id'           => 1,
					'simulated_country' => $country,
					'is_simulation'     => true,
				)
			);
			$this->assertFalse( $res['should_redirect'], "Country {$country} should stay on /" );
		}
	}

	public function test_saved_preference_overrides_geoip_and_invalid_cookie_is_ignored(): void {
		// Saved UK preference, BD GeoIP -> Redirect to /uk/
		$uk_pref = $this->router->evaluate_routing(
			array(
				'request_url'       => 'https://www.example.com/',
				'blog_id'           => 1,
				'preferred_market'  => 'uk',
				'simulated_country' => 'BD',
				'is_simulation'     => true,
			)
		);
		$this->assertTrue( $uk_pref['should_redirect'] );
		$this->assertSame( 'https://www.example.com/uk/', $uk_pref['target_url'] );
		$this->assertSame( 'preferred_market', $uk_pref['decision_source'] );

		// Saved US preference, GB GeoIP -> Redirect to /us/
		$us_pref = $this->router->evaluate_routing(
			array(
				'request_url'       => 'https://www.example.com/',
				'blog_id'           => 1,
				'preferred_market'  => 'us',
				'simulated_country' => 'GB',
				'is_simulation'     => true,
			)
		);
		$this->assertTrue( $us_pref['should_redirect'] );
		$this->assertSame( 'https://www.example.com/us/', $us_pref['target_url'] );

		// Invalid cookie -> ignored safely, falls back to BD GeoIP
		$invalid = $this->router->evaluate_routing(
			array(
				'request_url'       => 'https://www.example.com/',
				'blog_id'           => 1,
				'preferred_market'  => 'hack_invalid',
				'simulated_country' => 'BD',
				'is_simulation'     => true,
			)
		);
		$this->assertTrue( $invalid['should_redirect'] );
		$this->assertSame( 'https://www.example.com/bd/', $invalid['target_url'] );
		$this->assertSame( 'geoip', $invalid['decision_source'] );
	}

	public function test_regional_urls_and_subpages_are_never_auto_redirected(): void {
		$never_redirect = array(
			array( 'https://www.example.com/bd/', 2 ),
			array( 'https://www.example.com/uk/', 3 ),
			array( 'https://www.example.com/us/', 4 ),
			array( 'https://www.example.com/eu/', 5 ),
			array( 'https://www.example.com/uk/product/jacket/', 3 ),
			array( 'https://www.example.com/about/', 1 ),
			array( 'https://www.example.com/cart/', 1 ),
			array( 'https://www.example.com/checkout/', 1 ),
			array( 'https://www.example.com/wp-json/grr/v1/detect', 1 ),
			array( 'https://www.example.com/wc-api/WC_Gateway_Stripe/', 1 ),
		);

		foreach ( $never_redirect as list( $url, $blog_id ) ) {
			$res = $this->router->evaluate_routing(
				array(
					'request_url'       => $url,
					'blog_id'           => $blog_id,
					'preferred_market'  => 'us',
					'simulated_country' => 'BD',
					'is_simulation'     => true,
				)
			);
			$this->assertFalse( $res['should_redirect'], "URL {$url} must never auto-redirect" );
		}
	}

	public function test_woocommerce_flags_and_post_requests_never_redirect(): void {
		foreach ( array( 'is_cart', 'is_checkout', 'is_checkout_pay_page', 'is_order_received_page', 'is_account_page', 'is_wc_endpoint_url' ) as $flag ) {
			\GRR_Test_State::$wc_flags          = array();
			\GRR_Test_State::$wc_flags[ $flag ] = true;
			$res = $this->router->evaluate_routing(
				array(
					'request_url'       => 'https://www.example.com/',
					'blog_id'           => 1,
					'simulated_country' => 'BD',
					'is_simulation'     => true,
				)
			);
			$this->assertFalse( $res['should_redirect'], "WooCommerce flag {$flag} must never redirect" );
		}

		\GRR_Test_State::$wc_flags = array();

		// ?wc-ajax=checkout and ?add-to-cart=123 must never redirect
		foreach ( array( 'https://www.example.com/?wc-ajax=checkout', 'https://www.example.com/?add-to-cart=123' ) as $wc_url ) {
			$wc_res = $this->router->evaluate_routing(
				array(
					'request_url'       => $wc_url,
					'blog_id'           => 1,
					'simulated_country' => 'BD',
					'is_simulation'     => true,
				)
			);
			$this->assertFalse( $wc_res['should_redirect'], "WC URL {$wc_url} must never redirect" );
		}

		$post_req = $this->router->evaluate_routing(
			array(
				'request_url'       => 'https://www.example.com/',
				'blog_id'           => 1,
				'method'            => 'POST',
				'simulated_country' => 'BD',
				'is_simulation'     => true,
			)
		);
		$this->assertFalse( $post_req['should_redirect'] );
	}

	public function test_disabled_market_and_missing_blog_fail_safely(): void {
		\GRR_Test_State::$site_options['grr_options']['markets']['bd']['active']  = false;
		\GRR_Test_State::$site_options['grr_options']['markets']['uk']['blog_id'] = 999;
		$this->registry->flush_cache();

		$bd = $this->router->evaluate_routing(
			array(
				'request_url'       => 'https://www.example.com/',
				'blog_id'           => 1,
				'simulated_country' => 'BD',
				'is_simulation'     => true,
			)
		);
		$this->assertFalse( $bd['should_redirect'] );

		$uk = $this->router->evaluate_routing(
			array(
				'request_url'       => 'https://www.example.com/',
				'blog_id'           => 1,
				'simulated_country' => 'GB',
				'is_simulation'     => true,
			)
		);
		$this->assertFalse( $uk['should_redirect'] );
	}

	public function test_query_strings_http_and_crawler_protection(): void {
		// Safe query params preserved, internal control params stripped.
		$qs = $this->router->evaluate_routing(
			array(
				'request_url'       => 'https://www.example.com/?utm_source=ads&grr_test_country=BD',
				'blog_id'           => 1,
				'simulated_country' => 'BD',
				'is_simulation'     => true,
			)
		);
		$this->assertTrue( $qs['should_redirect'] );
		$this->assertSame( 'https://www.example.com/bd/?utm_source=ads', $qs['target_url'] );

		// Verified search engine crawler not redirected on /
		$bot = $this->router->evaluate_routing(
			array(
				'request_url'       => 'https://www.example.com/',
				'blog_id'           => 1,
				'simulated_country' => 'BD',
				'is_crawler'        => true,
				'is_simulation'     => true,
			)
		);
		$this->assertFalse( $bot['should_redirect'] );
	}

	public function test_switcher_changes_market_and_clears_preference(): void {
		$switch_res = $this->switcher->switch_to_market( 'uk' );
		$this->assertTrue( $switch_res['success'] );
		$this->assertSame( 'https://www.example.com/uk/', $switch_res['redirect_url'] );
		$this->assertSame( 'uk', $this->preferences->get_preferred_market() );

		$clear_res = $this->switcher->clear_market_preference();
		$this->assertTrue( $clear_res['success'] );
		$this->assertSame( 'https://www.example.com/', $clear_res['redirect_url'] );
		$this->assertNull( $this->preferences->get_preferred_market() );

		// After clearing preference, GeoIP BD automatically routes to /bd/
		$after_clear = $this->router->evaluate_routing(
			array(
				'request_url'       => 'https://www.example.com/',
				'blog_id'           => 1,
				'simulated_country' => 'BD',
				'is_simulation'     => true,
			)
		);
		$this->assertTrue( $after_clear['should_redirect'] );
		$this->assertSame( 'https://www.example.com/bd/', $after_clear['target_url'] );
	}

	public function test_http_https_canonical_host_trailing_slash_and_no_double_prefix(): void {
		// HTTP request on global root routes to configured HTTP site URL (when is_ssl is false).
		\GRR_Test_State::$is_ssl = false;
		$this->registry->flush_cache();

		$http_res = $this->router->evaluate_routing(
			array(
				'request_url'       => 'http://www.example.com/',
				'blog_id'           => 1,
				'simulated_country' => 'GB',
				'is_simulation'     => true,
			)
		);
		$this->assertTrue( $http_res['should_redirect'] );
		$this->assertSame( 'http://www.example.com/uk/', $http_res['target_url'] );

		// Repeated request on target /uk/ produces no redirect loop and no /uk/uk/.
		$repeat = $this->router->evaluate_routing(
			array(
				'request_url'       => 'http://www.example.com/uk/',
				'blog_id'           => 3,
				'simulated_country' => 'GB',
				'is_simulation'     => true,
			)
		);
		$this->assertFalse( $repeat['should_redirect'] );

		// Non-www canonical host configuration works seamlessly when sites use example.com.
		\GRR_Test_State::$is_ssl = true;
		\GRR_Test_State::$sites[1]->domain = 'example.com';
		\GRR_Test_State::$sites[3]->domain = 'example.com';
		$this->registry->flush_cache();

		$non_www = $this->router->evaluate_routing(
			array(
				'request_url'       => 'https://example.com',
				'blog_id'           => 1,
				'simulated_country' => 'GB',
				'is_simulation'     => true,
			)
		);
		$this->assertTrue( $non_www['should_redirect'] );
		$this->assertSame( 'https://example.com/uk/', $non_www['target_url'] );
	}

	public function test_resolve_blog_id_matches_longest_path_and_excludes_wp_query_routes(): void {
		\GRR_Test_State::$sites[6] = (object) array( 'blog_id' => 6, 'domain' => 'www.example.com', 'path' => '/uk-vip/', 'deleted' => 0, 'archived' => 0, 'spam' => 0 );
		\GRR_Test_State::$site_options['grr_options']['markets']['uk_vip'] = array(
			'code'      => 'uk_vip',
			'name'      => 'UK VIP',
			'countries' => array(),
			'blog_id'   => 6,
			'path'      => '/uk-vip/',
			'hreflang'  => 'en-GB',
			'active'    => true,
		);
		$this->registry->flush_cache();

		$this->assertSame( 6, $this->router->resolve_blog_id_for_url( 'https://www.example.com/uk-vip/shop/' ) );
		$this->assertSame( 3, $this->router->resolve_blog_id_for_url( 'https://www.example.com/uk/shop/' ) );

		// Archive/pagination/order-pay query routes on `/` must not redirect.
		foreach ( array( 'https://www.example.com/?cat=12', 'https://www.example.com/?paged=2', 'https://www.example.com/?order-pay=99' ) as $url ) {
			$res = $this->router->evaluate_routing(
				array(
					'request_url'       => $url,
					'blog_id'           => 1,
					'simulated_country' => 'BD',
					'is_simulation'     => true,
				)
			);
			$this->assertFalse( $res['should_redirect'], "Query route {$url} must not redirect" );
		}

		// Prompt-mode simulation with respect_user_exclusions honors admin skipping.
		\GRR_Test_State::$user_caps['manage_network_options'] = true;
		$admin_skip = $this->router->evaluate_routing(
			array(
				'request_url'             => 'https://www.example.com/',
				'blog_id'                 => 1,
				'simulated_country'       => 'BD',
				'is_simulation'           => true,
				'respect_user_exclusions' => true,
			)
		);
		$this->assertFalse( $admin_skip['should_redirect'] );
	}
}
