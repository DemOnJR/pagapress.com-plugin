<?php
/**
 * Statistics follow the order: unpaid, failed and refunded orders do not count, nothing is counted twice.
 */

use PagaPress\Admin\ToolStats;
use PagaPress\Modules\Analytics\Repository as Events;
use PagaPress\Modules\Bumps\Module as Bumps;
use PagaPress\Modules\Bumps\Repository as BumpRepo;
use PagaPress\Modules\Recovery\Conversion;
use PagaPress\OrderStats;

class OrderStatsTest extends PagaPress_TestCase {

	private function row( int $id, string $event, float $value, int $object = 0 ): array {
		return array( 'id' => $id, 'event' => $event, 'session' => 's', 'object_id' => $object, 'value' => $value, 'created_at' => '2026-12-01 10:00:00' );
	}

	public function test_only_paid_orders_count(): void {
		$paid = array( 'processing', 'completed' );
		$this->assertTrue( OrderStats::counts( 'processing', $paid, false ) );
		$this->assertTrue( OrderStats::counts( 'shipped', $paid, true ), 'custom status after payment' );
		$this->assertTrue( OrderStats::counts( 'on-hold', $paid, true ) );
		$this->assertFalse( OrderStats::counts( 'on-hold', $paid, false ), 'bank transfer not received' );
		foreach ( array( 'pending', 'failed', 'cancelled', 'refunded', 'trash', 'checkout-draft' ) as $status ) {
			$this->assertFalse( OrderStats::counts( $status, $paid, true ), $status );
		}
	}

	public function test_bump_revenue_after_refunds(): void {
		$this->assertEquals( array( 5 => 15.0, 6 => 4.0 ), OrderStats::bump_totals( array( array( 5, 10, 0 ), array( 5, 8, 3 ), array( 6, 4, 0 ) ), 100 ) );
		$this->assertSame( array(), OrderStats::bump_totals( array( array( 5, 10, 10 ) ), 50 ), 'refunded bump is gone' );
		$this->assertEquals( array( 5 => 0.0 ), OrderStats::bump_totals( array( array( 5, 0, 0 ) ), 50 ), 'a free bump still counts as an order' );
		$this->assertEquals( array( 5 => 6.0, 6 => 2.0 ), OrderStats::bump_totals( array( array( 5, 15, 0 ), array( 6, 5, 0 ) ), 8 ), 'never more than the order brought in' );
	}

	public function test_failed_order_is_parked_and_comes_back_when_paid(): void {
		$rows = array( $this->row( 1, 'order_placed', 50 ), $this->row( 2, 'bump_revenue', 10, 7 ), $this->row( 3, 'checkout_view', 50 ) );
		$plan = Events::plan( $rows, false, 50, array( 7 => 10.0 ) );
		$this->assertEquals( array( 1 => array( 'off_order_placed', 50.0 ), 2 => array( 'off_bump_revenue', 10.0 ) ), $plan['update'] );

		$rows[0]['event'] = 'off_order_placed';
		$rows[1]['event'] = 'off_bump_revenue';
		$plan             = Events::plan( $rows, true, 50, array( 7 => 10.0 ) );
		$this->assertEquals( array( 1 => array( 'order_placed', 50.0 ), 2 => array( 'bump_revenue', 10.0 ) ), $plan['update'] );
	}

	public function test_partial_refund_lowers_values_and_a_second_run_changes_nothing(): void {
		$rows = array( $this->row( 1, 'order_placed', 50 ), $this->row( 2, 'bump_revenue', 10, 7 ), $this->row( 3, 'cart_recovered', 50, 9 ), $this->row( 4, 'promo_applied', 5, 2 ) );
		$plan = Events::plan( $rows, true, 40, array() );
		$this->assertEquals( array( 1 => array( 'order_placed', 40.0 ), 2 => array( 'off_bump_revenue', 0.0 ), 3 => array( 'cart_recovered', 40.0 ) ), $plan['update'] );
		foreach ( $plan['update'] as $id => $c ) {
			$rows[ $id - 1 ]['event'] = $c[0];
			$rows[ $id - 1 ]['value'] = $c[1];
		}
		$this->assertSame( array( 'update' => array(), 'insert' => array() ), Events::plan( $rows, true, 40, array() ) );
	}

	public function test_bump_added_on_a_second_attempt_is_recorded_with_the_order(): void {
		$plan = Events::plan( array( $this->row( 1, 'order_placed', 50 ) ), true, 50, array( 7 => 10.0 ) );
		$this->assertSame( 'bump_revenue', $plan['insert'][0]['event'] );
		$this->assertSame( '2026-12-01 10:00:00', $plan['insert'][0]['created_at'] );
		$this->assertSame( array(), Events::plan( array( $this->row( 1, 'upsell_revenue', 50, 3 ) ), true, 50, array( 7 => 10.0 ) )['insert'] );
	}

	public function test_bump_counters_move_by_the_difference(): void {
		$this->assertEquals( array( 7 => array( 1, 10.0 ) ), BumpRepo::deltas( array(), array( 7 => 10.0 ) ) );
		$this->assertEquals( array( 7 => array( 0, -4.0 ) ), BumpRepo::deltas( array( 7 => 10.0 ), array( 7 => 6.0 ) ) );
		$this->assertEquals( array( 7 => array( -1, -6.0 ) ), BumpRepo::deltas( array( 7 => 6.0 ), array() ) );
		$this->assertSame( array(), BumpRepo::deltas( array( 7 => 6.0 ), array( 7 => 6.0 ) ) );
		$this->assertEquals( array( 7 => 12.0 ), Bumps::counted_before( array( 'items' => array( array( 'bump_id' => 7, 'revenue' => 10 ), array( 'bump_id' => 7, 'revenue' => 2 ) ) ) ) );
		$this->assertSame( array(), Bumps::counted_before( '' ) );
	}

	public function test_an_old_order_does_not_close_todays_cart(): void {
		$order = 1000000;
		$this->assertTrue( Conversion::cart_precedes_order( $order - 600, $order - 5, $order ) );
		$this->assertFalse( Conversion::cart_precedes_order( $order + 7 * 86400, $order + 7 * 86400, $order ) );
		$this->assertFalse( Conversion::cart_precedes_order( $order - 600, $order + 86400, $order ), 'cart still in use a day later' );
	}

	public function test_added_total_takes_a_bump_in_a_recovered_order_once(): void {
		$totals = array(
			'bump_revenue'   => array( 'count' => 2, 'sum' => 30.0 ),
			'cart_recovered' => array( 'count' => 1, 'sum' => 100.0 ),
			'upsell_revenue' => array( 'count' => 1, 'sum' => 20.0 ),
		);
		$this->assertSame( 140.0, ToolStats::added( ToolStats::revenue_by_tool( $totals, array( 'bumps', 'recovery', 'upsells' ) ), 10.0 ) );
		$this->assertSame( 30.0, ToolStats::added( ToolStats::revenue_by_tool( $totals, array( 'bumps' ) ), 10.0 ), 'recovery is off: nothing is counted twice' );
	}
}
