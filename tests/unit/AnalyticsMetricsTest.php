<?php

use PagaPress\Modules\Analytics\Chart;
use PagaPress\Modules\Analytics\EventSanitizer;
use PagaPress\Modules\Analytics\Ga4;
use PagaPress\Modules\Analytics\Metrics;

class AnalyticsMetricsTest extends PagaPress_TestCase {

	public function test_rate_and_aov() {
		$this->assertSame( 25.0, Metrics::rate( 1, 4 ) );
		$this->assertSame( null, Metrics::rate( 3, 0 ) );
		$this->assertSame( 33.33, Metrics::rate( 1, 3 ) );
		$this->assertSame( 50.0, Metrics::aov( 150, 3 ) );
		$this->assertSame( null, Metrics::aov( 150, 0 ) );
	}

	public function test_delta() {
		$this->assertSame( 50.0, Metrics::delta( 150.0, 100.0 ) );
		$this->assertSame( -25.0, Metrics::delta( 75.0, 100.0 ) );
		$this->assertSame( 0.0, Metrics::delta( 0.0, 0.0 ) );
		$this->assertSame( null, Metrics::delta( 5.0, 0.0 ) );
		$this->assertSame( null, Metrics::delta( null, 3.0 ) );
	}

	public function test_sanitize_days() {
		$this->assertSame( 7, Metrics::sanitize_days( '7' ) );
		$this->assertSame( 90, Metrics::sanitize_days( 90 ) );
		$this->assertSame( 30, Metrics::sanitize_days( 12 ) );
	}

	public function test_range_utc_and_offset() {
		$now = strtotime( '2026-11-05 10:30:00 UTC' );
		$r   = Metrics::range( 7, $now, 0 );
		$this->assertSame( '2026-10-30 00:00:00', $r['from'] );
		$this->assertSame( '2026-11-05 23:59:59', $r['to'] );
		$this->assertSame( '2026-10-23 00:00:00', $r['prev_from'] );
		$this->assertSame( '2026-10-29 23:59:59', $r['prev_to'] );
		$this->assertSame( '2026-10-30', $r['start_date'] );

		// UTC+2: local midnight is 22:00 UTC the day before.
		$r2 = Metrics::range( 1, $now, 7200 );
		$this->assertSame( '2026-11-04 22:00:00', $r2['from'] );
		$this->assertSame( '2026-11-05', $r2['start_date'] );

		// UTC-5 at 02:00 UTC is still the previous local day.
		$r3 = Metrics::range( 1, strtotime( '2026-11-05 02:00:00 UTC' ), -18000 );
		$this->assertSame( '2026-11-04', $r3['start_date'] );
		$this->assertSame( '2026-11-04 05:00:00', $r3['from'] );
	}

	public function test_kpis() {
		$cur  = array(
			'checkout_view'  => array( 'count' => 200, 'sum' => 0 ),
			'order_placed'   => array( 'count' => 10, 'sum' => 1000 ),
			'bump_revenue'   => array( 'count' => 3, 'sum' => 45.5 ),
			'upsell_revenue' => array( 'count' => 1, 'sum' => 20 ),
			'cart_recovered' => array( 'count' => 2, 'sum' => 130 ),
			'cart_abandoned' => array( 'count' => 8, 'sum' => 0 ),
		);
		$prev = array(
			'checkout_view' => array( 'count' => 100, 'sum' => 0 ),
			'order_placed'  => array( 'count' => 4, 'sum' => 400 ),
		);
		$k    = Metrics::kpis( $cur, $prev );
		$this->assertSame( 5.0, $k['conversion_rate']['value'] );
		$this->assertSame( 4.0, $k['conversion_rate']['previous'] );
		$this->assertSame( 25.0, $k['conversion_rate']['delta'] );
		$this->assertSame( 100.0, $k['aov']['value'] );
		$this->assertSame( 0.0, $k['aov']['delta'] );
		$this->assertSame( 45.5, $k['bump_revenue']['value'] );
		$this->assertSame( null, $k['bump_revenue']['delta'] );
		$this->assertSame( 130.0, $k['recovered_revenue']['value'] );
		$this->assertSame( 8.0, $k['abandoned_carts']['value'] );
		$this->assertSame( 100.0, $k['checkout_views']['delta'] );
	}

	public function test_funnel() {
		$f = Metrics::funnel( array( 'checkout_view' => 100, 'shipping' => 60, 'payment' => 30, 'order_placed' => 15 ) );
		$this->assertCount( 4, $f );
		$this->assertSame( 100.0, $f[0]['of_start'] );
		$this->assertSame( 60.0, $f[1]['of_start'] );
		$this->assertSame( 50.0, $f[2]['of_prev'] );
		$this->assertSame( 15.0, $f[3]['of_start'] );
		$empty = Metrics::funnel( array( 'checkout_view' => 0, 'order_placed' => 0 ) );
		$this->assertSame( null, $empty[1]['of_start'] );
	}

	public function test_daily_series_fills_gaps() {
		$rows = array(
			array( 'day' => '2026-11-01', 'event' => 'checkout_view', 'count' => 5, 'sum' => 0 ),
			array( 'day' => '2026-11-01', 'event' => 'order_placed', 'count' => 2, 'sum' => 40.5 ),
			array( 'day' => '2026-11-03', 'event' => 'checkout_view', 'count' => 1, 'sum' => 0 ),
		);
		$s    = Metrics::daily_series( $rows, '2026-10-31', 4 );
		$this->assertCount( 4, $s );
		$this->assertSame( '2026-10-31', $s[0]['date'] );
		$this->assertSame( 0, $s[0]['views'] );
		$this->assertSame( 5, $s[1]['views'] );
		$this->assertSame( 2, $s[1]['orders'] );
		$this->assertSame( 40.5, $s[1]['revenue'] );
		$this->assertSame( 0, $s[2]['views'] );
		$this->assertSame( '2026-11-03', $s[3]['date'] );
		$this->assertSame( 1, $s[3]['views'] );
	}

