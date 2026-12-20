<?php
/**
 * Email editor templates and step sanitizing; product ids used by bump rules.
 */

use PagaPress\Modules\Bumps\AdminPage as BumpsAdmin;
use PagaPress\Modules\Recovery\Admin\Page;
use PagaPress\Modules\Recovery\MergeTags;
use PagaPress\Modules\Recovery\Sequence;

class EditorsTest extends PagaPress_TestCase {

	public function test_every_template_is_a_sendable_email(): void {
		$templates = Sequence::templates();
		$this->assertTrue( count( $templates ) >= 5 );
		foreach ( $templates as $key => $tpl ) {
			$this->assertTrue( '' !== $tpl['label'] && '' !== $tpl['subject'] && '' !== $tpl['heading'], $key . ' has label, subject and heading' );
			$checked = Sequence::check( array( array_merge( Sequence::blank_step(), $tpl, array( 'enabled' => true ) ) ) );
			$this->assertCount( 0, $checked['issues'], $key . ' passes the save checks (subject and a link back to the cart)' );
			foreach ( MergeTags::used( $tpl['subject'] . $tpl['preheader'] . $tpl['heading'] . $tpl['body'] ) as $tag ) {
				$this->assertTrue( in_array( $tag, MergeTags::TAGS, true ), $key . ' uses only known merge tags: ' . $tag );
			}
		}
		$this->assertTrue( $templates['discount']['coupon'], 'the discount template switches the coupon on' );
	}

	public function test_clean_step_is_shared_by_save_and_preview(): void {
		$step = Page::clean_step(
			array(
				'enabled' => '1',
				'delay'   => '5000',
				'unit'    => 'weeks',
				'subject' => 'Hello {first_name}',
				'body'    => '<p>Hi</p>',
				'coupon'  => '',
				'extra'   => 'dropped',
			)
		);
		$this->assertSame( 999, $step['delay'] );
		$this->assertSame( 'hours', $step['unit'] );
		$this->assertTrue( $step['enabled'] );
		$this->assertFalse( $step['coupon'] );
		$this->assertFalse( isset( $step['extra'] ) );
		$this->assertSame( array_keys( Sequence::blank_step() ), array_keys( $step ), 'same fields as a stored step' );
	}

	public function test_rule_product_ids_come_only_from_product_conditions(): void {
		$rules = array(
			array(
				'conditions' => array(
					array( 'type' => 'product_in_cart', 'value' => array( 12, '15', 0 ) ),
					array( 'type' => 'subtotal_gte', 'value' => 40 ),
					array( 'type' => 'category_in_cart', 'value' => array( 99 ) ),
				),
			),
			array( 'conditions' => array( array( 'type' => 'any_product_in_cart', 'value' => array( 15, 20 ) ) ) ),
			array( 'conditions' => array( array( 'type' => 'unknown', 'value' => array( 77 ) ) ) ),
			array(),
		);
		$this->assertSame( array( 12, 15, 20 ), BumpsAdmin::rule_product_ids( $rules ) );
		$this->assertSame( array(), BumpsAdmin::rule_product_ids( array() ) );
	}
}
