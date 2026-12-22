<?php
/**
 * Renders a module's settings schema as an accessible form table.
 *
 * Long forms stay short: a section marked `fold` is closed until opened, and a setting with `when` shows only while the
 * setting it belongs to is on. Folded and hidden settings are still submitted, so saving never resets them.
 *
 * @package PagaPress
 */

namespace PagaPress\Admin;

use PagaPress\Context;
use PagaPress\Decimal;

defined( 'ABSPATH' ) || exit;

final class Fields {

	/** Types drawn as WooCommerce's search boxes. */
	const PICKERS = array( 'products', 'product', 'categories', 'pages' );

	/**
	 * @param string $module   Module id (input name prefix).
	 * @param array  $schema   fields().
	 * @param array  $values   Current values.
	 * @param array  $defaults Module defaults, to tell which folded sections are in use.
	 */
	public static function render_table( string $module, array $schema, array $values, array $defaults = array() ): void {
		foreach ( self::sections( $schema ) as $section ) {
			$head = $section['heading'];
			$fold = $head && ! empty( $head['fold'] );
			if ( $fold ) {
				echo '<details class="pagapress-fold"><summary><h2 class="pagapress-fold__title">' . esc_html( $head['label'] ?? '' ) . '</h2>';
				if ( self::in_use( $section['fields'], $values, $defaults ) ) {
					echo ' <span class="pagapress-badge">' . esc_html__( 'In use', 'paga' ) . '</span>';
				}
				echo '</summary>';
			} elseif ( $head ) {
				echo '<h2 class="pagapress-section">' . esc_html( $head['label'] ?? '' ) . '</h2>';
			}
			if ( $head && ! empty( $head['help'] ) ) {
				echo '<p class="description">' . wp_kses_post( $head['help'] ) . '</p>';
			}
			if ( $section['fields'] ) {
				echo '<table class="form-table" role="presentation"><tbody>';
				foreach ( $section['fields'] as $field ) {
					self::render_row( $module, $field, $values, $defaults );
				}
				echo '</tbody></table>';
			}
			if ( $fold ) {
				echo '</details>';
			}
		}
	}

	/**
	 * The schema cut into sections at its headings. Pure.
	 *
	 * @param array $schema fields().
	 * @return array[] [ 'heading' => array|null, 'fields' => array[] ]
	 */
	public static function sections( array $schema ): array {
		$out = array();
		foreach ( $schema as $field ) {
			if ( 'heading' === ( $field['type'] ?? 'text' ) ) {
				$out[] = array(
					'heading' => $field,
					'fields'  => array(),
				);
				continue;
			}
			if ( ! $out ) {
				$out[] = array(
					'heading' => null,
					'fields'  => array(),
				);
			}
			$out[ count( $out ) - 1 ]['fields'][] = $field;
		}
		return $out;
	}

