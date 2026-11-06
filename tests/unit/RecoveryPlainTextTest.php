<?php

use PagaPress\Modules\Recovery\Emails;

class RecoveryPlainTextTest extends PagaPress_TestCase {

	public function test_links_and_blocks() {
		$html = '<html><head><style>p{color:red}</style></head><body><h1>Hi&nbsp;Ada</h1><p>Your cart:</p><table><tr><td>Hoodie</td><td>$55.00</td></tr></table><p><a href="https://x.test/?a=1&amp;b=2">Complete my order</a></p></body></html>';
		$txt  = Emails::to_plain_text( $html );
		$this->assertContains( 'Hi Ada', $txt );
		$this->assertContains( 'Complete my order (https://x.test/?a=1&b=2)', $txt );
		$this->assertContains( 'Hoodie', $txt );
		$this->assertNotContains( 'color:red', $txt );
		$this->assertNotContains( '<', $txt );
	}

	public function test_preheader_and_cells() {
		$html = "<div style=\"display:none;max-height:0\">Saved for you \u{034F}\u{200C} \u{034F}\u{200C}</div><table>\n<tr>\n<td>\nHoodie\n</td>\n<td>1</td>\n<td>\n$55.00</td>\n</tr>\n</table>";
		$txt  = Emails::to_plain_text( $html );
		$this->assertNotContains( 'Saved for you', $txt );
		$this->assertNotContains( "\u{034F}", $txt );
		$this->assertSame( 'Hoodie 1 $55.00', preg_replace( '/\s+/', ' ', $txt ) );
		$this->assertCount( 1, explode( "\n", $txt ), 'one row = one line' );
	}

	public function test_bare_link() {
		$this->assertSame( 'https://x.test', Emails::to_plain_text( '<a href="https://x.test">https://x.test</a>' ) );
	}
}
