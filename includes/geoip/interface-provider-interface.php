<?php
namespace GRR\GeoIP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Interface Provider_Interface
 * Contract for modular GeoIP country detection providers.
 */
interface Provider_Interface {

	/**
	 * Unique provider identifier (e.g. 'hostinger', 'cloudflare', 'maxmind', 'custom').
	 *
	 * @return string
	 */
	public function get_id(): string;

	/**
	 * Human-readable provider label.
	 *
	 * @return string
	 */
	public function get_label(): string;

	/**
	 * Check whether the provider is currently available / configured.
	 *
	 * @param array $options Plugin options.
	 * @return array{available: bool, reason: string}
	 */
	public function is_available( array $options ): array;

	/**
	 * Attempt to detect a 2-letter ISO-3166-1 alpha-2 country code.
	 *
	 * @param array $context Detection context (options, client_ip, remote_addr, is_trusted_proxy, etc.).
	 * @return array{country: string, source: string, provider: string}|null
	 */
	public function detect( array $context ): ?array;
}
