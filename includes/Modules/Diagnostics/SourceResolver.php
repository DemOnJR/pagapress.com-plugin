<?php
/**
 * Pure helpers for the hook inspector: which hooks to inspect, callback naming, file → plugin/theme mapping.
 *
 * No WordPress calls; paths and plugin names are injected.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Diagnostics;

defined( 'ABSPATH' ) || exit;

final class SourceResolver {

	/** Hooks inspected by exact name. */
	const EXACT_HOOKS = array(
		'woocommerce_before_checkout_form',
		'woocommerce_after_checkout_form',
		'woocommerce_checkout_fields',
		'woocommerce_thankyou',
		'woocommerce_before_thankyou',
		'woocommerce_payment_complete',
		'woocommerce_package_rates',
		'woocommerce_cart_calculate_fees',
		'woocommerce_before_calculate_totals',
	);

	/** Hooks inspected by prefix. */
	const PREFIX_HOOKS = array( 'woocommerce_checkout_', 'woocommerce_review_order_' );

	/** @var array */
	private $roots;

	/**
	 * @param array $roots [
	 *   'plugins'      => WP_PLUGIN_DIR,
	 *   'mu_plugins'   => WPMU_PLUGIN_DIR,
	 *   'themes'       => [theme root dirs],
	 *   'abspath'      => ABSPATH,
	 *   'plugin_names' => [folder or file slug => human name],
	 *   'theme_names'  => [stylesheet => human name],
	 *   'self'         => plugin folder of PagaPress (e.g. 'pagapress'),
	 * ].
	 */
	public function __construct( array $roots ) {
		$this->roots = $roots;
	}

	public static function normalize_path( string $path ): string {
		$path = str_replace( '\\', '/', $path );
		$path = preg_replace( '#/+#', '/', $path );
		return rtrim( (string) $path, '/' );
	}

	/**
	 * Hook names to inspect out of all registered hook names.
	 *
	 * @param string[] $all Registered hook names.
	 * @param string[] $exact Exact names.
	 * @param string[] $prefixes Prefixes.
	 * @return string[] Sorted unique names.
	 */
	public static function matching_hooks( array $all, array $exact = self::EXACT_HOOKS, array $prefixes = self::PREFIX_HOOKS ): array {
		$out = array();
		foreach ( $all as $name ) {
			$name = (string) $name;
			if ( in_array( $name, $exact, true ) ) {
				$out[] = $name;
				continue;
			}
			foreach ( $prefixes as $prefix ) {
				if ( 0 === strpos( $name, $prefix ) ) {
					$out[] = $name;
					break;
				}
			}
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		return $out;
	}

	/**
	 * Human-readable callback name.
	 *
	 * @param mixed $callback Callable as stored in WP_Hook.
	 */
	public static function callback_name( $callback ): string {
		if ( is_string( $callback ) ) {
			return $callback;
		}
		if ( $callback instanceof \Closure ) {
			return '{closure}';
		}
		if ( is_array( $callback ) && 2 === count( $callback ) ) {
			list( $target, $method ) = array_values( $callback );
			if ( is_object( $target ) ) {
				return get_class( $target ) . '->' . (string) $method;
			}
			return (string) $target . '::' . (string) $method;
		}
		if ( is_object( $callback ) ) {
			return get_class( $callback ) . '->__invoke';
		}
		return '(unknown)';
	}

	/**
	 * File + line of a callback via Reflection.
	 *
	 * @param mixed $callback Callable.
	 * @return array{file:string,line:int}
	 */
	public static function reflect( $callback ): array {
		try {
			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) && 2 === count( $callback ) ) {
				list( $target, $method ) = array_values( $callback );
				$ref = new \ReflectionMethod( $target, (string) $method );
			} elseif ( $callback instanceof \Closure || ( is_string( $callback ) && function_exists( $callback ) ) ) {
				$ref = new \ReflectionFunction( $callback );
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$ref = new \ReflectionMethod( $callback, '__invoke' );
			} else {
				return array( 'file' => '', 'line' => 0 );
			}
			$file = $ref->getFileName();
			return array(
				'file' => $file ? (string) $file : '',
				'line' => (int) $ref->getStartLine(),
			);
		} catch ( \Throwable $e ) {
			return array( 'file' => '', 'line' => 0 );
		}
	}

	/**
	 * Map a file to its origin.
	 *
	 * @return array{type:string,slug:string,name:string,rel:string}
	 */
	public function resolve( string $file ): array {
		$file = self::normalize_path( $file );
		if ( '' === $file ) {
			return array( 'type' => 'unknown', 'slug' => '', 'name' => 'PHP internal', 'rel' => '' );
		}

		$plugins = self::normalize_path( (string) ( $this->roots['plugins'] ?? '' ) );
		if ( '' !== $plugins && 0 === strpos( $file, $plugins . '/' ) ) {
			$rel   = substr( $file, strlen( $plugins ) + 1 );
			$parts = explode( '/', $rel );
			$slug  = count( $parts ) > 1 ? $parts[0] : preg_replace( '/\.php$/', '', $parts[0] );
			$names = (array) ( $this->roots['plugin_names'] ?? array() );
			$type  = ( isset( $this->roots['self'] ) && $slug === $this->roots['self'] ) ? 'self' : ( 'woocommerce' === $slug ? 'woocommerce' : 'plugin' );
			return array(
				'type' => $type,
				'slug' => $slug,
				'name' => isset( $names[ $slug ] ) ? (string) $names[ $slug ] : $slug,
				'rel'  => $rel,
			);
		}

		$mu = self::normalize_path( (string) ( $this->roots['mu_plugins'] ?? '' ) );
		if ( '' !== $mu && 0 === strpos( $file, $mu . '/' ) ) {
			$rel   = substr( $file, strlen( $mu ) + 1 );
			$parts = explode( '/', $rel );
			return array(
				'type' => 'mu-plugin',
				'slug' => count( $parts ) > 1 ? $parts[0] : preg_replace( '/\.php$/', '', $parts[0] ),
				'name' => count( $parts ) > 1 ? $parts[0] : $parts[0],
				'rel'  => $rel,
			);
		}

		foreach ( (array) ( $this->roots['themes'] ?? array() ) as $theme_root ) {
			$theme_root = self::normalize_path( (string) $theme_root );
			if ( '' !== $theme_root && 0 === strpos( $file, $theme_root . '/' ) ) {
				$rel   = substr( $file, strlen( $theme_root ) + 1 );
				$slug  = explode( '/', $rel )[0];
				$names = (array) ( $this->roots['theme_names'] ?? array() );
				return array(
					'type' => 'theme',
					'slug' => $slug,
					'name' => isset( $names[ $slug ] ) ? (string) $names[ $slug ] : $slug,
					'rel'  => $rel,
				);
			}
		}

		$abspath = self::normalize_path( (string) ( $this->roots['abspath'] ?? '' ) );
		if ( '' !== $abspath && 0 === strpos( $file, $abspath . '/' ) ) {
			$rel = substr( $file, strlen( $abspath ) + 1 );
			if ( 0 === strpos( $rel, 'wp-includes/' ) || 0 === strpos( $rel, 'wp-admin/' ) ) {
				return array( 'type' => 'core', 'slug' => 'wordpress', 'name' => 'WordPress', 'rel' => $rel );
			}
			return array( 'type' => 'other', 'slug' => '', 'name' => $rel, 'rel' => $rel );
		}

		return array( 'type' => 'unknown', 'slug' => '', 'name' => basename( $file ), 'rel' => $file );
	}
}
