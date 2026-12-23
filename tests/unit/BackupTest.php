<?php
/** Settings as a file: numbers of products in another shop, and files that are not ours (1.8.0). */

use PagaPress\Backup;

require_once dirname( __DIR__, 2 ) . '/includes/Backup.php';

class BackupTest extends PagaPress_TestCase {

	public function test_numbers_are_replaced_where_they_mean_a_product_or_category(): void {
		$map = static function ( string $kind, int $id ) {
			return 9 === $id ? 0 : $id + ( 'product' === $kind ? 100 : 200 );
		};
		$rule = array(
			'id'         => 1,
			'priority'   => 5,
			'type'       => 'product',
			'discount'   => array( 'type' => 'percent', 'value' => 10 ),
			'targets'    => array( 'products' => array( 1, 9, 2 ), 'categories' => array( 3 ) ),
			'gift'       => array( 'product_id' => 4 ),
			'conditions' => array( array( array( 'type' => 'products', 'op' => 'any', 'value' => array( 5 ) ), array( 'type' => 'subtotal', 'op' => 'gte', 'value' => 50 ) ) ),
		);
		$new  = Backup::map_ids( $rule, $map );
		$this->assertSame( array( 101, 102 ), $new['targets']['products'], 'a missing one is left out' );
		$this->assertSame( array( 203 ), $new['targets']['categories'] );
		$this->assertSame( 104, $new['gift']['product_id'] );
		$this->assertSame( array( 105 ), $new['conditions'][0][0]['value'] );
		$this->assertSame( 50, $new['conditions'][0][1]['value'], 'an amount is not a product' );
		$this->assertSame( array( 1, 5, 10 ), array( $new['id'], $new['priority'], $new['discount']['value'] ) );
		$bump = Backup::map_ids( array( 'offer_id' => 1, 'rules' => array( array( 'conditions' => array( array( 'type' => 'category_in_cart', 'value' => array( 3 ) ), array( 'type' => 'item_count_gte', 'value' => 3 ) ) ) ) ), $map );
		$this->assertSame( array( 101, array( 203 ), 3 ), array( $bump['offer_id'], $bump['rules'][0]['conditions'][0]['value'], $bump['rules'][0]['conditions'][1]['value'] ) );
		$cart = Backup::map_ids( array( 'tier1_type' => 'free_gift', 'tier1_value' => 1, 'tier2_type' => 'percent', 'tier2_value' => 5 ), $map );
		$this->assertSame( array( 101, 5 ), array( $cart['tier1_value'], $cart['tier2_value'] ), 'the gift of a goal, not its percentage' );
	}

	public function test_only_our_own_files_are_read(): void {
		$this->assertSame( 'file', Backup::read( 'hello' ) );
		$this->assertSame( 'file', Backup::read( '{"type":"something","parts":{}}' ) );
		$this->assertSame( 'newer', Backup::read( '{"type":"paga-settings","format":99,"parts":{}}' ) );
		$file = Backup::read( "\xEF\xBB\xBF" . '{"type":"paga-settings","format":1,"parts":{"bumps":[{"id":1}],"evil":[1],"fields":"x"}}' );
		$this->assertSame( array( 'bumps' ), array_keys( $file['parts'] ) );
		$this->assertSame( array( 'bumps' => 1 ), Backup::counts( $file ) );
	}
}
