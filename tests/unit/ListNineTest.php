<?php

use PagaPress\Modules\Promotions\CartContext;
use PagaPress\Modules\Promotions\Conditions;
use PagaPress\Modules\Promotions\RuleSchema;

/** Who may see a price, when a limit starts to count, and single shipping rates (1.8.1). */
class ListNineTest extends PagaPress_TestCase {

	private function groups( array $conditions ): array {
		return RuleSchema::normalize( array( 'type' => 'product', 'conditions' => $conditions ) )['conditions'];
	}

	public function test_prices_of_a_group_are_only_for_that_group() {
		$groups = $this->groups( array( array( array( 'type' => 'role', 'op' => 'in', 'value' => array( 'wholesale' ) ), array( 'type' => 'subtotal', 'op' => 'gte', 'value' => 500 ) ) ) );
		$this->assertCount( 1, $groups );
		$guest = new CartContext();
		$buyer = new CartContext();

		$buyer->customer = array_merge( $buyer->customer, array( 'logged_in' => true, 'roles' => array( 'wholesale' ) ) );
		$this->assertFalse( Conditions::for_shopper( $groups, $guest ) );
		$this->assertTrue( Conditions::for_shopper( $groups, $buyer ), 'the amount in the cart does not count here' );
	}

	public function test_a_promotion_for_everybody_is_shown_to_everybody() {
		$this->assertTrue( Conditions::for_shopper( array(), new CartContext() ) );
		$this->assertTrue( Conditions::for_shopper( $this->groups( array( array( array( 'type' => 'subtotal', 'op' => 'gte', 'value' => 50 ) ) ) ), new CartContext() ) );
	}

	public function test_a_single_shipping_rate_can_be_chosen() {
		$rule = RuleSchema::normalize( array( 'type' => 'shipping', 'shipping' => array( 'methods' => array( 'flat_rate:3', 'free_shipping', '<b>x</b>', array( 'no' ) ) ) ) );
		$this->assertContains( 'flat_rate:3', $rule['shipping']['methods'] );
		$this->assertContains( 'free_shipping', $rule['shipping']['methods'] );
		$this->assertFalse( strpos( implode( '', $rule['shipping']['methods'] ), '<' ) );
	}

	public function test_the_moment_a_limit_was_set_is_kept() {
		$this->assertSame( 1700000000, RuleSchema::normalize( array( 'limits' => array( 'total' => 5, 'since' => '1700000000' ) ) )['limits']['since'] );
		$this->assertSame( 0, RuleSchema::normalize( array( 'limits' => array( 'total' => 5 ) ) )['limits']['since'], 'a limit from before 1.8.1 counts as it did' );
	}
}
