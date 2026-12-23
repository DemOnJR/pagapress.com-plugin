<?php
/**
 * Merge-tag renderer for recovery messages (pure, no WordPress calls).
 *
 * Tags: {first_name} {cart_items} {cart_total} {recovery_link} {coupon_code} {coupon_expiry}
 *       {store_name} {unsubscribe_link} {checkout_button}
 * Conditional blocks: {if_coupon}...{/if_coupon} (only when a coupon was issued) and
 *                     {if_no_coupon}...{/if_no_coupon}.
 *
 * In HTML context every value is escaped except the pre-rendered HTML tags (RAW_HTML).
 * Unknown tags are left untouched (so literal braces in merchant copy survive).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

defined( 'ABSPATH' ) || exit;

final class MergeTags {

	const TAGS = array( 'first_name', 'cart_items', 'cart_total', 'recovery_link', 'coupon_code', 'coupon_expiry', 'store_name', 'unsubscribe_link', 'checkout_button' );

	/** Tags whose values are trusted, pre-escaped HTML. */
	const RAW_HTML = array( 'cart_items', 'checkout_button', 'cart_total', 'order_items', 'order_total', 'pay_button', 'delivery_details', 'change_button' );

	/** URL tags (escaped as attribute-safe URLs). */
	const URLS = array( 'recovery_link', 'unsubscribe_link', 'pay_link' );

	/** Tag => description for the editor. */
	public static function descriptions(): array {
		return array(
			'first_name'       => __( 'Shopper first name (falls back to a friendly greeting word)', 'paga' ),
			'cart_items'       => __( 'Table of cart items (respects your tax display setting)', 'paga' ),
			'cart_total'       => __( 'Cart total', 'paga' ),
			'recovery_link'    => __( 'URL that restores the cart and opens checkout', 'paga' ),
			'coupon_code'      => __( 'Unique coupon code (steps with coupon enabled)', 'paga' ),
			'coupon_expiry'    => __( 'Coupon expiry date', 'paga' ),
			'store_name'       => __( 'Store name', 'paga' ),
			'unsubscribe_link' => __( 'One-click unsubscribe URL', 'paga' ),
			'checkout_button'  => __( 'Button linking to the recovery URL', 'paga' ),
		);
	}

	/**
	 * Render a template.
	 *
	 * @param string $template Template with tags.
	 * @param array  $vars     tag => value (strings).
	 * @param bool   $html     HTML context (escape values) or plain text (strip tags from raw HTML values).
	 */
	public static function render( string $template, array $vars, bool $html = true ): string {
		$has_coupon = isset( $vars['coupon_code'] ) && '' !== (string) $vars['coupon_code'];
		$template   = self::bare_links( $template );
		$template   = self::conditional( $template, 'if_coupon', $has_coupon );
		$template   = self::conditional( $template, 'if_no_coupon', ! $has_coupon );

		return (string) preg_replace_callback(
			'/\{([a-z_]+)\}/',
			static function ( $m ) use ( $vars, $html ) {
				$tag = $m[1];
				if ( ! array_key_exists( $tag, $vars ) ) {
					return $m[0];
				}
				$value = is_scalar( $vars[ $tag ] ) ? (string) $vars[ $tag ] : '';
				if ( ! $html ) {
					return in_array( $tag, self::RAW_HTML, true ) ? self::to_text( $value ) : $value;
				}
				if ( in_array( $tag, self::RAW_HTML, true ) ) {
					return $value;
				}
				return self::esc( $value );
			},
			$template
		);
	}

	/**
	 * The tags that stand for a link already start with http. WordPress's link button adds another "http://" in front of
	 * them, which breaks the link.
	 */
	public static function bare_links( string $template ): string {
		return (string) preg_replace( '#(?:https?://)+(?=\{(?:' . implode( '|', self::URLS ) . ')\})#i', '', $template );
	}

	/**
	 * The visual editor puts a lone tag in a paragraph of its own. A table or button inside a paragraph breaks in some
	 * mail programs, so the paragraph goes.
	 */
	public static function unwrap_blocks( string $template ): string {
		return (string) preg_replace( '#<p>\s*\{(cart_items|order_items|delivery_details|change_button|/?if_coupon|/?if_no_coupon)\}\s*</p>#', '{$1}', $template );
	}

	/** Whether a language is written from right to left. */
	public static function is_rtl_locale( string $locale ): bool {
		return (bool) preg_match( '/^(ar|arc|ary|azb|ckb|dv|fa|haz|he|ps|sd|skr|ug|ur|yi)($|[_\-])/i', $locale );
	}

	/** An email body with its own writing direction; our item table is mirrored for right-to-left. */
	public static function directed( string $html, bool $rtl ): string {
		if ( $rtl ) {
			$html = (string) preg_replace_callback(
				'#<table class="pagapress-cart-items".*?</table>#s',
				static function ( $m ) {
					return strtr(
						$m[0],
						array(
							'text-align:left;'  => 'text-align:right;',
							'text-align:right;' => 'text-align:left;',
							'margin-right:10px' => 'margin-left:10px',
						)
					);
				},
				$html
			);
		}
		return '<div dir="' . ( $rtl ? 'rtl' : 'ltr' ) . '" style="direction:' . ( $rtl ? 'rtl' : 'ltr' ) . ';text-align:' . ( $rtl ? 'right' : 'left' ) . ';">' . $html . '</div>';
	}

	/** Plain-text render for subjects, preheaders and SMS. */
	public static function render_text( string $template, array $vars ): string {
		return trim( preg_replace( '/[ \t]+/', ' ', self::render( $template, $vars, false ) ) );
	}

	/** Find tags used in a template. */
	public static function used( string $template ): array {
		preg_match_all( '/\{([a-z_]+)\}/', $template, $m );
		return array_values( array_unique( array_intersect( $m[1], self::TAGS ) ) );
	}

	/**
	 * Cart items table (email-safe inline styles; values must be pre-formatted display strings).
	 *
	 * @param array $items  Each: name, qty, price (display string, may contain HTML from wc_price), sku?, meta? (string), image? (url).
	 * @param array $args   show_sku (bool), show_images (bool), tax_note (string), labels (product, qty, price).
	 */
	public static function items_table( array $items, array $args = array() ): string {
		$args   = array_merge(
			array(
				'show_sku'    => false,
				'show_images' => true,
				'tax_note'    => '',
				'labels'      => array(),
			),
			$args
		);
		$labels = array_merge(
			array(
				'product' => __( 'Product', 'paga' ),
				'qty'     => __( 'Qty', 'paga' ),
				'price'   => __( 'Price', 'paga' ),
				'sku'     => __( 'SKU', 'paga' ),
			),
			(array) $args['labels']
		);
		$cell = 'padding:8px;border-bottom:1px solid #e5e5e5;text-align:left;vertical-align:middle;';
		$out  = '<table class="pagapress-cart-items" cellspacing="0" cellpadding="0" border="0" role="presentation" style="width:100%;border-collapse:collapse;margin:0 0 16px;">';
		$out .= '<thead><tr><th scope="col" style="' . $cell . '">' . self::esc( $labels['product'] ) . '</th><th scope="col" style="' . $cell . 'text-align:center;">' . self::esc( $labels['qty'] ) . '</th><th scope="col" style="' . $cell . 'text-align:right;">' . self::esc( $labels['price'] ) . '</th></tr></thead><tbody>';
		foreach ( $items as $item ) {
			$name  = self::esc( (string) ( $item['name'] ?? '' ) );
			$extra = '';
			if ( $args['show_sku'] && ! empty( $item['sku'] ) ) {
				$extra .= '<br /><small style="color:#777;">' . self::esc( $labels['sku'] ) . ': ' . self::esc( (string) $item['sku'] ) . '</small>';
			}
			if ( ! empty( $item['meta'] ) ) {
				$extra .= '<br /><small style="color:#777;">' . self::esc( (string) $item['meta'] ) . '</small>';
			}
			$img = '';
			if ( $args['show_images'] && ! empty( $item['image'] ) ) {
				$img = '<img src="' . self::esc( (string) $item['image'] ) . '" alt="" width="48" height="48" style="width:48px;height:48px;object-fit:cover;vertical-align:middle;margin-right:10px;border-radius:4px;" />';
			}
			$out .= '<tr><td style="' . $cell . '">' . $img . $name . $extra . '</td>';
			$out .= '<td style="' . $cell . 'text-align:center;">' . (int) ( $item['qty'] ?? 1 ) . '</td>';
			$out .= '<td style="' . $cell . 'text-align:right;">' . self::strip_unsafe( (string) ( $item['price'] ?? '' ) ) . '</td></tr>';
		}
		$out .= '</tbody></table>';
		if ( '' !== (string) $args['tax_note'] ) {
			$out .= '<p style="margin:-8px 0 16px;font-size:12px;color:#777;">' . self::esc( (string) $args['tax_note'] ) . '</p>';
		}
		return $out;
	}

	/** Email-safe CTA button. */
	public static function button( string $url, string $label, string $bg = '#1f6feb', string $fg = '#ffffff' ): string {
		$bg = preg_match( '/^#[0-9a-fA-F]{3,6}$/', $bg ) ? $bg : '#1f6feb';
		$fg = preg_match( '/^#[0-9a-fA-F]{3,6}$/', $fg ) ? $fg : '#ffffff';
		return '<a href="' . self::esc( $url ) . '" class="pagapress-button" style="display:inline-block;padding:14px 28px;background:' . $bg . ';color:' . $fg . ';text-decoration:none;border-radius:6px;font-weight:bold;">' . self::esc( $label ) . '</a>';
	}

	/** Preheader: hidden preview text placed first in the body. */
	public static function preheader( string $text ): string {
		if ( '' === trim( $text ) ) {
			return '';
		}
		return '<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;mso-hide:all;">' . self::esc( $text ) . str_repeat( '&#847;&zwnj;&nbsp;', 30 ) . '</div>';
	}

	private static function conditional( string $template, string $name, bool $keep ): string {
		$pattern = '/\{' . $name . '\}(.*?)\{\/' . $name . '\}/s';
		return (string) preg_replace_callback(
			$pattern,
			static function ( $m ) use ( $keep ) {
				return $keep ? $m[1] : '';
			},
			$template
		);
	}

	private static function esc( string $s ): string {
		return htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' );
	}

	/** Allow only harmless inline markup produced by wc_price(). */
	private static function strip_unsafe( string $html ): string {
		return strip_tags( $html, '<span><bdi><small><del><ins><strong>' );
	}

	private static function to_text( string $html ): string {
		$html = preg_replace( '/<(br|\/p|\/tr|\/li)[^>]*>/i', "\n", $html );
		$html = preg_replace( '/<\/t[dh]>/i', ' ', $html );
		$text = html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES, 'UTF-8' );
		return trim( preg_replace( "/[ \t]+/", ' ', preg_replace( "/\n\s*\n+/", "\n", $text ) ) );
	}
}
