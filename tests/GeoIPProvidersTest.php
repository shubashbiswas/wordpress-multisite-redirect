<?php
declare(strict_types=1);

use GRR\Country_Detector;
use GRR\GeoIP\Cloudflare_Provider;
use GRR\GeoIP\Custom_Provider;
use GRR\GeoIP\Hostinger_Provider;
use GRR\GeoIP\MaxMind_Provider;
use GRR\Logger;
use GRR\Market_Registry;
use GRR\Plugin;
use PHPUnit\Framework\TestCase;

class GeoIPProvidersTest extends TestCase {

	protected function setUp(): void {
		\GRR_Test_State::reset();
		unset(
			$_SERVER['GEOIP_COUNTRY_CODE'],
			$_SERVER['REDIRECT_GEOIP_COUNTRY_CODE'],
			$_SERVER['HTTP_CF_IPCOUNTRY'],
			$_SERVER['HTTP_CF_CONNECTING_IP'],
			$_SERVER['HTTP_X_FORWARDED_FOR'],
			$_SERVER['HTTP_X_GEOIP_COUNTRY'],
			$_SERVER['REMOTE_ADDR']
		);
		putenv( 'GEOIP_COUNTRY_CODE' );
	}

	public function test_hostinger_provider_reads_server_var_and_rejects_invalid_values(): void {
		$provider = new Hostinger_Provider();

		$_SERVER['GEOIP_COUNTRY_CODE'] = 'bd';
		$res = $provider->detect( array( 'options' => array( 'country_source_hostinger' => 1 ) ) );
		$this->assertSame( 'BD', $res['country'] ?? null );

		$_SERVER['GEOIP_COUNTRY_CODE'] = 'XX';
		$this->assertNull( $provider->detect( array( 'options' => array( 'country_source_hostinger' => 1 ) ) ) );

		$_SERVER['GEOIP_COUNTRY_CODE'] = 'INVALID';
		$this->assertNull( $provider->detect( array( 'options' => array( 'country_source_hostinger' => 1 ) ) ) );

		unset( $_SERVER['GEOIP_COUNTRY_CODE'] );
		$avail = $provider->is_available( array( 'country_source_hostinger' => 1 ) );
		$this->assertFalse( $avail['available'] );
	}

	public function test_cloudflare_provider_never_trusts_spoofed_headers_from_untrusted_peer(): void {
		\GRR_Test_State::$site_options['grr_options'] = array(
			'primary_provider'      => 'cloudflare',
			'fallback_providers'    => array(),
			'country_source_cf'     => 1,
			'trust_cloudflare_ips'  => 1,
			'trusted_proxies'       => '',
		);

		// Attacker connects directly and spoofs CF headers.
		$_SERVER['REMOTE_ADDR']           = '203.0.113.50';
		$_SERVER['HTTP_CF_IPCOUNTRY']     = 'US';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '8.8.8.8';

		$detector = new Country_Detector( new Logger(), new Market_Registry() );
		$result   = $detector->detect_country();
		$this->assertSame( 'UNKNOWN', $result['country'] );
		$this->assertSame( '203.0.113.50', $detector->get_client_ip() );

		// Real Cloudflare edge IP (104.16.0.10 falls in 104.16.0.0/13).
		$_SERVER['REMOTE_ADDR'] = '104.16.0.10';
		$trusted_result         = $detector->detect_country();
		$this->assertSame( 'US', $trusted_result['country'] );
		$this->assertSame( 'cloudflare', $trusted_result['provider'] );
		$this->assertSame( '8.8.8.8', $detector->get_client_ip() );
	}

	public function test_maxmind_provider_reads_bundled_mmdb_for_public_ip(): void {
		$provider = new MaxMind_Provider();
		$res      = $provider->detect(
			array(
				'options'   => array(),
				'client_ip' => '8.8.8.8',
			)
		);

		$this->assertIsArray( $res );
		$this->assertSame( 'US', $res['country'] );
	}

	public function test_custom_provider_filter_and_fallback_order(): void {
		\GRR_Test_State::$site_options['grr_options'] = array(
			'primary_provider'         => 'hostinger',
			'fallback_providers'       => array( 'custom', 'maxmind' ),
			'country_source_hostinger' => 1,
		);

		add_filter(
			'grr_custom_country_provider',
			static fn( $c ) => 'GB'
		);

		$detector = new Country_Detector( new Logger(), new Market_Registry() );
		// Hostinger unavailable -> falls back to custom -> GB.
		$res = $detector->detect_country();
		$this->assertSame( 'GB', $res['country'] );
		$this->assertSame( 'custom', $res['provider'] );

		// Hostinger available -> primary wins over custom.
		$_SERVER['GEOIP_COUNTRY_CODE'] = 'BD';
		$primary_res                   = $detector->detect_country();
		$this->assertSame( 'BD', $primary_res['country'] );
		$this->assertSame( 'hostinger', $primary_res['provider'] );
	}

	public function test_x_forwarded_for_walks_right_to_left_skipping_trusted_proxies(): void {
		\GRR_Test_State::$site_options['grr_options'] = array(
			'trusted_proxies' => "10.0.0.0/8\n192.168.1.5",
		);

		$_SERVER['REMOTE_ADDR']          = '10.0.0.1';
		// Leftmost IP (198.51.100.99) is client-spoofed; 203.0.113.50 is rightmost untrusted public IP; 192.168.1.5 is trusted proxy hop.
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.99, 203.0.113.50, 192.168.1.5';

		$detector = new Country_Detector( new Logger(), new Market_Registry() );
		$this->assertSame( '203.0.113.50', $detector->get_client_ip() );
	}

