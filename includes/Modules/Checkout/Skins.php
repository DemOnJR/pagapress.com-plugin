<?php
/**
 * Skin definitions (CSS-variable themes) and the variable builder. Pure PHP.
 *
 * Every skin is checked for WCAG AA contrast in tests/unit/CheckoutSkinsTest.php:
 * text/muted/primary/danger/success vs bg and surface >= 4.5, primary-contrast vs primary >= 4.5,
 * border vs bg and surface >= 3 (non-text UI contrast, WCAG 1.4.11).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Checkout;

defined( 'ABSPATH' ) || exit;

final class Skins {

	const FONTS = array(
		'inherit' => 'inherit',
		'system'  => '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif',
		'serif'   => 'Georgia, Cambria, "Times New Roman", Times, serif',
	);

	/** @return array<string,array<string,string>> skin id => tokens */
	public static function all(): array {
		return array(
			'clean'   => array(
				'label'            => 'Clean',
				'bg'               => '#ffffff',
				'surface'          => '#f6f8fa',
				'text'             => '#1b1f24',
				'muted'            => '#57606a',
				'border'           => '#7d8590',
				'primary'          => '#0f62d6',
				'primary-contrast' => '#ffffff',
				'danger'           => '#c11f2a',
				'success'          => '#1a7f37',
				'radius'           => '8px',
				'shadow'           => '0 1px 3px rgba(27,31,36,.12)',
			),
			'bold'    => array(
				'label'            => 'Bold',
				'bg'               => '#ffffff',
				'surface'          => '#f5f1ff',
				'text'             => '#111111',
				'muted'            => '#4a4a57',
				'border'           => '#6e6e7c',
				'primary'          => '#6d28d9',
				'primary-contrast' => '#ffffff',
				'danger'           => '#b4141e',
				'success'          => '#15712f',
				'radius'           => '14px',
				'shadow'           => '0 10px 30px rgba(76,29,149,.14)',
			),
			'minimal' => array(
				'label'            => 'Minimal',
				'bg'               => '#ffffff',
				'surface'          => '#fafafa',
				'text'             => '#222222',
				'muted'            => '#595959',
				'border'           => '#767676',
				'primary'          => '#222222',
				'primary-contrast' => '#ffffff',
				'danger'           => '#b3261e',
				'success'          => '#1e6b34',
				'radius'           => '0px',
				'shadow'           => 'none',
			),
			'dark'    => array(
				'label'            => 'Dark',
				'bg'               => '#0d1117',
				'surface'          => '#161b22',
				'text'             => '#e6edf3',
				'muted'            => '#9da7b3',
				'border'           => '#768390',
				'primary'          => '#58a6ff',
				'primary-contrast' => '#0d1117',
				'danger'           => '#ff7b72',
				'success'          => '#56d364',
				'radius'           => '8px',
				'shadow'           => '0 8px 24px rgba(0,0,0,.5)',
			),
			'soft'    => array(
				'label'            => 'Soft',
				'bg'               => '#fffaf5',
				'surface'          => '#fbefe4',
				'text'             => '#2d2a26',
				'muted'            => '#5f564d',
				'border'           => '#8c7f72',
				'primary'          => '#a3431c',
				'primary-contrast' => '#ffffff',
				'danger'           => '#b0251c',
				'success'          => '#2a6b35',
				'radius'           => '18px',
				'shadow'           => '0 6px 20px rgba(120,72,40,.12)',
			),
		);
	}

	public static function get( string $id ): array {
		$all = self::all();
		return $all[ $id ] ?? $all['clean'];
	}

	/** @return array<string,string> id => label */
	public static function options(): array {
		$out = array();
		foreach ( self::all() as $id => $skin ) {
			$out[ $id ] = $skin['label'];
		}
		return $out;
	}

	/**
	 * Build the CSS custom properties for a skin + merchant overrides.
	 * A custom primary colour is accepted, but the contrast colour is computed and the
	 * link colour is adjusted until it reaches AA on the skin background.
	 *
	 * @param string $skin Skin id.
	 * @param array  $opts primary (hex|''), radius (''|int px), font (inherit|system|serif).
	 * @return array<string,string> --pagapress-* => value
	 */
	public static function vars( string $skin, array $opts = array() ): array {
		$t       = self::get( $skin );
		$primary = Contrast::normalize( (string) ( $opts['primary'] ?? '' ) );
		$pc      = $t['primary-contrast'];
		if ( '' !== $primary ) {
			$pc = Contrast::readable_on( $primary, '#ffffff', '#111111' );
		} else {
			$primary = $t['primary'];
		}
		$radius = ( isset( $opts['radius'] ) && '' !== $opts['radius'] && is_numeric( $opts['radius'] ) ) ? max( 0, min( 40, (int) $opts['radius'] ) ) . 'px' : $t['radius'];
		$font   = self::FONTS[ $opts['font'] ?? 'inherit' ] ?? 'inherit';

		// A colour that hardly shows on this look (dark on dark, say) gets a lighter or darker edge and focus ring.
		// Any other colour is left alone: "initial" lets the stylesheets fall back to the colour itself.
		$ring      = Contrast::ensure( Contrast::ensure( $primary, $t['bg'], Contrast::AA_UI ), $t['surface'], Contrast::AA_UI );
		$focus_rgb = Contrast::rgb( $ring );
		return array(
			'--pagapress-bg'               => $t['bg'],
			'--pagapress-surface'          => $t['surface'],
			'--pagapress-text'             => $t['text'],
			'--pagapress-muted'            => $t['muted'],
			'--pagapress-border'           => $t['border'],
			'--pagapress-primary'          => $primary,
			'--pagapress-primary-contrast' => $pc,
			'--pagapress-ring'             => $ring === $primary ? 'initial' : $ring,
			// Links are on the page and on the order summary: readable on both.
			'--pagapress-link'             => Contrast::ensure( Contrast::ensure( $primary, $t['bg'], Contrast::AA_TEXT ), $t['surface'], Contrast::AA_TEXT ),
			'--pagapress-danger'           => $t['danger'],
			'--pagapress-success'          => $t['success'],
			'--pagapress-radius'           => $radius,
			'--pagapress-font'             => $font,
			'--pagapress-shadow'           => $t['shadow'],
			'--pagapress-focus'            => sprintf( '0 0 0 3px rgba(%d,%d,%d,.45)', $focus_rgb[0], $focus_rgb[1], $focus_rgb[2] ),
		);
	}

	/** Render vars as a CSS rule for $selector. Values are generated from whitelisted data only. */
	public static function css( string $selector, array $vars ): string {
		$lines = array();
		foreach ( $vars as $name => $value ) {
			$value   = str_replace( array( '<', '>', '{', '}', ';' ), '', (string) $value );
			$lines[] = $name . ':' . $value . ';';
		}
		return $selector . '{' . implode( '', $lines ) . '}';
	}
}
