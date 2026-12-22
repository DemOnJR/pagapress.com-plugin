<?php
/**
 * Settings storage and sanitization.
 *
 * Option `pagapress_settings` = [ 'modules' => [ id => bool ], '<module id>' => [ key => value ] ].
 *
 * @package PagaPress
 */

namespace PagaPress;

defined( 'ABSPATH' ) || exit;

final class Settings {

	const OPTION = 'pagapress_settings';

	/** @var array|null */
	private static $cache = null;

	public static function all(): array {
		if ( null === self::$cache ) {
			$raw         = get_option( self::OPTION, array() );
			self::$cache = is_array( $raw ) ? $raw : array();
		}
		return self::$cache;
	}

	public static function flush_cache(): void {
		self::$cache = null;
	}

	/**
	 * Get a module option, merged with the module's defaults.
	 *
	 * @param string $module  Module id.
	 * @param string $key     Key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public static function get( string $module, string $key, $default = null ) {
		$all = self::all();
		if ( isset( $all[ $module ] ) && is_array( $all[ $module ] ) && array_key_exists( $key, $all[ $module ] ) ) {
			return $all[ $module ][ $key ];
		}
		$defaults = self::defaults_for( $module );
		return array_key_exists( $key, $defaults ) ? $defaults[ $key ] : $default;
	}

	/** All options for a module merged with defaults. */
	public static function module( string $module ): array {
		$all   = self::all();
		$saved = isset( $all[ $module ] ) && is_array( $all[ $module ] ) ? $all[ $module ] : array();
		return array_merge( self::defaults_for( $module ), $saved );
	}

	public static function defaults_for( string $module ): array {
		$m = Plugin::instance()->module( $module );
		return $m ? $m->defaults() : array();
	}

	public static function module_enabled( string $module ): bool {
		$all = self::all();
		if ( isset( $all['modules'][ $module ] ) ) {
			return (bool) $all['modules'][ $module ];
		}
		$m = Plugin::instance()->module( $module );
		return $m ? $m->enabled_by_default() : false;
	}

	/**
	 * A text of a module's settings as shoppers read it, in the language of the page: what the owner typed, translated by
	 * WPML or Polylang where one is used, or Paga's own standard text.
	 *
	 * @param string $module Module id.
	 * @param string $key    Setting.
	 * @param string $locale For an email: the language of its reader, such as "de_DE". Empty: the page's.
	 */
	public static function text( string $module, string $key, string $locale = '' ): string {
		$own = self::own_text( $module, $key );
		return null === $own ? (string) ( self::defaults_for( $module )[ $key ] ?? '' ) : Multilingual::translate( Multilingual::setting_name( $module, $key ), $own, $locale );
	}

	/** The text the owner typed (it can be empty), or null while the standard text is used. */
	public static function own_text( string $module, string $key ): ?string {
		$saved = self::all()[ $module ][ $key ] ?? null;
		return is_string( $saved ) && ( self::defaults_for( $module )[ $key ] ?? null ) !== $saved ? $saved : null;
	}

	/**
	 * Of the texts just typed, those that are still the standard text. They are not stored: stored, a standard text would
	 * stay in the language of whoever pressed "Save", for shoppers of every language.
	 *
	 * @param string[] $texts    Keys of the module's texts.
	 * @param array    $values   What is about to be saved.
	 * @param array    $defaults The module's defaults, in the language the form was shown in.
	 * @return string[]
	 */
	public static function standard_texts( array $texts, array $values, array $defaults ): array {
		return array_values(
			array_filter(
				$texts,
				static function ( $key ) use ( $values, $defaults ) {
					return isset( $values[ $key ], $defaults[ $key ] ) && $values[ $key ] === $defaults[ $key ];
				}
			)
		);
	}

	/**
	 * Persist values for a module (already sanitized).
	 *
	 * @param string   $module Module id.
	 * @param array    $values Key => value.
	 * @param string[] $forget Keys to drop, so that the default applies again.
	 */
	public static function update_module( string $module, array $values, array $forget = array() ): void {
		$all            = self::all();
		$all[ $module ] = array_diff_key( array_merge( isset( $all[ $module ] ) && is_array( $all[ $module ] ) ? $all[ $module ] : array(), $values ), array_flip( $forget ) );
		update_option( self::OPTION, $all, false );
		self::$cache = $all;
	}

	public static function set_module_enabled( string $module, bool $enabled ): void {
		$all                       = self::all();
		$all['modules'][ $module ] = $enabled;
		update_option( self::OPTION, $all, false );
		self::$cache = $all;
	}

