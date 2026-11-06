<?php
/**
 * Template loader with theme overrides.
 *
 * Theme override path: yourtheme/pagapress/{name}.php
 *
 * @package PagaPress
 */

namespace PagaPress;

defined( 'ABSPATH' ) || exit;

final class Templates {

	public static function locate( string $name ): string {
		$name  = ltrim( preg_replace( '/\.php$/', '', $name ), '/' ) . '.php';
		$theme = locate_template( array( 'pagapress/' . $name ) );
		$path  = $theme ? $theme : PAGAPRESS_DIR . 'templates/' . $name;
		return (string) apply_filters( 'pagapress_template_path', $path, $name );
	}

	/**
	 * Render a template.
	 *
	 * @param string $name Template name without .php, e.g. 'sidecart/drawer'.
	 * @param array  $vars Variables extracted into template scope.
	 * @param bool   $echo Echo (true) or return (false).
	 * @return string
	 */
	public static function render( string $name, array $vars = array(), bool $echo = true ): string {
		$path = self::locate( $name );
		if ( ! is_readable( $path ) ) {
			return '';
		}
		$vars = (array) apply_filters( 'pagapress_template_vars', $vars, $name );
		ob_start();
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract
		extract( $vars, EXTR_SKIP );
		include $path;
		$html = (string) ob_get_clean();
		if ( $echo ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- templates escape their own output.
		}
		return $html;
	}
}
