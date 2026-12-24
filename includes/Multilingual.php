<?php
/**
 * Texts the shop owner types, in the shopper's language (WPML String Translation, Polylang).
 *
 * Each text has a fixed name. The names and texts are handed to the language plugin when somebody opens one of Paga's
 * screens or the language plugin's own list of texts; translate() looks the translation up where the text is shown.
 * Without a language plugin nothing is registered and every text comes back as it is.
 *
 * @package PagaPress
 */

namespace PagaPress;

defined( 'ABSPATH' ) || exit;

final class Multilingual {

	/** WPML files our texts under this name and Polylang under GROUP. Finished translations hang on them: never change them. */
	const DOMAIN = 'pagapress';
	const GROUP  = 'Paga';

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register_all' ), 20 );
	}

	/** Is a plugin there that translates texts? */
	public static function active(): bool {
		return function_exists( 'pll_register_string' ) || (bool) has_filter( 'wpml_translate_single_string' );
	}

	/**
	 * Every text to translate: name => text. The settings' own texts, and what the tools add (offers, promotions,
	 * delivery times, fields …).
	 */
	public static function texts(): array {
		$texts = array();
		foreach ( Plugin::instance()->modules() as $id => $module ) {
			foreach ( $module instanceof Modules\AbstractModule && Settings::module_enabled( $id ) ? $module->texts() : array() as $key ) {
				$texts[ self::setting_name( $id, $key ) ] = Settings::own_text( $id, $key );
			}
		}
		/**
		 * Texts typed by the shop owner that language plugins should offer for translation.
		 *
		 * @param array $texts Name => text. Keep a name once it is used, and use the same one in Multilingual::translate().
		 */
		$texts = (array) apply_filters( 'pagapress_translatable_texts', $texts );
		return array_filter(
			$texts,
			static function ( $text ) {
				return is_string( $text ) && '' !== trim( $text );
			}
		);
	}

	/** Hand the texts over, on Paga's screens and on the language plugins' lists of texts only. */
	public static function register_all(): void {
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides whether the texts are listed.
		if ( ! self::active() || ! self::lists_texts( $page ) ) {
			return;
		}
		foreach ( self::texts() as $name => $text ) {
			self::register( (string) $name, $text );
		}
	}

	/** Admin pages where the texts have to be known: ours, Polylang's "Translations" and WPML's "String Translation". */
	public static function lists_texts( string $page ): bool {
		return 0 === strpos( $page, 'pagapress' ) || 'mlang_strings' === $page || false !== strpos( $page, 'string-translation' );
	}

	public static function register( string $name, string $text ): void {
		if ( function_exists( 'pll_register_string' ) ) {
			pll_register_string( $name, $text, self::GROUP, strlen( $text ) > 80 || false !== strpos( $text, "\n" ) );
		}
		do_action( 'wpml_register_single_string', self::DOMAIN, $name, $text ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
	}

	/**
	 * A text in the shopper's language.
	 *
	 * @param string $name   The name it is registered under.
	 * @param string $text   The text as the owner typed it.
	 * @param string $locale Language to use, such as "de_DE", where it is not the page's own (an email, for example).
	 */
	public static function translate( string $name, string $text, string $locale = '' ): string {
		if ( '' === trim( $text ) ) {
			return $text;
		}
		if ( function_exists( 'pll_translate_string' ) && function_exists( 'pll__' ) ) {
			$slug = '' === $locale ? '' : self::polylang_slug( $locale );
			$text = (string) ( '' === $slug ? ( '' === $locale ? pll__( $text ) : $text ) : pll_translate_string( $text, $slug ) );
		}
		if ( has_filter( 'wpml_translate_single_string' ) ) {
			$code = '' === $locale ? null : self::wpml_code( $locale );
			$text = (string) apply_filters( 'wpml_translate_single_string', $text, self::DOMAIN, $name, $code ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
		}
		return $text;
	}

	/** Code of the page's language in the language plugin, such as "de"; '' where there is none. */
	public static function language(): string {
		$now = function_exists( 'pll_current_language' ) ? pll_current_language() : apply_filters( 'wpml_current_language', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
		return is_string( $now ) ? $now : '';
	}

	/** Is the page in the shop's main language? Yes where no language plugin says otherwise. */
	public static function is_main_language(): bool {
		$now = self::language();
		return '' === $now || ( function_exists( 'pll_default_language' ) ? pll_default_language() : apply_filters( 'wpml_default_language', null ) ) === $now; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
	}

	/** The name of a text in a tool's settings. */
	public static function setting_name( string $module, string $key ): string {
		return 'setting_' . $module . '_' . $key;
	}

	private static function polylang_slug( string $locale ): string {
		if ( ! function_exists( 'pll_languages_list' ) ) {
			return '';
		}
		$at = array_search( $locale, (array) pll_languages_list( array( 'fields' => 'locale' ) ), true );
		return false === $at ? '' : (string) ( ( (array) pll_languages_list( array( 'fields' => 'slug' ) ) )[ $at ] ?? '' );
	}

	/** WPML's code of a language, or null (the language WPML is using) when it does not know it. */
	private static function wpml_code( string $locale ): ?string {
		foreach ( (array) apply_filters( 'wpml_active_languages', array(), array( 'skip_missing' => 0 ) ) as $code => $language ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook.
			if ( is_array( $language ) && ( $language['default_locale'] ?? '' ) === $locale ) {
				return (string) ( $language['language_code'] ?? $code );
			}
		}
		return null;
	}

	/**
	 * Switch to the language the shop itself is run in, for a message to the owner. WooCommerce's own function asks
	 * get_locale(), which WPML and Polylang answer with the language of the visitor.
	 *
	 * @return bool Switched: call restore_previous_locale() afterwards.
	 */
	public static function to_shop_language(): bool {
		$locale = get_option( 'WPLANG' );
		$locale = false === $locale && is_multisite() ? get_site_option( 'WPLANG' ) : $locale;
		$locale = $locale ? (string) $locale : 'en_US';
		return $locale !== determine_locale() && switch_to_locale( $locale );
	}
}
