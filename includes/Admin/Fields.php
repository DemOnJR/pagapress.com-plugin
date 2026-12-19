<?php
/**
 * Renders a module's settings schema as an accessible form table.
 *
 * @package PagaPress
 */

namespace PagaPress\Admin;

defined( 'ABSPATH' ) || exit;

final class Fields {

	/**
	 * @param string $module Module id (input name prefix).
	 * @param array  $schema fields().
	 * @param array  $values Current values.
	 */
	public static function render_table( string $module, array $schema, array $values ): void {
		$open = false;
		foreach ( $schema as $field ) {
			$type = $field['type'] ?? 'text';
			if ( 'heading' === $type ) {
				if ( $open ) {
					echo '</tbody></table>';
				}
				echo '<h2 class="pagapress-section">' . esc_html( $field['label'] ?? '' ) . '</h2>';
				if ( ! empty( $field['help'] ) ) {
					echo '<p class="description">' . wp_kses_post( $field['help'] ) . '</p>';
				}
				echo '<table class="form-table" role="presentation"><tbody>';
				$open = true;
				continue;
			}
			if ( ! $open ) {
				echo '<table class="form-table" role="presentation"><tbody>';
				$open = true;
			}
			$key   = $field['key'];
			$id    = 'pagapress-' . $module . '-' . $key;
			$name  = $module . '[' . $key . ']';
			$value = $values[ $key ] ?? ( $field['default'] ?? '' );
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ?? $key ) . '</label></th><td>';
			self::render_input( $type, $id, $name, $value, $field );
			if ( ! empty( $field['help'] ) ) {
				echo '<p class="description" id="' . esc_attr( $id ) . '-help">' . wp_kses_post( $field['help'] ) . '</p>';
			}
			echo '</td></tr>';
		}
		if ( $open ) {
			echo '</tbody></table>';
		}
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
					echo '<label style="display:inline-block;margin-right:12px"><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( (string) $opt ) . '" ' . checked( in_array( (string) $opt, array_map( 'strval', $value ), true ), true, false ) . ' /> ' . esc_html( $label ) . '</label>';
				}
				echo '</fieldset>';
				break;
			case 'products':
			case 'categories':
				$value = implode( ',', array_map( 'absint', (array) $value ) );
				echo '<input type="text" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . $describedby . ' placeholder="' . esc_attr( 'products' === $type ? __( 'Product IDs, comma separated', 'pagapress' ) : __( 'Category IDs, comma separated', 'pagapress' ) ) . '" />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'color':
				echo '<input type="text" class="pagapress-color" data-default-color="' . esc_attr( (string) ( $field['default'] ?? '' ) ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"' . $describedby . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'number':
				$min = isset( $field['min'] ) ? ' min="' . esc_attr( (string) $field['min'] ) . '"' : '';
				$max = isset( $field['max'] ) ? ' max="' . esc_attr( (string) $field['max'] ) . '"' : '';
				$stp = isset( $field['step'] ) ? ' step="' . esc_attr( (string) $field['step'] ) . '"' : '';
				echo '<input type="number" class="small-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"' . $min . $max . $stp . $describedby . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'secret':
				// Write-only: the saved value is never printed back into the page. Blank keeps it.
				$has = is_scalar( $value ) && '' !== (string) $value;
				echo '<input type="password" class="regular-text" autocomplete="new-password" spellcheck="false" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value=""' . $describedby . ' placeholder="' . esc_attr( $has ? __( 'Saved. Leave blank to keep it.', 'pagapress' ) : __( 'Not set', 'pagapress' ) ) . '" />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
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
