<?php
/**
 * Admin screen "PagaPress → Order bumps": list with stats + add/edit form with rules builder.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Bumps;

defined( 'ABSPATH' ) || exit;

final class AdminPage {

	const CAP  = 'manage_woocommerce';
	const SLUG = 'pagapress-bumps';

	public function hooks(): void {
		add_action( 'admin_post_pagapress_bump_save', array( $this, 'save' ) );
		add_action( 'admin_post_pagapress_bump_action', array( $this, 'row_action' ) );
		add_action( 'pagapress_admin_enqueue', array( $this, 'enqueue' ) );
		add_action( 'wp_ajax_pagapress_bump_preview', array( $this, 'preview' ) );
	}

	private function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'tab' => 'bumps' ), $args ), admin_url( 'admin.php' ) );
	}

	public static function slot_labels(): array {
		return array(
			'before_payment'          => __( 'Before payment methods', 'pagapress' ),
			'after_order_review'      => __( 'After order review', 'pagapress' ),
			'before_customer_details' => __( 'Before customer details', 'pagapress' ),
			'after_place_order'       => __( 'After "Place order" button', 'pagapress' ),
			'side_cart'               => __( 'Side cart', 'pagapress' ),
		);
	}

	public static function discount_labels(): array {
		return array(
			'none'        => __( 'No discount', 'pagapress' ),
			'percent'     => __( 'Percentage off', 'pagapress' ),
			'fixed'       => __( 'Fixed amount off', 'pagapress' ),
			'fixed_price' => __( 'Fixed price', 'pagapress' ),
		);
	}

	public static function condition_labels(): array {
		return array(
			'product_in_cart'        => __( 'Cart contains all of these products', 'pagapress' ),
			'any_product_in_cart'    => __( 'Cart contains any of these products', 'pagapress' ),
			'category_in_cart'       => __( 'Cart contains a product from category', 'pagapress' ),
			'subtotal_gte'           => __( 'Cart subtotal is at least', 'pagapress' ),
			'subtotal_lte'           => __( 'Cart subtotal is at most', 'pagapress' ),
			'item_count_gte'         => __( 'Number of items is at least', 'pagapress' ),
			'logged_in'              => __( 'Customer is logged in', 'pagapress' ),
			'user_role'              => __( 'Customer has role', 'pagapress' ),
			'billing_country_in'     => __( 'Billing country is one of', 'pagapress' ),
			'billing_country_not_in' => __( 'Billing country is not one of', 'pagapress' ),
			'coupon_applied'         => __( 'Coupon applied (empty = any coupon)', 'pagapress' ),
		);
	}

	public function enqueue( $hook ): void {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_script( 'wc-enhanced-select' );
		wp_enqueue_style( 'woocommerce_admin_styles' );
		// The real card styles, so the preview in the editor is the card customers get.
		wp_enqueue_style( 'pagapress-bumps', PAGAPRESS_URL . 'assets/css/bumps/bumps.css', array(), PAGAPRESS_VERSION );
		wp_enqueue_style( 'pagapress-bumps-admin', PAGAPRESS_URL . 'assets/css/bumps/admin.css', array( 'pagapress-bumps' ), PAGAPRESS_VERSION );
		if ( \PagaPress\Settings::module_enabled( 'checkout' ) ) {
			// Same colours, corners and font as the PagaPress checkout skin.
			$vars = \PagaPress\Modules\Checkout\Skins::vars(
				(string) \PagaPress\Settings::get( 'checkout', 'skin', 'clean' ),
				array(
					'primary' => (string) \PagaPress\Settings::get( 'checkout', 'primary_color', '' ),
					'radius'  => (string) \PagaPress\Settings::get( 'checkout', 'radius', '' ),
					'font'    => (string) \PagaPress\Settings::get( 'checkout', 'font', 'inherit' ),
				)
			);
			wp_add_inline_style( 'pagapress-bumps-admin', \PagaPress\Modules\Checkout\Skins::css( '.pagapress-bump-preview__stage', $vars ) );
		}
		wp_enqueue_script( 'pagapress-bumps-admin', PAGAPRESS_URL . 'assets/js/bumps/admin.js', array(), PAGAPRESS_VERSION, true );

		$cats = array();
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => 500 ) );
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$cats[ $term->term_id ] = $term->name;
			}
		}
		$roles = array();
		foreach ( wp_roles()->get_names() as $key => $name ) {
			$roles[ $key ] = translate_user_role( $name );
		}
		$kinds = array();
		foreach ( RulesEngine::TYPES as $type => $kind ) {
			$kinds[ $type ] = $kind;
		}
		wp_localize_script(
			'pagapress-bumps-admin',
			'pagapressBumpsAdmin',
			array(
				'types'      => self::condition_labels(),
				'kinds'      => $kinds,
				'categories' => $cats,
				'roles'      => $roles,
				'countries'  => function_exists( 'WC' ) ? WC()->countries->get_countries() : array(),
				'ajax'       => admin_url( 'admin-ajax.php' ),
				'searchNonce' => wp_create_nonce( 'search-products' ),
				'previewNonce' => wp_create_nonce( 'pagapress_bump_preview' ),
				'templates'  => BumpConfig::templates(),
				'products'   => self::rule_product_names( isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0 ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
				'i18n'       => array(
					'or'           => __( 'OR', 'pagapress' ),
					'and'          => __( 'AND', 'pagapress' ),
					'addGroup'     => __( 'Add rule group (OR)', 'pagapress' ),
					'addCondition' => __( 'Add condition (AND)', 'pagapress' ),
					'remove'       => __( 'Remove', 'pagapress' ),
					'removeGroup'  => __( 'Remove group', 'pagapress' ),
					'group'        => __( 'Rule group', 'pagapress' ),
					'condition'    => __( 'Condition', 'pagapress' ),
					'value'        => __( 'Value', 'pagapress' ),
					'ids'          => __( 'Product IDs, comma separated', 'pagapress' ),
					'search'       => __( 'Search products…', 'pagapress' ),
					'noProducts'   => __( 'No products found.', 'pagapress' ),
					'noneChosen'   => __( 'No products chosen yet.', 'pagapress' ),
					/* translators: %s: product name */
					'removeProduct' => __( 'Remove %s', 'pagapress' ),
					/* translators: %s: product name */
					'addProduct'   => __( 'Add %s', 'pagapress' ),
					'codes'        => __( 'Coupon codes, comma separated', 'pagapress' ),
					'yes'          => __( 'Yes', 'pagapress' ),
					'no'           => __( 'No (guest)', 'pagapress' ),
					'empty'        => __( 'No rules: the bump is shown to everyone (subject to the options above).', 'pagapress' ),
					'chooseImage'  => __( 'Choose image', 'pagapress' ),
					'confirm'      => __( 'Delete this bump permanently?', 'pagapress' ),
					'replace'      => __( 'Replace the headline, description, checkbox label, discount and position with this template?', 'pagapress' ),
					'previewLoading' => __( 'Updating preview…', 'pagapress' ),
					'previewFailed' => __( 'The preview could not be loaded. Your changes are not lost.', 'pagapress' ),
				),
			)
		);
	}

	/**
	 * Names of the products used in a bump's rules, so the editor shows names instead of bare IDs.
	 *
	 * @return array<int,string> product id => name
	 */
	public static function rule_product_names( int $bump_id ): array {
		$bump = $bump_id ? Repository::get( $bump_id ) : null;
		$out  = array();
		foreach ( self::rule_product_ids( $bump ? (array) $bump['config']['rules'] : array() ) as $id ) {
			$product    = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
			/* translators: %d: product id */
			$out[ $id ] = $product ? wp_strip_all_tags( $product->get_formatted_name() ) : sprintf( __( 'Missing product #%d', 'pagapress' ), $id );
		}
		return $out;
	}

	/** Product IDs referenced by product conditions in a rules array (pure). */
	public static function rule_product_ids( array $rules ): array {
		$ids = array();
		foreach ( $rules as $group ) {
			foreach ( (array) ( $group['conditions'] ?? array() ) as $cond ) {
				if ( 'products' === ( RulesEngine::TYPES[ $cond['type'] ?? '' ] ?? '' ) ) {
					foreach ( (array) ( $cond['value'] ?? array() ) as $id ) {
						$ids[ (int) $id ] = true;
					}
				}
			}
		}
		unset( $ids[0] );
		return array_keys( $ids );
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		echo '<div class="pagapress-bumps-admin">';
		if ( 'edit' === $action || 'new' === $action ) {
			$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$this->render_form( 'edit' === $action ? Repository::get( $id ) : null );
		} else {
			$this->render_list();
		}
		echo '</div>';
	}

	private function notice(): void {
		$msg = isset( $_GET['pagapress_msg'] ) ? sanitize_key( wp_unslash( $_GET['pagapress_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$map = array(
			'saved'   => __( 'Bump saved.', 'pagapress' ),
			'deleted' => __( 'Bump deleted.', 'pagapress' ),
			'updated' => __( 'Bump updated.', 'pagapress' ),
			'error'   => __( 'The bump could not be saved. Please choose an offer product.', 'pagapress' ),
		);
		if ( isset( $map[ $msg ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', 'error' === $msg ? 'error' : 'success', esc_html( $map[ $msg ] ) );
		}
	}

	private function render_list(): void {
		$bumps = Repository::all();
		$stats = Repository::stats( wp_list_pluck( $bumps, 'id' ) );
		$slots = self::slot_labels();

		$this->notice();
		$dated = \PagaPress\Admin\ToolStats::available();
		if ( $dated ) {
			$stats = $this->dated_stats( $stats );
		} else {
			\PagaPress\Admin\ToolStats::unavailable_note();
		}
		echo '<p class="description">' . esc_html__( 'Views, accepts and revenue are measured from real visits and orders (revenue = bump line totals of placed orders, excluding tax).', 'pagapress' ) . '</p>';

		echo '<table class="widefat striped pagapress-bumps-table"><thead><tr>';
		foreach ( array( __( 'Bump', 'pagapress' ), __( 'Offer', 'pagapress' ), __( 'Position', 'pagapress' ), __( 'Status', 'pagapress' ), __( 'Priority', 'pagapress' ), __( 'Views', 'pagapress' ), __( 'Accepts', 'pagapress' ), __( 'Conversion', 'pagapress' ), __( 'Orders', 'pagapress' ), __( 'Revenue', 'pagapress' ) ) as $col ) {
			echo '<th scope="col">' . esc_html( $col ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $bumps ) {
			echo '<tr><td colspan="10">' . esc_html__( 'No bumps yet. Start from one of the templates below, or add an empty one.', 'pagapress' ) . '</td></tr>';
		}
		$now = time();
		foreach ( $bumps as $bump ) {
			$c       = $bump['config'];
			$s       = $stats[ $bump['id'] ];
			$product = $c['offer_id'] ? wc_get_product( $c['offer_id'] ) : null;
			$edit    = $this->url( array( 'action' => 'edit', 'id' => $bump['id'] ) );
			$toggle  = wp_nonce_url( add_query_arg( array( 'action' => 'pagapress_bump_action', 'do' => $c['active'] ? 'deactivate' : 'activate', 'id' => $bump['id'] ), admin_url( 'admin-post.php' ) ), 'pagapress_bump_action_' . $bump['id'] );
			$delete  = wp_nonce_url( add_query_arg( array( 'action' => 'pagapress_bump_action', 'do' => 'delete', 'id' => $bump['id'] ), admin_url( 'admin-post.php' ) ), 'pagapress_bump_action_' . $bump['id'] );
			if ( ! $c['active'] ) {
				$status = __( 'Inactive', 'pagapress' );
			} elseif ( ! BumpConfig::in_schedule( $c, $now ) ) {
				$status = $c['start'] && $now < $c['start'] ? __( 'Scheduled', 'pagapress' ) : __( 'Ended', 'pagapress' );
			} else {
				$status = __( 'Active', 'pagapress' );
			}
			$title = $bump['title'] ? $bump['title'] : ( $c['headline'] ? $c['headline'] : __( '(no title)', 'pagapress' ) );

			echo '<tr>';
			echo '<td><strong><a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a></strong><div class="row-actions">';
			echo '<span class="edit"><a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'pagapress' ) . '</a> | </span>';
			echo '<span><a href="' . esc_url( $toggle ) . '">' . esc_html( $c['active'] ? __( 'Deactivate', 'pagapress' ) : __( 'Activate', 'pagapress' ) ) . '</a> | </span>';
			echo '<span class="trash"><a href="' . esc_url( $delete ) . '" class="pagapress-confirm" data-confirm="' . esc_attr__( 'Delete this bump permanently?', 'pagapress' ) . '">' . esc_html__( 'Delete', 'pagapress' ) . '</a></span>';
			echo '</div></td>';
			echo '<td>' . ( $product ? esc_html( $product->get_name() ) . ' <span class="description">#' . (int) $product->get_id() . '</span>' : '<span class="description">' . esc_html__( 'Missing product', 'pagapress' ) . '</span>' ) . '</td>';
			echo '<td>' . esc_html( $slots[ $c['slot'] ] ?? $c['slot'] ) . '</td>';
			echo '<td>' . esc_html( $status ) . '</td>';
			echo '<td>' . (int) $c['priority'] . '</td>';
			echo '<td>' . esc_html( number_format_i18n( $s['views'] ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( $s['accepts'] ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( $s['rate'], 1 ) ) . '%</td>';
			echo '<td>' . esc_html( number_format_i18n( $s['orders'] ) ) . '</td>';
			echo '<td>' . wp_kses_post( wc_price( $s['revenue'] ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
		if ( ! $bumps ) {
			$this->render_gallery();
		}
	}

	/** Template cards for the empty list: each opens the "Add order bump" form already filled in. */
	private function render_gallery(): void {
		echo '<h2>' . esc_html__( 'Start from a template', 'pagapress' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Each template fills in the wording, discount and position. You choose the product and can change everything before saving.', 'pagapress' ) . '</p>';
		echo '<ul class="pagapress-bump-gallery">';
		$discounts = self::discount_labels();
		$slots     = self::slot_labels();
		foreach ( BumpConfig::templates() as $key => $tpl ) {
			$meta = 'none' === $tpl['discount_type'] ? $discounts['none'] : ( 'percent' === $tpl['discount_type'] ? sprintf( '%s%%', (float) $tpl['discount_value'] ) . ' ' . __( 'off', 'pagapress' ) : $discounts[ $tpl['discount_type'] ] );
			echo '<li class="pagapress-bump-gallery__item">';
			echo '<strong>' . esc_html( $tpl['label'] ) . '</strong>';
			echo '<span class="description">' . esc_html( $tpl['hint'] ) . '</span>';
			echo '<span class="pagapress-bump-gallery__meta">' . esc_html( $meta . ' · ' . ( $slots[ $tpl['slot'] ] ?? $tpl['slot'] ) ) . '</span>';
			/* translators: %s: template name */
			echo '<a class="button" href="' . esc_url( $this->url( array( 'action' => 'new', 'template' => $key ) ) ) . '" aria-label="' . esc_attr( sprintf( __( 'Use the template: %s', 'pagapress' ), $tpl['label'] ) ) . '">' . esc_html__( 'Use this template', 'pagapress' ) . '</a>';
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Range switch and cards for all bumps, then per-bump figures for the range in place of the all-time counters.
	 *
	 * @param array $stats All-time stats by bump id (keys kept, values replaced).
	 */
	private function dated_stats( array $stats ): array {
		$ts     = \PagaPress\Admin\ToolStats::class;
		$days   = $ts::days( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display filter.
		$events = array( 'bump_view', 'bump_accept', 'bump_revenue' );
		$p      = $ts::period( $events, $days );
		$c      = $p['cur'];
		$v      = $p['prev'];
		\PagaPress\Admin\Shell::range_picker( $days, array( 'page' => 'pagapress-bumps', 'tab' => 'bumps' ) );
		$rate_c = $ts::rate( $ts::get( $c, 'bump_accept' ), $ts::get( $c, 'bump_view' ) );
		$rate_p = $ts::rate( $ts::get( $v, 'bump_accept' ), $ts::get( $v, 'bump_view' ) );
		\PagaPress\Admin\Shell::cards(
			array(
				$ts::card( __( 'Bump views', 'pagapress' ), number_format_i18n( $ts::get( $c, 'bump_view' ) ), $ts::get( $c, 'bump_view' ), $ts::get( $v, 'bump_view' ) ),
				$ts::card( __( 'Accepts', 'pagapress' ), number_format_i18n( $ts::get( $c, 'bump_accept' ) ), $ts::get( $c, 'bump_accept' ), $ts::get( $v, 'bump_accept' ) ),
				$ts::card( __( 'Accept rate', 'pagapress' ), $ts::pct( $rate_c ), (float) $rate_c, (float) $rate_p, __( 'Accepts ÷ views', 'pagapress' ) ),
				$ts::card( __( 'Bump revenue', 'pagapress' ), $ts::money( $ts::get( $c, 'bump_revenue', 'sum' ) ), $ts::get( $c, 'bump_revenue', 'sum' ), $ts::get( $v, 'bump_revenue', 'sum' ), __( 'Bump lines of placed orders, excluding tax', 'pagapress' ) ),
			),
			__( 'Order bump results', 'pagapress' ),
			$days
		);
		$by = $ts::by_object( $events, $p['range']['from'], $p['range']['to'] );
		foreach ( array_keys( $stats ) as $id ) {
			$views        = (int) ( $by['bump_view'][ $id ]['count'] ?? 0 );
			$accepts      = (int) ( $by['bump_accept'][ $id ]['count'] ?? 0 );
			$stats[ $id ] = array(
				'views'   => $views,
				'accepts' => $accepts,
				'rate'    => (float) $ts::rate( $accepts, $views ),
				'orders'  => (int) ( $by['bump_revenue'][ $id ]['count'] ?? 0 ),
				'revenue' => (float) ( $by['bump_revenue'][ $id ]['sum'] ?? 0 ),
			);
		}
		/* translators: %d: number of days */
		echo '<h2 class="pagapress-list-title">' . esc_html( sprintf( __( 'Bumps (figures for the last %d days)', 'pagapress' ), $days ) ) . '</h2>';
		return $stats;
	}

	private function datetime_value( int $ts ): string {
		return $ts ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $ts ), 'Y-m-d\TH:i' ) : '';
	}

	private function render_form( ?array $bump ): void {
		$tpl   = isset( $_GET['template'] ) ? sanitize_key( wp_unslash( $_GET['template'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Prefills an unsaved form.
		$c     = $bump ? $bump['config'] : BumpConfig::from_template( $tpl );
		$id    = $bump ? (int) $bump['id'] : 0;
		$title = $bump ? $bump['title'] : '';
		$prod  = $c['offer_id'] ? wc_get_product( $c['offer_id'] ) : null;

		echo '<h2>' . esc_html( $id ? __( 'Edit order bump', 'pagapress' ) : __( 'Add order bump', 'pagapress' ) ) . '</h2>';
		echo '<p><a href="' . esc_url( $this->url() ) . '">&larr; ' . esc_html__( 'All bumps', 'pagapress' ) . '</a></p>';
		$this->notice();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pagapress-bump-form">';
		wp_nonce_field( 'pagapress_bump_save' );
		echo '<input type="hidden" name="action" value="pagapress_bump_save" /><input type="hidden" name="id" value="' . (int) $id . '" />';
		echo '<div class="pagapress-bump-editor"><div class="pagapress-bump-editor__fields">';
		echo '<table class="form-table" role="presentation"><tbody>';

		$pick = '<select id="pagapress-bump-template"><option value="">' . esc_html__( 'Choose a template…', 'pagapress' ) . '</option>';
		foreach ( BumpConfig::templates() as $key => $t ) {
			$pick .= '<option value="' . esc_attr( $key ) . '" ' . selected( ! $bump && $tpl === $key, true, false ) . '>' . esc_html( $t['label'] ) . '</option>';
		}
		$pick .= '</select>';
		$this->row( 'pagapress-bump-template', __( 'Start from a template', 'pagapress' ), $pick, __( 'Fills in the headline, description, checkbox label, discount and position. Nothing is saved until you press the button below.', 'pagapress' ) );

		$this->row( 'pagapress-bump-title', __( 'Internal name', 'pagapress' ), '<input type="text" class="regular-text" id="pagapress-bump-title" name="title" value="' . esc_attr( $title ) . '" />' );

		$select  = '<select class="wc-product-search" style="width:100%;max-width:420px" id="pagapress-bump-offer" name="offer_id" required data-allow_clear="true" data-placeholder="' . esc_attr__( 'Search for a product or variation…', 'pagapress' ) . '" data-action="woocommerce_json_search_products_and_variations" data-exclude_type="variable,grouped,external">';
		$select .= $prod ? '<option value="' . (int) $prod->get_id() . '" selected>' . esc_html( wp_strip_all_tags( $prod->get_formatted_name() ) ) . '</option>' : '';
		$select .= '</select>';
		$this->row( 'pagapress-bump-offer', __( 'Offer product', 'pagapress' ), $select, __( 'A simple product or a specific variation (all attributes set).', 'pagapress' ) );

		$dt = '<select id="pagapress-bump-dtype" name="discount_type">';
		foreach ( self::discount_labels() as $k => $label ) {
			$dt .= '<option value="' . esc_attr( $k ) . '" ' . selected( $c['discount_type'], $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$dt .= '</select> <label class="screen-reader-text" for="pagapress-bump-dvalue">' . esc_html__( 'Discount value', 'pagapress' ) . '</label><input type="number" class="small-text" step="0.01" min="0" id="pagapress-bump-dvalue" name="discount_value" value="' . esc_attr( (string) $c['discount_value'] ) . '" />';
		$this->row( 'pagapress-bump-dtype', __( 'Discount', 'pagapress' ), $dt, __( 'Percentage (0–100), amount off, or the final unit price. Never higher than the product price.', 'pagapress' ) );

		$this->row( 'pagapress-bump-headline', __( 'Headline', 'pagapress' ), '<input type="text" class="regular-text" id="pagapress-bump-headline" name="headline" value="' . esc_attr( $c['headline'] ) . '" placeholder="' . esc_attr__( 'Defaults to the product name', 'pagapress' ) . '" />' );
		$this->row( 'pagapress-bump-desc', __( 'Description', 'pagapress' ), '<textarea class="large-text" rows="4" id="pagapress-bump-desc" name="description">' . esc_textarea( $c['description'] ) . '</textarea>' );

		$img  = '<input type="number" class="small-text" min="0" id="pagapress-bump-image" name="image_id" value="' . esc_attr( (string) $c['image_id'] ) . '" /> ';
		$img .= '<button type="button" class="button pagapress-bump-media" data-target="pagapress-bump-image">' . esc_html__( 'Choose image', 'pagapress' ) . '</button> ';
		$img .= '<span class="pagapress-bump-image-preview">' . ( $c['image_id'] ? wp_get_attachment_image( $c['image_id'], array( 48, 48 ) ) : '' ) . '</span>';
		$this->row( 'pagapress-bump-image', __( 'Image', 'pagapress' ), $img, __( 'Attachment ID. Leave 0 to use the product image.', 'pagapress' ) );

		$this->row( 'pagapress-bump-cblabel', __( 'Checkbox label', 'pagapress' ), '<input type="text" class="regular-text" id="pagapress-bump-cblabel" name="checkbox_label" value="' . esc_attr( $c['checkbox_label'] ) . '" placeholder="' . esc_attr__( 'Yes, add this to my order', 'pagapress' ) . '" />' );

		$slot = '<select id="pagapress-bump-slot" name="slot">';
		foreach ( self::slot_labels() as $k => $label ) {
			$slot .= '<option value="' . esc_attr( $k ) . '" ' . selected( $c['slot'], $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$slot .= '</select>';
		$this->row( 'pagapress-bump-slot', __( 'Position', 'pagapress' ), $slot, __( 'On the Checkout block, all checkout positions are shown in the order summary area. "Side cart" needs the Side cart module.', 'pagapress' ) );

		$this->row( 'pagapress-bump-priority', __( 'Priority', 'pagapress' ), '<input type="number" class="small-text" id="pagapress-bump-priority" name="priority" value="' . esc_attr( (string) $c['priority'] ) . '" />', __( 'Lower numbers are shown first.', 'pagapress' ) );
		$this->row( 'pagapress-bump-active', __( 'Active', 'pagapress' ), '<input type="checkbox" id="pagapress-bump-active" name="active" value="1" ' . checked( $c['active'], true, false ) . ' />' );
		$this->row( 'pagapress-bump-start', __( 'Start', 'pagapress' ), '<input type="datetime-local" id="pagapress-bump-start" name="start" value="' . esc_attr( $this->datetime_value( (int) $c['start'] ) ) . '" />', __( 'Optional, site time zone.', 'pagapress' ) );
		$this->row( 'pagapress-bump-end', __( 'End', 'pagapress' ), '<input type="datetime-local" id="pagapress-bump-end" name="end" value="' . esc_attr( $this->datetime_value( (int) $c['end'] ) ) . '" />', __( 'Optional, site time zone.', 'pagapress' ) );
		$this->row( 'pagapress-bump-exclude', __( 'Hide if already in cart', 'pagapress' ), '<input type="checkbox" id="pagapress-bump-exclude" name="exclude_in_cart" value="1" ' . checked( $c['exclude_in_cart'], true, false ) . ' />', __( 'Do not offer the product when the customer already has it in the cart.', 'pagapress' ) );
		echo '</tbody></table>';
		echo '</div>';
		echo '<aside class="pagapress-bump-preview" aria-label="' . esc_attr__( 'Preview', 'pagapress' ) . '">';
		echo '<h3>' . esc_html__( 'Preview', 'pagapress' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'How customers see this bump. It follows the form as you change it.', 'pagapress' ) . '</p>';
		$data = self::preview_data( $c );
		echo '<p class="pagapress-bump-preview__where">' . esc_html( $data['where'] ) . '</p>';
		echo '<div class="pagapress-bump-preview__stage">' . $data['html'] . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered by the bumps/bump template, which escapes its own output.
		echo '<p class="pagapress-bump-preview__note' . ( $data['warn'] ? ' is-warning' : '' ) . '" role="status" aria-live="polite">' . esc_html( $data['note'] ) . '</p>';
		echo '</aside></div>';

		echo '<h2>' . esc_html__( 'Display rules', 'pagapress' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'The bump is shown when ANY group matches; inside a group ALL conditions must match. When the rules stop matching, an accepted bump is removed from the cart automatically.', 'pagapress' ) . '</p>';
		echo '<div id="pagapress-bump-rules" class="pagapress-bump-rules"></div>';
		echo '<p><label for="pagapress-bump-rules-json" class="pagapress-rules-json-label">' . esc_html__( 'Rules (JSON)', 'pagapress' ) . '</label><br />';
		echo '<textarea class="large-text code" rows="6" id="pagapress-bump-rules-json" name="rules_json">' . esc_textarea( (string) wp_json_encode( $c['rules'] ) ) . '</textarea></p>';

		submit_button( $id ? __( 'Update bump', 'pagapress' ) : __( 'Create bump', 'pagapress' ) );
		echo '</form>';
	}

	private function row( string $id, string $label, string $control, string $help = '' ): void {
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo $control; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
		if ( $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	/** Convert a datetime-local value in site time to a UTC timestamp. */
	private function parse_datetime( string $value ): int {
		$value = trim( $value );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value ) ) {
			return 0;
		}
		$gmt = get_gmt_from_date( str_replace( 'T', ' ', $value ) . ':00' );
		$ts  = strtotime( $gmt . ' UTC' );
		return $ts ? (int) $ts : 0;
	}

	/**
	 * Form fields as raw config values (still unsanitized). Shared by save and the live preview.
	 *
	 * @param array $post Unslashed request fields.
	 */
	private function raw( array $post ): array {
		$rules = json_decode( (string) ( $post['rules_json'] ?? '[]' ), true );
		return array(
			'offer_id'        => $post['offer_id'] ?? 0,
			'discount_type'   => $post['discount_type'] ?? 'none',
			'discount_value'  => $post['discount_value'] ?? 0,
			'headline'        => $post['headline'] ?? '',
			'description'     => $post['description'] ?? '',
			'image_id'        => $post['image_id'] ?? 0,
			'checkbox_label'  => $post['checkbox_label'] ?? '',
			'slot'            => $post['slot'] ?? 'before_payment',
			'priority'        => $post['priority'] ?? 10,
			'active'          => ! empty( $post['active'] ),
			'start'           => $this->parse_datetime( (string) ( $post['start'] ?? '' ) ),
			'end'             => $this->parse_datetime( (string) ( $post['end'] ?? '' ) ),
			'exclude_in_cart' => ! empty( $post['exclude_in_cart'] ),
			'rules'           => is_array( $rules ) ? $rules : array(),
		);
	}

	/** Ajax: the bump card for the values now in the form (nothing is saved). */
	public function preview(): void {
		if ( ! current_user_can( self::CAP ) || ! check_ajax_referer( 'pagapress_bump_preview', 'preview_nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'pagapress' ) ), 403 );
		}
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by BumpConfig::sanitize().
		wp_send_json_success( self::preview_data( BumpConfig::sanitize( $this->raw( $post ) ) ) );
	}

	/**
	 * The card customers get for a config, plus a note when they would not see it as the merchant expects.
	 *
	 * @param array $config Sanitized bump config.
	 * @return array{html:string,note:string,warn:bool,where:string}
	 */
	public static function preview_data( array $config ): array {
		$slots = self::slot_labels();
		/* translators: %s: position on the page, e.g. "Before payment methods" */
		$where   = sprintf( __( 'Position: %s', 'pagapress' ), $slots[ $config['slot'] ] ?? $config['slot'] );
		$product = $config['offer_id'] && function_exists( 'wc_get_product' ) ? wc_get_product( $config['offer_id'] ) : null;
		if ( ! $product ) {
			return array( 'html' => '', 'note' => __( 'Choose an offer product to see the preview.', 'pagapress' ), 'warn' => false, 'where' => $where );
		}
		$card = Module::card_vars( array( 'id' => 0, 'config' => $config, 'product' => $product, 'in_cart' => false ), 'preview' );
		$note = self::preview_note( Module::offer_available( $product ), $config['discount_type'], (float) $card['base'], (float) $card['price'] );
		return array(
			'html'  => \PagaPress\Templates::render( 'bumps/bump', array( 'card' => $card ), false ),
			'note'  => $note,
			'warn'  => '' !== $note,
			'where' => $where,
		);
	}

	/** Why the customer would not see the offer as set up ('' = nothing to warn about). Pure. */
	public static function preview_note( bool $available, string $discount_type, float $base, float $price ): string {
		if ( ! $available ) {
			return __( 'Customers will not see this bump yet: the product is out of stock, cannot be bought, or is a variable product without a chosen variation.', 'pagapress' );
		}
		if ( 'none' !== $discount_type && $price >= $base ) {
			return __( 'This discount does not lower the price, so customers see the normal price.', 'pagapress' );
		}
		if ( $price <= 0 ) {
			return __( 'With this discount the product is free.', 'pagapress' );
		}
		return '';
	}

	public function save(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'pagapress' ) );
		}
		check_admin_referer( 'pagapress_bump_save' );
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by BumpConfig::sanitize().
		$id   = absint( $post['id'] ?? 0 );

		$raw    = $this->raw( $post );
		$config = (array) apply_filters( 'pagapress_bumps_sanitize_config', BumpConfig::sanitize( $raw ), $raw, $id );
		if ( ! $config['offer_id'] || ! wc_get_product( $config['offer_id'] ) ) {
			wp_safe_redirect( $this->url( array( 'action' => $id ? 'edit' : 'new', 'id' => $id, 'pagapress_msg' => 'error' ) ) );
			exit;
		}
		$title = sanitize_text_field( (string) ( $post['title'] ?? '' ) );
		$saved = Repository::save( $id, $title, $config );
		do_action( 'pagapress_bumps_saved', $saved, $config );
		wp_safe_redirect( $this->url( array( 'action' => 'edit', 'id' => $saved, 'pagapress_msg' => $saved ? 'saved' : 'error' ) ) );
		exit;
	}

	public function row_action(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'pagapress' ) );
		}
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'pagapress_bump_action_' . $id );
		$do  = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		$msg = 'updated';
		if ( 'delete' === $do ) {
			Repository::delete( $id );
			$msg = 'deleted';
		} elseif ( 'activate' === $do || 'deactivate' === $do ) {
			Repository::set_active( $id, 'activate' === $do );
		}
		wp_safe_redirect( $this->url( array( 'pagapress_msg' => $msg ) ) );
		exit;
	}
}
