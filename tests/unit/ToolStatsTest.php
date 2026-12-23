<?php
/**
 * Per-tool stats maths, Overview alerts and the cart recovery health alerts.
 */

use PagaPress\Admin\ToolStats;
use PagaPress\Admin\Overview;
use PagaPress\Modules\Recovery\Admin\Alerts;

class ToolStatsTest extends PagaPress_TestCase {

	public function test_days_accepts_only_known_ranges(): void {
		$this->assertSame( 30, ToolStats::days( array() ) );
		$this->assertSame( 7, ToolStats::days( array( 'days' => '7' ) ) );
		$this->assertSame( 90, ToolStats::days( array( 'days' => 90 ) ) );
		$this->assertSame( 30, ToolStats::days( array( 'days' => '365' ) ) );
		$this->assertSame( 30, ToolStats::days( array( 'days' => 'x' ) ) );
	}

	public function test_range_covers_local_days_and_the_period_before(): void {
		// 2026-12-20 10:00 UTC, site at UTC+2 → local 12:00, today starts 2026-12-19 22:00 UTC.
		$now = gmmktime( 10, 0, 0, 12, 20, 2026 );
		$r   = ToolStats::range( 7, $now, new DateTimeZone( '+02:00' ) );
		$this->assertSame( '2026-12-13 22:00:00', $r['from'] );
		$this->assertSame( '2026-12-20 21:59:59', $r['to'] );
		$this->assertSame( '2026-12-06 22:00:00', $r['prev_from'] );
		$this->assertSame( '2026-12-13 21:59:59', $r['prev_to'] );
		$this->assertSame( '2026-12-14', $r['start_date'] );

		// West of UTC: 2026-12-20 03:00 UTC at UTC-5 is still 2026-12-19 locally.
		$r = ToolStats::range( 1, gmmktime( 3, 0, 0, 12, 20, 2026 ), new DateTimeZone( '-05:00' ) );
		$this->assertSame( '2026-12-19 05:00:00', $r['from'] );
		$this->assertSame( '2026-12-20 04:59:59', $r['to'] );
	}

	public function test_range_starts_at_midnight_also_across_a_clock_change(): void {
		// Rome, 26 October 2026: the clocks went back the day before, so the week has 169 hours.
		$r = ToolStats::range( 7, gmmktime( 10, 0, 0, 10, 26, 2026 ), new DateTimeZone( 'Europe/Rome' ) );
		$this->assertSame( '2026-10-19 22:00:00', $r['from'] );
		$this->assertSame( '2026-10-26 22:59:59', $r['to'] );
		$this->assertSame( '2026-10-12 22:00:00', $r['prev_from'] );
		$this->assertSame( '2026-10-19 21:59:59', $r['prev_to'] );
		$this->assertSame( '2026-10-20', $r['start_date'] );
	}

	public function test_rate_and_delta(): void {
		$this->assertTrue( null === ToolStats::rate( 3, 0 ) );
		$this->assertSame( 25.0, ToolStats::rate( 1, 4 ) );
		$this->assertSame( 50.0, ToolStats::delta( 15, 10 ) );
		$this->assertSame( -100.0, ToolStats::delta( 0, 10 ) );
		$this->assertSame( 0.0, ToolStats::delta( 0, 0 ) );
		$this->assertTrue( null === ToolStats::delta( 5, 0 ), 'no previous value: no comparison' );
	}

	public function test_revenue_by_tool_only_lists_tools_that_are_on(): void {
		$totals = array(
			'bump_revenue'   => array( 'count' => 4, 'sum' => 40.5, 'orders' => 3 ),
			'cart_recovered' => array( 'count' => 2, 'sum' => 120.0, 'orders' => 2 ),
			'promo_applied'  => array( 'count' => 5, 'sum' => 30.0, 'orders' => 4 ),
		);
		$rows = ToolStats::revenue_by_tool( $totals, array( 'bumps', 'recovery', 'promotions' ) );
		$this->assertSame( array( 'bumps', 'recovery', 'promotions' ), array_column( $rows, 'key' ) );
		$this->assertSame( array( 3, 2, 4 ), array_column( $rows, 'orders' ), 'distinct orders, not event rows' );
		$this->assertSame( array( 40.5, 120.0, 30.0 ), array_column( $rows, 'value' ) );
		$this->assertSame( array( 'added', 'added', 'cost' ), array_column( $rows, 'kind' ) );

		$rows = ToolStats::revenue_by_tool( array(), array( 'upsells' ) );
		$this->assertSame( array( 'upsells', 'next_coupon' ), array_column( $rows, 'key' ), 'zero rows still listed for tools that are on' );
		$this->assertSame( array( 0.0, 0.0 ), array_column( $rows, 'value' ) );
	}

	public function test_core_alerts_flag_classic_only_tools_on_block_checkout(): void {
		$support = array( 'fields' => 'none', 'checkout' => 'partial', 'bumps' => 'full' );
		$titles  = array( 'fields' => 'Checkout fields' );
		$this->assertCount( 0, Overview::core_alerts( $support, $titles, array( 'fields', 'bumps' ), false ) );
		$out = Overview::core_alerts( $support, $titles, array( 'fields', 'checkout', 'bumps' ), true );
		$this->assertCount( 1, $out );
		$this->assertContains( 'Checkout fields', $out[0][1] );
		$this->assertCount( 0, Overview::core_alerts( $support, $titles, array( 'checkout' ), true ) );
	}

	public function test_recovery_alerts(): void {
		$urls = array( 'health' => 'H', 'sequence' => 'S' );
		$this->assertCount( 0, Alerts::build( array( 'stale' => false, 'enabled_steps' => 3, 'failed_7d' => 0, 'from' => 'shop@example.com' ), $urls ) );

		$out = Alerts::build( array( 'stale' => true, 'enabled_steps' => 0, 'failed_7d' => 2, 'from' => '' ), $urls );
		$this->assertSame( array( 'error', 'warning', 'warning', 'warning' ), array_column( $out, 0 ) );
		$this->assertSame( 'H', $out[0][2] );
		$this->assertSame( 'S', $out[1][2] );
		$this->assertContains( '2 cart recovery emails failed', $out[2][1] );
		$this->assertContains( 'From address', $out[3][1] );

		$one = Alerts::build( array( 'failed_7d' => 1 ), $urls );
		$this->assertContains( '1 cart recovery email failed', $one[0][1] );
	}
}
