<?php

use PagaPress\Modules\Checkout\Contrast;
use PagaPress\Modules\Checkout\Skins;

class CheckoutSkinsTest extends PagaPress_TestCase {

	public function test_contrast_ratio_reference_values() {
		$this->assertSame( 21.0, round( Contrast::ratio( '#000000', '#ffffff' ), 2 ) );
		$this->assertSame( 1.0, round( Contrast::ratio( '#777', '#777777' ), 2 ) );
		// #767676 on white is the well-known minimum AA grey (4.54).
		$this->assertSame( 4.54, round( Contrast::ratio( '#767676', '#ffffff' ), 2 ) );
	}

	public function test_normalize() {
		$this->assertSame( '#aabbcc', Contrast::normalize( '#ABC' ) );
		$this->assertSame( '', Contrast::normalize( 'red' ) );
	}

	public function test_five_skins_exist() {
		$this->assertCount( 5, Skins::all() );
		foreach ( array( 'clean', 'bold', 'minimal', 'dark', 'soft' ) as $id ) {
			$this->assertTrue( isset( Skins::all()[ $id ] ), $id );
		}
	}

	public function test_every_skin_passes_wcag_aa() {
		foreach ( Skins::all() as $id => $t ) {
			foreach ( array( 'bg', 'surface' ) as $bg ) {
				foreach ( array( 'text', 'muted', 'primary', 'danger', 'success' ) as $fg ) {
					$r = Contrast::ratio( $t[ $fg ], $t[ $bg ] );
					$this->assertTrue( $r >= 4.5, "$id: $fg on $bg = " . round( $r, 2 ) );
				}
				$r = Contrast::ratio( $t['border'], $t[ $bg ] );
				$this->assertTrue( $r >= 3.0, "$id: border on $bg = " . round( $r, 2 ) );
			}
			$r = Contrast::ratio( $t['primary-contrast'], $t['primary'] );
			$this->assertTrue( $r >= 4.5, "$id: button text = " . round( $r, 2 ) );
			// Completed-step badge: bg colour on success.
			$r = Contrast::ratio( $t['bg'], $t['success'] );
			$this->assertTrue( $r >= 4.5, "$id: bg on success = " . round( $r, 2 ) );
		}
	}

	public function test_custom_primary_gets_readable_contrast_and_link() {
		$vars = Skins::vars( 'clean', array( 'primary' => '#ffd400' ) ); // Yellow: needs dark text, link must be darkened.
		$this->assertSame( '#ffd400', $vars['--pagapress-primary'] );
		$this->assertTrue( Contrast::ratio( $vars['--pagapress-primary-contrast'], '#ffd400' ) >= 4.5 );
		$this->assertTrue( Contrast::ratio( $vars['--pagapress-link'], '#ffffff' ) >= 4.5, 'link ' . $vars['--pagapress-link'] );

		$dark = Skins::vars( 'dark', array( 'primary' => '#1a1a80' ) ); // Too dark for a dark bg: link lightened.
		$this->assertTrue( Contrast::ratio( $dark['--pagapress-link'], '#0d1117' ) >= 4.5 );
	}

	public function test_ring_only_for_a_colour_that_hardly_shows() {
		$dark = Skins::vars( 'dark', array( 'primary' => '#1a1a80' ) );
		$this->assertTrue( Contrast::ratio( $dark['--pagapress-ring'], Skins::get( 'dark' )['bg'] ) >= 3.0, 'ring ' . $dark['--pagapress-ring'] );
		$this->assertTrue( Contrast::ratio( $dark['--pagapress-ring'], Skins::get( 'dark' )['surface'] ) >= 3.0, 'ring ' . $dark['--pagapress-ring'] );
		$this->assertSame( '#1a1a80', $dark['--pagapress-primary'], 'the button keeps the chosen colour' );

		// The looks' own colours and an ordinary own colour: no ring of their own, so nothing changes.
		foreach ( array_keys( Skins::all() ) as $id ) {
			$this->assertSame( 'initial', Skins::vars( $id )['--pagapress-ring'], $id );
		}
		$this->assertSame( 'initial', Skins::vars( 'clean', array( 'primary' => '#e5484d' ) )['--pagapress-ring'] );
	}

	public function test_only_the_dark_look_needs_fields_for_a_dark_page() {
		foreach ( Skins::all() as $id => $t ) {
			$this->assertSame( 'dark' === $id, Contrast::is_dark( $t['bg'] ), $id );
		}
		$this->assertTrue( Contrast::is_dark( '#222' ) );
		$this->assertTrue( ! Contrast::is_dark( 'var(--page)' ), 'a colour Paga cannot read' );
	}

	public function test_radius_font_and_invalid_input() {
		$vars = Skins::vars( 'nope', array( 'radius' => '12', 'font' => 'serif', 'primary' => 'javascript:alert(1)' ) );
		$this->assertSame( '12px', $vars['--pagapress-radius'] );
		$this->assertContains( 'Georgia', $vars['--pagapress-font'] );
		$this->assertSame( Skins::get( 'clean' )['primary'], $vars['--pagapress-primary'] );
		$this->assertSame( '0px', Skins::vars( 'minimal' )['--pagapress-radius'] );
	}

	public function test_css_output_strips_breakout_chars() {
		$css = Skins::css( 'body.x', array( '--a' => 'red;}</style><script>' ) );
		$this->assertNotContains( '</style>', $css );
		$this->assertNotContains( '}<', $css );
		$this->assertContains( 'body.x{--a:red', $css );
	}

	public function test_form_template_keeps_every_woo_hook_in_order() {
		$src   = file_get_contents( PAGAPRESS_DIR . 'templates/checkout/form-checkout.php' );
		$hooks = array(
			"do_action( 'woocommerce_before_checkout_form'",
			"woocommerce_checkout_must_be_logged_in_message",
			"do_action( 'woocommerce_checkout_before_customer_details' )",
			"do_action( 'woocommerce_checkout_billing' )",
			"do_action( 'woocommerce_checkout_shipping' )",
			"do_action( 'woocommerce_checkout_after_customer_details' )",
			"do_action( 'woocommerce_checkout_before_order_review_heading' )",
			'id="order_review_heading"',
			"do_action( 'woocommerce_checkout_before_order_review' )",
			"do_action( 'woocommerce_checkout_order_review' )",
			"do_action( 'woocommerce_checkout_after_order_review' )",
			"do_action( 'woocommerce_after_checkout_form'",
		);
		$pos = -1;
		foreach ( $hooks as $hook ) {
			$p = strpos( $src, $hook );
			$this->assertTrue( false !== $p, 'missing ' . $hook );
			$this->assertTrue( $p > $pos, 'out of order ' . $hook );
			$pos = $p;
		}
		$this->assertContains( 'name="checkout"', $src );
		$this->assertContains( 'class="checkout woocommerce-checkout', $src );
		$this->assertContains( 'id="customer_details"', $src );
		$this->assertContains( 'id="order_review" class="woocommerce-checkout-review-order"', $src );
	}
}
