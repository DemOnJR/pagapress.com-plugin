<?php
/**
 * Pure logic for rule-based thank-you content blocks: normalisation and selection.
 *
 * No WordPress calls (HTML must be sanitised by the caller before normalize()). Conditions reuse Rules.
 * Unit-tested in tests/unit/UpsellsContentBlocksTest.php.
 *
 * Block shape: ['id'=>string, 'title'=>string, 'heading'=>string, 'html'=>string, 'position'=>before|after,
 *               'priority'=>int, 'enabled'=>bool, 'conditions'=>Rules conditions].
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Upsells;

defined( 'ABSPATH' ) || exit;

final class ContentBlocks {

	const POSITIONS = array( 'before', 'after' );
	const MAX       = 50;

	/**
	 * Normalise a list of raw blocks. Blocks without any content are dropped.
	 *
	 * @param mixed    $raw   List of blocks.
	 * @param callable $newid Generates an id for blocks without one: fn( int $index ): string.
	 */
	public static function normalize( $raw, ?callable $newid = null ): array {
		$out  = array();
		$seen = array();
		foreach ( is_array( $raw ) ? array_values( $raw ) : array() as $i => $b ) {
			if ( ! is_array( $b ) || ! empty( $b['delete'] ) ) {
				continue;
			}
			$html = trim( (string) ( $b['html'] ?? '' ) );
			if ( '' === $html ) {
				continue;
			}
			$id = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) ( $b['id'] ?? '' ) ) );
			$id = substr( (string) $id, 0, 20 );
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				$id = $newid ? substr( preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $newid( $i ) ) ), 0, 20 ) : 'b' . $i;
			}
			$seen[ $id ] = true;
			$position    = (string) ( $b['position'] ?? 'after' );
			$out[]       = array(
				'id'         => $id,
				'title'      => self::line( $b['title'] ?? '' ),
				'heading'    => self::line( $b['heading'] ?? '' ),
				'html'       => $html,
				'position'   => in_array( $position, self::POSITIONS, true ) ? $position : 'after',
				'priority'   => is_numeric( $b['priority'] ?? null ) ? (int) $b['priority'] : 10,
				'enabled'    => ! array_key_exists( 'enabled', $b ) || ( ! empty( $b['enabled'] ) && 'no' !== $b['enabled'] ),
				'conditions' => Rules::normalize_conditions( $b['conditions'] ?? array() ),
			);
			if ( count( $out ) >= self::MAX ) {
				break;
			}
		}
		return $out;
	}

	private static function line( $s ): string {
		return substr( trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $s ) ) ), 0, 200 );
	}

	/**
	 * Every enabled block for a position whose conditions match, highest priority first (ties keep list order).
	 *
	 * @param array  $blocks   Normalised blocks.
	 * @param array  $ctx      Order context (see Rules).
	 * @param string $position before|after.
	 */
	public static function select( array $blocks, array $ctx, string $position ): array {
		$matches = array();
		foreach ( array_values( $blocks ) as $i => $b ) {
			if ( empty( $b['enabled'] ) || ( $b['position'] ?? 'after' ) !== $position || '' === trim( (string) ( $b['html'] ?? '' ) ) ) {
				continue;
			}
			if ( ! Rules::matches( (array) ( $b['conditions'] ?? array() ), $ctx ) ) {
				continue;
			}
			$b['_i']   = $i;
			$matches[] = $b;
		}
		usort(
			$matches,
			static function ( $a, $b ) {
				return (int) $a['priority'] === (int) $b['priority'] ? ( $a['_i'] <=> $b['_i'] ) : ( (int) $b['priority'] <=> (int) $a['priority'] );
			}
		);
		return array_map(
			static function ( $b ) {
				unset( $b['_i'] );
				return $b;
			},
			$matches
		);
	}

	/** "Maria" as "M.", for a preview that does not need the whole name. */
	public static function initial( string $name ): string {
		$name = trim( $name );
		$name = mb_substr( $name, 0, 1 );
		// WordPress stands in for mb_substr() where PHP has no mbstring, but not for mb_strtoupper().
		return '' === $name ? '' : ( function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $name ) : strtoupper( $name ) ) . '.';
	}

	/** "maria@example.com" as "m…@example.com". */
	public static function short_email( string $email ): string {
		$at = strrpos( $email, '@' );
		return false === $at || 0 === $at ? '' : mb_substr( $email, 0, 1 ) . '…' . substr( $email, $at );
	}

	/**
	 * Replace merge tags in block HTML. Values must already be escaped by the caller.
	 *
	 * @param string $html Block HTML.
	 * @param array  $tags tag (without braces) => escaped value.
	 */
	public static function merge( string $html, array $tags ): string {
		$map = array();
		foreach ( $tags as $k => $v ) {
			$map[ '{' . $k . '}' ] = (string) $v;
		}
		return strtr( $html, $map );
	}
}