	/**
	 * Whether any of these settings differs from its default. Pure.
	 *
	 * @param array $fields   Settings of one section.
	 * @param array $values   Current values.
	 * @param array $defaults Module defaults.
	 */
	public static function in_use( array $fields, array $values, array $defaults ): bool {
		$plain = static function ( $v ) {
			if ( is_array( $v ) ) {
				$v = array_map( 'strval', array_filter( $v, 'is_scalar' ) );
				sort( $v );
				return $v;
			}
			if ( null === $v || false === $v ) {
				return '';
			}
			return is_numeric( $v ) ? ( 0.0 === (float) $v ? '' : (float) $v ) : (string) $v;
		};
		foreach ( $fields as $field ) {
			$key = (string) ( $field['key'] ?? '' );
			if ( '' === $key || ! array_key_exists( $key, $values ) ) {
				continue;
			}
			$default = array_key_exists( $key, $defaults ) ? $defaults[ $key ] : ( $field['default'] ?? null );
			$now     = $plain( $values[ $key ] );
			$then    = $plain( $default );
			if ( $now !== $then && ! ( array() === $now && '' === $then ) && ! ( '' === $now && array() === $then ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a setting's `when` is met by the current values. Pure.
	 *
	 * @param array $field    Schema item.
	 * @param array $values   Current values.
	 * @param array $defaults Module defaults.
	 */
	public static function applies( array $field, array $values, array $defaults = array() ): bool {
		if ( empty( $field['when']['key'] ) ) {
			return true;
		}
		$key = $field['when']['key'];
		$now = $values[ $key ] ?? ( $defaults[ $key ] ?? '' );
		if ( ! array_key_exists( 'value', $field['when'] ) ) {
			return ! empty( $now );
		}
		return in_array( is_scalar( $now ) ? (string) $now : '', array_map( 'strval', (array) $field['when']['value'] ), true );
	}

	private static function render_row( string $module, array $field, array $values, array $defaults ): void {
		$type  = $field['type'] ?? 'text';
		$key   = $field['key'];
		$id    = 'pagapress-' . $module . '-' . $key;
		$name  = $module . '[' . $key . ']';
		$value = $values[ $key ] ?? ( $field['default'] ?? '' );
		if ( ! empty( $field['when']['key'] ) ) {
			// Hidden by script only: without JavaScript every setting stays reachable.
			printf(
				'<tr class="pagapress-when%s" data-pagapress-when="%s"%s>',
				self::applies( $field, $values, $defaults ) ? '' : ' hide-if-js',
				esc_attr( $module . '[' . $field['when']['key'] . ']' ),
				array_key_exists( 'value', $field['when'] ) ? ' data-pagapress-value="' . esc_attr( wp_json_encode( array_map( 'strval', (array) $field['when']['value'] ) ) ) . '"' : ''
			);
		} else {
			echo '<tr>';
		}
		echo '<th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ?? $key ) . '</label>';
		if ( ! empty( $field['classic'] ) ) {
			self::classic_tag();
		}
		echo '</th><td>';
		self::render_input( $type, $id, $name, $value, $field );
		if ( ! empty( $field['after'] ) ) {
			echo ' <span class="pagapress-after">' . esc_html( $field['after'] ) . '</span>';
		}
		if ( ! empty( $field['help'] ) ) {
			echo '<p class="description" id="' . esc_attr( $id ) . '-help">' . wp_kses_post( $field['help'] ) . '</p>';
		}
		echo '</td></tr>';
	}

	/** "Classic checkout only", printed where the shop's checkout page is the Checkout block. */
	public static function classic_tag(): void {
		static $block = null;
		if ( null === $block ) {
			$block = Context::is_block_checkout();
		}
		if ( $block ) {
			echo ' <span class="pagapress-tag" title="' . esc_attr__( 'Your checkout page uses the Checkout block, which does not use this setting.', 'paga' ) . '">' . esc_html__( 'Classic checkout only', 'paga' ) . '</span>';
		}
	}

	/** Script and style of WooCommerce's search boxes. */
	public static function enqueue_pickers(): void {
		wp_enqueue_script( 'wc-enhanced-select' );
		wp_enqueue_style( 'woocommerce_admin_styles' );
	}

	/**
	 * A search box for products, categories or pages, with the names of what is chosen now.
	 *
	 * @param string $type  One of PICKERS.
	 * @param string $id    Element id.
	 * @param string $name  Input name, without [].
	 * @param mixed  $value Id(s).
	 * @param array  $args  'variations' => true also finds single variations; 'single' => true for one instead of several;
	 *                      'attr' => extra attributes, already escaped.
	 */
	public static function render_picker( string $type, string $id, string $name, $value, array $args = array() ): void {
		$many  = 'product' !== $type && empty( $args['single'] );
		$ids   = array_values( array_unique( array_filter( array_map( 'absint', is_array( $value ) ? $value : explode( ',', is_scalar( $value ) ? (string) $value : '' ) ) ) ) );
		$class = array(
			'products'   => 'wc-product-search',
			'product'    => 'wc-product-search',
			'categories' => 'wc-category-search',
			'pages'      => 'wc-page-search',
		)[ $type ] ?? 'wc-product-search';
		$hint  = array(
			'products'   => __( 'Search for a product…', 'paga' ),
			'product'    => __( 'Search for a product…', 'paga' ),
			'categories' => __( 'Search for a category…', 'paga' ),
			'pages'      => __( 'Search for a page…', 'paga' ),
		)[ $type ] ?? '';
		printf(
			'<select id="%s" name="%s" class="%s pagapress-picker"%s data-placeholder="%s" data-allow_clear="true"%s%s>',
			esc_attr( $id ),
			esc_attr( $many ? $name . '[]' : $name ),
			esc_attr( $class ),
			$many ? ' multiple="multiple"' : '',
			esc_attr( $hint ),
			'categories' === $type ? ' data-return_id="id"' : ( 'wc-product-search' === $class ? ' data-action="' . ( empty( $args['variations'] ) ? 'woocommerce_json_search_products' : 'woocommerce_json_search_products_and_variations' ) . '"' : '' ),
			$args['attr'] ?? '' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Documented as already escaped.
		);
		if ( ! $many ) {
			echo '<option value=""></option>';
		}
		foreach ( $many ? $ids : array_slice( $ids, 0, 1 ) as $one ) {
			echo '<option value="' . esc_attr( (string) $one ) . '" selected="selected">' . esc_html( self::picker_name( $type, $one ) ) . '</option>';
		}
		echo '</select>';
	}

	private static function picker_name( string $type, int $id ): string {
		$name = '';
		if ( 'categories' === $type ) {
			$term = get_term( $id, 'product_cat' );
			$name = $term instanceof \WP_Term ? $term->name : '';
		} elseif ( 'pages' === $type ) {
			$name = get_the_title( $id );
		} else {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
			$name    = $product ? wp_strip_all_tags( $product->get_formatted_name() ) : '';
		}
		/* translators: %d: number of a product, category or page that no longer exists */
		return '' !== $name ? html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ) : sprintf( __( 'Deleted (#%d)', 'paga' ), $id );
	}

	/**
	 * @param mixed $value
	 */
	private static function render_input( string $type, string $id, string $name, $value, array $field ): void {
		$describedby = ! empty( $field['help'] ) ? ' aria-describedby="' . esc_attr( $id ) . '-help"' : '';
		$placeholder = isset( $field['placeholder'] ) ? ' placeholder="' . esc_attr( $field['placeholder'] ) . '"' : '';
		switch ( $type ) {
			case 'checkbox':
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="0" />';
				echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1" ' . checked( (bool) $value, true, false ) . $describedby . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'textarea':
			case 'html':
			case 'code':
				$rows = 'code' === $type ? 8 : 5;
				echo '<textarea class="large-text' . ( 'code' === $type ? ' code' : '' ) . '" rows="' . (int) $rows . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $describedby . $placeholder . '>' . esc_textarea( (string) $value ) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'json':
				echo '<textarea class="large-text code" data-pagapress-json="1" rows="8" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $describedby . '>' . esc_textarea( wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'select':
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $describedby . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				foreach ( (array) ( $field['options'] ?? array() ) as $opt => $label ) {
					echo '<option value="' . esc_attr( (string) $opt ) . '" ' . selected( (string) $value, (string) $opt, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select>';
				break;
			case 'multiselect':
			case 'roles':
				$options = 'roles' === $type ? wp_list_pluck( get_editable_roles(), 'name' ) : (array) ( $field['options'] ?? array() );
				$value   = (array) $value;
				echo '<fieldset id="' . esc_attr( $id ) . '"' . $describedby . '><legend class="screen-reader-text">' . esc_html( $field['label'] ?? '' ) . '</legend>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				foreach ( $options as $opt => $label ) {
					echo '<label class="pagapress-choice"><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( (string) $opt ) . '" ' . checked( in_array( (string) $opt, array_map( 'strval', $value ), true ), true, false ) . ' /> ' . esc_html( $label ) . '</label>';
				}
				echo '</fieldset>';
				break;
			case 'products':
			case 'product':
			case 'categories':
			case 'pages':
				self::render_picker(
					$type,
					$id,
					$name,
					$value,
					array(
						'variations' => ! empty( $field['variations'] ),
						'attr'       => $describedby,
					)
				);
				break;
			case 'color':
				echo '<input type="text" class="pagapress-color" data-default-color="' . esc_attr( (string) ( $field['default'] ?? '' ) ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"' . $describedby . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'number':
				if ( Decimal::field( $field ) ) {
					echo Decimal::box( $id, $name, $value, $describedby ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in box().
					break;
				}
				$min = isset( $field['min'] ) ? ' min="' . esc_attr( (string) $field['min'] ) . '"' : '';
				$max = isset( $field['max'] ) ? ' max="' . esc_attr( (string) $field['max'] ) . '"' : '';
				$stp = isset( $field['step'] ) ? ' step="' . esc_attr( (string) $field['step'] ) . '"' : '';
				echo '<input type="number" class="small-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"' . $min . $max . $stp . $describedby . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'secret':
				// Write-only: the saved value is never printed back into the page. Blank keeps it.
				$has = is_scalar( $value ) && '' !== (string) $value;
				echo '<input type="password" class="regular-text" autocomplete="new-password" spellcheck="false" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value=""' . $describedby . ' placeholder="' . esc_attr( $has ? __( 'Saved. Leave blank to keep it.', 'paga' ) : __( 'Not set', 'paga' ) ) . '" />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'email':
			case 'url':
			case 'text':
			default:
				$input_type = in_array( $type, array( 'email', 'url' ), true ) ? $type : 'text';
				echo '<input type="' . esc_attr( $input_type ) . '" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( is_scalar( $value ) ? (string) $value : '' ) . '"' . $describedby . $placeholder . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}
}
