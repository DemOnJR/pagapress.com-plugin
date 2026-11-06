<?php

use PagaPress\Settings;

class SettingsTest extends PagaPress_TestCase {

	public function test_sanitize_by_type() {
		$schema = array(
			array( 'key' => 'on', 'type' => 'checkbox' ),
			array( 'key' => 'n', 'type' => 'number', 'min' => 1, 'max' => 10 ),
			array( 'key' => 's', 'type' => 'select', 'options' => array( 'a' => 'A', 'b' => 'B' ) ),
			array( 'key' => 'c', 'type' => 'color' ),
			array( 'key' => 't', 'type' => 'text' ),
			array( 'key' => 'p', 'type' => 'products' ),
			array( 'key' => 'j', 'type' => 'json' ),
			array( 'key' => 'css', 'type' => 'code' ),
		);
		$out = Settings::sanitize(
			$schema,
			array(
				'on'  => '1',
				'n'   => '99',
				's'   => 'zzz',
				'c'   => 'red',
				't'   => '<b>Hi</b>  there',
				'p'   => '3, 5,x',
				'j'   => '{"a":1}',
				'css' => 'body{color:red}</style><script>x</script>',
			)
		);
		$this->assertTrue( $out['on'] );
		$this->assertSame( 10, $out['n'] );
		$this->assertSame( 'a', $out['s'] );
		$this->assertSame( '', $out['c'] );
		$this->assertSame( 'Hi there', $out['t'] );
		$this->assertSame( array( 3, 5 ), $out['p'] );
		$this->assertSame( array( 'a' => 1 ), $out['j'] );
		$this->assertNotContains( '<script>', $out['css'] );
	}

	public function test_update_and_get() {
		Settings::update_module( 'x', array( 'k' => 'v' ) );
		$this->assertSame( 'v', Settings::get( 'x', 'k' ) );
		$this->assertSame( 'd', Settings::get( 'x', 'missing', 'd' ) );
	}
}
