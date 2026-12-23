<?php
/**
 * WCAG 2.x colour contrast helpers. Pure PHP, no WordPress calls.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Checkout;

defined( 'ABSPATH' ) || exit;

final class Contrast {

	const AA_TEXT = 4.5;
	const AA_UI   = 3.0;

	/**
	 * Normalise #rgb / #rrggbb to lowercase #rrggbb. Returns '' for invalid input.
	 */
	public static function normalize( string $hex ): string {
		$hex = strtolower( trim( $hex ) );
		if ( preg_match( '/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $hex, $m ) ) {
			return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
		}
		return preg_match( '/^#[0-9a-f]{6}$/', $hex ) ? $hex : '';
	}

	/** @return int[] [r,g,b] 0-255 */
	public static function rgb( string $hex ): array {
		$hex = self::normalize( $hex );
		if ( '' === $hex ) {
			return array( 0, 0, 0 );
		}
		return array( hexdec( substr( $hex, 1, 2 ) ), hexdec( substr( $hex, 3, 2 ) ), hexdec( substr( $hex, 5, 2 ) ) );
	}

	public static function to_hex( array $rgb ): string {
		return sprintf( '#%02x%02x%02x', max( 0, min( 255, (int) round( $rgb[0] ) ) ), max( 0, min( 255, (int) round( $rgb[1] ) ) ), max( 0, min( 255, (int) round( $rgb[2] ) ) ) );
	}

	/** Relative luminance per WCAG 2.x. */
	public static function luminance( string $hex ): float {
		$out = array();
		foreach ( self::rgb( $hex ) as $channel ) {
			$c     = $channel / 255;
			$out[] = $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
		}
		return 0.2126 * $out[0] + 0.7152 * $out[1] + 0.0722 * $out[2];
	}

	/** Contrast ratio 1..21. */
	public static function ratio( string $a, string $b ): float {
		$l1 = self::luminance( $a );
		$l2 = self::luminance( $b );
		return ( max( $l1, $l2 ) + 0.05 ) / ( min( $l1, $l2 ) + 0.05 );
	}

	/** Best readable text colour (#ffffff or #000000-ish) on a background. */
	public static function readable_on( string $bg, string $light = '#ffffff', string $dark = '#111111' ): string {
		return self::ratio( $light, $bg ) >= self::ratio( $dark, $bg ) ? $light : $dark;
	}

	/** Does a page of this colour need light text? */
	public static function is_dark( string $bg ): bool {
		$bg = self::normalize( $bg );
		return '' !== $bg && '#ffffff' === self::readable_on( $bg );
	}

	/**
	 * Darken or lighten $fg (towards black or white, whichever increases contrast with $bg)
	 * until the ratio reaches $min. Returns the adjusted colour.
	 */
	public static function ensure( string $fg, string $bg, float $min = self::AA_TEXT ): string {
		$fg = self::normalize( $fg );
		if ( '' === $fg ) {
			return self::readable_on( $bg );
		}
		if ( self::ratio( $fg, $bg ) >= $min ) {
			return $fg;
		}
		$target = self::luminance( $bg ) > 0.18 ? array( 0, 0, 0 ) : array( 255, 255, 255 );
		$rgb    = self::rgb( $fg );
		for ( $i = 1; $i <= 20; $i++ ) {
			$t   = $i / 20;
			$mix = array(
				$rgb[0] + ( $target[0] - $rgb[0] ) * $t,
				$rgb[1] + ( $target[1] - $rgb[1] ) * $t,
				$rgb[2] + ( $target[2] - $rgb[2] ) * $t,
			);
			$hex = self::to_hex( $mix );
			if ( self::ratio( $hex, $bg ) >= $min ) {
				return $hex;
			}
		}
		return self::to_hex( $target );
	}
}
