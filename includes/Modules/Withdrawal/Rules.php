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
	 * The same form sent twice (a double click, the back button) is one withdrawal. The form carries a mark of its own, so
	 * the same words in a new form are a new withdrawal: somebody may give back one cup today and the other tomorrow.
	 *
	 * @param string $once   Mark of the form.
	 * @param string $ref    Signed reference of the order, '' without one.
	 * @param array  $values What was typed and ticked.
	 */
	public static function key( string $once, string $ref, array $values ): string {
		return sha1( $once . '|' . $ref . '|' . serialize( $values ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only hashed, never read back.
	}

	/**
	 * How many of an order line can still be withdrawn.
	 *
	 * @param float        $ordered  Quantity of the line.
	 * @param float        $refunded Refunded by the shop.
	 * @param float|null[] $sent     Quantities withdrawn before; null = all of it.
	 */
	public static function left( float $ordered, float $refunded, array $sent ): float {
		if ( in_array( null, $sent, true ) ) {
			return 0.0;
		}
		// What was withdrawn is refunded later: the same goods, so the larger of the two counts, not both.
		return max( 0.0, round( $ordered - max( $refunded, (float) array_sum( $sent ) ), 4 ) );
	}

	/** A quantity as typed, between one and what is left; '' = all that is left. */
	public static function quantity( string $typed, float $left ): float {
		$typed = str_replace( ',', '.', trim( $typed ) );
		if ( '' === $typed ) {
			return $left;
		}
		return is_numeric( $typed ) && $typed > 0 ? min( $left, (float) $typed ) : 0.0;
	}
}
