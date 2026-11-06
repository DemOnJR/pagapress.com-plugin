<?php
/**
 * Lightweight event bus. Analytics (or anyone) listens on `pagapress_track`.
 *
 * @package PagaPress
 */

namespace PagaPress;

defined( 'ABSPATH' ) || exit;

final class Events {

	public static function init(): void {}

	/**
	 * Track an event.
	 *
	 * @param string $event Event name (see SPEC §2).
	 * @param array  $props Props: value (float), order_id (int), object_id (int), any scalar extras.
	 */
	public static function track( string $event, array $props = array() ): void {
		if ( ! isset( $props['session'] ) ) {
			$props['session'] = Context::session_key();
		}
		do_action( 'pagapress_track', $event, $props );
	}
}
