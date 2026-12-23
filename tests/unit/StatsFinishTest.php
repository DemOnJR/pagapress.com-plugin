<?php
/**
 * Cart recovery overview maths, local date ranges and the all-offers list.
 */

use PagaPress\Admin\OffersHub;
use PagaPress\Admin\ToolStats;
use PagaPress\Modules\Recovery\Stats;

class StatsFinishTest extends PagaPress_TestCase {

	public function test_local_dates_match_the_gmt_range(): void {
		$now = gmmktime( 10, 0, 0, 12, 20, 2026 );
		$d   = ToolStats::local_dates( 7, $now, new DateTimeZone( '+02:00' ) );
		$this->assertSame( array( '2026-12-14', '2026-12-20', '2026-12-07', '2026-12-13' ), array( $d['from'], $d['to'], $d['prev_from'], $d['prev_to'] ) );
		$d = ToolStats::local_dates( 30, gmmktime( 3, 0, 0, 12, 20, 2026 ), new DateTimeZone( '-05:00' ) );
		$this->assertSame( '2026-12-19', $d['to'], 'west of UTC it is still yesterday' );
		$this->assertSame( '2026-11-20', $d['from'] );
		$this->assertSame( '2026-11-19', $d['prev_to'] );
	}

	public function test_steps_table_rates_and_off_steps(): void {
		$steps = array(
			1 => array( 'enabled' => true, 'subject' => 'Forgot something?' ),
			2 => array( 'enabled' => true, 'subject' => 'Still there?' ),
			3 => array( 'enabled' => false, 'subject' => '' ),
			4 => array( 'enabled' => false, 'subject' => 'Old' ),
		);
		$msg  = array(
			array( 'step' => '1', 'sent' => '10', 'clicks' => '4', 'failed' => '1' ),
			array( 'step' => '4', 'sent' => '2', 'clicks' => '0', 'failed' => '0' ),
		);
		$rec  = array( array( 'step' => '1', 'recovered' => '2', 'revenue' => '120.5' ) );
		$rows = Stats::steps_table( $msg, $rec, $steps );
		$this->assertSame( array( 1, 2, 4 ), array_column( $rows, 'step' ), 'off steps with nothing sent are left out' );
		$this->assertSame( 40.0, $rows[0]['click_rate'] );
		$this->assertSame( 20.0, $rows[0]['recovery_rate'] );
		$this->assertSame( 120.5, $rows[0]['revenue'] );
		$this->assertTrue( null === $rows[1]['click_rate'], 'nothing sent yet: no rate' );
		$this->assertFalse( $rows[2]['enabled'] );
	}

	public function test_top_products_counts_each_cart_once(): void {
		$carts = array(
			array( 'status' => 'abandoned', 'items' => array( array( 'product_id' => 7, 'name' => 'Beans', 'quantity' => 2, 'line_total' => 20, 'line_tax' => 2 ), array( 'product_id' => 7, 'name' => 'Beans', 'variation_id' => 9, 'quantity' => 1, 'line_total' => 10, 'line_tax' => 1 ) ) ),
			array( 'status' => 'recovered', 'items' => array( array( 'product_id' => 7, 'name' => 'Beans', 'quantity' => 1, 'line_total' => 10 ), array( 'product_id' => 8, 'name' => 'Mug', 'quantity' => 1, 'line_total' => 12 ) ) ),
			array( 'status' => 'abandoned', 'items' => array( array( 'product_id' => 0 ) ) ),
		);
		$top = Stats::top_products( $carts, 5 );
		$this->assertSame( array( 7, 8 ), array_column( $top, 'product_id' ) );
		$this->assertSame( 2, $top[0]['carts'], 'two lines of one product in a cart count as one cart' );
		$this->assertSame( 4.0, $top[0]['quantity'] );
		$this->assertSame( 43.0, $top[0]['value'] );
		$this->assertSame( 1, $top[0]['recovered'] );
		$this->assertCount( 1, Stats::top_products( $carts, 1 ) );
	}

	public function test_reasons_group_and_sort(): void {
		$rows = Stats::reasons( array( 'no_contact', 'below_min_total', 'no_contact' ), 3, array( 'suppressed' => 1, '' => 4 ) );
		$this->assertSame( array( 'not_eligible', 'holdout', 'no_contact', 'below_min_total', 'suppressed' ), array_column( $rows, 'code' ) );
		$this->assertSame( array( 4, 3, 2, 1, 1 ), array_column( $rows, 'count' ) );
		$this->assertSame( 'email', $rows[0]['kind'] );
		$this->assertSame( 'cart', $rows[1]['kind'] );
		$this->assertContains( 'control group', strtolower( $rows[1]['label'] ) );
		$this->assertCount( 0, Stats::reasons( array(), 0, array() ) );
	}

	public function test_all_offers_rows_get_the_same_stats_and_sort_by_revenue(): void {
		$items = array(
			array( 'type' => 'bump', 'id' => 1, 'title' => 'Filters' ),
			array( 'type' => 'upsell', 'id' => 1, 'title' => 'Kettle' ),
			array( 'type' => 'bump', 'id' => 2, 'title' => 'New' ),
		);
		$by = array(
			'bump_view'      => array( 1 => array( 'count' => 40, 'sum' => 0 ) ),
			'bump_accept'    => array( 1 => array( 'count' => 8, 'sum' => 72 ) ),
			'bump_revenue'   => array( 1 => array( 'count' => 6, 'sum' => 54 ) ),
			'upsell_view'    => array( 1 => array( 'count' => 20, 'sum' => 0 ) ),
			'upsell_accept'  => array( 1 => array( 'count' => 3, 'sum' => 72 ) ),
			'upsell_revenue' => array( 1 => array( 'count' => 2, 'sum' => 60 ) ),
		);
		$rows = OffersHub::with_stats( $items, $by );
		$this->assertSame( array( 'Kettle', 'Filters', 'New' ), array_column( $rows, 'title' ), 'ids of different kinds never mix' );
		$this->assertSame( 15.0, $rows[0]['rate'] );
		$this->assertSame( 20.0, $rows[1]['rate'] );
		$this->assertTrue( null === $rows[2]['rate'] );
		$this->assertSame( 0.0, $rows[2]['revenue'] );
	}
}