	/**
	 * Sanitize a list of raw values against a module's schema.
	 *
	 * @param array $schema Module fields().
	 * @param array $raw    Raw input (e.g. $_POST[module]).
	 * @return array
	 */
	public static function sanitize( array $schema, array $raw, array $defaults = array(), array $current = array() ): array {
		$out = array();
		foreach ( $schema as $field ) {
			if ( empty( $field['key'] ) || 'heading' === ( $field['type'] ?? '' ) ) {
				continue;
			}
			$key = $field['key'];
			if ( ! array_key_exists( 'default', $field ) && array_key_exists( $key, $defaults ) ) {
				$field['default'] = $defaults[ $key ];
			}
			if ( 'secret' === ( $field['type'] ?? '' ) && ( ! isset( $raw[ $key ] ) || '' === trim( (string) ( is_scalar( $raw[ $key ] ) ? $raw[ $key ] : '' ) ) ) ) {
				// Secret fields are never printed back, so an empty submission means "keep the saved value".
				$out[ $key ] = isset( $current[ $key ] ) && is_scalar( $current[ $key ] ) ? (string) $current[ $key ] : '';
				continue;
			}
			$out[ $key ] = self::sanitize_field( $field, $raw[ $key ] ?? null );
		}
		return $out;
	}

	/**
	 * Sanitize one value by field type.
	 *
	 * @param array $field Schema item.
	 * @param mixed $value Raw value.
	 * @return mixed
	 */
	public static function sanitize_field( array $field, $value ) {
		$type = $field['type'] ?? 'text';
		switch ( $type ) {
			case 'checkbox':
				return ! empty( $value ) && 'no' !== $value;
			case 'number':
				if ( is_string( $value ) && Decimal::field( $field ) ) {
					$value = Decimal::parse( wp_unslash( $value ) );
					// 10 and not 10.0, as for the other numbers.
					$value = null !== $value && abs( $value ) < 1e15 && floor( $value ) === $value ? (int) $value : $value;
				}
				if ( '' === ( $field['default'] ?? null ) && ! is_numeric( $value ) ) {
					return ''; // May be left empty.
				}
				// An emptied or invalid number falls back to the module default, not 0.
				$num = is_numeric( $value ) ? $value + 0 : ( is_numeric( $field['default'] ?? null ) ? $field['default'] + 0 : 0 );
				if ( isset( $field['min'] ) && $num < $field['min'] ) {
					$num = $field['min'];
				}
				if ( isset( $field['max'] ) && $num > $field['max'] ) {
					$num = $field['max'];
				}
				return $num;
			case 'select':
				$options = array_map( 'strval', array_keys( $field['options'] ?? array() ) );
				$value   = is_scalar( $value ) ? (string) $value : '';
				if ( in_array( $value, $options, true ) ) {
					return $value;
				}
				// Unknown value: keep the module default when it is a valid option, else the first option.
				$default = isset( $field['default'] ) && is_scalar( $field['default'] ) ? (string) $field['default'] : '';
				return in_array( $default, $options, true ) ? $default : ( $options[0] ?? '' );
			case 'multiselect':
			case 'roles':
				$options = array_map( 'strval', array_keys( $field['options'] ?? array() ) );
				$value   = is_array( $value ) ? array_map( 'strval', $value ) : array();
				return 'roles' === $type ? array_values( array_map( 'sanitize_key', $value ) ) : array_values( array_intersect( $value, $options ) );
			case 'products':
			case 'categories':
			case 'pages':
				if ( is_string( $value ) ) {
					$value = explode( ',', $value );
				}
				return array_values( array_unique( array_filter( array_map( 'absint', (array) $value ) ) ) );
			case 'product':
				return is_scalar( $value ) ? absint( $value ) : 0;
			case 'color':
				$color = is_string( $value ) ? sanitize_hex_color( $value ) : '';
				return $color ? $color : '';
			case 'email':
				return is_string( $value ) ? sanitize_email( $value ) : '';
			case 'url':
				return is_string( $value ) ? esc_url_raw( $value ) : '';
			case 'textarea':
				return is_string( $value ) ? sanitize_textarea_field( wp_unslash( $value ) ) : '';
			case 'html':
				return is_string( $value ) ? wp_kses_post( wp_unslash( $value ) ) : '';
			case 'code':
				// CSS only; strip tags so it cannot break out of <style>.
				return is_string( $value ) ? wp_strip_all_tags( wp_unslash( $value ) ) : '';
			case 'secret':
				return is_scalar( $value ) ? trim( sanitize_text_field( wp_unslash( (string) $value ) ) ) : '';
			case 'json':
				if ( is_array( $value ) ) {
					return $value;
				}
				$decoded = is_string( $value ) ? json_decode( wp_unslash( $value ), true ) : null;
				return is_array( $decoded ) ? $decoded : array();
			case 'text':
			default:
				return is_scalar( $value ) ? sanitize_text_field( wp_unslash( (string) $value ) ) : '';
		}
	}
}
