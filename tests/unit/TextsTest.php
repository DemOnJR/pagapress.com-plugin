<?php
/**
 * The shop owner's own words for the texts shoppers see most.
 */

use PagaPress\Settings;
use PagaPress\Texts;

final class TextsTest extends PagaPress_TestCase {

	private function own( array $texts ): void {
		update_option( Settings::OPTION, array( 'texts' => $texts ) );
		Settings::flush_cache();
		Texts::init();
	}

	public function test_an_own_text_takes_the_place_of_the_standard_one(): void {
		$this->own( array( 'cart_view' => 'View basket', 'step_next' => 'Next: {step} (100% safe)', 'gone' => 'x' ) );
		$this->assertSame( 'View basket', Texts::replace( 'Warenkorb ansehen', 'View cart' ) );
		$this->assertSame( 'Next: Payment (100% safe)', sprintf( Texts::replace( 'Continue to %s', 'Continue to %s' ), 'Payment' ) );
		$this->assertSame( 'Zur Kasse', Texts::replace( 'Zur Kasse', 'Checkout' ), 'Not changed: the translation stays.' );
		$this->assertSame( array( 'cart_view' => 'View basket', 'step_next' => 'Next: {step} (100% safe)' ), Texts::own() );
	}

	public function test_a_translation_that_lost_a_word_never_breaks_the_page(): void {
		$this->assertSame( 'Continue to %s', Texts::for_code( 'step_next', 'Weiter' ) );
		$this->assertSame( 'Noch %1$s bis %2$s', Texts::for_code( 'reward_more', 'Noch {amount} bis {reward}' ) );
	}

	public function test_other_languages_keep_their_translation_until_the_own_text_is_translated(): void {
		$this->own( array( 'cart_view' => 'View basket' ) );
		add_filter( 'wpml_current_language', static function () { return 'de'; } );
		add_filter( 'wpml_default_language', static function () { return 'en'; } );
		$this->assertSame( 'Warenkorb ansehen', Texts::replace( 'Warenkorb ansehen', 'View cart' ) );
		add_filter( 'wpml_translate_single_string', static function ( $text, $domain, $name ) { return 'text_cart_view' === $name ? 'Zum Korb' : $text; } );
		$this->assertSame( 'Zum Korb', Texts::replace( 'Warenkorb ansehen', 'View cart' ) );
	}

	public function test_empty_and_standard_texts_are_not_stored(): void {
		$standard = array( 'cart_view' => 'View cart', 'step_next' => 'Continue to {step}' );
		list( $keep, $lost ) = Texts::sanitize( array( 'cart_view' => ' View cart ', 'cart_shop' => '', 'coupon' => '<b>Got a code?</b>', 'step_next' => 'Next', 'other' => 'x', 'offer_no' => array( 'x' ) ), $standard );
		$this->assertSame( array( 'coupon' => 'Got a code?' ), $keep );
		$this->assertSame( array( 'step_next' ), $lost, 'Without {step} the button would not say where it goes.' );
		$this->assertFalse( Texts::has_words( 'step_next', '{step} {step}' ) );
	}

	public function test_the_owners_screens_keep_the_standard_text(): void {
		$this->own( array( 'cart_checkout' => 'Pay now' ) );
		$GLOBALS['pagapress_test_is_admin'] = true;
		$this->assertSame( 'Checkout', Texts::replace( 'Checkout', 'Checkout' ), 'Checkout is also the name of a tool.' );
		$GLOBALS['pagapress_test_did_action'] = array( 'woocommerce_email_header' => 1 );
		$this->assertSame( 'Pay now', Texts::replace( 'Checkout', 'Checkout' ), 'An email sent from the order screen is for the shopper.' );
		$GLOBALS['pagapress_test_did_action']['woocommerce_email_footer'] = 1;
		$this->assertSame( 'Checkout', Texts::replace( 'Checkout', 'Checkout' ) );
	}

	/** A text that was reworded in the code would silently stop following the owner's text. */
	public function test_every_standard_text_is_really_in_the_code(): void {
		$code = '';
		foreach ( array( 'includes', 'templates' ) as $dir ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/' . $dir, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				if ( 'php' === $file->getExtension() && ! in_array( $file->getFilename(), array( 'Texts.php', 'TextsPage.php' ), true ) ) {
					$code .= file_get_contents( $file->getPathname() );
				}
			}
		}
		$screen = file_get_contents( dirname( __DIR__, 2 ) . '/includes/Admin/TextsPage.php' );
		foreach ( Texts::STANDARD as $id => $text ) {
			$this->assertContains( "'" . $text . "', 'paga' )", $code, $id );
			$this->assertContains( "'" . $text . "', 'paga' )", $screen, $id . ' on the screen' );
		}
	}
}
