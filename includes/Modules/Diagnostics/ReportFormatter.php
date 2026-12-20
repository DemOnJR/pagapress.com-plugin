<?php
/**
 * Pure: formats system-report sections as plain text and tails log content.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Diagnostics;

defined( 'ABSPATH' ) || exit;

final class ReportFormatter {

	/**
	 * @param array $sections [section title => [label => value|string[]]].
	 */
	public static function to_text( array $sections ): string {
		$out = array();
		foreach ( $sections as $title => $rows ) {
			$out[] = '### ' . $title . ' ###';
			foreach ( (array) $rows as $label => $value ) {
				if ( is_array( $value ) ) {
					$out[] = $label . ':' . ( $value ? '' : ' –' );
					foreach ( $value as $item ) {
						$out[] = '  - ' . self::scalar( $item );
					}
				} else {
					$out[] = $label . ': ' . self::scalar( $value );
				}
			}
			$out[] = '';
		}
		return rtrim( implode( "\n", $out ) ) . "\n";
	}

	private static function scalar( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'Yes' : 'No';
		}
		if ( null === $value || '' === $value ) {
			return '–';
		}
		return is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
	}

	/**
	 * Last $n non-empty lines of a text.
	 *
	 * @return string[]
	 */
	public static function tail( string $content, int $n ): array {
		$lines = preg_split( '/\r\n|\r|\n/', $content );
		$lines = array_values(
			array_filter(
				(array) $lines,
				static function ( $l ) {
					return '' !== trim( (string) $l );
				}
			)
		);
		return array_slice( $lines, -max( 0, $n ) );
	}
}
