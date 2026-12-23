<?php
/**
 * The shared settings form: sections, folded sections that say they are in use, settings that depend on another.
 */

use PagaPress\Admin\Fields;
use PagaPress\Settings;

class AdminFieldsTest extends PagaPress_TestCase {

	private function schema(): array {
		return array(
			array( 'key' => 'first', 'type' => 'text' ),
			array( 'type' => 'heading', 'label' => 'Main' ),
			array( 'key' => 'on', 'type' => 'checkbox' ),
			array( 'key' => 'how', 'type' => 'select', 'options' => array( 'a' => 'A', 'b' => 'B' ), 'when' => array( 'key' => 'on' ) ),
			array( 'type' => 'heading', 'label' => 'Extra', 'fold' => true ),
			array( 'key' => 'minutes', 'type' => 'number', 'when' => array( 'key' => 'how', 'value' => array( 'b' ) ) ),
		);
	}

	public function test_sections_start_at_headings(): void {
		$s = Fields::sections( $this->schema() );
		$this->assertCount( 3, $s );
		$this->assertSame( null, $s[0]['heading'] );
		$this->assertSame( array( 'on', 'how' ), array_column( $s[1]['fields'], 'key' ) );
		$this->assertSame( 'Extra', $s[2]['heading']['label'] );
		$this->assertSame( array(), Fields::sections( array() ) );
	}

	public function test_folded_section_is_in_use_only_when_something_differs(): void {
		$fields   = array(
			array( 'key' => 'url' ),
			array( 'key' => 'flag' ),
			array( 'key' => 'days' ),
			array( 'key' => 'list' ),
		);
		$defaults = array( 'url' => '', 'flag' => false, 'days' => 7, 'list' => array( 1, 2 ) );
		$this->assertFalse( Fields::in_use( $fields, $defaults, $defaults ) );
		$this->assertFalse( Fields::in_use( $fields, array( 'url' => '', 'flag' => 0, 'days' => '7', 'list' => array( '2', '1' ) ), $defaults ), 'the same values as a form saves them' );
		$this->assertTrue( Fields::in_use( $fields, array( 'url' => 'https://example.test' ), $defaults ) );
		$this->assertTrue( Fields::in_use( $fields, array( 'flag' => true ), $defaults ) );
		$this->assertTrue( Fields::in_use( $fields, array( 'days' => 0 ), $defaults ), 'zero is not seven' );
		$this->assertTrue( Fields::in_use( $fields, array( 'list' => array() ), $defaults ) );
		$this->assertFalse( Fields::in_use( array( array( 'key' => 'tags', 'default' => array() ) ), array( 'tags' => '' ), array() ) );
	}

	public function test_dependent_setting_applies(): void {
		$how     = $this->schema()[3];
		$minutes = $this->schema()[5];
		$this->assertTrue( Fields::applies( array( 'key' => 'x' ), array() ) );
		$this->assertTrue( Fields::applies( $how, array( 'on' => true ) ) );
		$this->assertFalse( Fields::applies( $how, array( 'on' => false ), array( 'on' => true ) ) );
		$this->assertTrue( Fields::applies( $how, array(), array( 'on' => true ) ), 'the default counts while nothing is saved' );
		$this->assertTrue( Fields::applies( $minutes, array( 'how' => 'b' ) ) );
		$this->assertFalse( Fields::applies( $minutes, array( 'how' => 'a' ) ) );
	}

	public function test_search_boxes_save_ids(): void {
		$this->assertSame( array( 5, 9 ), Settings::sanitize_field( array( 'type' => 'products' ), array( '5', '', '9', '5', 'x' ) ) );
		$this->assertSame( array( 5, 9 ), Settings::sanitize_field( array( 'type' => 'categories' ), '5, 9' ), 'the old comma list still works' );
		$this->assertSame( array(), Settings::sanitize_field( array( 'type' => 'pages' ), null ) );
		$this->assertSame( 12, Settings::sanitize_field( array( 'type' => 'product' ), '12' ) );
		$this->assertSame( 0, Settings::sanitize_field( array( 'type' => 'product' ), array( 12 ) ) );
	}
}
