<?php
/**
 * Texts the shop owner types, in the shopper's language.
 */

use PagaPress\Modules\Delivery\Service as Delivery;
use PagaPress\Modules\Fields\FieldConfig;
use PagaPress\Modules\Recovery\Emails;
use PagaPress\Multilingual;
use PagaPress\Settings;

final class MultilingualTest extends PagaPress_TestCase {

	private function shop( array $sidecart ): void {
		update_option( Settings::OPTION, array( 'sidecart' => $sidecart ) );
		Settings::flush_cache();
	}

	/** WPML as far as these texts go: names with translations, and the languages of the shop. */
	private function wpml( array $translations, string $current ): void {
		add_filter(
			'wpml_translate_single_string',
			static function ( $text, $domain, $name, $language ) use ( $translations, $current ) {
				return 'pagapress' === $domain ? ( $translations[ $name ][ $language ?? $current ] ?? $text ) : $text;
			}
		);
		add_filter(
			'wpml_active_languages',
			static function () {
				return array( 'en' => array( 'language_code' => 'en', 'default_locale' => 'en_US' ), 'de' => array( 'language_code' => 'de', 'default_locale' => 'de_DE' ) );
			}
		);
	}

	public function test_a_text_is_the_owners_own_or_the_standard_one(): void {
		$standard = Settings::defaults_for( 'sidecart' )['title'];
		$this->shop( array() );
		$this->assertSame( null, Settings::own_text( 'sidecart', 'title' ) );
		$this->assertSame( $standard, Settings::text( 'sidecart', 'title' ) );
		$this->shop( array( 'title' => $standard ) );
		$this->assertSame( null, Settings::own_text( 'sidecart', 'title' ), 'Saved as it was: still the standard text.' );
		$this->shop( array( 'title' => 'Your bag' ) );
		$this->assertSame( 'Your bag', Settings::text( 'sidecart', 'title' ) );
		$this->shop( array( 'title' => '' ) );
		$this->assertSame( '', Settings::text( 'sidecart', 'title' ), 'Emptied on purpose.' );
	}

	public function test_saving_keeps_standard_texts_out_of_the_database(): void {
		$defaults = array( 'title' => 'Your cart', 'recs_title' => 'You may also like' );
		$typed    = array( 'title' => 'Your cart', 'recs_title' => 'Goes well with', 'auto_open' => true );
		$this->assertSame( array( 'title' ), Settings::standard_texts( array( 'title', 'recs_title', 'gone' ), $typed, $defaults ) );
		$this->shop( array( 'title' => 'Your bag', 'auto_open' => false ) );
		Settings::update_module( 'sidecart', $typed, array( 'title' ) );
		$this->assertSame( array( 'sidecart' => array( 'auto_open' => true, 'recs_title' => 'Goes well with' ) ), get_option( Settings::OPTION ) );
	}

	public function test_wpml_translates_what_the_owner_typed(): void {
		$this->wpml( array( 'setting_sidecart_title' => array( 'de' => 'Dein Korb', 'en' => 'Your bag' ) ), 'de' );
		$this->shop( array( 'title' => 'Your bag' ) );
		$this->assertSame( 'Dein Korb', Settings::text( 'sidecart', 'title' ) );
		$this->assertSame( 'Your bag', Multilingual::translate( 'setting_sidecart_title', 'Your bag', 'en_US' ), 'An email in the language of its reader.' );
		$this->assertSame( 'Dein Korb', Multilingual::translate( 'setting_sidecart_title', 'Your bag', 'xx_XX' ), 'A language WPML does not have: the current one.' );
		$this->assertSame( 'Other', Multilingual::translate( 'bump_7_title', 'Other' ), 'Not translated yet.' );
		$this->assertSame( ' ', Multilingual::translate( 'setting_sidecart_title', ' ' ) );
		$this->shop( array() );
		$this->assertSame( Settings::defaults_for( 'sidecart' )['title'], Settings::text( 'sidecart', 'title' ), 'The standard text comes from Paga\'s own translation.' );
	}

	public function test_texts_are_listed_where_somebody_translates_or_saves_them(): void {
		$this->assertTrue( Multilingual::lists_texts( 'pagapress-promotions' ) );
		$this->assertTrue( Multilingual::lists_texts( 'mlang_strings' ) );
		$this->assertTrue( Multilingual::lists_texts( 'wpml-string-translation/menu/string-translation.php' ) );
		$this->assertFalse( Multilingual::lists_texts( 'wc-orders' ) );
		$this->assertFalse( Multilingual::lists_texts( '' ) );
	}

