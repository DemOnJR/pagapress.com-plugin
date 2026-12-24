<?php
/**
 * One line at the top of a tool's screen: does the shop show it, and if not, why.
 *
 * It says what the settings mean, not what a theme draws, so it never promises more than Paga knows.
 *
 * @package PagaPress
 */

namespace PagaPress\Admin;

use PagaPress\Modules\AbstractModule;

defined( 'ABSPATH' ) || exit;

final class Status {

	/**
	 * The status lines of a tool. In safe mode there is one: the tool is paused, whatever its settings say.
	 *
	 * @param object|null $module Tool.
	 * @return array[] For render().
	 */
	public static function of( $module ): array {
		$items = $module instanceof AbstractModule ? $module->status() : array();
		// These say it in their own words, or work in safe mode too.
		if ( ! $items || ! SafeMode::is_on() || in_array( $module->id(), array( 'diagnostics', 'guard', 'withdrawal' ), true ) ) {
			return $items;
		}
		return array( array( 'off', __( 'Safe mode is on, so shoppers see none of this.', 'paga' ), '', '', __( 'Paused', 'paga' ) ) );
	}

	/**
	 * @param array[] $items Each [ 'on'|'off'|'warning', text, url, link text, first word(s) ]; the last three may be left out.
	 */
	public static function render( array $items ): void {
		foreach ( $items as $item ) {
			if ( is_array( $item ) && isset( $item[0], $item[1] ) ) {
				self::line( (string) $item[0], (string) $item[1], (string) ( $item[2] ?? '' ), (string) ( $item[3] ?? '' ), (string) ( $item[4] ?? '' ) );
			}
		}
	}

	/**
	 * @param string $state 'on' | 'off' | 'warning'.
	 * @param string $text  The rest of the sentence, in plain words.
	 * @param string $url   Where to look or what to change.
	 * @param string $link  Text of that link.
	 * @param string $label Replaces "Showing" / "Not showing" / "Check this".
	 */
	public static function line( string $state, string $text, string $url = '', string $link = '', string $label = '' ): void {
		$labels = array(
			'on'      => __( 'Showing', 'paga' ),
			'off'     => __( 'Not showing', 'paga' ),
			'warning' => __( 'Check this', 'paga' ),
		);
		$state  = isset( $labels[ $state ] ) ? $state : 'off';
		echo '<p class="pagapress-status pagapress-status--' . esc_attr( $state ) . '"><strong class="pagapress-status__label">' . esc_html( '' !== $label ? $label : $labels[ $state ] ) . '</strong> <span>' . esc_html( $text ) . '</span>';
		if ( '' !== $url && '' !== $link ) {
			$outside = 0 !== strpos( $url, admin_url() );
			echo ' <a href="' . esc_url( $url ) . '"' . ( $outside ? ' target="_blank" rel="noopener"' : '' ) . '>' . esc_html( $link );
			if ( $outside ) {
				echo '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'paga' ) . '</span>';
			}
			echo '</a>';
		}
		echo '</p>';
	}

	/**
	 * The checkout with a product in the cart, to look at what Paga adds there. Without a product, a simple one that can be
	 * bought is taken; '' when the shop has none.
	 *
	 * @param int $product_id Product to put in the cart.
	 */
	public static function checkout_url( int $product_id = 0 ): string {
		if ( ! function_exists( 'wc_get_checkout_url' ) || ! function_exists( 'wc_get_products' ) ) {
			return '';
		}
		if ( ! $product_id ) {
			$found = wc_get_products(
				array(
					'status'       => 'publish',
					'type'         => 'simple',
					'stock_status' => 'instock',
					'limit'        => 10,
					'orderby'      => 'date',
					'order'        => 'DESC',
				)
			);
			foreach ( is_array( $found ) ? $found : array() as $product ) {
				if ( $product->is_purchasable() && $product->is_in_stock() ) {
					$product_id = $product->get_id();
					if ( $product->needs_shipping() ) {
						break;
					}
				}
			}
		}
		return $product_id ? add_query_arg( 'add-to-cart', $product_id, wc_get_checkout_url() ) : '';
	}
}
