<?php
declare(strict_types=1);

use GRR\Market_Registry;
use GRR\Preference_Manager;
use PHPUnit\Framework\TestCase;

class Testable_Preference_Manager extends Preference_Manager {
	public array $dispatched = array();

	protected function dispatch_cookie( string $name, string $value, int $expires ): bool {
		$this->dispatched[] = array(
			'name'    => $name,
			'value'   => $value,
			'expires' => $expires,
			'options' => $this->build_cookie_options( $expires ),
		);
		return true;
	}
}

class PreferenceManagerTest extends TestCase {

	protected function setUp(): void {
		\GRR_Test_State::reset();
		unset( $_COOKIE[ Preference_Manager::COOKIE_NAME ] );
		\GRR_Test_State::$site_options['grr_options'] = Market_Registry::get_default_options();
		\GRR_Test_State::$site_options['grr_options']['markets']['bd']['blog_id'] = 2;
		\GRR_Test_State::$site_options['grr_options']['markets']['uk']['blog_id'] = 3;
		\GRR_Test_State::$site_options['grr_options']['markets']['uk']['active']  = true;
		\GRR_Test_State::$site_options['grr_options']['markets']['us']['blog_id'] = 4;
		\GRR_Test_State::$site_options['grr_options']['markets']['us']['active']  = false;
	}

	public function test_cookie_attributes_on_https_and_http(): void {
		\GRR_Test_State::$is_ssl = true;
		$pm = new Testable_Preference_Manager( new Market_Registry() );

		$this->assertTrue( $pm->set_preferred_market( 'uk' ) );
		$last = end( $pm->dispatched );
		$this->assertSame( 'preferred_market', $last['name'] );
		$this->assertSame( 'uk', $last['value'] );
		$this->assertSame( '/', $last['options']['path'] );
		$this->assertTrue( $last['options']['secure'] );
		$this->assertTrue( $last['options']['httponly'] );
		$this->assertSame( 'Lax', $last['options']['samesite'] );
		$this->assertArrayNotHasKey( 'domain', $last['options'] );
		$this->assertGreaterThan( time() + ( 364 * DAY_IN_SECONDS ), $last['options']['expires'] );

		\GRR_Test_State::$is_ssl = false;
		$pm->set_preferred_market( 'bd' );
		$last_http = end( $pm->dispatched );
		$this->assertFalse( $last_http['options']['secure'] );
	}

	public function test_invalid_or_disabled_market_rejected_and_ignored(): void {
		$pm = new Testable_Preference_Manager( new Market_Registry() );

		$this->assertFalse( $pm->set_preferred_market( 'us' ) ); // disabled
		$this->assertFalse( $pm->set_preferred_market( 'invalid!' ) );

		$_COOKIE['preferred_market'] = 'us';
		$this->assertNull( $pm->get_preferred_market() );

		$_COOKIE['preferred_market'] = 'not_a_market';
		$this->assertNull( $pm->get_preferred_market() );
	}

	public function test_clear_preferred_market_unsets_cookie(): void {
		$pm = new Testable_Preference_Manager( new Market_Registry() );
		$pm->set_preferred_market( 'uk' );
		$this->assertSame( 'uk', $pm->get_preferred_market() );

		$this->assertTrue( $pm->clear_preferred_market() );
		$this->assertNull( $pm->get_preferred_market() );
		$last = end( $pm->dispatched );
		$this->assertLessThan( time(), $last['expires'] );
	}
}
