<?php
/**
 * Admin dashboard (rendered on the `pagapress_admin_dashboard` action).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Analytics;

defined( 'ABSPATH' ) || exit;

final class Dashboard {

	/** @var Report */
	private $report;

	public function __construct( Report $report ) {
		$this->report = $report;
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$days    = Metrics::sanitize_days( isset( $_GET['days'] ) ? absint( $_GET['days'] ) : 30 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$summary = $this->report->summary( $days );
		$base    = admin_url( 'admin.php?page=pagapress-reports' );

		echo '<nav class="pagapress-range" aria-label="' . esc_attr__( 'Date range', 'paga' ) . '"><ul>';
		foreach ( Metrics::RANGES as $range ) {
			/* translators: %d: number of days */
			$label = sprintf( _n( 'Last %d day', 'Last %d days', $range, 'paga' ), $range );
			$curr  = $range === $days ? ' aria-current="page"' : '';
			echo '<li><a class="button' . ( $range === $days ? ' button-primary' : '' ) . '" href="' . esc_url( add_query_arg( 'days', $range, $base ) ) . '"' . $curr . '>' . esc_html( $label ) . '</a></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</ul></nav>';
		\PagaPress\Admin\ToolStats::currency_note();
		echo '<p class="description">' . esc_html__( 'Visits and clicks of people who manage the shop are not counted. Their real orders are.', 'paga' ) . '</p>';

		$this->render_kpis( $summary['kpis'] );
		$this->render_funnel( $summary['funnel'] );
		$this->render_chart( $summary['daily'] );
		$this->render_top( $summary['top'] );

		echo '<p class="description">' . esc_html__( 'Only paid orders count, on the day they were placed. Orders waiting for payment (a bank transfer, for example) are added once paid; failed, cancelled and fully refunded orders are left out, and partial refunds are subtracted. Days follow the site timezone.', 'paga' ) . '</p>';
		do_action( 'pagapress_analytics_dashboard_after', $summary );
	}

	private function money( $value ): string {
		if ( null === $value ) {
			return '—';
		}
		return wp_strip_all_tags( wc_price( (float) $value ) );
	}

	private function render_kpis( array $kpis ): void {
		$labels = array(
			'checkout_views'    => array( __( 'Checkout views', 'paga' ), 'int', __( 'Visits to the checkout, once per visitor a day', 'paga' ) ),
			'orders'            => array( __( 'Orders', 'paga' ), 'int', __( 'Paid orders placed in these days', 'paga' ) ),
			'conversion_rate'   => array( __( 'Checkout conversion', 'paga' ), 'pct', __( 'Paid orders for every 100 checkout views', 'paga' ) ),
			'aov'               => array( __( 'Average order value', 'paga' ), 'money', __( 'What a paid order is worth on average', 'paga' ) ),
			'bump_revenue'      => array( __( 'Order bump revenue', 'paga' ), 'money', __( 'Products added from order bumps, without tax', 'paga' ) ),
			'upsell_revenue'    => array( __( 'After-purchase revenue', 'paga' ), 'money', __( 'Paid after-purchase offers, without tax and shipping, minus refunds', 'paga' ) ),
			'recovered_revenue' => array( __( 'Recovered revenue', 'paga' ), 'money', __( 'Paid orders that came back from cart recovery', 'paga' ) ),
			'abandoned_carts'   => array( __( 'Abandoned carts', 'paga' ), 'int', __( 'Carts with an email address that were left without an order', 'paga' ) ),
		);
		echo '<h2 class="screen-reader-text">' . esc_html__( 'Key figures', 'paga' ) . '</h2>';
		echo '<ul class="pagapress-cards">';
		foreach ( $labels as $key => $def ) {
			if ( ! isset( $kpis[ $key ] ) ) {
				continue;
			}
			$kpi = $kpis[ $key ];
			switch ( $def[1] ) {
				case 'pct':
					$value = null === $kpi['value'] ? '—' : number_format_i18n( (float) $kpi['value'], 2 ) . '%';
					break;
				case 'money':
					$value = $this->money( $kpi['value'] );
					break;
				default:
					$value = number_format_i18n( (float) $kpi['value'] );
			}
			$delta = $kpi['delta'];
			if ( null === $delta ) {
				$delta_text  = __( 'no data for the previous period', 'paga' );
				$delta_class = 'flat';
			} else {
				$delta_class = $delta > 0 ? 'up' : ( $delta < 0 ? 'down' : 'flat' );
				/* translators: %s: signed percent change */
				$delta_text = sprintf( __( '%s vs previous period', 'paga' ), ( $delta > 0 ? '+' : '' ) . number_format_i18n( $delta, 1 ) . '%' );
			}
			// Abandoned carts going up is bad.
			if ( 'abandoned_carts' === $key && 'flat' !== $delta_class ) {
				$delta_class .= ' pagapress-delta--inverse';
			}
			echo '<li class="pagapress-card"><div class="pagapress-card__label">' . esc_html( $def[0] ) . '</div>';
			echo '<div class="pagapress-card__value">' . esc_html( $value ) . '</div>';
			echo '<div class="pagapress-delta pagapress-delta--' . esc_attr( $delta_class ) . '">' . esc_html( $delta_text ) . '</div>';
			echo '<div class="pagapress-card__note">' . esc_html( $def[2] ) . '</div></li>';
		}
		echo '</ul>';
	}

	private function render_funnel( array $funnel ): void {
		$labels = array(
			'checkout_view' => __( 'Checkout viewed', 'paga' ),
			'shipping'      => __( 'Shipping step', 'paga' ),
			'payment'       => __( 'Payment step', 'paga' ),
			'order_placed'  => __( 'Order placed', 'paga' ),
		);
		echo '<h2>' . esc_html__( 'Checkout funnel', 'paga' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'How many visitors reached each stage, each counted once.', 'paga' ) . '</p>';
		echo '<div class="pagapress-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Checkout funnel', 'paga' ) . '"><table class="widefat striped pagapress-funnel"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Stage', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Sessions', 'paga' ) . '</th><th scope="col">' . esc_html__( '% of checkout views', 'paga' ) . '</th><th scope="col">' . esc_html__( '% of previous stage', 'paga' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $funnel as $step ) {
			$pct = null === $step['of_start'] ? 0 : min( 100, (float) $step['of_start'] );
			echo '<tr><th scope="row">' . esc_html( $labels[ $step['key'] ] ?? $step['key'] ) . '</th>';
			echo '<td>' . esc_html( number_format_i18n( $step['count'] ) ) . '</td>';
			echo '<td><span class="pagapress-funnel__bar" aria-hidden="true"><span style="width:' . esc_attr( (string) $pct ) . '%"></span></span> ' . esc_html( null === $step['of_start'] ? '—' : number_format_i18n( (float) $step['of_start'], 1 ) . '%' ) . '</td>';
			echo '<td>' . esc_html( null === $step['of_prev'] ? '—' : number_format_i18n( (float) $step['of_prev'], 1 ) . '%' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		echo '<p class="description">' . esc_html__( 'Step stages are only recorded by the multi-step checkout layout; one-page and block checkouts go straight from view to order.', 'paga' ) . '</p>';
	}

	private function render_chart( array $daily ): void {
		$views  = 0;
		$orders = 0;
		foreach ( $daily as $d ) {
			$views  += $d['views'];
			$orders += $d['orders'];
		}
		echo '<h2>' . esc_html__( 'By day', 'paga' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Checkout views and paid orders on each day.', 'paga' ) . '</p>';
		echo '<div class="pagapress-chart-wrap">';
		echo '<p class="pagapress-chart-legend" aria-hidden="true"><span class="pagapress-chart-legend__bar"></span> ' . esc_html__( 'Checkout views (left axis)', 'paga' ) . ' <span class="pagapress-chart-legend__line"></span> ' . esc_html__( 'Orders (right axis)', 'paga' ) . '</p>';
		// Plain-text labels; Chart::svg() escapes every value it prints (esc_html/esc_attr).
		$chart_labels = array(
			'title'  => __( 'Checkout views and orders per day', 'paga' ),
			/* translators: 1: checkout views, 2: orders, 3: days */
			'desc'   => sprintf( __( '%1$s checkout views and %2$s orders over %3$s days. The data table below lists every day.', 'paga' ), number_format_i18n( $views ), number_format_i18n( $orders ), count( $daily ) ),
			'views'  => __( 'views', 'paga' ),
			'orders' => __( 'orders', 'paga' ),
		);
		echo Chart::svg( $daily, $chart_labels ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Chart::svg() escapes every value.
		echo '</div>';
		echo '<details class="pagapress-chart-table"><summary>' . esc_html__( 'Show data table', 'paga' ) . '</summary>';
		echo '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__( 'Checkout views, orders and revenue per day', 'paga' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Date', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Checkout views', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Orders', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Revenue', 'paga' ) . '</th></tr></thead><tbody>';
		foreach ( array_reverse( $daily ) as $d ) {
			echo '<tr><th scope="row">' . esc_html( date_i18n( get_option( 'date_format' ), strtotime( $d['date'] . ' 12:00:00' ) ) ) . '</th><td>' . esc_html( number_format_i18n( $d['views'] ) ) . '</td><td>' . esc_html( number_format_i18n( $d['orders'] ) ) . '</td><td>' . esc_html( $this->money( $d['revenue'] ) ) . '</td></tr>';
		}
		echo '</tbody></table></details>';
	}

	private function render_top( array $top ): void {
		echo '<h2>' . esc_html__( 'Top order bumps and after-purchase offers', 'paga' ) . '</h2>';
		if ( ! $top ) {
			echo '<p>' . esc_html__( 'No shopper saw an order bump or an after-purchase offer in this period.', 'paga' ) . '</p>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'Views: times an offer was seen, once per visitor a day. Accepts: times it was taken. Revenue: what paid orders got from it.', 'paga' ) . '</p>';
		echo '<div class="pagapress-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Top order bumps and after-purchase offers', 'paga' ) . '"><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Offer', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Type', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Views', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Accepts', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Accept rate', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Revenue', 'paga' ) . '</th></tr></thead><tbody>';
		foreach ( $top as $row ) {
			// Order bumps have an editor of their own.
			$bump = array( 'page' => 'pagapress-bumps', 'tab' => 'bumps', 'action' => 'edit', 'id' => $row['id'] );
			$link = 'bump' !== $row['type'] ? get_edit_post_link( $row['id'], 'raw' ) : ( get_post( $row['id'] ) ? add_query_arg( $bump, admin_url( 'admin.php' ) ) : '' );
			$name = $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $row['name'] ) . '</a>' : esc_html( $row['name'] );
			echo '<tr><th scope="row">' . $name . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			echo '<td>' . esc_html( 'bump' === $row['type'] ? __( 'Order bump', 'paga' ) : __( 'After-purchase offer', 'paga' ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( $row['views'] ) ) . '</td><td>' . esc_html( number_format_i18n( $row['accepts'] ) ) . '</td>';
			echo '<td>' . esc_html( null === $row['accept_rate'] ? '—' : number_format_i18n( (float) $row['accept_rate'], 1 ) . '%' ) . '</td>';
			echo '<td>' . esc_html( $this->money( $row['revenue'] ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
