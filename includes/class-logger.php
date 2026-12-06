<?php
namespace GRR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Logger
 * Privacy-friendly network-central debug logging system with retention pruning.
 */
class Logger {

	/**
	 * Log file absolute path.
	 *
	 * @var string
	 */
	private string $log_filepath;

	/**
	 * Constructor.
	 * Resolves a single network-central log directory on the main Multisite blog.
	 */
	public function __construct() {
		$basedir = $this->resolve_central_upload_basedir();
		$this->log_filepath = trailingslashit( $basedir ) . 'grr-logs/geo-regional-router-debug.log';
	}

	/**
	 * Resolve main site uploads basedir so Multisite subsites share one log file.
	 *
	 * @return string
	 */
	private function resolve_central_upload_basedir(): string {
		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'switch_to_blog' ) && function_exists( 'get_main_site_id' ) ) {
			$switched = false;
			$main_id  = (int) get_main_site_id();
			if ( function_exists( 'get_current_blog_id' ) && (int) get_current_blog_id() !== $main_id ) {
				switch_to_blog( $main_id );
				$switched = true;
			}
			$upload_dir = wp_upload_dir();
			if ( $switched && function_exists( 'restore_current_blog' ) ) {
				restore_current_blog();
			}
			if ( ! empty( $upload_dir['basedir'] ) ) {
				return (string) $upload_dir['basedir'];
			}
		}

		if ( function_exists( 'wp_upload_dir' ) ) {
			$upload_dir = wp_upload_dir();
			if ( ! empty( $upload_dir['basedir'] ) ) {
				return (string) $upload_dir['basedir'];
			}
		}

		return defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/uploads' : dirname( __DIR__ );
	}

	/**
	 * Write a message to the debug log file if debug mode is enabled.
	 *
	 * @param string $message Log entry message.
	 */
	public function log( string $message ): void {
		$options = get_site_option( Market_Registry::OPTION_NAME, array() );
		if ( empty( $options['debug_mode'] ) ) {
			return;
		}

		$this->ensure_directory_protection();

		$retention_days = max( 1, (int) ( $options['log_retention_days'] ?? 14 ) );
		$this->prune_old_entries_if_needed( $retention_days );

		$timestamp = gmdate( 'Y-m-d H:i:s' );
		$entry     = sprintf( "[%s UTC] %s\n", $timestamp, $this->sanitize_log_message( $message ) );

		@file_put_contents( $this->log_filepath, $entry, FILE_APPEND | LOCK_EX );
	}

	/**
	 * Ensure log folder has `.htaccess` and `index.html` protection against public HTTP browsing.
	 */
	private function ensure_directory_protection(): void {
		$dir = dirname( $this->log_filepath );
		if ( ! file_exists( $dir ) && function_exists( 'wp_mkdir_p' ) ) {
			wp_mkdir_p( $dir );
		} elseif ( ! file_exists( $dir ) ) {
			@mkdir( $dir, 0755, true );
		}

		$htaccess_file = trailingslashit( $dir ) . '.htaccess';
		if ( ! file_exists( $htaccess_file ) ) {
			@file_put_contents( $htaccess_file, "Order deny,allow\nDeny from all\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n" );
		}

		$index_file = trailingslashit( $dir ) . 'index.html';
		if ( ! file_exists( $index_file ) ) {
			@file_put_contents( $index_file, '' );
		}
	}

	/**
	 * Prune log entries older than configured retention days (and cap log file at ~2MB).
	 *
	 * @param int $retention_days Days to retain.
	 */
	public function prune_old_entries_if_needed( int $retention_days = 14 ): void {
		if ( ! file_exists( $this->log_filepath ) ) {
			return;
		}

		$size = @filesize( $this->log_filepath );
		if ( false === $size ) {
			return;
		}

		// Only scan/prune when file exceeds 256KB to avoid unnecessary I/O on every request.
		if ( $size < 262144 ) {
			return;
		}

		$lines = @file( $this->log_filepath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		if ( ! is_array( $lines ) ) {
			return;
		}

		$cutoff = time() - ( $retention_days * DAY_IN_SECONDS );
		$kept   = array();

		foreach ( $lines as $line ) {
			if ( preg_match( '/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(?:\s+UTC)?\]/', $line, $m ) ) {
				$ts = strtotime( $m[1] . ' UTC' );
				if ( false !== $ts && $ts >= $cutoff ) {
					$kept[] = $line;
				}
			}
		}

		// Cap to last 2000 lines maximum.
		if ( count( $kept ) > 2000 ) {
			$kept = array_slice( $kept, -2000 );
		}

		@file_put_contents( $this->log_filepath, empty( $kept ) ? '' : implode( "\n", $kept ) . "\n", LOCK_EX );
	}

	/**
	 * Read recent log lines for Network Admin inspection.
	 *
	 * @param int $max_lines Maximum trailing lines to return.
	 * @return string[]
	 */
	public function get_recent_entries( int $max_lines = 50 ): array {
		if ( ! file_exists( $this->log_filepath ) || ! is_readable( $this->log_filepath ) ) {
			return array();
		}

		$lines = @file( $this->log_filepath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		if ( ! is_array( $lines ) ) {
			return array();
		}

		return array_slice( $lines, -abs( $max_lines ) );
	}

	/**
	 * Remove sensitive IPv4 and IPv6 addresses from log messages without mangling HH:MM:SS timestamps.
	 *
	 * @param string $message Raw log message.
	 * @return string
	 */
	public function sanitize_log_message( string $message ): string {
		// Redact IPv4 addresses.
		$message = (string) preg_replace( '/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[REDACTED_IP]', $message );

		// Redact IPv6 addresses by validating candidate colon-hex tokens via inet_pton/filter_var.
		$message = (string) preg_replace_callback(
			'/(?<![a-zA-Z0-9:])(?:[0-9a-fA-F]{0,4}:){2,7}[0-9a-fA-F]{0,4}(?![a-zA-Z0-9:])/',
			static function ( array $matches ): string {
				$candidate = $matches[0];
				if ( false !== filter_var( $candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
					return '[REDACTED_IP]';
				}
				return $candidate;
			},
			$message
		);

		return $message;
	}

	/**
	 * Clear the debug log file.
	 *
	 * @return bool
	 */
	public function clear_log(): bool {
		if ( file_exists( $this->log_filepath ) ) {
			return @unlink( $this->log_filepath );
		}
		return false;
	}

	/**
	 * Get absolute file path to debug log.
	 *
	 * @return string
	 */
	public function get_log_filepath(): string {
		return $this->log_filepath;
	}
}