	public function test_top_objects() {
		$rows = array(
			array( 'event' => 'bump_view', 'object_id' => 7, 'count' => 10, 'sum' => 0 ),
			array( 'event' => 'bump_accept', 'object_id' => 7, 'count' => 2, 'sum' => 0 ),
			array( 'event' => 'bump_revenue', 'object_id' => 7, 'count' => 2, 'sum' => 19.98 ),
			array( 'event' => 'upsell_view', 'object_id' => 9, 'count' => 4, 'sum' => 0 ),
			array( 'event' => 'upsell_revenue', 'object_id' => 9, 'count' => 1, 'sum' => 50 ),
			array( 'event' => 'checkout_view', 'object_id' => 1, 'count' => 1, 'sum' => 0 ),
		);
		$top  = Metrics::top_objects( $rows );
		$this->assertCount( 2, $top );
		$this->assertSame( 'upsell', $top[0]['type'] );
		$this->assertSame( 50.0, $top[0]['revenue'] );
		$this->assertSame( 20.0, $top[1]['accept_rate'] );
		$this->assertSame( 19.98, $top[1]['revenue'] );
	}

	public function test_sanitizer_strips_pii() {
		$row = EventSanitizer::normalize(
			array(
				'session'    => 'abc<>123',
				'order_id'   => '12',
				'bump_id'    => '5',
				'value'      => '9.99',
				'email'      => 'a@b.com',
				'first_name' => 'Ann',
				'billing_city' => 'X',
				'note'       => 'contact me at ann@example.org',
				'step'       => 'shipping',
				'flag'       => true,
				'nested'     => array( 1 ),
				'name'       => 'Ann Lee',
				'product_name' => 'T-shirt',
			)
		);
		$this->assertSame( 'abc123', $row['session'] );
		$this->assertSame( 12, $row['order_id'] );
		$this->assertSame( 5, $row['object_id'] );
		$this->assertSame( 9.99, $row['value'] );
		$this->assertSame( array( 'step' => 'shipping', 'flag' => 1, 'product_name' => 'T-shirt' ), $row['meta'] );
		$this->assertTrue( EventSanitizer::is_pii_key( 'billing_email' ) );
		$this->assertTrue( EventSanitizer::is_pii_key( 'Phone' ) );
		$this->assertFalse( EventSanitizer::is_pii_key( 'shipping_method' ) );
		$this->assertFalse( EventSanitizer::is_pii_key( 'payment_method' ) );
	}

	public function test_event_names() {
		$this->assertTrue( EventSanitizer::is_valid_event( 'checkout_view' ) );
		$this->assertFalse( EventSanitizer::is_valid_event( 'Checkout View' ) );
		$this->assertFalse( EventSanitizer::is_valid_event( str_repeat( 'a', 41 ) ) );
		$this->assertTrue( EventSanitizer::is_view_event( 'bump_view' ) );
		$this->assertFalse( EventSanitizer::is_view_event( 'bump_accept' ) );
		$this->assertSame( 'payment', EventSanitizer::view_discriminator( array( 'step' => 'payment' ) ) );
	}

	public function test_ga4_payloads() {
		$lines = array(
			array( 'id' => 3, 'sku' => 'TS-1', 'name' => 'Tee', 'price' => 10, 'qty' => 2, 'category' => 'Shirts' ),
			array( 'id' => 4, 'sku' => '', 'name' => 'Cap', 'price' => 5.555, 'qty' => 1, 'variant' => 'Red' ),
		);
		$e     = Ga4::event( 'begin_checkout', 'EUR', $lines, array( 'coupon' => '' ) );
		$this->assertSame( 'begin_checkout', $e['event'] );
		$this->assertSame( 25.56, $e['ecommerce']['value'] );
		$this->assertSame( 'TS-1', $e['ecommerce']['items'][0]['item_id'] );
		$this->assertSame( '4', $e['ecommerce']['items'][1]['item_id'] );
		$this->assertSame( 'Red', $e['ecommerce']['items'][1]['item_variant'] );
		$this->assertFalse( isset( $e['ecommerce']['coupon'] ) );

		$p = Ga4::purchase( array( 'id' => 101, 'currency' => 'EUR', 'total' => 30.5, 'tax' => 5, 'shipping' => 4.9, 'coupon' => 'X', 'lines' => $lines ) );
		$this->assertSame( '101', $p['ecommerce']['transaction_id'] );
		$this->assertSame( 30.5, $p['ecommerce']['value'] );
		$this->assertSame( 'X', $p['ecommerce']['coupon'] );
		$this->assertCount( 2, $p['ecommerce']['items'] );
	}

	public function test_chart_svg() {
		$this->assertSame( 1.0, Chart::nice_max( 0 ) );
		$this->assertSame( 5.0, Chart::nice_max( 4.2 ) );
		$this->assertSame( 200.0, Chart::nice_max( 120 ) );
		$series = Metrics::daily_series( array( array( 'day' => '2026-11-02', 'event' => 'checkout_view', 'count' => 3, 'sum' => 0 ) ), '2026-11-01', 3 );
		$svg    = Chart::svg( $series, array( 'title' => 'T <x>', 'desc' => 'D', 'views' => 'views', 'orders' => 'orders' ) );
		$this->assertContains( 'role="img"', $svg );
		$this->assertContains( 'T &lt;x&gt;', $svg );
		$this->assertSame( 3, substr_count( $svg, '<rect' ) );
		$this->assertContains( '<polyline', $svg );
	}
}
