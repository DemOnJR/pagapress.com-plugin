<?php

use PagaPress\Modules\Recovery\MergeTags;

class RecoveryMergeTagsTest extends PagaPress_TestCase {

	private function vars( $coupon = '' ) {
		return array(
			'first_name'       => 'Ann <b>',
			'store_name'       => 'Shop & Co',
			'cart_total'       => '<span class="amount">$10.00</span>',
			'recovery_link'    => 'https://shop.test/?pagapress_rc=abc&s=1',
			'unsubscribe_link' => 'https://shop.test/?pagapress_unsub=1.sig',
			'coupon_code'      => $coupon,
			'coupon_expiry'    => 'May 1',
			'cart_items'       => '<table><tr><td>Hat</td><td>1</td></tr></table>',
			'checkout_button'  => MergeTags::button( 'https://shop.test/?pagapress_rc=abc&s=1', 'Finish' ),
		);
	}

	public function test_html_escapes_plain_values_but_keeps_html_tags() {
		$out = MergeTags::render( '<p>Hi {first_name} from {store_name}</p>{cart_items}<a href="{recovery_link}">go</a>', $this->vars() );
		$this->assertContains( 'Hi Ann &lt;b&gt; from Shop &amp; Co', $out );
		$this->assertContains( '<table><tr><td>Hat</td>', $out );
		$this->assertContains( 'href="https://shop.test/?pagapress_rc=abc&amp;s=1"', $out );
	}

	public function test_text_render_for_subjects() {
		$out = MergeTags::render_text( 'Your {store_name} cart: {cart_total}', $this->vars() );
		$this->assertSame( 'Your Shop & Co cart: $10.00', $out );
	}

	public function test_unknown_tags_left_alone() {
		$this->assertSame( 'a {nope} b', MergeTags::render( 'a {nope} b', $this->vars() ) );
	}

	public function test_coupon_conditionals() {
		$tpl = '{if_coupon}Code {coupon_code} until {coupon_expiry}.{/if_coupon}{if_no_coupon}No code.{/if_no_coupon}';
		$this->assertSame( 'No code.', MergeTags::render( $tpl, $this->vars() ) );
		$this->assertSame( 'Code SAVE10 until May 1.', MergeTags::render( $tpl, $this->vars( 'SAVE10' ) ) );
	}

	public function test_used_tags() {
		$this->assertSame( array( 'first_name', 'coupon_code' ), MergeTags::used( '{first_name} {coupon_code} {first_name} {zzz}' ) );
	}

	public function test_items_table() {
		$html = MergeTags::items_table(
			array(
				array(
					'name'  => 'Blue <Hat>',
					'qty'   => 2,
					'price' => '<span class="woocommerce-Price-amount">$20.00</span><script>x</script>',
					'sku'   => 'H-1',
					'meta'  => 'Size: L',
					'image' => 'https://img.test/a.jpg',
				),
			),
			array(
				'show_sku' => true,
				'tax_note' => 'Prices include tax',
			)
		);
		$this->assertContains( 'Blue &lt;Hat&gt;', $html );
		$this->assertContains( 'SKU: H-1', $html );
		$this->assertContains( 'Size: L', $html );
		$this->assertContains( '<span class="woocommerce-Price-amount">$20.00</span>', $html );
		$this->assertNotContains( '<script>', $html );
		$this->assertContains( 'Prices include tax', $html );
		$this->assertContains( 'scope="col"', $html );
		$no_sku = MergeTags::items_table( array( array( 'name' => 'Hat', 'qty' => 1, 'price' => '$1', 'sku' => 'H-1' ) ), array( 'show_sku' => false ) );
		$this->assertNotContains( 'H-1', $no_sku );
	}

	public function test_button_and_preheader() {
		$b = MergeTags::button( 'https://x.test/?a=1&b=2', 'Go "now"', 'red' );
		$this->assertContains( 'href="https://x.test/?a=1&amp;b=2"', $b );
		$this->assertContains( 'background:#1f6feb', $b );
		$this->assertContains( 'Go &quot;now&quot;', $b );
		$this->assertContains( 'display:none', MergeTags::preheader( 'Hello' ) );
		$this->assertSame( '', MergeTags::preheader( '  ' ) );
	}

	public function test_all_documented_tags_have_descriptions() {
		foreach ( MergeTags::TAGS as $tag ) {
			$this->assertTrue( isset( MergeTags::descriptions()[ $tag ] ), $tag );
		}
	}
}
