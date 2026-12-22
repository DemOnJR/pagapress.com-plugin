<?php
/**
 * The texts shoppers see most, in the shop owner's own words (Checkout design → Texts).
 *
 * Only Paga's standard texts are here: what belongs to one offer, field, popup or email is edited on its own screen.
 * An owner's text takes the place of the translation of the standard text wherever the code prints it, also in theme
 * templates, so nothing has to be done where a text is printed.
 *
 * @package PagaPress
 */

namespace PagaPress;

defined( 'ABSPATH' ) || exit;

final class Texts {

	/** Key in Settings::OPTION: [ id => text ]. */
	const KEY = 'texts';

	/** Longer than any of these texts should be. */
	const MAX = 200;

	/** Id => the text as it stands in the code. Saved texts and translations hang on the ids: never change them. */
	const STANDARD = array(
		'cart_empty'       => 'Your cart is empty.',
		'cart_shop'        => 'Continue shopping',
		'cart_note'        => 'Shipping and taxes are calculated at checkout.',
		'cart_checkout'    => 'Checkout',
		'cart_view'        => 'View cart',
		'reward_more'      => 'Spend %1$s more to unlock %2$s',
		'reward_all'       => 'You have unlocked all rewards!',
		'step_information' => 'Information',
		'step_shipping'    => 'Shipping',
		'step_payment'     => 'Payment',
		'step_next'        => 'Continue to %s',
		'summary_title'    => 'Your order',
		'summary_show'     => 'Show order summary',
		'summary_hide'     => 'Hide order summary',
		'coupon'           => 'Have a coupon?',
		'delivery_date'    => 'Delivery date',
		'pickup_date'      => 'Pickup date',
		'offer_yes'        => 'Yes, add it to my order',
		'offer_no'         => 'No thanks',
	);

	/** Words the owner sees in braces, and what the code has in their place. */
	const WORDS = array(
		'reward_more' => array(
			'{amount}' => '%1$s',
			'{reward}' => '%2$s',
		),
		'step_next'   => array( '{step}' => '%s' ),
	);

	/** Standard text => id, for the texts that were changed. */
	private static $changed = array();

	public static function init(): void {
		self::$changed = array_flip( array_intersect_key( self::STANDARD, self::own() ) );
		if ( self::$changed ) {
			add_filter( 'gettext_paga', array( __CLASS__, 'replace' ), 20, 2 );
		}
		add_filter( 'pagapress_translatable_texts', array( __CLASS__, 'to_translate' ) );
	}

	/** The texts the owner changed: id => text. */
	public static function own(): array {
		$saved = Settings::all()[ self::KEY ] ?? array();
		return array_filter( array_intersect_key( is_array( $saved ) ? $saved : array(), self::STANDARD ), 'is_string' );
	}

	/**
	 * The owner's text in place of a standard one.
	 *
	 * @param string $translation Paga's own translation.
	 * @param string $text        The text as it stands in the code.
	 */
	public static function replace( $translation, $text ) {
		$id = self::$changed[ $text ] ?? '';
		if ( '' === $id || ! self::for_shoppers() ) {
			return $translation;
		}
		$own  = self::own()[ $id ] ?? '';
		$mine = Multilingual::translate( 'text_' . $id, $own );
		// Not translated yet: on a page in another language, Paga's translation says more than the owner's own language.
		return '' === $own || ( $mine === $own && ! Multilingual::is_main_language() ) ? $translation : self::for_code( $id, $mine );
	}

	/** Not on the shop owner's own screens. The emails sent from there are for shoppers again. */
	private static function for_shoppers(): bool {
		return ! is_admin() || wp_doing_ajax() || did_action( 'woocommerce_email_header' ) > did_action( 'woocommerce_email_footer' );
	}

	/** Texts for WPML and Polylang. */
	public static function to_translate( $texts ): array {
		foreach ( self::own() as $id => $text ) {
			$texts[ 'text_' . $id ] = $text;
		}
		return (array) $texts;
	}

	/** An owner's text as the code expects it: "Next: {step}" becomes "Next: %s". */
	public static function for_code( string $id, string $text ): string {
		$words = self::WORDS[ $id ] ?? array();
		if ( ! $words ) {
			return $text;
		}
		// A translation can have lost a word: sprintf() must get what it expects either way.
		return self::has_words( $id, $text ) ? strtr( str_replace( '%', '%%', $text ), $words ) : self::STANDARD[ $id ];
	}

	/** A text of the code as the owner sees it: "Continue to %s" becomes "Continue to {step}". */
	public static function for_owner( string $id, string $text ): string {
		return strtr( $text, array_flip( self::WORDS[ $id ] ?? array() ) );
	}

	/** Are the words in braces still there, each once? */
	public static function has_words( string $id, string $text ): bool {
		foreach ( array_keys( self::WORDS[ $id ] ?? array() ) as $word ) {
			if ( 1 !== substr_count( $text, $word ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Clean what was typed. A text that is empty or the standard one is left out, so the standard text applies.
	 *
	 * @param array $raw      Id => text as sent by the form.
	 * @param array $standard Id => standard text as the form showed it.
	 * @return array [ texts to keep, ids of texts that lost a word in braces ]
	 */
	public static function sanitize( array $raw, array $standard ): array {
		$keep = array();
		$lost = array();
		foreach ( array_keys( self::STANDARD ) as $id ) {
			$text = isset( $raw[ $id ] ) && is_string( $raw[ $id ] ) ? sanitize_text_field( wp_unslash( $raw[ $id ] ) ) : '';
			$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::MAX ) : substr( $text, 0, self::MAX );
			if ( '' === $text || ( $standard[ $id ] ?? null ) === $text ) {
				continue;
			}
			if ( self::has_words( $id, $text ) ) {
				$keep[ $id ] = $text;
			} else {
				$lost[] = $id;
			}
		}
		return array( $keep, $lost );
	}
}
