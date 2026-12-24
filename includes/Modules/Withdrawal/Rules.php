<?php
/**
 * When the withdrawal button is shown, and what a withdrawal says. Pure: no database, no WordPress state.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Withdrawal;

defined( 'ABSPATH' ) || exit;

final class Rules {

	/** Nothing to withdraw from: never paid, or undone already. */
	const CLOSED = array( 'pending', 'failed', 'cancelled', 'refunded', 'checkout-draft', 'auto-draft', 'trash' );

	/** European Union, and the EEA countries that take over its consumer law. */
	const COUNTRIES = array( 'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'IS', 'LI', 'NO' );

	/** @param string[] $countries The shop's own country, and those of the order. */
	public static function in_eu( array $countries ): bool {
		return (bool) array_intersect( array_map( 'strtoupper', array_map( 'strval', $countries ) ), self::COUNTRIES );
	}

	/**
	 * @param string $status    Order status without wc-.
	 * @param int    $completed When the order was completed; 0 = not yet.
	 * @param int    $days      Days the button stays after that.
	 * @param int    $now       Now.
	 * @return string open | late | closed.
	 */
	public static function state( string $status, int $completed, int $days, int $now ): string {
		if ( in_array( $status, self::CLOSED, true ) ) {
			return 'closed';
		}
		return $completed > 0 && $now > $completed + max( 1, $days ) * 86400 ? 'late' : 'open';
	}

	/** The number at the start of a signed value, "31.5e7c…" => 31. A plain (int) would read that one as 315000000. */
	public static function number_of( string $signed ): int {
		return preg_match( '/^(\d{1,18})\.[a-f0-9]{32}$/', $signed, $m ) ? (int) $m[1] : 0;
	}

	/** One line or several, without addresses of websites: the confirmation must not carry somebody's advertising. */
	public static function plain( string $text, int $max ): string {
		$text = (string) preg_replace( '#\b(?:[a-z][a-z0-9+.-]*://|www\.)#i', '', $text );
		$text = trim( (string) preg_replace( '/[^\S\n]+/u', ' ', $text ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}

	/**
	 * The same statement sent twice (a double click, the back button) is one withdrawal.
	 *
	 * @param int      $order_id Order, 0 when unknown.
	 * @param string   $email    Email address.
	 * @param string   $order    Order number as typed.
	 * @param string[] $items    What is withdrawn.
	 * @param string   $note     Note.
	 */
	public static function key( int $order_id, string $email, string $order, array $items, string $note ): string {
		return sha1( implode( '|', array( $order_id ? $order_id : strtolower( trim( $email ) ) . '|' . strtolower( trim( $order ) ), implode( "\n", $items ), trim( $note ) ) ) );
	}
}
