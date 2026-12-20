<?php
/**
 * Ready-made bumps and promotions, and the notes under the bump preview.
 */

use PagaPress\Modules\Bumps\AdminPage as BumpsAdmin;
use PagaPress\Modules\Bumps\BumpConfig;
use PagaPress\Modules\Promotions\RuleSchema;

class EditorTemplatesTest extends PagaPress_TestCase {

	public function test_every_bump_template_is_a_valid_config(): void {
		$templates = BumpConfig::templates();
		$this->assertTrue( count( $templates ) >= 6 );
		foreach ( $templates as $key => $tpl ) {
			$this->assertTrue( '' !== $tpl['label'] && '' !== $tpl['hint'] && '' !== $tpl['headline'] && '' !== $tpl['checkbox_label'], $key . ' has its wording' );
			$this->assertTrue( in_array( $tpl['slot'], BumpConfig::slots(), true ), $key . ' uses a real position' );
			$config = BumpConfig::from_template( $key );
			$this->assertSame( array_keys( BumpConfig::defaults() ), array_keys( $config ), $key . ' has exactly the config fields' );
			$this->assertSame( 0, $config['offer_id'], $key . ' leaves the product to the merchant' );
			$clean = BumpConfig::sanitize( array_merge( $config, array( 'offer_id' => 7 ) ) );
			foreach ( array( 'headline', 'description', 'checkbox_label', 'discount_type', 'discount_value', 'slot' ) as $field ) {
				$this->assertSame( $config[ $field ], $clean[ $field ], $key . ': saving keeps ' . $field );
			}
			if ( 'none' === $tpl['discount_type'] ) {
				$this->assertSame( 0.0, $tpl['discount_value'], $key . ' has no stray discount value' );
			}
		}
	}

	public function test_unknown_bump_template_gives_the_plain_defaults(): void {
		$this->assertSame( BumpConfig::defaults(), BumpConfig::from_template( 'nope' ) );
		$this->assertSame( BumpConfig::defaults(), BumpConfig::from_template( '' ) );
	}

	public function test_preview_note_warns_only_when_the_customer_sees_something_else(): void {
		$this->assertSame( '', BumpsAdmin::preview_note( true, 'percent', 20.0, 18.0 ), 'a working discount needs no note' );
		$this->assertSame( '', BumpsAdmin::preview_note( true, 'none', 20.0, 20.0 ), 'no discount at the normal price needs no note' );
		$this->assertTrue( false !== strpos( BumpsAdmin::preview_note( false, 'percent', 20.0, 18.0 ), 'will not see' ), 'a product that cannot be bought is called out first' );
		$this->assertTrue( false !== strpos( BumpsAdmin::preview_note( true, 'fixed_price', 20.0, 20.0 ), 'does not lower' ), 'a fixed price above the product price' );
		$this->assertTrue( false !== strpos( BumpsAdmin::preview_note( true, 'percent', 20.0, 0.0 ), 'free' ), '100% off' );
	}

	public function test_every_promotion_template_can_be_saved_as_it_is(): void {
		$templates = RuleSchema::templates();
		$this->assertTrue( count( $templates ) >= 6 );
		$types = array();
		foreach ( $templates as $key => $tpl ) {
			$rule = $tpl['rule'];
			$this->assertTrue( '' !== $tpl['label'] && '' !== $tpl['hint'], $key . ' has a label and a hint' );
			$this->assertSame( 0, $rule['id'], $key . ' is a new rule' );
			$this->assertSame( 'active', $rule['status'] );
			$this->assertSame( array(), RuleSchema::errors( $rule ), $key . ' passes validation' );
			$this->assertSame( $rule, RuleSchema::normalize( $rule ), $key . ' is already normalized' );
			$this->assertSame( array_keys( RuleSchema::defaults() ), array_keys( $rule ), $key . ' has every rule field' );
			$types[ $rule['type'] ] = true;
		}
		foreach ( array( 'cart', 'shipping', 'tiers', 'bogo', 'product' ) as $type ) {
			$this->assertTrue( isset( $types[ $type ] ), 'there is a template of type ' . $type );
		}
	}

	public function test_promotion_templates_keep_their_conditions_and_tiers(): void {
		$t = RuleSchema::templates();
		$this->assertSame( array( array( array( 'type' => 'subtotal', 'op' => 'gte', 'value' => 50.0 ) ) ), $t['spend_save']['rule']['conditions'] );
		$this->assertSame( array( array( array( 'type' => 'first_order', 'op' => 'is', 'value' => true ) ) ), $t['first_order']['rule']['conditions'] );
		$this->assertSame( array( 3, 5, 10 ), array_values( array_map( static function ( $x ) { return $x['min']; }, $t['bulk']['rule']['tiers']['tiers'] ) ) );
		$this->assertTrue( $t['bulk']['rule']['display']['table'] );
		$this->assertSame( 2, $t['bogo']['rule']['bogo']['buy_qty'] );
		$this->assertTrue( $t['sale']['rule']['targets']['exclude_sale'] );
	}
}
