<?php
/**
 * Dependency-free inline SVG chart: bars = checkout views (left axis), line = orders (right axis).
 *
 * Pure (only esc_* calls, stubbed in tests). The dashboard always prints an accessible data table next to it.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Analytics;

defined( 'ABSPATH' ) || exit;

final class Chart {

	const W      = 760;
	const H      = 260;
	const PAD_L  = 44;
	const PAD_R  = 44;
	const PAD_T  = 16;
	const PAD_B  = 34;

	/** Round a max value up to a "nice" axis maximum (1, 2, 5 × 10^n). */
	public static function nice_max( float $max ): float {
		if ( $max <= 0 ) {
			return 1.0;
		}
		$exp  = floor( log10( $max ) );
		$base = pow( 10, $exp );
		foreach ( array( 1, 2, 5, 10 ) as $m ) {
			if ( $max <= $m * $base ) {
				return (float) ( $m * $base );
			}
		}
		return (float) ( 10 * $base );
	}

	/**
	 * Render the SVG.
	 *
	 * @param array $series Output of Metrics::daily_series().
	 * @param array $labels ['title'=>..,'desc'=>..,'views'=>..,'orders'=>..].
	 * @return string SVG markup (escaped).
	 */
	public static function svg( array $series, array $labels ): string {
		$n         = count( $series );
		$plot_w    = self::W - self::PAD_L - self::PAD_R;
		$plot_h    = self::H - self::PAD_T - self::PAD_B;
		$max_views = 0;
		$max_ord   = 0;
		foreach ( $series as $p ) {
			$max_views = max( $max_views, (int) $p['views'] );
			$max_ord   = max( $max_ord, (int) $p['orders'] );
		}
		$top_v = self::nice_max( (float) $max_views );
		$top_o = self::nice_max( (float) $max_ord );
		$slot  = $n > 0 ? $plot_w / $n : $plot_w;
		$bar_w = max( 1.0, $slot * 0.7 );

		$out  = '<svg class="pagapress-chart" viewBox="0 0 ' . self::W . ' ' . self::H . '" role="img" aria-labelledby="pagapress-chart-title pagapress-chart-desc" preserveAspectRatio="xMidYMid meet" xmlns="http://www.w3.org/2000/svg">';
		$out .= '<title id="pagapress-chart-title">' . esc_html( $labels['title'] ?? '' ) . '</title>';
		$out .= '<desc id="pagapress-chart-desc">' . esc_html( $labels['desc'] ?? '' ) . '</desc>';

		// Grid + axis labels (4 steps).
		for ( $i = 0; $i <= 4; $i++ ) {
			$y    = self::PAD_T + $plot_h - ( $plot_h * $i / 4 );
			$out .= '<line class="pagapress-chart__grid" x1="' . self::PAD_L . '" x2="' . ( self::W - self::PAD_R ) . '" y1="' . self::f( $y ) . '" y2="' . self::f( $y ) . '" stroke="#dcdcde" stroke-width="1" />';
			$out .= '<text class="pagapress-chart__axis" x="' . ( self::PAD_L - 6 ) . '" y="' . self::f( $y + 4 ) . '" text-anchor="end" font-size="11" fill="#50575e">' . esc_html( self::num( $top_v * $i / 4 ) ) . '</text>';
			$out .= '<text class="pagapress-chart__axis" x="' . ( self::W - self::PAD_R + 6 ) . '" y="' . self::f( $y + 4 ) . '" text-anchor="start" font-size="11" fill="#50575e">' . esc_html( self::num( $top_o * $i / 4 ) ) . '</text>';
		}

		$points = array();
		$every  = max( 1, (int) ceil( $n / 10 ) );
		foreach ( $series as $i => $p ) {
			$cx = self::PAD_L + $slot * $i + $slot / 2;
			$bh = $plot_h * ( (int) $p['views'] / $top_v );
			$by = self::PAD_T + $plot_h - $bh;
			$out .= '<rect class="pagapress-chart__bar" x="' . self::f( $cx - $bar_w / 2 ) . '" y="' . self::f( $by ) . '" width="' . self::f( $bar_w ) . '" height="' . self::f( $bh ) . '" fill="#72aee6"><title>' . esc_html( $p['date'] . ': ' . (int) $p['views'] . ' ' . ( $labels['views'] ?? '' ) . ', ' . (int) $p['orders'] . ' ' . ( $labels['orders'] ?? '' ) ) . '</title></rect>';
			$points[] = self::f( $cx ) . ',' . self::f( self::PAD_T + $plot_h - $plot_h * ( (int) $p['orders'] / $top_o ) );
			if ( 0 === $i % $every ) {
				$out .= '<text class="pagapress-chart__axis" x="' . self::f( $cx ) . '" y="' . ( self::H - 12 ) . '" text-anchor="middle" font-size="11" fill="#50575e">' . esc_html( substr( (string) $p['date'], 5 ) ) . '</text>';
			}
		}
		if ( $points ) {
			$out .= '<polyline class="pagapress-chart__line" fill="none" stroke="#d63638" stroke-width="2" points="' . esc_attr( implode( ' ', $points ) ) . '" />';
			foreach ( $points as $pt ) {
				list( $x, $y ) = explode( ',', $pt );
				$out          .= '<circle class="pagapress-chart__dot" cx="' . esc_attr( $x ) . '" cy="' . esc_attr( $y ) . '" r="2.5" fill="#d63638" />';
			}
		}
		$out .= '</svg>';
		return $out;
	}

	private static function f( float $v ): string {
		return rtrim( rtrim( number_format( $v, 1, '.', '' ), '0' ), '.' );
	}

	private static function num( float $v ): string {
		return $v >= 10 || 0.0 === $v ? (string) (int) round( $v ) : rtrim( rtrim( number_format( $v, 2, '.', '' ), '0' ), '.' );
	}
}
