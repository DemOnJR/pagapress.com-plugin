<?php

use PagaPress\Admin\Hub;
use PagaPress\Modules\Analytics\Module as Analytics;
use PagaPress\Modules\Bumps\BumpConfig;
use PagaPress\Modules\Upsells\Module as Upsells;

/** Ready-made wording shoppers see must be true for any shop, and help texts must name screens that exist. */
class ShopperTextsTest extends PagaPress_TestCase {

	public function test_bump_templates_promise_nothing_for_the_shop(): void {
		foreach ( BumpConfig::templates() as $key => $tpl ) {
			$text = $tpl['headline'] . ' ' . $tpl['description'] . ' ' . $tpl['checkbox_label'];
			$this->assertSame( 0, preg_match( '/\b(we|most|only|customers|ships)\b/i', $text ), $key . ' makes a claim: ' . $text );
		}
	}

	public function test_default_next_steps_text_promises_no_email_or_shipping(): void {
		$text = ( new Upsells() )->defaults()['next_steps_html'];
		$this->assertSame( 0, preg_match( '/\b(email|emailed|ships|tracking)\b/i', $text ), $text );
	}

	public function test_reports_tool_has_the_name_of_its_menu_page(): void {
		$titles = array_column( Hub::pages(), 'title', 'id' );
		$this->assertSame( $titles['reports'], ( new Analytics() )->title() );
	}
}
