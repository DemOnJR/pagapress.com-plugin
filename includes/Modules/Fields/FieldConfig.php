<?php
/**
 * Field editor configuration: sanitizing the editor JSON and merging it into WooCommerce's field arrays.
 * Pure PHP: only uses sanitize_key / sanitize_text_field / __ (stubbed in tests).
 *
 * Config shape (stored as JSON in option `pagapress_fields_config`):
 * {
 *   "billing":  [ entry, ... ],   // order of entries = display order
 *   "shipping": [ ... ],
 *   "order":    [ ... ]
 * }
 * entry: { key, custom?, type?, label?, placeholder?, required?, width? (full|half), hidden?, priority?,
 *          options? [{value,label}], conditions? {match, rules[]}, show_admin?, show_email?, show_thankyou?, block? }
 *
 * Merge rules (compatibility-first): fields that are not in the config (e.g. added by other plugins) are
 * never touched; a field is only removed when its entry says hidden=true; custom fields are added.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Fields;

defined( 'ABSPATH' ) || exit;

final class FieldConfig {

	const SECTIONS = array( 'billing', 'shipping', 'order' );

	const TYPES = array( 'text', 'textarea', 'select', 'radio', 'checkbox', 'date', 'tel', 'email', 'number' );

	/** Fields that must not be hidden (Woo needs them to create an order). */
	const PROTECTED_KEYS = array( 'billing_email', 'billing_country', 'shipping_country' );

	const MAX_PER_SECTION = 100;

	/**
	 * What the editor calls each type, in the order of TYPES.
	 *
	 * @param bool $block Whether the shop uses the Checkout block, which draws some types differently.
	 * @return array<string,string> type => name
	 */
	public static function type_labels( bool $block = false ): array {
		return array(
			'text'     => __( 'Short text', 'paga' ),
			'textarea' => $block ? __( 'Longer text (one line in the Checkout block)', 'paga' ) : __( 'Longer text', 'paga' ),
			'select'   => __( 'Dropdown', 'paga' ),
			'radio'    => $block ? __( 'One choice (a dropdown in the Checkout block)', 'paga' ) : __( 'One choice (buttons)', 'paga' ),
			'checkbox' => __( 'Tick box', 'paga' ),
			'date'     => __( 'Date', 'paga' ),
			'tel'      => __( 'Phone number', 'paga' ),
			'email'    => __( 'Email address', 'paga' ),
			'number'   => __( 'Number', 'paga' ),
		);
	}

	/* ------------------------------------------------------------------
	 * Sanitize
	 * ---------------------------------------------------------------- */

	/**
	 * @param mixed $raw Decoded JSON (array) or JSON string.
	 */
	public static function sanitize( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}
		$out = array();
		foreach ( self::SECTIONS as $section ) {
			$out[ $section ] = array();
			$list            = isset( $raw[ $section ] ) && is_array( $raw[ $section ] ) ? array_values( $raw[ $section ] ) : array();
			$seen            = array();
			foreach ( array_slice( $list, 0, self::MAX_PER_SECTION ) as $i => $entry ) {
				$clean = self::sanitize_entry( is_array( $entry ) ? $entry : array(), $section, $i );
				if ( null === $clean || isset( $seen[ $clean['key'] ] ) ) {
					continue;
				}
				$seen[ $clean['key'] ] = true;
				$out[ $section ][]     = $clean;
			}
		}
		return $out;
	}

	/** Expected key prefix for custom fields of a section. */
	public static function prefix( string $section ): string {
		return 'order' === $section ? 'pagapress_' : $section . '_pagapress_';
	}

	private static function sanitize_entry( array $e, string $section, int $index ): ?array {
		$key = substr( sanitize_key( (string) ( $e['key'] ?? '' ) ), 0, 64 );
		if ( '' === $key ) {
			return null;
		}
		$custom = ! empty( $e['custom'] );
		if ( $custom && 0 !== strpos( $key, self::prefix( $section ) ) ) {
			$key = substr( self::prefix( $section ) . preg_replace( '/^(billing_|shipping_|pagapress_)+/', '', $key ), 0, 64 );
		}
		$clean = array(
			'key'      => $key,
			'custom'   => $custom,
			'priority' => isset( $e['priority'] ) && is_numeric( $e['priority'] ) ? (int) $e['priority'] : ( $index + 1 ) * 10,
		);
		if ( isset( $e['label'] ) && is_scalar( $e['label'] ) ) {
			$clean['label'] = sanitize_text_field( (string) $e['label'] );
		}
		if ( isset( $e['placeholder'] ) && is_scalar( $e['placeholder'] ) ) {
			$clean['placeholder'] = sanitize_text_field( (string) $e['placeholder'] );
		}
		if ( isset( $e['required'] ) ) {
			$clean['required'] = self::bool( $e['required'] );
		}
		if ( isset( $e['width'] ) && in_array( $e['width'], array( 'full', 'half' ), true ) ) {
			$clean['width'] = $e['width'];
		}
		$clean['hidden'] = self::bool( $e['hidden'] ?? false ) && ! in_array( $key, self::PROTECTED_KEYS, true );

		if ( $custom ) {
			$type          = (string) ( $e['type'] ?? 'text' );
			$clean['type'] = in_array( $type, self::TYPES, true ) ? $type : 'text';
			if ( ! isset( $clean['label'] ) || '' === $clean['label'] ) {
				$clean['label'] = $key;
			}
			if ( in_array( $clean['type'], array( 'select', 'radio' ), true ) ) {
				$clean['options'] = self::sanitize_options( $e['options'] ?? array() );
			}
			if ( isset( $e['default'] ) && is_scalar( $e['default'] ) ) {
				$clean['default'] = sanitize_text_field( (string) $e['default'] );
			}
			foreach ( array( 'show_admin', 'show_email', 'show_thankyou', 'block' ) as $flag ) {
				$clean[ $flag ] = self::bool( $e[ $flag ] ?? true );
			}
		}

		$conditions = in_array( $key, self::PROTECTED_KEYS, true ) ? array() : self::sanitize_conditions( $e['conditions'] ?? array() );
		if ( $conditions ) {
			$clean['conditions'] = $conditions;
		}
		return $clean;
	}

	/** @return array<int,array{value:string,label:string}> */
	public static function sanitize_options( $options ): array {
		if ( is_string( $options ) ) {
			$lines   = preg_split( '/\r\n|\r|\n/', $options );
			$options = array();
			foreach ( $lines as $line ) {
				$parts     = array_map( 'trim', explode( '|', $line, 2 ) );
				$options[] = array( 'value' => $parts[0], 'label' => $parts[1] ?? $parts[0] );
			}
		}
		$out  = array();
		$seen = array();
		foreach ( (array) $options as $opt ) {
			if ( ! is_array( $opt ) ) {
				continue;
			}
			$value = sanitize_text_field( (string) ( $opt['value'] ?? '' ) );
			$label = sanitize_text_field( (string) ( $opt['label'] ?? $value ) );
			if ( '' === $value || isset( $seen[ $value ] ) ) {
				continue;
			}
			$seen[ $value ] = true;
			$out[]          = array( 'value' => $value, 'label' => '' === $label ? $value : $label );
		}
		return array_slice( $out, 0, 200 );
	}

	public static function sanitize_conditions( $c ): array {
		if ( ! is_array( $c ) || empty( $c['rules'] ) || ! is_array( $c['rules'] ) ) {
			return array();
		}
		$rules = array();
		foreach ( array_slice( $c['rules'], 0, 20 ) as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$type = (string) ( $r['type'] ?? '' );
			if ( ! isset( RuleEvaluator::OPERATORS[ $type ] ) ) {
				continue;
			}
			$op = (string) ( $r['operator'] ?? '' );
			if ( ! in_array( $op, RuleEvaluator::OPERATORS[ $type ], true ) ) {
				$op = RuleEvaluator::OPERATORS[ $type ][0];
			}
			$rule = array(
				'type'     => $type,
				'operator' => $op,
			);
			switch ( $type ) {
				case 'field':
					$rule['field'] = sanitize_key( (string) ( $r['field'] ?? '' ) );
					$raw_value     = $r['value'] ?? '';
					$rule['value'] = sanitize_text_field( is_scalar( $raw_value ) ? (string) $raw_value : '' );
					if ( '' === $rule['field'] ) {
						continue 2;
					}
					break;
				case 'country':
					$field         = (string) ( $r['field'] ?? 'billing_country' );
					$rule['field'] = in_array( $field, array( 'billing_country', 'shipping_country' ), true ) ? $field : 'billing_country';
					$rule['value'] = array_values(
						array_filter(
							array_map(
								static function ( $v ) {
									return strtoupper( preg_replace( '/[^A-Za-z]/', '', $v ) );
								},
								RuleEvaluator::to_list( $r['value'] ?? array() )
							),
							static function ( $v ) {
								return 2 === strlen( $v );
							}
						)
					);
					break;
				case 'cart_product':
				case 'cart_category':
					$rule['value'] = array_values( array_filter( array_map( 'intval', RuleEvaluator::to_list( $r['value'] ?? array() ) ) ) );
					break;
				case 'subtotal':
					$rule['value'] = is_numeric( $r['value'] ?? null ) ? (float) $r['value'] : 0.0;
					break;
			}
			$rules[] = $rule;
		}
		if ( ! $rules ) {
			return array();
		}
		return array(
			'match' => 'any' === ( $c['match'] ?? 'all' ) ? 'any' : 'all',
			'rules' => $rules,
		);
	}

	private static function bool( $v ): bool {
		return true === $v || 1 === $v || in_array( strtolower( (string) $v ), array( '1', 'true', 'yes', 'on' ), true );
	}

	/**
	 * Display rules on a protected field would hide it and drop what WooCommerce needs for the order.
	 * Older saved configurations may still have them.
	 */
	public static function drop_protected_rules( array $config ): array {
		foreach ( self::SECTIONS as $section ) {
			if ( empty( $config[ $section ] ) || ! is_array( $config[ $section ] ) ) {
				continue;
			}
			foreach ( $config[ $section ] as $i => $e ) {
				if ( isset( $e['key'] ) && in_array( $e['key'], self::PROTECTED_KEYS, true ) ) {
					unset( $config[ $section ][ $i ]['conditions'] );
				}
			}
		}
		return $config;
	}

	/* ------------------------------------------------------------------
	 * Merge
	 * ---------------------------------------------------------------- */

	/**
	 * Note on each address field whether the country hides it. Older WooCommerce does not put the locale's
	 * `hidden` flag on the field itself, so apply() could not tell.
	 *
	 * @param array  $fields Address fields (key => args).
	 * @param array  $locale The country's locale entry (unprefixed key => args).
	 * @param string $prefix billing_ | shipping_.
	 */
	public static function mark_country_hidden( array $fields, array $locale, string $prefix ): array {
		foreach ( $locale as $base => $args ) {
			if ( ! empty( $args['hidden'] ) && isset( $fields[ $prefix . $base ] ) ) {
				$fields[ $prefix . $base ]['pagapress_country_hidden'] = true;
			}
		}
		return $fields;
	}

	/** Make fields that have display rules optional, for forms where the rules do not run. */
	public static function relax_conditional( array $fields, array $entries ): array {
		foreach ( $entries as $e ) {
			$key = $e['key'] ?? '';
			if ( ! empty( $e['conditions'] ) && isset( $fields[ $key ] ) ) {
				$fields[ $key ]['required'] = false;
			}
		}
		return $fields;
	}

	/**
	 * Apply one section's entries to a WooCommerce fields array (key => args).
	 *
	 * @param array $fields  Existing fields (from Woo + other plugins).
	 * @param array $entries Sanitized entries for this section.
	 * @return array
	 */
	public static function apply( array $fields, array $entries ): array {
		$width_touched = false;
		foreach ( $entries as $e ) {
			$key = $e['key'] ?? '';
			if ( '' === $key ) {
				continue;
			}
			if ( ! empty( $e['hidden'] ) ) {
				unset( $fields[ $key ] );
				continue;
			}
			if ( isset( $fields[ $key ] ) && is_array( $fields[ $key ] ) ) {
				$f = $fields[ $key ];
			} elseif ( ! empty( $e['custom'] ) ) {
				$f = self::build_custom( $e );
			} else {
				continue; // Field no longer exists (plugin removed): never resurrect it.
			}

			if ( isset( $e['label'] ) && '' !== $e['label'] ) {
				$f['label'] = $e['label'];
			}
			if ( array_key_exists( 'placeholder', $e ) ) {
				$f['placeholder'] = $e['placeholder'];
			}
			if ( isset( $e['required'] ) ) {
				// Never ask for a field the country hides: nobody could fill it in.
				$f['required'] = $e['required'] && empty( $f['hidden'] ) && empty( $f['pagapress_country_hidden'] );
			}
			if ( isset( $e['priority'] ) ) {
				$f['priority'] = (int) $e['priority'];
			}
			if ( isset( $e['width'] ) ) {
				$f['pagapress_width'] = $e['width'];
				$width_touched    = true;
			}
			if ( ! empty( $e['conditions'] ) ) {
				$f['class'] = self::add_class( $f['class'] ?? array(), 'pagapress-conditional' );
			}
			$fields[ $key ] = $f;
		}

		if ( $width_touched ) {
			$fields = self::apply_widths( $fields );
		}
		return $fields;
	}

	/**
	 * Re-assign form-row-first / form-row-last / form-row-wide so half-width fields pair up.
	 */
	public static function apply_widths( array $fields ): array {
		$order = self::sorted_keys( $fields );
		$next  = 'first';
		foreach ( $order as $key ) {
			$f       = $fields[ $key ];
			$classes = is_array( $f['class'] ?? null ) ? $f['class'] : array();
			$half    = isset( $f['pagapress_width'] )
				? 'half' === $f['pagapress_width']
				: (bool) array_intersect( $classes, array( 'form-row-first', 'form-row-last' ) );
			$classes = array_values( array_diff( $classes, array( 'form-row-first', 'form-row-last', 'form-row-wide' ) ) );
			if ( $half ) {
				$classes[] = 'form-row-' . $next;
				$next      = 'first' === $next ? 'last' : 'first';
			} else {
				$classes[] = 'form-row-wide';
				$next      = 'first';
			}
			$f['class'] = $classes;
			unset( $f['pagapress_width'] );
			$fields[ $key ] = $f;
		}
		return $fields;
	}

	/** Keys sorted by priority (stable). */
	public static function sorted_keys( array $fields ): array {
		$keys = array_keys( $fields );
		$pos  = array_flip( $keys );
		usort(
			$keys,
			static function ( $a, $b ) use ( $fields, $pos ) {
				$pa = (float) ( $fields[ $a ]['priority'] ?? 0 );
				$pb = (float) ( $fields[ $b ]['priority'] ?? 0 );
				return $pa === $pb ? $pos[ $a ] <=> $pos[ $b ] : $pa <=> $pb;
			}
		);
		return $keys;
	}

	/** Woo field args for a custom entry. */
	public static function build_custom( array $e ): array {
		$type = $e['type'] ?? 'text';
		$f    = array(
			'type'         => $type,
			'label'        => $e['label'] ?? '',
			'placeholder'  => $e['placeholder'] ?? '',
			'required'     => ! empty( $e['required'] ),
			'class'        => array( 'form-row-wide', 'pagapress-custom-field' ),
			'priority'     => (int) ( $e['priority'] ?? 200 ),
			'pagapress_custom' => true,
		);
		if ( isset( $e['default'] ) && '' !== $e['default'] ) {
			$f['default'] = $e['default'];
		}
		if ( in_array( $type, array( 'select', 'radio' ), true ) ) {
			$opts = array();
			if ( 'select' === $type ) {
				$opts[''] = '' !== ( $e['placeholder'] ?? '' ) ? $e['placeholder'] : '—';
			}
			foreach ( (array) ( $e['options'] ?? array() ) as $o ) {
				$opts[ $o['value'] ] = $o['label'];
			}
			$f['options'] = $opts;
		}
		if ( 'email' === $type ) {
			$f['validate']     = array( 'email' );
			$f['autocomplete'] = 'email';
		} elseif ( 'tel' === $type ) {
			$f['validate']     = array( 'phone' );
			$f['autocomplete'] = 'tel';
		}
		return $f;
	}

	private static function add_class( $classes, string $class ): array {
		$classes = is_array( $classes ) ? $classes : array();
		if ( ! in_array( $class, $classes, true ) ) {
			$classes[] = $class;
		}
		return $classes;
	}

	/** All entries of all sections keyed by field key. */
	public static function index( array $config ): array {
		$out = array();
		foreach ( self::SECTIONS as $section ) {
			foreach ( (array) ( $config[ $section ] ?? array() ) as $e ) {
				if ( ! empty( $e['key'] ) ) {
					$e['section']       = $section;
					$out[ $e['key'] ] = $e;
				}
			}
		}
		return $out;
	}

	/**
	 * Keys hidden by conditions for this context.
	 *
	 * @param array $config Sanitized config.
	 * @param array $ctx    RuleEvaluator context.
	 * @return string[]
	 */
	public static function hidden_by_conditions( array $config, array $ctx ): array {
		$hidden = array();
		$fields = self::index( $config );
		// The answer of a hidden field counts as empty, which can hide the next one: repeat until nothing changes.
		do {
			$before = count( $hidden );
			foreach ( $fields as $key => $e ) {
				if ( ! isset( $hidden[ $key ] ) && ! empty( $e['conditions'] ) && empty( $e['hidden'] ) && ! RuleEvaluator::visible( $e['conditions'], $ctx ) ) {
					$hidden[ $key ] = $key;
				}
			}
			foreach ( $hidden as $key ) {
				$ctx['values'][ $key ] = '';
			}
		} while ( count( $hidden ) > $before );
		return array_values( $hidden );
	}

	/**
	 * The name a text of a field has in WPML and Polylang. Translations hang on it: never change it.
	 *
	 * @param string $key   Field key.
	 * @param string $what  'label', 'placeholder' or 'choice'.
	 * @param string $value The stored value of the choice.
	 */
	public static function text_name( string $key, string $what, string $value = '' ): string {
		return 'field_' . $key . '_' . $what . ( 'choice' === $what ? '_' . ( strlen( $value ) > 60 ? md5( $value ) : $value ) : '' );
	}

	/** The texts of a field that shoppers read: name => text. */
	public static function texts( array $e ): array {
		$texts = array();
		self::translated(
			$e,
			static function ( $name, $text ) use ( &$texts ) {
				$texts[ $name ] = $text;
				return $text;
			}
		);
		return $texts;
	}

	/**
	 * The field with its texts put through $translate( $name, $text ). Its key and the values orders store stay.
	 *
	 * @param array    $e         Entry.
	 * @param callable $translate Returns the text to show.
	 */
	public static function translated( array $e, callable $translate ): array {
		foreach ( array( 'label', 'placeholder' ) as $what ) {
			if ( '' !== (string) ( $e[ $what ] ?? '' ) ) {
				$e[ $what ] = $translate( self::text_name( (string) $e['key'], $what ), (string) $e[ $what ] );
			}
		}
		foreach ( (array) ( $e['options'] ?? array() ) as $i => $o ) {
			$e['options'][ $i ]['label'] = $translate( self::text_name( (string) $e['key'], 'choice', (string) $o['value'] ), (string) $o['label'] );
		}
		return $e;
	}

	/** Human-readable value for display (checkbox → yes/no label, select/radio → option label). */
	public static function display_value( array $entry, $value, string $yes = 'Yes', string $no = 'No' ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		$type  = $entry['type'] ?? 'text';
		if ( 'checkbox' === $type ) {
			return '' !== $value && '0' !== $value ? $yes : $no;
		}
		if ( in_array( $type, array( 'select', 'radio' ), true ) ) {
			foreach ( (array) ( $entry['options'] ?? array() ) as $o ) {
				if ( (string) $o['value'] === $value ) {
					return (string) $o['label'];
				}
			}
		}
		return $value;
	}
}