	public function test_delivery_names_follow_the_page_and_orders_keep_the_owners_words(): void {
		$config = Delivery::save_config(
			array(
				'slots'     => array( array( 'id' => 's1', 'start' => '09:00', 'end' => '12:00', 'label' => 'Morning' ), array( 'id' => 's2', 'start' => '12:00', 'end' => '15:00' ) ),
				'locations' => array( array( 'id' => 'loc1', 'name' => 'Harbour shop', 'address' => 'Quay 1', 'slots' => array( array( 'id' => 'p1', 'start' => '10:00', 'end' => '11:00', 'label' => 'Early' ) ) ) ),
			)
		);
		$texts = array_filter( Delivery::translatable_texts( array() ) );
		$this->assertSame( array( 'delivery_place_loc1' => 'Harbour shop', 'delivery_address_loc1' => 'Quay 1', 'delivery_time_s1' => 'Morning', 'delivery_time_p1' => 'Early' ), $texts );
		$this->wpml( array( 'delivery_place_loc1' => array( 'de' => 'Laden am Hafen' ), 'delivery_time_p1' => array( 'de' => 'Früh' ) ), 'de' );
		$this->assertSame( 'Früh', Delivery::slot_text( $config['locations'][0]['slots'][0] ) );
		$this->assertSame( 'Early', Delivery::slot_label( $config['locations'][0]['slots'][0] ) );
		$meta = array( 'type' => 'pickup', 'date' => '', 'location_id' => 'loc1', 'location_label' => 'Harbour shop', 'location_address' => 'Quay 1', 'slot_id' => '' );
		$this->assertSame( "Laden am Hafen\nQuay 1", Delivery::display_rows( $meta )[0][1] );
		$this->assertSame( 'Harbour shop', Delivery::plain_meta( array( 'date' => '2026-12-24' ) + $meta )['_paga_delivery_location'] );
	}

	public function test_field_names_and_choices_are_translated_but_never_what_orders_store(): void {
		$field = array( 'key' => 'order_pagapress_wrap', 'type' => 'select', 'label' => 'Gift wrap', 'placeholder' => '', 'options' => array( array( 'value' => 'red', 'label' => 'Red paper' ), array( 'value' => str_repeat( 'x', 80 ), 'label' => 'Long' ) ) );
		$names = array_keys( FieldConfig::texts( $field ) );
		$this->assertSame( array( 'field_order_pagapress_wrap_label', 'field_order_pagapress_wrap_choice_red', 'field_order_pagapress_wrap_choice_' . md5( str_repeat( 'x', 80 ) ) ), $names );
		$this->wpml( array( $names[0] => array( 'de' => 'Geschenkpapier' ), $names[1] => array( 'de' => 'Rotes Papier' ) ), 'de' );
		$german = FieldConfig::translated( $field, array( Multilingual::class, 'translate' ) );
		$this->assertSame( 'Geschenkpapier', $german['label'] );
		$this->assertSame( array( 'value' => 'red', 'label' => 'Rotes Papier' ), $german['options'][0] );
		$this->assertSame( 'order_pagapress_wrap', $german['key'] );
	}

	public function test_the_words_of_an_after_purchase_offer_are_translated_but_not_its_name(): void {
		$this->wpml( array( 'offer_7_headline' => array( 'de' => 'Noch eine Tasse?' ) ), 'de' );
		$offer = \PagaPress\Modules\Upsells\Offers::translated( array( 'id' => 7, 'title' => 'Mug offer', 'headline' => 'One more mug?', 'copy' => '' ) );
		$this->assertSame( 'Noch eine Tasse?', $offer['headline'] );
		$this->assertSame( 'Mug offer', $offer['title'] );
		$this->assertSame( '', $offer['copy'] );
		$this->assertSame( 'bump_3_checkbox_label', \PagaPress\Modules\Bumps\BumpConfig::text_name( 3, 'checkbox_label' ) );
	}

	public function test_a_reminder_is_written_in_the_language_of_its_reader(): void {
		$this->wpml( array( 'recovery_step_1_subject' => array( 'de' => 'Dein Korb wartet' ), 'setting_recovery_button_text' => array( 'de' => 'Zur Kasse' ) ), 'en' );
		$emails = ( new ReflectionClass( Emails::class ) )->newInstanceWithoutConstructor();
		$step   = array( 'number' => 1, 'subject' => 'Your cart is waiting', 'body' => 'Hello' );
		$this->assertSame( 'Dein Korb wartet', $emails->translate_step( $step, 'de_DE' )['subject'], 'Sent by the scheduler, which works in the main language.' );
		$this->assertSame( 'Your cart is waiting', $emails->translate_step( $step, 'en_US' )['subject'] );
		$this->assertSame( 'Hello', $emails->translate_step( $step, 'de_DE' )['body'] );
		update_option( Settings::OPTION, array( 'recovery' => array( 'button_text' => 'Finish my order' ) ) );
		Settings::flush_cache();
		$this->assertSame( 'Zur Kasse', Settings::text( 'recovery', 'button_text', 'de_DE' ) );
		$this->assertSame( 'Finish my order', Settings::text( 'recovery', 'button_text' ) );
	}

	public function test_tools_add_their_own_texts(): void {
		$this->shop( array() );
		add_filter( 'pagapress_translatable_texts', static function ( $texts ) { return $texts + array( 'bump_1_title' => 'Add a filter', 'bump_1_text' => ' ', 'bump_1_id' => 7 ); } );
		$texts = Multilingual::texts();
		$this->assertSame( 'Add a filter', $texts['bump_1_title'] );
		$this->assertFalse( isset( $texts['bump_1_text'] ) || isset( $texts['bump_1_id'] ), 'Nothing to translate.' );
	}
}
