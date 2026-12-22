<?php

use PagaPress\Modules\Recovery\Capture;

class RecoveryCaptureConsentTest extends PagaPress_TestCase {

	public function test_checkbox_mode_keeps_contact_only_with_the_box_ticked() {
		$this->assertFalse( Capture::may_keep_contact( 'checkbox', false ) );
		$this->assertTrue( Capture::may_keep_contact( 'checkbox', true ) );
	}

	public function test_other_modes_do_not_need_a_box() {
		$this->assertTrue( Capture::may_keep_contact( 'notice', false ) );
		$this->assertTrue( Capture::may_keep_contact( 'none', false ) );
	}
}
