<?php
/**
 * Reads the last lines of WooCommerce logs with source `pagapress` (file handler or database handler).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Diagnostics;

defined( 'ABSPATH' ) || exit;

final class LogReader {

	const MAX_BYTES = 262144; // Read at most the last 256 KB of each file.

	private static function uses_db_handler(): bool {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\LoggingUtil' ) && method_exists( '\Automattic\WooCommerce\Utilities\LoggingUtil', 'get_default_handler' ) ) {
			$handler = \Automattic\WooCommerce\Utilities\LoggingUtil::get_default_handler();
		} else {
			$handler = defined( 'WC_LOG_HANDLER' ) ? WC_LOG_HANDLER : '';
		}
		return is_string( $handler ) && false !== stripos( $handler, 'DB' );
	}

	/**
	 * @return string[] Last $n lines, oldest first.
	 */
	public static function last_lines( int $n = 200 ): array {
		return self::uses_db_handler() ? self::from_db( $n ) : self::from_files( $n );
	}

	private static function from_db( int $n ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'woocommerce_log';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce's woocommerce_log table (DB log handler); Diagnostics screen must show the latest lines.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT timestamp, level, message FROM %i WHERE source = %s ORDER BY log_id DESC LIMIT %d', $table, Logger::SOURCE, $n ), ARRAY_A );
		$out  = array();
		foreach ( array_reverse( (array) $rows ) as $row ) {
			$level = class_exists( '\WC_Log_Levels' ) ? strtoupper( (string) \WC_Log_Levels::get_severity_level( (int) $row['level'] ) ) : (string) $row['level'];
			$out[] = $row['timestamp'] . ' ' . $level . ' ' . $row['message'];
		}
		return $out;
	}

	private static function from_files( int $n ): array {
		$dir = defined( 'WC_LOG_DIR' ) ? WC_LOG_DIR : '';
		if ( class_exists( '\Automattic\WooCommerce\Utilities\LoggingUtil' ) && method_exists( '\Automattic\WooCommerce\Utilities\LoggingUtil', 'get_log_directory' ) ) {
			$dir = \Automattic\WooCommerce\Utilities\LoggingUtil::get_log_directory();
		}
		if ( ! $dir || ! is_dir( $dir ) ) {
			return array();
		}
		$files = glob( trailingslashit( $dir ) . Logger::SOURCE . '-*.log' );
		if ( ! $files ) {
			return array();
		}
		usort(
			$files,
			static function ( $a, $b ) {
				return filemtime( $b ) <=> filemtime( $a );
			}
		);
		$lines = array();
		foreach ( $files as $file ) {
			$size = (int) filesize( $file );
			$fh   = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Read-only tail of a log file: WP_Filesystem has no seek, and loading a multi-MB log just to show 200 lines is wasteful.
			if ( ! $fh ) {
				continue;
			}
			if ( $size > self::MAX_BYTES ) {
				fseek( $fh, -self::MAX_BYTES, SEEK_END );
			}
			$content = (string) stream_get_contents( $fh );
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the handle opened above.
			if ( $size > self::MAX_BYTES ) {
				$content = (string) substr( $content, (int) strpos( $content, "\n" ) + 1 ); // Drop partial first line.
			}
			$lines = array_merge( ReportFormatter::tail( $content, $n ), $lines );
			if ( count( $lines ) >= $n ) {
				break;
			}
		}
		return array_slice( $lines, -$n );
	}
}