	public function test_cloudflare_ranges_prefer_synced_site_option_when_available(): void {
		\GRR_Test_State::$site_options['grr_cloudflare_ips'] = array(
			'ipv4'      => array( '198.51.100.0/24' ),
			'ipv6'      => array( '2001:db8::/32' ),
			'synced_at' => time(),
		);

		$this->assertSame( array( '198.51.100.0/24' ), Cloudflare_Provider::get_cloudflare_ipv4_ranges() );
		$this->assertSame( array( '2001:db8::/32' ), Cloudflare_Provider::get_cloudflare_ipv6_ranges() );
	}

	public function test_maxmind_updater_uses_basic_auth_does_not_leak_auth_to_r2_and_honors_last_modified(): void {
		$plugin = Plugin::get_instance();
		$tmpDb  = sys_get_temp_dir() . '/grr_test_mm_' . uniqid() . '.mmdb';
		@unlink( $tmpDb );

		// 1. Missing Account ID fails with clear message.
		\GRR_Test_State::$site_options['grr_options'] = array(
			'maxmind_account_id'  => '',
			'maxmind_license_key' => 'test_key',
			'maxmind_db_path'     => $tmpDb,
		);
		$plugin->get_registry()->flush_cache();
		$missing = $plugin->update_maxmind_database( true );
		$this->assertFalse( $missing['success'] );

		// 2. 401/403 credentials failure handled cleanly.
		\GRR_Test_State::$site_options['grr_options']['maxmind_account_id'] = '123456';
		$plugin->get_registry()->flush_cache();

		$unauth = $plugin->update_maxmind_database(
			true,
			static fn( string $m, string $u, array $args ) => array(
				'response' => array( 'code' => 401 ),
				'headers'  => array(),
			)
		);
		$this->assertFalse( $unauth['success'] );

		// 3. Valid 302 -> R2 presigned URL flow sends Basic Auth ONLY to download.maxmind.com, extracts MMDB, and caches Last-Modified.
		$tarPath = sys_get_temp_dir() . '/grr_src_' . uniqid() . '.tar';
		$gzPath  = $tarPath . '.gz';
		$phar    = new \PharData( $tarPath );
		$phar->addFromString( 'GeoLite2-Country_20261206/GeoLite2-Country.mmdb', 'FAKE_MMDB_PAYLOAD' );
		$phar->compress( \Phar::GZ );
		unset( $phar );
		@unlink( $tarPath );
		$gzBytes = file_get_contents( $gzPath );
		@unlink( $gzPath );

		$recordedRequests = array();
		$handler          = static function ( string $method, string $url, array $args ) use ( &$recordedRequests, $gzBytes ) {
			$recordedRequests[] = array(
				'method' => $method,
				'url'    => $url,
				'auth'   => $args['headers']['Authorization'] ?? null,
			);

			if ( false !== strpos( $url, 'download.maxmind.com' ) ) {
				return array(
					'response' => array( 'code' => 302 ),
					'headers'  => array(
						// Simulate R2 SigV4 method-bound presigned URL (HEAD vs GET).
						'location' => 'https://mm-prod-geoip-databases.r2.cloudflarestorage.com/signed.tar.gz?method=' . $method . '&X-Amz-Signature=abc',
					),
				);
			}

			// Enforce R2 SigV4 method match (rejects HEAD-signed URL when requested with GET -> HTTP 400).
			if ( false !== strpos( $url, 'method=' ) && false === strpos( $url, 'method=' . $method ) ) {
				return array(
					'response' => array( 'code' => 400 ),
					'headers'  => array(),
				);
			}

			if ( 'HEAD' === $method ) {
				return array(
					'response' => array( 'code' => 200 ),
					'headers'  => array( 'last-modified' => 'Tue, 01 Dec 2026 12:00:00 GMT' ),
				);
			}

			if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
				file_put_contents( $args['filename'], $gzBytes );
			}
			return array(
				'response' => array( 'code' => 200 ),
				'headers'  => array( 'last-modified' => 'Tue, 01 Dec 2026 12:00:00 GMT' ),
			);
		};

		$ok = $plugin->update_maxmind_database( true, $handler );
		$this->assertTrue( $ok['success'] );
		$this->assertFileExists( $tmpDb );
		$this->assertSame( 'FAKE_MMDB_PAYLOAD', file_get_contents( $tmpDb ) );
		$this->assertSame( 'Basic ' . base64_encode( '123456:test_key' ), $recordedRequests[0]['auth'] );
		$this->assertNull( $recordedRequests[1]['auth'], 'Basic Auth must NOT be sent to R2 presigned URL' );

		// 4. Subsequent cron check (force=false) skips download when Last-Modified matches.
		$recordedRequests = array();
		$skipped          = $plugin->update_maxmind_database( false, $handler );
		$this->assertTrue( $skipped['success'] );
		$this->assertTrue( ! empty( $skipped['skipped'] ) );
		$this->assertCount( 2, $recordedRequests ); // Only HEAD to maxmind + HEAD to R2, no GET!

		@unlink( $tmpDb );
	}
}
