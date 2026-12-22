<?php

use PagaPress\Modules\Upsells\ContentBlocks;

class UpsellsPreviewTest extends PagaPress_TestCase {

	public function test_names_are_shortened() {
		$this->assertSame( 'M.', ContentBlocks::initial( ' maria ' ) );
		$this->assertSame( 'Ș.', ContentBlocks::initial( 'ștefan' ) );
		$this->assertSame( '', ContentBlocks::initial( '' ) );
	}

	public function test_email_is_shortened() {
		$this->assertSame( 'm…@example.com', ContentBlocks::short_email( 'maria@example.com' ) );
		$this->assertSame( '', ContentBlocks::short_email( 'no-address' ) );
		$this->assertSame( '', ContentBlocks::short_email( '@example.com' ) );
	}
}
