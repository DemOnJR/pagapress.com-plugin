<?php
/**
 * Lists callbacks attached to the key checkout hooks, with their priority and the plugin/theme they come from.
 *
 * Read-only: inspects $wp_filter, never adds/removes callbacks.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Diagnostics;

defined( 'ABSPATH' ) || exit;

final class HookInspector {

	const SNAPSHOT = 'pagapress_diag_hook_snapshot';

	public static function resolver(): SourceResolver {
		$plugin_names = array();
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( get_plugins() as $basename => $data ) {
			$slug                  = false !== strpos( $basename, '/' ) ? dirname( $basename ) : preg_replace( '/\.php$/', '', $basename );
			$plugin_names[ $slug ] = $data['Name'];
		}
		$theme_names = array();
		$theme       = wp_get_theme();
		$theme_names[ $theme->get_stylesheet() ] = $theme->get( 'Name' );
		if ( $theme->parent() ) {
			$theme_names[ $theme->get_template() ] = $theme->parent()->get( 'Name' );
		}
		$theme_roots = array_values( array_unique( array_map( 'strval', (array) get_theme_roots() ) ) );
		$theme_roots = array_map(
			static function ( $root ) {
				return 0 === strpos( $root, '/' ) && is_dir( $root ) ? $root : WP_CONTENT_DIR . $root;
			},
			$theme_roots
		);
		$theme_roots[] = get_theme_root();
		return new SourceResolver(
			array(
				'plugins'      => WP_PLUGIN_DIR,
				'mu_plugins'   => defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : '',
				'themes'       => array_unique( $theme_roots ),
				'abspath'      => ABSPATH,
				'plugin_names' => $plugin_names,
				'theme_names'  => $theme_names,
				'self'         => basename( PAGAPRESS_DIR ),
			)
		);
	}

	/**
	 * Collect the current request's callbacks.
	 *
	 * @return array<string,array<int,array>> hook => rows.
	 */
	public static function collect(): array {
		global $wp_filter;
		$resolver = self::resolver();
		$hooks    = (array) apply_filters( 'pagapress_diagnostics_inspected_hooks', SourceResolver::matching_hooks( array_keys( (array) $wp_filter ) ) );
		$abspath  = SourceResolver::normalize_path( ABSPATH );
		$out      = array();
		foreach ( $hooks as $hook ) {
			if ( empty( $wp_filter[ $hook ] ) || ! is_object( $wp_filter[ $hook ] ) || empty( $wp_filter[ $hook ]->callbacks ) ) {
				continue;
			}
			$rows = array();
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( (array) $callbacks as $cb ) {
					$fn     = $cb['function'] ?? null;
					$loc    = SourceResolver::reflect( $fn );
					$source = $resolver->resolve( $loc['file'] );
					$file   = SourceResolver::normalize_path( $loc['file'] );
					if ( '' !== $abspath && 0 === strpos( $file, $abspath . '/' ) ) {
						$file = substr( $file, strlen( $abspath ) + 1 );
					}
					$rows[] = array(
						'priority' => (int) $priority,
						'callback' => SourceResolver::callback_name( $fn ),
						'args'     => (int) ( $cb['accepted_args'] ?? 1 ),
						'type'     => $source['type'],
						'source'   => $source['name'],
						'file'     => $file,
						'line'     => $loc['line'],
					);
				}
			}
			if ( $rows ) {
				$out[ $hook ] = $rows;
			}
		}
		return $out;
	}

	/** Store a snapshot taken on the front end (checkout page), where most checkout hooks are registered. */
	public static function save_snapshot( string $url ): void {
		set_transient(
			self::SNAPSHOT,
			array(
				'time'  => time(),
				'url'   => $url,
				'hooks' => self::collect(),
			),
			DAY_IN_SECONDS
		);
	}

	public static function snapshot(): ?array {
		$snap = get_transient( self::SNAPSHOT );
		return is_array( $snap ) && isset( $snap['hooks'] ) ? $snap : null;
	}
}
