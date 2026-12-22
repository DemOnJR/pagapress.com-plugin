<?php
/**
 * Debug logger for every PagaPress module: writes to the WooCommerce logger (source `pagapress`) only when
 * Diagnostics → "Keep a log for support" is on.
 *
 * Usage: \PagaPress\Modules\Diagnostics\Logger::log( 'Recovery email sent', 'info' );
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Diagnostics;

use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class Logger {

	const SOURCE = 'pagapress';
	const LEVELS = array( 'emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug' );

	public static function enabled(): bool {
		return (bool) Settings::get( 'diagnostics', 'debug_log', false );
	}

	/**
	 * @param mixed  $msg     Message (non-strings are JSON-encoded).
	 * @param string $level   PSR-3 level.
	 * @param array  $context Extra context for the WC logger.
	 */
	public static function log( $msg, string $level = 'info', array $context = array() ): void {
		if ( ! self::enabled() || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		$level = in_array( $level, self::LEVELS, true ) ? $level : 'info';
		if ( ! is_string( $msg ) ) {
			$msg = (string) wp_json_encode( $msg );
		}
		$context['source'] = self::SOURCE;
		wc_get_logger()->log( $level, $msg, $context );
	}
}
