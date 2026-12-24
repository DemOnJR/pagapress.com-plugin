<?php
/**
 * Admin for post-purchase offers: list page `pagapress-upsells`, edit-screen meta box, save handler.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Upsells;

use PagaPress\Decimal;

defined( 'ABSPATH' ) || exit;

final class OfferAdmin {

	const NONCE = 'pagapress_upsell_save';

	public static function init(): void {
		add_action( 'add_meta_boxes_' . Offers::CPT, array( __CLASS__, 'meta_boxes' ) );
		add_action( 'save_post_' . Offers::CPT, array( __CLASS__, 'save' ), 10, 2 );
		add_action( 'deleted_post', array( __CLASS__, 'flush' ) );
		add_action( 'trashed_post', array( __CLASS__, 'flush' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );
		add_action( 'admin_notices', array( __CLASS__, 'why_not_shown' ) );
		add_filter( 'parent_file', array( __CLASS__, 'parent_file' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'submenu_file' ) );
	}

	public static function flush(): void {
		Offers::flush();
	}

	private static function is_offer_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && Offers::CPT === $screen->post_type;
	}

	/** On the screen of an offer that is published and still never shows: say what is missing. */
	public static function why_not_shown(): void {
		$post = get_post();
		if ( ! self::is_offer_screen() || ! $post || 'publish' !== $post->post_status ) {
			return;
		}
		$offer = Offers::get( $post->ID );
		if ( $offer && ! Offers::product( $offer ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $offer['product_id'] ? __( 'Shoppers do not see this offer: its product cannot be sold right now.', 'paga' ) : __( 'Shoppers do not see this offer yet: choose a product.', 'paga' ) ) . '</p></div>';
		}
		self::offers_off();
	}

	private static function offers_off(): void {
		if ( ! \PagaPress\Settings::get( 'upsells', 'offers' ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'After-purchase offers are switched off, so shoppers see none of them.', 'paga' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=pagapress-bumps&tab=settings' ) ) . '">' . esc_html__( 'Open the settings', 'paga' ) . '</a></p></div>';
		}
	}

	public static function parent_file( $file ) {
		return self::is_offer_screen() ? 'pagapress' : $file;
	}

	public static function submenu_file( $file ) {
		return self::is_offer_screen() ? 'pagapress-upsells' : $file;
	}

	public static function enqueue( $hook ): void {
		$page    = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$content = 'pagapress-upsells' === $page;
		if ( ! $content && ( ! self::is_offer_screen() || ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) ) {
			return;
		}
		wp_enqueue_script( 'wc-enhanced-select' );
		wp_enqueue_style( 'woocommerce_admin_styles' );
	}

	public static function meta_boxes(): void {
		add_meta_box( 'pagapress-upsell-offer', __( 'Offer', 'paga' ), array( __CLASS__, 'render_offer_box' ), Offers::CPT, 'normal', 'high' );
		add_meta_box( 'pagapress-upsell-conditions', __( 'Show when', 'paga' ), array( __CLASS__, 'render_conditions_box' ), Offers::CPT, 'normal', 'default' );
	}

	private static function product_options( array $ids ): string {
		$html = '';
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( $product ) {
				$html .= '<option value="' . esc_attr( (string) $id ) . '" selected="selected">' . esc_html( wp_strip_all_tags( $product->get_formatted_name() ) ) . '</option>';
			}
		}
		return $html;
	}

	public static function render_offer_box( \WP_Post $post ): void {
		$offer = Offers::get( $post->ID );
		wp_nonce_field( self::NONCE, '_pagapress_upsell_nonce' );
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="pagapress-upsell-product">' . esc_html__( 'Offered product', 'paga' ) . '</label></th><td>';
		echo '<select id="pagapress-upsell-product" name="pagapress_upsell[product_id]" class="wc-product-search" style="width:100%;max-width:420px" data-placeholder="' . esc_attr__( 'Search for a product…', 'paga' ) . '" data-action="woocommerce_json_search_products_and_variations" data-exclude_type="grouped,external" data-allow_clear="true" aria-describedby="pagapress-upsell-product-help">';
		echo self::product_options( $offer && $offer['product_id'] ? array( $offer['product_id'] ) : array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in product_options().
		echo '</select><p class="description" id="pagapress-upsell-product-help">' . esc_html__( 'With a product that has options, your customers choose the size or colour in the offer. To offer only one of them, choose that one here.', 'paga' ) . '</p></td></tr>';

		$type = $offer ? $offer['discount_type'] : 'percent';
		echo '<tr><th scope="row"><label for="pagapress-upsell-discount-type">' . esc_html__( 'Discount', 'paga' ) . '</label></th><td>';
		echo '<select id="pagapress-upsell-discount-type" name="pagapress_upsell[discount_type]">';
		foreach ( array(
			'percent' => __( 'Percentage off', 'paga' ),
			'fixed'   => __( 'Fixed amount off', 'paga' ),
			'price'   => __( 'Fixed price', 'paga' ),
		) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $type, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> <label class="screen-reader-text" for="pagapress-upsell-discount">' . esc_html__( 'Discount value', 'paga' ) . '</label>';
		echo Decimal::box( 'pagapress-upsell-discount', 'pagapress_upsell[discount]', $offer ? $offer['discount'] : 10, 'style="width:7em"' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in box().

		echo '<tr><th scope="row"><label for="pagapress-upsell-headline">' . esc_html__( 'Headline', 'paga' ) . '</label></th><td>';
		echo '<input type="text" class="large-text" id="pagapress-upsell-headline" name="pagapress_upsell[headline]" value="' . esc_attr( $offer ? $offer['headline'] : '' ) . '" placeholder="' . esc_attr__( 'Add this to your order', 'paga' ) . '" /></td></tr>';

		echo '<tr><th scope="row"><label for="pagapress-upsell-copy">' . esc_html__( 'Description', 'paga' ) . '</label></th><td>';
		echo '<textarea class="large-text" rows="4" id="pagapress-upsell-copy" name="pagapress_upsell[copy]">' . esc_textarea( $offer ? $offer['copy'] : '' ) . '</textarea></td></tr>';

		echo '<tr><th scope="row"><label for="pagapress-upsell-priority">' . esc_html__( 'Priority (highest first)', 'paga' ) . '</label></th><td>';
		echo '<input type="number" step="1" class="small-text" id="pagapress-upsell-priority" name="pagapress_upsell[priority]" value="' . esc_attr( $offer ? (string) $offer['priority'] : '10' ) . '" aria-describedby="pagapress-upsell-priority-help" />';
		echo '<p class="description" id="pagapress-upsell-priority-help">' . esc_html__( 'Only one offer is shown per order. When several fit, the one with the highest number wins.', 'paga' ) . '</p></td></tr>';
		echo '</tbody></table>';
	}

	public static function render_conditions_box( \WP_Post $post ): void {
		$offer = Offers::get( $post->ID );
		$c     = $offer ? $offer['conditions'] : Rules::normalize_conditions( array() );
		echo '<p>' . esc_html__( 'All filled-in conditions must match. Leave everything empty to show the offer after every eligible order.', 'paga' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="pagapress-upsell-c-products">' . esc_html__( 'Order contains any of these products', 'paga' ) . '</label></th><td>';
		echo '<select id="pagapress-upsell-c-products" name="pagapress_upsell[conditions][products][]" multiple="multiple" class="wc-product-search" style="width:100%;max-width:420px" data-placeholder="' . esc_attr__( 'Any product', 'paga' ) . '" data-action="woocommerce_json_search_products_and_variations">';
		echo self::product_options( $c['products'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in product_options().
		echo '</select></td></tr>';

		echo '<tr><th scope="row"><label for="pagapress-upsell-c-cats">' . esc_html__( 'Order contains a product in any of these categories', 'paga' ) . '</label></th><td>';
		echo '<select id="pagapress-upsell-c-cats" name="pagapress_upsell[conditions][categories][]" multiple="multiple" class="wc-enhanced-select" style="width:100%;max-width:420px" data-placeholder="' . esc_attr__( 'Any category', 'paga' ) . '">';
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'number'     => 500,
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			echo '<option value="' . esc_attr( (string) $term->term_id ) . '" ' . selected( in_array( (int) $term->term_id, $c['categories'], true ), true, false ) . '>' . esc_html( $term->name ) . '</option>';
		}
		echo '</select></td></tr>';

		echo '<tr><th scope="row"><label for="pagapress-upsell-c-min">' . esc_html__( 'Order total at least', 'paga' ) . '</label></th><td>';
		echo Decimal::box( 'pagapress-upsell-c-min', 'pagapress_upsell[conditions][min_total]', $c['min_total'], 'style="width:7em"' ) . ' ' . esc_html( get_woocommerce_currency_symbol() ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in box().

		echo '<tr><th scope="row">' . esc_html__( 'Paid with', 'paga' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Paid with', 'paga' ) . '</legend>';
		$gateways = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		foreach ( $gateways as $id => $gateway ) {
			echo '<label style="display:inline-block;margin:0 14px 6px 0"><input type="checkbox" name="pagapress_upsell[conditions][payment_methods][]" value="' . esc_attr( $id ) . '" ' . checked( in_array( $id, $c['payment_methods'], true ), true, false ) . ' /> ' . esc_html( wp_strip_all_tags( $gateway->get_method_title() ? $gateway->get_method_title() : $id ) ) . '</label>';
		}
		echo '<p class="description">' . esc_html__( 'None checked = any payment method.', 'paga' ) . '</p></fieldset></td></tr>';

		$skip = $offer ? $offer['skip_in_order'] : true;
		echo '<tr><th scope="row">' . esc_html__( 'Already bought', 'paga' ) . '</th><td><input type="hidden" name="pagapress_upsell[skip_in_order]" value="0" /><label><input type="checkbox" name="pagapress_upsell[skip_in_order]" value="1" ' . checked( $skip, true, false ) . ' /> ' . esc_html__( 'Do not show when the order already contains the offered product', 'paga' ) . '</label></td></tr>';
		echo '</tbody></table>';
	}

	/**
	 * @param int      $post_id Post id.
	 * @param \WP_Post $post    Post.
	 */
	public static function save( $post_id, $post ): void {
		Offers::flush();
		if ( ! isset( $_POST['_pagapress_upsell_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_pagapress_upsell_nonce'] ) ), self::NONCE ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$raw = isset( $_POST['pagapress_upsell'] ) && is_array( $_POST['pagapress_upsell'] ) ? wp_unslash( $_POST['pagapress_upsell'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per field below.

		$type = isset( $raw['discount_type'] ) ? sanitize_key( $raw['discount_type'] ) : 'percent';
		$type = in_array( $type, Rules::DISCOUNT_TYPES, true ) ? $type : 'percent';
		$val  = max( 0.0, (float) Decimal::parse( $raw['discount'] ?? '' ) );
		if ( 'percent' === $type ) {
			$val = min( 100.0, $val );
		}
		update_post_meta( $post_id, '_pagapress_product_id', isset( $raw['product_id'] ) ? absint( $raw['product_id'] ) : 0 );
		update_post_meta( $post_id, '_pagapress_discount_type', $type );
		update_post_meta( $post_id, '_pagapress_discount_value', $val );
		update_post_meta( $post_id, '_pagapress_headline', isset( $raw['headline'] ) ? sanitize_text_field( $raw['headline'] ) : '' );
		update_post_meta( $post_id, '_pagapress_copy', isset( $raw['copy'] ) ? wp_kses_post( $raw['copy'] ) : '' );
		update_post_meta( $post_id, '_pagapress_priority', isset( $raw['priority'] ) ? (int) $raw['priority'] : 10 );
		update_post_meta( $post_id, '_pagapress_skip_in_order', ! empty( $raw['skip_in_order'] ) ? '1' : '0' );

		$cond                    = isset( $raw['conditions'] ) && is_array( $raw['conditions'] ) ? $raw['conditions'] : array();
		$cond['payment_methods'] = array_map( 'sanitize_key', (array) ( $cond['payment_methods'] ?? array() ) );
		$cond['min_total']       = Decimal::parse( $cond['min_total'] ?? '' );
		update_post_meta( $post_id, '_pagapress_conditions', Rules::normalize_conditions( $cond ) );
		do_action( 'pagapress_upsells_offer_saved', $post_id );
	}

	/**
	 * Range switch and cards (offers, then next-order coupons). Returns per-offer figures for the range, or null
	 * without Reports.
	 */
	private static function render_stats(): ?array {
		$ts = \PagaPress\Admin\ToolStats::class;
		if ( ! $ts::available() ) {
			echo '<p class="description">' . esc_html__( 'Turn on Reports (Paga → Modules) to see how often each offer is shown, accepted and paid.', 'paga' ) . '</p>';
			return null;
		}
		$days   = $ts::days( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display filter.
		$events = array( 'upsell_view', 'upsell_accept', 'upsell_revenue', 'next_coupon_issued', 'next_coupon_redeemed' );
		$p      = $ts::period( $events, $days );
		$c      = $p['cur'];
		$v      = $p['prev'];
		\PagaPress\Admin\Shell::range_picker( $days, array( 'page' => 'pagapress-upsells' ) );
		$ts::currency_note();
		$card = static function ( string $label, string $event, string $field = 'count', string $note = '' ) use ( $ts, $c, $v ) {
			$cur = $ts::get( $c, $event, $field );
			return $ts::card( $label, 'sum' === $field ? $ts::money( $cur ) : number_format_i18n( $cur ), $cur, $ts::get( $v, $event, $field ), $note );
		};
		$rate_c = $ts::rate( $ts::get( $c, 'upsell_accept' ), $ts::get( $c, 'upsell_view' ) );
		$rate_p = $ts::rate( $ts::get( $v, 'upsell_accept' ), $ts::get( $v, 'upsell_view' ) );
		echo '<h2>' . esc_html__( 'After-purchase offers', 'paga' ) . '</h2>';
		\PagaPress\Admin\Shell::cards(
			array(
				$card( __( 'Offers shown', 'paga' ), 'upsell_view' ),
				$card( __( 'Accepted', 'paga' ), 'upsell_accept' ),
				$ts::card( __( 'Accept rate', 'paga' ), $ts::pct( $rate_c ), (float) $rate_c, (float) $rate_p, __( 'Accepted ÷ shown', 'paga' ) ),
				$card( __( 'Paid revenue', 'paga' ), 'upsell_revenue', 'sum', __( 'Paid offers, without tax and shipping, minus refunds', 'paga' ) ),
			),
			__( 'After-purchase offer results', 'paga' ),
			$days
		);
		echo '<h2>' . esc_html__( 'Next-order coupons', 'paga' ) . '</h2>';
		$red_c = $ts::rate( $ts::get( $c, 'next_coupon_redeemed' ), $ts::get( $c, 'next_coupon_issued' ) );
		$red_p = $ts::rate( $ts::get( $v, 'next_coupon_redeemed' ), $ts::get( $v, 'next_coupon_issued' ) );
		\PagaPress\Admin\Shell::cards(
			array(
				$card( __( 'Coupons issued', 'paga' ), 'next_coupon_issued' ),
				$card( __( 'Coupons used', 'paga' ), 'next_coupon_redeemed' ),
				$ts::card( __( 'Use rate', 'paga' ), $ts::pct( $red_c ), (float) $red_c, (float) $red_p, __( 'Used ÷ issued in the same period', 'paga' ) ),
				$card( __( 'Orders with a coupon', 'paga' ), 'next_coupon_redeemed', 'sum', __( 'Totals of the orders that used one', 'paga' ) ),
			),
			__( 'Next-order coupon results', 'paga' ),
			$days
		);
		/* translators: %d: number of days */
		echo '<h2>' . esc_html( sprintf( __( 'Offers (figures for the last %d days)', 'paga' ), $days ) ) . '</h2>';
		return $ts::by_object( array( 'upsell_view', 'upsell_accept', 'upsell_revenue' ), $p['range']['from'], $p['range']['to'] );
	}

	public static function render_list(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$tab  = isset( $_GET['tab'] ) && 'content' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ? 'content' : 'offers'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$add = admin_url( 'post-new.php?post_type=' . Offers::CPT );
		// Header, tabs and the "Add offer" action come from the shared admin shell (PagaPress → Offers).
		echo '<div class="pagapress-upsells-admin">';
		if ( 'content' === $tab ) {
			ThankYouContent::render_admin();
			echo '</div>';
			return;
		}
		echo '<p>' . esc_html__( 'After paying, the customer sees one offer on the thank-you page. If they accept it, a second order is made and they pay for it: nobody is charged without confirming.', 'paga' ) . ' ' . esc_html__( 'When several offers fit, the first one in this list is shown.', 'paga' ) . '</p>';
		self::offers_off();
		$by = self::render_stats();
		$query = new \WP_Query(
			array(
				'post_type'      => Offers::CPT,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
				'posts_per_page' => 100,
				'no_found_rows'  => true,
			)
		);
		usort(
			$query->posts,
			static function ( $a, $b ) {
				return array( (int) get_post_meta( $b->ID, '_pagapress_priority', true ), $a->ID ) <=> array( (int) get_post_meta( $a->ID, '_pagapress_priority', true ), $b->ID );
			}
		);
		if ( ! $query->posts ) {
			echo '<p>' . esc_html__( 'No offers yet.', 'paga' ) . ' <a href="' . esc_url( $add ) . '">' . esc_html__( 'Create your first offer', 'paga' ) . '</a></p></div>';
			return;
		}
		$types = array(
			'percent' => '%s%%',
			'fixed'   => '-%s',
			'price'   => '= %s',
		);
		$cols = null === $by ? '' : '<th scope="col">' . esc_html__( 'Shown', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Accepted', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Accept rate', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Paid revenue', 'paga' ) . '</th>';
		echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Offer', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Product', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Discount', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Priority (highest first)', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Status', 'paga' ) . '</th>' . $cols . '</tr></thead><tbody>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped parts.
		foreach ( $query->posts as $post ) {
			$offer   = Offers::get( $post->ID );
			$product = $offer['product_id'] ? wc_get_product( $offer['product_id'] ) : null;
			$amount  = 'percent' === $offer['discount_type'] ? wc_format_localized_decimal( $offer['discount'] ) : wp_strip_all_tags( wc_price( $offer['discount'] ) );
			$valid   = $product && Offers::product( $offer );
			echo '<tr><th scope="row"><a href="' . esc_url( (string) get_edit_post_link( $post->ID ) ) . '">' . esc_html( $post->post_title ? $post->post_title : __( '(no title)', 'paga' ) ) . '</a></th>';
			echo '<td>' . ( $product ? esc_html( wp_strip_all_tags( $product->get_formatted_name() ) ) : '—' ) . ( $product && ! $valid ? ' <span class="pagapress-badge pagapress-badge--lost">' . esc_html__( 'not offerable', 'paga' ) . '</span>' : '' ) . '</td>';
			echo '<td>' . esc_html( sprintf( $types[ $offer['discount_type'] ], $amount ) ) . '</td>';
			echo '<td>' . esc_html( (string) $offer['priority'] ) . '</td>';
			$live = 'publish' === $post->post_status;
			echo '<td>' . ( $live && ! $valid ? '<strong>' . esc_html( $product ? __( 'Not shown: this product cannot be sold', 'paga' ) : __( 'Not shown: choose a product', 'paga' ) ) . '</strong>' : esc_html( get_post_status_object( $post->post_status ) ? get_post_status_object( $post->post_status )->label : $post->post_status ) ) . '</td>';
			if ( null !== $by ) {
				$shown    = (int) ( $by['upsell_view'][ $post->ID ]['count'] ?? 0 );
				$accepted = (int) ( $by['upsell_accept'][ $post->ID ]['count'] ?? 0 );
				echo '<td>' . esc_html( number_format_i18n( $shown ) ) . '</td><td>' . esc_html( number_format_i18n( $accepted ) ) . '</td>';
				echo '<td>' . esc_html( \PagaPress\Admin\ToolStats::pct( \PagaPress\Admin\ToolStats::rate( $accepted, $shown ) ) ) . '</td>';
				echo '<td>' . esc_html( \PagaPress\Admin\ToolStats::money( (float) ( $by['upsell_revenue'][ $post->ID ]['sum'] ?? 0 ) ) ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div></div>';
	}
}
