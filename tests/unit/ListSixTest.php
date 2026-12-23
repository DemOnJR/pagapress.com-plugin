<?php

use PagaPress\Modules\Promotions\CartContext;
use PagaPress\Modules\Promotions\Engine;
use PagaPress\Modules\Promotions\Limits;
use PagaPress\Modules\Promotions\CatalogPrices;
use PagaPress\Modules\Promotions\RuleSchema;

/** Usage limits, choices in offers, failed payments, STOP and delivery reminders (1.7.0). */
class ListSixTest extends PagaPress_TestCase {

	private function limited( array $limits, array $used ): array {
		$rules = RuleSchema::compile( array( array( 'id' => 7, 'name' => 'First hundred', 'type' => 'cart', 'discount' => array( 'type' => 'percent', 'value' => 10 ), 'limits' => $limits ) ) )['rules'];
		$ctx   = CartContext::from_array( array( 'lines' => array( 'a' => array( 'product_id' => 1, 'price' => 100, 'qty' => 1 ) ), 'now' => 1767225600, 'uses' => static function ( $id ) use ( $used ) { return 7 === $id ? $used : array(); } ) );
		return ( new Engine() )->run( $ctx, $rules );
	}

	public function test_a_promotion_stops_after_its_last_order() {
		$this->assertEquals( 10.0, $this->limited( array( 'total' => 100 ), array( 'all' => 99, 'mine' => 5 ) )['savings'] );
		$res = $this->limited( array( 'total' => 100 ), array( 'all' => 100, 'mine' => 0 ) );
		$this->assertEquals( 0.0, $res['savings'] );
		$this->assertSame( 'limit_total', $res['trace'][0]['reason'] );
	}

	public function test_a_customer_gets_it_only_so_often() {
		$this->assertEquals( 10.0, $this->limited( array( 'customer' => 1 ), array( 'all' => 500, 'mine' => 0 ) )['savings'] );
		$res = $this->limited( array( 'customer' => 1 ), array( 'all' => 500, 'mine' => 1 ) );
		$this->assertEquals( 0.0, $res['savings'] );
		$this->assertSame( 'limit_customer', $res['trace'][0]['reason'] );
	}

	public function test_no_limit_asks_nobody() {
		$this->assertEquals( 10.0, $this->limited( array(), array( 'all' => 9999, 'mine' => 9999 ) )['savings'] );
		$this->assertFalse( Limits::has( RuleSchema::normalize( array( 'limits' => array( 'total' => '', 'customer' => -3 ) ) ) ) );
	}

	public function test_prices_for_everybody_leave_out_what_a_customer_may_use_once() {
		$rule = array( 'id' => 1, 'name' => 'Sale', 'type' => 'product', 'discount' => array( 'type' => 'percent', 'value' => 10 ) );
		$this->assertCount( 1, CatalogPrices::public_rules( RuleSchema::compile( array( $rule + array( 'limits' => array( 'total' => 5 ) ) ) )['rules'] ) );
		$this->assertCount( 0, CatalogPrices::public_rules( RuleSchema::compile( array( $rule + array( 'limits' => array( 'customer' => 1 ) ) ) )['rules'] ) );
		$this->assertTrue( RuleSchema::needs_history( RuleSchema::normalize( $rule + array( 'limits' => array( 'customer' => 1 ) ) ) ) );
	}
}
