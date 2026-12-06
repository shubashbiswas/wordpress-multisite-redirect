<?php
declare(strict_types=1);

use GRR\Market_Registry;
use PHPUnit\Framework\TestCase;

class MarketRegistryTest extends TestCase {

	protected function setUp(): void {
		\GRR_Test_State::reset();
	}

	public function test_default_markets_include_bd_uk_us_and_eu_excluding_non_eu(): void {
		$defaults = Market_Registry::get_default_markets();

		$this->assertArrayHasKey( 'bd', $defaults );
		$this->assertArrayHasKey( 'uk', $defaults );
		$this->assertArrayHasKey( 'us', $defaults );
		$this->assertArrayHasKey( 'eu', $defaults );

		$this->assertSame( array( 'BD' ), $defaults['bd']['countries'] );
		$this->assertSame( '/bd/', $defaults['bd']['path'] );
		$this->assertSame( array( 'GB' ), $defaults['uk']['countries'] );
		$this->assertSame( '/uk/', $defaults['uk']['path'] );
		$this->assertSame( array( 'US' ), $defaults['us']['countries'] );
		$this->assertSame( '/us/', $defaults['us']['path'] );

		// EU must include EU member states (e.g. DE, FR, IT) and NOT non-EU European countries (GB, CH, NO, IS, UA).
		$eu = $defaults['eu']['countries'];
		$this->assertContains( 'DE', $eu );
		$this->assertContains( 'FR', $eu );
		$this->assertNotContains( 'GB', $eu );
		$this->assertNotContains( 'CH', $eu );
		$this->assertNotContains( 'NO', $eu );
		$this->assertNotContains( 'IS', $eu );
		$this->assertNotContains( 'UA', $eu );
	}

	public function test_blog_validation_rejects_missing_deleted_archived_and_spam_sites(): void {
		\GRR_Test_State::$sites[10] = (object) array( 'blog_id' => 10, 'domain' => 'www.example.com', 'path' => '/del/', 'deleted' => 1, 'archived' => 0, 'spam' => 0 );
		\GRR_Test_State::$sites[11] = (object) array( 'blog_id' => 11, 'domain' => 'www.example.com', 'path' => '/arc/', 'deleted' => 0, 'archived' => 1, 'spam' => 0 );
		\GRR_Test_State::$sites[12] = (object) array( 'blog_id' => 12, 'domain' => 'www.example.com', 'path' => '/spm/', 'deleted' => 0, 'archived' => 0, 'spam' => 1 );

		$registry = new Market_Registry();
		$this->assertTrue( $registry->is_valid_blog( 2 ) );
		$this->assertFalse( $registry->is_valid_blog( 0 ) );
		$this->assertFalse( $registry->is_valid_blog( 999 ) );
		$this->assertFalse( $registry->is_valid_blog( 10 ) );
		$this->assertFalse( $registry->is_valid_blog( 11 ) );
		$this->assertFalse( $registry->is_valid_blog( 12 ) );
	}

	public function test_duplicate_country_assignment_rejected_unless_allowed(): void {
		$registry = new Market_Registry();
		$payload  = array(
			array( 'code' => 'uk', 'name' => 'United Kingdom', 'countries' => 'GB', 'blog_id' => 3, 'path' => '/uk/', 'active' => 1 ),
			array( 'code' => 'eu', 'name' => 'European Union', 'countries' => 'DE, GB', 'blog_id' => 5, 'path' => '/eu/', 'active' => 1 ),
		);

		$blocked = $registry->validate_markets_payload( $payload, false );
		$this->assertNotEmpty( $blocked['errors'] );

		$allowed = $registry->validate_markets_payload( $payload, true );
		$this->assertEmpty( $allowed['errors'] );
	}

	public function test_v1_legacy_options_migrate_cleanly(): void {
		\GRR_Test_State::$site_options['grr_options'] = array(
			'enabled'            => 1,
			'site_global'        => 1,
			'site_bd'            => 2,
			'site_in'            => 6,
			'cookie_persistence' => '30d',
		);

		$registry = new Market_Registry();
		$options  = $registry->get_options();

		$this->assertSame( 2, $options['markets']['bd']['blog_id'] );
		$this->assertArrayHasKey( 'in', $options['markets'] );
		$this->assertSame( 6, $options['markets']['in']['blog_id'] );
		$this->assertSame( 30, $options['preference_cookie_ttl_days'] );
	}

	public function test_normalize_market_entry_derives_path_when_root_slash_is_submitted(): void {
		$registry = new Market_Registry();
		$entry    = $registry->normalize_market_entry(
			array(
				'code'    => 'uk',
				'name'    => 'United Kingdom',
				'blog_id' => 3,
				'path'    => '/',
				'active'  => 1,
			)
		);
		$this->assertSame( '/uk/', $entry['path'] );

		$custom_code = $registry->normalize_market_entry(
			array(
				'code'    => 'ca',
				'name'    => 'Canada',
				'blog_id' => 0,
				'path'    => '/',
				'active'  => 1,
			)
		);
		$this->assertSame( '/ca/', $custom_code['path'] );
	}
}
