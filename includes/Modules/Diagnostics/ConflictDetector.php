<?php
/**
 * Pure, data-driven conflict detection.
 *
 * A rule matches when ANY of its `when` groups matches; a group matches when ALL of its present
 * condition lists match, and each list matches when ANY of its entries is true:
 *   'plugins'   => [folder slugs]  (active)
 *   'options'   => [['name'=>..,'path'=>'a.b','compare'=>'truthy'|'in','values'=>[..]]]
 *   'constants' => [names] (defined and truthy)
 *   'server'    => [$_SERVER keys present]
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Diagnostics;

defined( 'ABSPATH' ) || exit;

final class ConflictDetector {

	/** @var array */
	private $env;

	/**
	 * @param array $env [
	 *   'plugins'   => string[] active plugin basenames (e.g. 'wp-rocket/wp-rocket.php'),
	 *   'option'    => callable(string $name): mixed,
	 *   'constants' => [name => value],
	 *   'server'    => array,
	 * ].
	 */
	public function __construct( array $env ) {
		$this->env = $env;
	}

	/** Folder slug of an active plugin basename ('hello.php' → 'hello'). */
	public static function slug( string $basename ): string {
		$basename = str_replace( '\\', '/', $basename );
		return false !== strpos( $basename, '/' ) ? explode( '/', $basename )[0] : preg_replace( '/\.php$/', '', $basename );
	}

	/** Read a nested value with a dot path. */
	public static function dig( $value, string $path ) {
		if ( '' === $path ) {
			return $value;
		}
		foreach ( explode( '.', $path ) as $key ) {
			if ( is_array( $value ) && array_key_exists( $key, $value ) ) {
				$value = $value[ $key ];
			} elseif ( is_object( $value ) && isset( $value->$key ) ) {
				$value = $value->$key;
			} else {
				return null;
			}
		}
		return $value;
	}

	private function active_slugs(): array {
		return array_map( array( __CLASS__, 'slug' ), (array) ( $this->env['plugins'] ?? array() ) );
	}

	private function option_matches( array $cond ): bool {
		$getter = $this->env['option'] ?? null;
		if ( ! is_callable( $getter ) || empty( $cond['name'] ) ) {
			return false;
		}
		$value   = self::dig( $getter( (string) $cond['name'] ), (string) ( $cond['path'] ?? '' ) );
		$compare = $cond['compare'] ?? 'truthy';
		if ( 'in' === $compare ) {
			return in_array( is_scalar( $value ) ? (string) $value : '', array_map( 'strval', (array) ( $cond['values'] ?? array() ) ), true );
		}
		if ( is_string( $value ) ) {
			return '' !== $value && '0' !== $value && 'no' !== strtolower( $value ) && 'off' !== strtolower( $value );
		}
		return ! empty( $value );
	}

	private function group_matches( array $group ): bool {
		$checked = false;
		if ( ! empty( $group['plugins'] ) ) {
			$checked = true;
			if ( ! array_intersect( (array) $group['plugins'], $this->active_slugs() ) ) {
				return false;
			}
		}
		if ( ! empty( $group['options'] ) ) {
			$checked = true;
			$any     = false;
			foreach ( (array) $group['options'] as $cond ) {
				if ( $this->option_matches( (array) $cond ) ) {
					$any = true;
					break;
				}
			}
			if ( ! $any ) {
				return false;
			}
		}
		if ( ! empty( $group['constants'] ) ) {
			$checked   = true;
			$constants = (array) ( $this->env['constants'] ?? array() );
			$any       = false;
			foreach ( (array) $group['constants'] as $name ) {
				if ( ! empty( $constants[ $name ] ) ) {
					$any = true;
					break;
				}
			}
			if ( ! $any ) {
				return false;
			}
		}
		if ( ! empty( $group['server'] ) ) {
			$checked = true;
			$server  = (array) ( $this->env['server'] ?? array() );
			$any     = false;
			foreach ( (array) $group['server'] as $key ) {
				if ( isset( $server[ $key ] ) && '' !== $server[ $key ] ) {
					$any = true;
					break;
				}
			}
			if ( ! $any ) {
				return false;
			}
		}
		return $checked;
	}

	/**
	 * Matching rules.
	 *
	 * @param array $rules Rules (see ConflictRules::all()).
	 * @return array Matching rules, each with 'matched_plugins' (names of matching active plugins).
	 */
	public function detect( array $rules ): array {
		$found  = array();
		$active = $this->active_slugs();
		foreach ( $rules as $rule ) {
			foreach ( (array) ( $rule['when'] ?? array() ) as $group ) {
				if ( $this->group_matches( (array) $group ) ) {
					$plugins = array();
					foreach ( (array) ( $rule['when'] ?? array() ) as $g ) {
						$plugins = array_merge( $plugins, array_intersect( (array) ( $g['plugins'] ?? array() ), $active ) );
					}
					$rule['matched_plugins'] = array_values( array_unique( $plugins ) );
					$found[]                 = $rule;
					break;
				}
			}
		}
		return $found;
	}

	/**
	 * Whether HTTP response headers show a cache HIT (page-level caching).
	 *
	 * @param array $headers Lower-cased header => value.
	 * @return string Header that indicates caching, or ''.
	 */
	public static function cache_hit_header( array $headers ): string {
		$headers = array_change_key_case( $headers, CASE_LOWER );
		foreach ( array( 'x-cache', 'cf-cache-status', 'x-litespeed-cache', 'x-proxy-cache', 'x-sg-cache', 'x-wpe-cached', 'x-kinsta-cache', 'x-varnish-cache', 'x-fastcgi-cache', 'x-nginx-cache', 'x-cache-status', 'x-rocket-nginx-serving-static' ) as $name ) {
			if ( ! isset( $headers[ $name ] ) ) {
				continue;
			}
			$value = strtolower( is_array( $headers[ $name ] ) ? implode( ',', $headers[ $name ] ) : (string) $headers[ $name ] );
			if ( false !== strpos( $value, 'hit' ) ) {
				return $name . ': ' . $value;
			}
		}
		if ( isset( $headers['age'] ) && (int) $headers['age'] > 0 ) {
			return 'age: ' . (int) $headers['age'];
		}
		return '';
	}

	/**
	 * Result of requesting the checkout twice, each time with a new marker that a fresh page repeats.
	 *
	 * @param int    $code    HTTP status of the second response.
	 * @param array  $headers Its headers.
	 * @param string $body    Its body.
	 * @param string $first   Marker sent with the first request.
	 * @param string $second  Marker sent with the second request.
	 * @return array{0:string,1:string} Verdict (cached|fresh|redirect|error|unknown) and detail.
	 */
	public static function cache_verdict( int $code, array $headers, string $body, string $first, string $second ): array {
		$hit = self::cache_hit_header( $headers );
		if ( '' !== $hit ) {
			return array( 'cached', $hit );
		}
		if ( $code >= 300 && $code < 400 ) {
			$headers = array_change_key_case( $headers, CASE_LOWER );
			$to      = $headers['location'] ?? '';
			return array( 'redirect', (string) ( is_array( $to ) ? end( $to ) : $to ) );
		}
		if ( 200 !== $code ) {
			return array( 'error', 'HTTP ' . $code );
		}
		if ( false !== strpos( $body, $second ) ) {
			return array( 'fresh', '' );
		}
		// The marker of the first request, or of an earlier test.
		return false !== strpos( $body, $first ) || false !== strpos( $body, 'paga-cache-test' ) ? array( 'cached', '' ) : array( 'unknown', '' );
	}
}
