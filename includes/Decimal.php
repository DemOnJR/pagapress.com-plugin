<?php
/**
 * Amounts and percentages as people type them: "2,5", "2.5" or "1.250,00".
 *
 * A browser in another language than the shop drops the comma from a number box without a word, so "2,5" becomes 25.
 * Amounts therefore go in a text box that shows the shop's own decimal sign, like WooCommerce's price boxes, and are
 * read here. Only for what comes out of a form: a stored value always has a point.
 *
 * assets/js/admin/admin.js reads them by the same rules.
 *
 * @package PagaPress
 */

namespace PagaPress;

defined( 'ABSPATH' ) || exit;

final class Decimal {

	/** The decimal sign of the shop (WooCommerce → Settings → General). */
	public static function sign(): string {
		return function_exists( 'wc_get_price_decimal_separator' ) && ',' === wc_get_price_decimal_separator() ? ',' : '.';
	}

	/**
	 * The number in a text, or null when there is none.
	 *
	 * With one sign that is not the shop's, "1.250" is a thousand and more, and "12.5" is twelve and a half.
	 *
	 * @param mixed  $text Unslashed form value; a number is returned as it is.
	 * @param string $sign Decimal sign to expect. Default: the shop's.
	 */
	public static function parse( $text, string $sign = '' ): ?float {
		if ( is_int( $text ) || is_float( $text ) ) {
			return (float) $text;
		}
		if ( ! is_string( $text ) ) {
			return null;
		}
		$sign = '' !== $sign ? $sign : self::sign();
		$text = (string) preg_replace( '/[\s\x{00A0}\x{2009}\x{202F}\'\x{2019}]+/u', '', $text );
		$text = (string) preg_replace( '/%$/', '', str_replace( "\u{2212}", '-', $text ) );
		if ( ! preg_match( '/^[+-]?[0-9.,]*[0-9][0-9.,]*$/', $text ) ) {
			return null;
		}
		$dots   = substr_count( $text, '.' );
		$commas = substr_count( $text, ',' );
		$point  = '';
		if ( $dots && $commas ) {
			$point = strrpos( $text, '.' ) > strrpos( $text, ',' ) ? '.' : ','; // The last one is the decimal sign.
			if ( ( '.' === $point ? $dots : $commas ) > 1 ) {
				return null;
			}
		} elseif ( 1 === $dots + $commas ) {
			$point = $dots ? '.' : ',';
			if ( $point !== $sign && preg_match( '/^[+-]?[1-9][0-9]{0,2}[.,][0-9]{3}$/', $text ) ) {
				$point = '';
			}
		}
		$parts = '' === $point ? array( $text ) : explode( $point, $text );
		if ( ! preg_match( '/^[+-]?(?:[0-9]*|[0-9]{1,3}(?:[.,][0-9]{2,3})*[.,][0-9]{3})$/', $parts[0] ) ) {
			return null; // Such as "1.2.3".
		}
		return (float) ( str_replace( array( '.', ',' ), '', $parts[0] ) . ( isset( $parts[1] ) ? '.' . $parts[1] : '' ) );
	}

	/**
	 * A stored number with the shop's decimal sign, for a box.
	 *
	 * @param mixed $value Number, or '' / null for an empty box.
	 */
	public static function show( $value ): string {
		// Before PHP 8 a number can turn into text with the comma of the server's language.
		return is_scalar( $value ) ? str_replace( array( '.', ',' ), self::sign(), (string) $value ) : '';
	}

	/** What a box says about itself when its text is no number. */
	public static function help(): string {
		/* translators: %s: example of a number, with the decimal sign of the shop */
		return sprintf( __( 'Type a number, for example %s', 'paga' ), self::show( 2.5 ) );
	}

	/**
	 * A box for an amount or percentage. Everything in it is escaped.
	 *
	 * @param string $id       Element id.
	 * @param string $name     Input name.
	 * @param mixed  $value    Stored number, or '' / null.
	 * @param string $attr     Extra attributes, already escaped.
	 * @param bool   $negative Whether it may be below zero (the number keys of a phone have no minus).
	 */
	public static function box( string $id, string $name, $value, string $attr = '', bool $negative = false ): string {
		return '<input type="text" inputmode="' . ( $negative ? 'text' : 'decimal' ) . '" autocomplete="off" class="small-text pagapress-decimal" pattern="' . ( $negative ? '-?' : '' ) . '[0-9.,\s]*%?" title="' . esc_attr( self::help() ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( self::show( $value ) ) . '"' . ( '' !== $attr ? ' ' . trim( $attr ) : '' ) . ' />';
	}

	/** Whether a setting of the type "number" takes parts of a whole, such as an amount or a percentage. */
	public static function field( array $field ): bool {
		$step = (string) ( $field['step'] ?? '1' );
		return 'any' === $step || ( is_numeric( $step ) && 0.0 !== fmod( (float) $step, 1.0 ) );
	}
}
