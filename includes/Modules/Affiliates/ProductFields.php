<?php
/**
 * Store-wide per-product (and per-variation) and per-category commission rates / exclusions.
 * Saved as product meta / term meta and converted into resolver rules (ids "p:ID" / "c:ID").
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Affiliates;

defined( 'ABSPATH' ) || exit;

final class ProductFields {

	const TYPE    = '_pagapress_aff_rate_type';
	const RATE    = '_pagapress_aff_rate';
	const EXCLUDE = '_pagapress_aff_exclude';

	const TERM_TYPE     = 'pagapress_aff_rate_type';
	const TERM_RATE     = 'pagapress_aff_rate';
	const TERM_EXCLUDE  = 'pagapress_aff_exclude';
	const TERM_PRIORITY = 'pagapress_aff_priority';

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	public function hooks(): void {
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'variation_fields' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation' ), 10, 2 );
		add_action( 'product_cat_add_form_fields', array( $this, 'term_add' ) );
		add_action( 'product_cat_edit_form_fields', array( $this, 'term_edit' ) );
		add_action( 'created_product_cat', array( $this, 'save_term' ) );
		add_action( 'edited_product_cat', array( $this, 'save_term' ) );
	}

	// ---- Product -------------------------------------------------------------------------------------------

	public function tab( array $tabs ): array {
		$tabs['pagapress_affiliates'] = array(
			'label'    => __( 'Affiliates', 'pagapress' ),
			'target'   => 'pagapress_affiliates_data',
			'class'    => array(),
			'priority' => 90,
		);
		return $tabs;
	}

	private static function type_options(): array {
		return array(
			''        => __( 'Use default rules', 'pagapress' ),
			'percent' => __( 'Percentage', 'pagapress' ),
			'flat'    => __( 'Flat amount per item', 'pagapress' ),
		);
	}

	public function panel(): void {
		global $post;
		$product = $post ? wc_get_product( $post->ID ) : null;
		echo '<div id="pagapress_affiliates_data" class="panel woocommerce_options_panel hidden"><div class="options_group">';
		wp_nonce_field( 'pagapress_aff_product', 'pagapress_aff_product_nonce' );
		woocommerce_wp_select(
			array(
				'id'      => 'pagapress_aff_rate_type',
				'label'   => __( 'Commission type', 'pagapress' ),
				'options' => self::type_options(),
				'value'   => $product ? (string) $product->get_meta( self::TYPE ) : '',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => 'pagapress_aff_rate',
				'label'       => __( 'Commission rate', 'pagapress' ),
				'data_type'   => 'decimal',
				'desc_tip'    => true,
				'description' => __( 'Store-wide rate for this product. Affiliate-specific and group rates still take precedence (see PagaPress → Affiliates → Rules).', 'pagapress' ),
				'value'       => $product ? (string) $product->get_meta( self::RATE ) : '',
			)
		);
		woocommerce_wp_checkbox(
			array(
				'id'          => 'pagapress_aff_exclude',
				'label'       => __( 'No commission', 'pagapress' ),
				'description' => __( 'Never pay affiliate commission on this product (overrides every rule).', 'pagapress' ),
				'value'       => $product && 'yes' === $product->get_meta( self::EXCLUDE ) ? 'yes' : 'no',
			)
		);
		echo '</div></div>';
	}

	public function save_product( \WC_Product $product ): void {
		if ( ! isset( $_POST['pagapress_aff_product_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['pagapress_aff_product_nonce'] ) ), 'pagapress_aff_product' ) ) {
			return;
		}
		$type = isset( $_POST['pagapress_aff_rate_type'] ) ? sanitize_key( wp_unslash( $_POST['pagapress_aff_rate_type'] ) ) : '';
		$rate = isset( $_POST['pagapress_aff_rate'] ) ? wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['pagapress_aff_rate'] ) ) ) : '';
		self::write( $product, $type, (string) $rate, ! empty( $_POST['pagapress_aff_exclude'] ) );
	}

	private static function write( \WC_Data $obj, string $type, string $rate, bool $exclude ): void {
		$type = in_array( $type, array( 'percent', 'flat' ), true ) ? $type : '';
		if ( '' === $type || '' === $rate ) {
			$obj->delete_meta_data( self::TYPE );
			$obj->delete_meta_data( self::RATE );
		} else {
			$obj->update_meta_data( self::TYPE, $type );
			$obj->update_meta_data( self::RATE, (string) max( 0, (float) $rate ) );
		}
		if ( $exclude ) {
			$obj->update_meta_data( self::EXCLUDE, 'yes' );
		} else {
			$obj->delete_meta_data( self::EXCLUDE );
		}
	}

	public function variation_fields( $loop, $variation_data, $variation ): void {
		$v = wc_get_product( $variation->ID );
		if ( ! $v ) {
			return;
		}
		$loop = (int) $loop;
		echo '<div class="pagapress-aff-variation form-row form-row-full">';
		wp_nonce_field( 'pagapress_aff_variation', 'pagapress_aff_variation_nonce' );
		woocommerce_wp_select(
			array(
				'id'            => 'pagapress_aff_v_type_' . $loop,
				'name'          => 'pagapress_aff_v_type[' . $loop . ']',
				'label'         => __( 'Affiliate commission type', 'pagapress' ),
				'options'       => self::type_options(),
				'value'         => (string) $v->get_meta( self::TYPE ),
				'wrapper_class' => 'form-row form-row-first',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'            => 'pagapress_aff_v_rate_' . $loop,
				'name'          => 'pagapress_aff_v_rate[' . $loop . ']',
				'label'         => __( 'Affiliate commission rate', 'pagapress' ),
				'data_type'     => 'decimal',
				'value'         => (string) $v->get_meta( self::RATE ),
				'wrapper_class' => 'form-row form-row-last',
			)
		);
		echo '</div>';
	}

	public function save_variation( $variation_id, $loop ): void {
		if ( ! isset( $_POST['pagapress_aff_variation_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['pagapress_aff_variation_nonce'] ) ), 'pagapress_aff_variation' ) ) {
			return;
		}
		$v = wc_get_product( (int) $variation_id );
		if ( ! $v ) {
			return;
		}
		$loop = (int) $loop;
		$type = isset( $_POST['pagapress_aff_v_type'][ $loop ] ) ? sanitize_key( wp_unslash( $_POST['pagapress_aff_v_type'][ $loop ] ) ) : '';
		$rate = isset( $_POST['pagapress_aff_v_rate'][ $loop ] ) ? (string) wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['pagapress_aff_v_rate'][ $loop ] ) ) ) : '';
		self::write( $v, $type, $rate, false );
		$v->save();
	}

	// ---- Category term meta ---------------------------------------------------------------------------------

	public function term_add(): void {
		wp_nonce_field( 'pagapress_aff_term', 'pagapress_aff_term_nonce' );
		echo '<div class="form-field"><label for="pagapress-aff-term-type">' . esc_html__( 'Affiliate commission type', 'pagapress' ) . '</label><select id="pagapress-aff-term-type" name="pagapress_aff_rate_type">';
		foreach ( self::type_options() as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $l ) . '</option>';
		}
		echo '</select></div>';
		echo '<div class="form-field"><label for="pagapress-aff-term-rate">' . esc_html__( 'Affiliate commission rate', 'pagapress' ) . '</label><input type="text" inputmode="decimal" id="pagapress-aff-term-rate" name="pagapress_aff_rate" value="" /></div>';
		echo '<div class="form-field"><label for="pagapress-aff-term-priority">' . esc_html__( 'Affiliate rate priority', 'pagapress' ) . '</label><input type="number" id="pagapress-aff-term-priority" name="pagapress_aff_priority" value="0" /><p>' . esc_html__( 'Used when a product is in several categories at the same depth. Higher wins.', 'pagapress' ) . '</p></div>';
		echo '<div class="form-field"><label><input type="checkbox" name="pagapress_aff_exclude" value="1" /> ' . esc_html__( 'No affiliate commission on products in this category', 'pagapress' ) . '</label></div>';
	}

	public function term_edit( $term ): void {
		$id   = (int) $term->term_id;
		$type = (string) get_term_meta( $id, self::TERM_TYPE, true );
		echo '<tr class="form-field"><th scope="row"><label for="pagapress-aff-term-type">' . esc_html__( 'Affiliate commission type', 'pagapress' ) . '</label></th><td>';
		wp_nonce_field( 'pagapress_aff_term', 'pagapress_aff_term_nonce' );
		echo '<select id="pagapress-aff-term-type" name="pagapress_aff_rate_type">';
		foreach ( self::type_options() as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $type, $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr class="form-field"><th scope="row"><label for="pagapress-aff-term-rate">' . esc_html__( 'Affiliate commission rate', 'pagapress' ) . '</label></th><td><input type="text" inputmode="decimal" id="pagapress-aff-term-rate" name="pagapress_aff_rate" value="' . esc_attr( (string) get_term_meta( $id, self::TERM_RATE, true ) ) . '" /></td></tr>';
		echo '<tr class="form-field"><th scope="row"><label for="pagapress-aff-term-priority">' . esc_html__( 'Affiliate rate priority', 'pagapress' ) . '</label></th><td><input type="number" id="pagapress-aff-term-priority" name="pagapress_aff_priority" value="' . esc_attr( (string) (int) get_term_meta( $id, self::TERM_PRIORITY, true ) ) . '" /><p class="description">' . esc_html__( 'Used when a product is in several categories at the same depth. Higher wins.', 'pagapress' ) . '</p></td></tr>';
		echo '<tr class="form-field"><th scope="row">' . esc_html__( 'Exclude', 'pagapress' ) . '</th><td><label><input type="checkbox" name="pagapress_aff_exclude" value="1" ' . checked( 'yes', get_term_meta( $id, self::TERM_EXCLUDE, true ), false ) . ' /> ' . esc_html__( 'No affiliate commission on products in this category', 'pagapress' ) . '</label></td></tr>';
	}

	public function save_term( $term_id ): void {
		if ( ! isset( $_POST['pagapress_aff_term_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['pagapress_aff_term_nonce'] ) ), 'pagapress_aff_term' ) || ! current_user_can( 'manage_product_terms' ) ) {
			return;
		}
		$term_id = (int) $term_id;
		$type    = isset( $_POST['pagapress_aff_rate_type'] ) ? sanitize_key( wp_unslash( $_POST['pagapress_aff_rate_type'] ) ) : '';
		$rate    = isset( $_POST['pagapress_aff_rate'] ) ? (string) wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['pagapress_aff_rate'] ) ) ) : '';
		if ( in_array( $type, array( 'percent', 'flat' ), true ) && '' !== $rate ) {
			update_term_meta( $term_id, self::TERM_TYPE, $type );
			update_term_meta( $term_id, self::TERM_RATE, (string) max( 0, (float) $rate ) );
		} else {
			delete_term_meta( $term_id, self::TERM_TYPE );
			delete_term_meta( $term_id, self::TERM_RATE );
		}
		update_term_meta( $term_id, self::TERM_PRIORITY, isset( $_POST['pagapress_aff_priority'] ) ? (int) $_POST['pagapress_aff_priority'] : 0 );
		if ( ! empty( $_POST['pagapress_aff_exclude'] ) ) {
			update_term_meta( $term_id, self::TERM_EXCLUDE, 'yes' );
		} else {
			delete_term_meta( $term_id, self::TERM_EXCLUDE );
		}
	}

	// ---- Rules from meta ------------------------------------------------------------------------------------

	/**
	 * Resolver rules from product/variation meta and product_cat term meta.
	 *
	 * @param int[] $product_ids Product + variation ids.
	 * @param int[] $term_ids    Category ids.
	 */
	public static function meta_rules( array $product_ids, array $term_ids ): array {
		$rules = array();
		foreach ( array_unique( array_filter( array_map( 'intval', $product_ids ) ) ) as $pid ) {
			$p = wc_get_product( $pid );
			if ( ! $p ) {
				continue;
			}
			if ( 'yes' === $p->get_meta( self::EXCLUDE ) ) {
				$rules[] = array( 'id' => 'px:' . $pid, 'scope' => 'product', 'object_id' => $pid, 'exclude' => true ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- 'exclude' is a commission-rule flag in a plain array, not a WP_Query/get_posts() argument.
			}
			$type = (string) $p->get_meta( self::TYPE );
			$rate = (string) $p->get_meta( self::RATE );
			if ( '' !== $type && '' !== $rate ) {
				$rules[] = array( 'id' => 'p:' . $pid, 'scope' => 'product', 'object_id' => $pid, 'rate_type' => $type, 'rate' => (float) $rate );
			}
		}
		foreach ( array_unique( array_filter( array_map( 'intval', $term_ids ) ) ) as $tid ) {
			if ( 'yes' === get_term_meta( $tid, self::TERM_EXCLUDE, true ) ) {
				$rules[] = array( 'id' => 'cx:' . $tid, 'scope' => 'category', 'object_id' => $tid, 'exclude' => true ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- 'exclude' is a commission-rule flag in a plain array, not a WP_Query/get_posts() argument.
			}
			$type = (string) get_term_meta( $tid, self::TERM_TYPE, true );
			$rate = (string) get_term_meta( $tid, self::TERM_RATE, true );
			if ( '' !== $type && '' !== $rate ) {
				$rules[] = array( 'id' => 'c:' . $tid, 'scope' => 'category', 'object_id' => $tid, 'rate_type' => $type, 'rate' => (float) $rate, 'priority' => (int) get_term_meta( $tid, self::TERM_PRIORITY, true ) );
			}
		}
		return $rules;
	}
}
