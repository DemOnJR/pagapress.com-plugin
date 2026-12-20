<?php
/**
 * Cart recovery problems the merchant should fix, shown on PagaPress → Overview.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery\Admin;

defined( 'ABSPATH' ) || exit;

final class Alerts {

	/**
	 * Alerts from a health snapshot (pure).
	 *
	 * @param array $state stale (bool), enabled_steps (int), failed_7d (int), from (string): the From address.
	 * @param array $urls  health, sequence: where each fix happens.
	 * @return array<int,array{0:string,1:string,2:string}> [level, message, url]
	 */
	public static function build( array $state, array $urls ): array {
		$out = array();
		if ( ! empty( $state['stale'] ) ) {
			$out[] = array( 'error', __( 'Cart recovery emails are not going out: the scheduler that sends them has not run in the last 30 minutes.', 'pagapress' ), $urls['health'] ?? '' );
		}
		if ( isset( $state['enabled_steps'] ) && 0 === (int) $state['enabled_steps'] ) {
			$out[] = array( 'warning', __( 'Cart recovery is on, but every recovery email is switched off, so no reminders are sent.', 'pagapress' ), $urls['sequence'] ?? '' );
		}
		$failed = (int) ( $state['failed_7d'] ?? 0 );
		if ( $failed > 0 ) {
			/* translators: %d: number of messages */
			$out[] = array( 'warning', sprintf( _n( '%d cart recovery email failed to send in the last 7 days.', '%d cart recovery emails failed to send in the last 7 days.', $failed, 'pagapress' ), $failed ), $urls['health'] ?? '' );
		}
		if ( array_key_exists( 'from', $state ) && ! is_email( (string) $state['from'] ) ) {
			$out[] = array( 'warning', __( 'No valid From address is set for store emails, so recovery emails may be rejected (WooCommerce → Settings → Emails).', 'pagapress' ), admin_url( 'admin.php?page=wc-settings&tab=email' ) );
		}
		return $out;
	}
}
