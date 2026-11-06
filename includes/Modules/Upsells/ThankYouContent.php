<?php
/**
 * Rule-based thank-you content: storage (JSON option, not autoloaded), front rendering and the admin tab
 * "Thank-you content" on the PagaPress → Upsells page.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Upsells;

use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

final class ThankYouContent {

	const OPTION = 'pagapress_upsells_content_blocks';
	const NONCE  = 'pagapress_upsells_save_content';

	/** @var array|null */
	private static $cache = null;

	/** All normalised blocks. */
	public static function all(): array {
		if ( null === self::$cache ) {
			$raw         = get_option( self::OPTION, '' );
			$decoded     = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : ( is_array( $raw ) ? $raw : array() );
			self::$cache = ContentBlocks::normalize( is_array( $decoded ) ? $decoded : array() );
		}
		/**
		 * Filter the thank-you content blocks.
		 *
		 * @param array $blocks Normalised blocks.
		 */
		return (array) apply_filters( 'pagapress_upsells_content_blocks', self::$cache );
	}

	public static function save( array $blocks ): void {
		$blocks = ContentBlocks::normalize(
			$blocks,
			static function () {
				return 'b' . strtolower( wp_generate_password( 10, false ) );
			}
		);
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, wp_json_encode( $blocks ), '', false );
		} else {
			update_option( self::OPTION, wp_json_encode( $blocks ), false );
		}
		self::$cache = null;
	}

	/* ------------------------------------------------------------------ front */

	/**
	 * Render every matching block for a position.
	 *
	 * @param \WC_Order $order    Order (already access-checked).
	 * @param string    $position before|after.
	 */
	public static function render( \WC_Order $order, string $position ): void {
		$blocks = self::all();
		if ( ! $blocks || $order->has_status( array( 'failed', 'cancelled', 'refunded' ) ) ) {
			return;
		}
		$ctx = (array) apply_filters( 'pagapress_upsells_order_context', Offers::context( $order ), $order );
		$tags = array(
			'order_number' => esc_html( $order->get_order_number() ),
			'first_name'   => esc_html( $order->get_billing_first_name() ),
			'email'        => esc_html( $order->get_billing_email() ),
			'account_url'  => esc_url( wc_get_page_permalink( 'myaccount' ) ),
			'downloads_url' => esc_url( wc_get_account_endpoint_url( 'downloads' ) ),
		);
		foreach ( ContentBlocks::select( $blocks, $ctx, $position ) as $block ) {
			$html = ContentBlocks::merge( (string) $block['html'], $tags );
			/**
			 * Filter a content block's HTML before output (run through wp_kses_post afterwards).
			 *
			 * @param string    $html  HTML with merge tags replaced.
			 * @param array     $block Block.
			 * @param \WC_Order $order Order.
			 */
			$html = (string) apply_filters( 'pagapress_upsells_content_block_html', $html, $block, $order );
			if ( '' === trim( wp_strip_all_tags( $html, true ) ) && false === stripos( $html, '<img' ) ) {
				continue;
			}
			Templates::render(
				'upsells/content-block',
				array(
					'block' => $block,
					'html'  => $html,
					'order' => $order,
				)
			);
		}
	}

	/* ------------------------------------------------------------------ admin */

	public static function admin_init(): void {
		add_action( 'admin_post_' . self::NONCE, array( __CLASS__, 'handle_save' ) );
	}

	public static function handle_save(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'pagapress' ), 403 );
		}
		check_admin_referer( self::NONCE );
		$raw    = isset( $_POST['pagapress_blocks'] ) && is_array( $_POST['pagapress_blocks'] ) ? wp_unslash( $_POST['pagapress_blocks'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per field below.
		$blocks = array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$cond                     = isset( $row['conditions'] ) && is_array( $row['conditions'] ) ? $row['conditions'] : array();
			$cond['payment_methods']  = array_map( 'sanitize_key', (array) ( $cond['payment_methods'] ?? array() ) );
			$cond['shipping_methods'] = array_map( 'sanitize_text_field', (array) ( $cond['shipping_methods'] ?? array() ) );
			$cond['products']         = array_map( 'absint', (array) ( $cond['products'] ?? array() ) );
			$cond['categories']       = array_map( 'absint', (array) ( $cond['categories'] ?? array() ) );
			$cond['min_total']        = isset( $cond['min_total'] ) ? wc_format_decimal( sanitize_text_field( (string) $cond['min_total'] ) ) : '';
			$blocks[]                 = array(
				'id'         => isset( $row['id'] ) ? sanitize_key( (string) $row['id'] ) : '',
				'title'      => isset( $row['title'] ) ? sanitize_text_field( (string) $row['title'] ) : '',
				'heading'    => isset( $row['heading'] ) ? sanitize_text_field( (string) $row['heading'] ) : '',
				'html'       => isset( $row['html'] ) ? wp_kses_post( (string) $row['html'] ) : '',
				'position'   => isset( $row['position'] ) ? sanitize_key( (string) $row['position'] ) : 'after',
				'priority'   => isset( $row['priority'] ) ? (int) $row['priority'] : 10,
				'enabled'    => ! empty( $row['enabled'] ),
				'delete'     => ! empty( $row['delete'] ),
				'conditions' => $cond,
			);
		}
		self::save( $blocks );
		do_action( 'pagapress_upsells_content_saved', self::all() );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'  => 'pagapress-upsells',
					'tab'   => 'content',
					'saved' => 1,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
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

	/** Shipping method choices: method ids plus every zone instance ("flat_rate:3"). */
	private static function shipping_choices(): array {
		$out = array();
		if ( ! function_exists( 'WC' ) || ! WC()->shipping() ) {
			return $out;
		}
		foreach ( WC()->shipping()->get_shipping_methods() as $id => $method ) {
			/* translators: %s: shipping method title */
			$out[ $id ] = sprintf( __( '%s (any zone)', 'pagapress' ), wp_strip_all_tags( $method->get_method_title() ) );
		}
		if ( class_exists( '\WC_Shipping_Zones' ) ) {
			$zones   = \WC_Shipping_Zones::get_zones();
			$zones[] = array(
				'zone_name'        => __( 'Rest of the world', 'pagapress' ),
				'shipping_methods' => ( new \WC_Shipping_Zone( 0 ) )->get_shipping_methods(),
			);
			foreach ( $zones as $zone ) {
				foreach ( (array) ( $zone['shipping_methods'] ?? array() ) as $method ) {
					$key         = $method->id . ':' . (int) $method->get_instance_id();
					$out[ $key ] = wp_strip_all_tags( $zone['zone_name'] . ' — ' . $method->get_title() );
				}
			}
		}
		return $out;
	}

	/**
	 * One repeater row. $i is the index or the placeholder "__i__" (template row).
	 *
	 * @param string|int $i     Row index.
	 * @param array      $block Block (empty for a new row).
	 * @param array      $ctx   Shared choices.
	 */
	private static function render_row( $i, array $block, array $ctx ): void {
		$new  = empty( $block );
		$b    = $new ? array(
			'id'         => '',
			'title'      => '',
			'heading'    => '',
			'html'       => '',
			'position'   => 'after',
			'priority'   => 10,
			'enabled'    => true,
			'conditions' => Rules::normalize_conditions( array() ),
		) : $block;
		$c    = $b['conditions'];
		$n    = 'pagapress_blocks[' . $i . ']';
		$id   = 'pagapress-block-' . $i;
		$name = '' !== $b['title'] ? $b['title'] : ( $new ? __( 'New content block', 'pagapress' ) : __( '(untitled block)', 'pagapress' ) );

		echo '<fieldset class="pagapress-cb" data-pagapress-cb><legend class="pagapress-cb__legend">' . esc_html( $name ) . '</legend>';
		echo '<input type="hidden" name="' . esc_attr( $n . '[id]' ) . '" value="' . esc_attr( $b['id'] ) . '" />';
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="' . esc_attr( $id . '-title' ) . '">' . esc_html__( 'Internal name', 'pagapress' ) . '</label></th><td><input type="text" class="regular-text" id="' . esc_attr( $id . '-title' ) . '" name="' . esc_attr( $n . '[title]' ) . '" value="' . esc_attr( $b['title'] ) . '" placeholder="' . esc_attr__( 'e.g. Ebook download instructions', 'pagapress' ) . '" /></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Status', 'pagapress' ) . '</th><td><label><input type="checkbox" name="' . esc_attr( $n . '[enabled]' ) . '" value="1" ' . checked( (bool) $b['enabled'], true, false ) . ' /> ' . esc_html__( 'Enabled', 'pagapress' ) . '</label>';
		if ( ! $new ) {
			echo ' &nbsp; <label><input type="checkbox" name="' . esc_attr( $n . '[delete]' ) . '" value="1" /> ' . esc_html__( 'Delete this block on save', 'pagapress' ) . '</label>';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="' . esc_attr( $id . '-heading' ) . '">' . esc_html__( 'Heading (shown)', 'pagapress' ) . '</label></th><td><input type="text" class="regular-text" id="' . esc_attr( $id . '-heading' ) . '" name="' . esc_attr( $n . '[heading]' ) . '" value="' . esc_attr( $b['heading'] ) . '" placeholder="' . esc_attr__( 'Optional', 'pagapress' ) . '" /></td></tr>';

		echo '<tr><th scope="row"><label for="' . esc_attr( $id . '-html' ) . '">' . esc_html__( 'Content', 'pagapress' ) . '</label></th><td><textarea class="large-text" rows="5" id="' . esc_attr( $id . '-html' ) . '" name="' . esc_attr( $n . '[html]' ) . '" aria-describedby="pagapress-cb-tags">' . esc_textarea( $b['html'] ) . '</textarea></td></tr>';

		echo '<tr><th scope="row"><label for="' . esc_attr( $id . '-position' ) . '">' . esc_html__( 'Position', 'pagapress' ) . '</label></th><td><select id="' . esc_attr( $id . '-position' ) . '" name="' . esc_attr( $n . '[position]' ) . '">';
		foreach ( array(
			'before' => __( 'Before the order details', 'pagapress' ),
			'after'  => __( 'After the order details', 'pagapress' ),
		) as $v => $l ) {
			echo '<option value="' . esc_attr( $v ) . '" ' . selected( $b['position'], $v, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select> &nbsp; <label for="' . esc_attr( $id . '-priority' ) . '">' . esc_html__( 'Priority', 'pagapress' ) . '</label> <input type="number" step="1" class="small-text" id="' . esc_attr( $id . '-priority' ) . '" name="' . esc_attr( $n . '[priority]' ) . '" value="' . esc_attr( (string) $b['priority'] ) . '" aria-describedby="pagapress-cb-priority-help" /></td></tr>';

		echo '<tr><th scope="row"><label for="' . esc_attr( $id . '-products' ) . '">' . esc_html__( 'Order contains any of these products', 'pagapress' ) . '</label></th><td>';
		echo '<select id="' . esc_attr( $id . '-products' ) . '" name="' . esc_attr( $n . '[conditions][products][]' ) . '" multiple="multiple" class="wc-product-search" style="width:100%;max-width:420px" data-placeholder="' . esc_attr__( 'Any product', 'pagapress' ) . '" data-action="woocommerce_json_search_products_and_variations">';
		echo self::product_options( $c['products'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in product_options().
		echo '</select></td></tr>';

		echo '<tr><th scope="row"><label for="' . esc_attr( $id . '-cats' ) . '">' . esc_html__( 'Order contains a product in any of these categories', 'pagapress' ) . '</label></th><td>';
		echo '<select id="' . esc_attr( $id . '-cats' ) . '" name="' . esc_attr( $n . '[conditions][categories][]' ) . '" multiple="multiple" class="wc-enhanced-select" style="width:100%;max-width:420px" data-placeholder="' . esc_attr__( 'Any category', 'pagapress' ) . '">';
		foreach ( $ctx['terms'] as $term ) {
			echo '<option value="' . esc_attr( (string) $term->term_id ) . '" ' . selected( in_array( (int) $term->term_id, $c['categories'], true ), true, false ) . '>' . esc_html( $term->name ) . '</option>';
		}
		echo '</select></td></tr>';

		echo '<tr><th scope="row"><label for="' . esc_attr( $id . '-min' ) . '">' . esc_html__( 'Order total at least', 'pagapress' ) . '</label></th><td><input type="number" min="0" step="any" class="small-text" id="' . esc_attr( $id . '-min' ) . '" name="' . esc_attr( $n . '[conditions][min_total]' ) . '" value="' . esc_attr( null === $c['min_total'] ? '' : (string) $c['min_total'] ) . '" /> ' . esc_html( get_woocommerce_currency_symbol() ) . '</td></tr>';

		foreach ( array(
			'payment_methods'  => array( __( 'Paid with', 'pagapress' ), $ctx['gateways'], __( 'None checked = any payment method.', 'pagapress' ) ),
			'shipping_methods' => array( __( 'Shipped with', 'pagapress' ), $ctx['shipping'], __( 'None checked = any (or no) shipping method.', 'pagapress' ) ),
		) as $key => $def ) {
			echo '<tr><th scope="row">' . esc_html( $def[0] ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html( $def[0] ) . '</legend>';
			foreach ( $def[1] as $value => $label ) {
				echo '<label style="display:inline-block;margin:0 14px 6px 0"><input type="checkbox" name="' . esc_attr( $n . '[conditions][' . $key . '][]' ) . '" value="' . esc_attr( (string) $value ) . '" ' . checked( in_array( (string) $value, $c[ $key ], true ), true, false ) . ' /> ' . esc_html( $label ) . '</label>';
			}
			echo '<p class="description">' . esc_html( $def[2] ) . '</p></fieldset></td></tr>';
		}
		echo '</tbody></table></fieldset>';
	}

	/** The "Thank-you content" tab. */
	public static function render_admin(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$terms    = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'number'     => 500,
			)
		);
		$gateways = array();
		if ( function_exists( 'WC' ) && WC()->payment_gateways() ) {
			foreach ( WC()->payment_gateways()->payment_gateways() as $gid => $gateway ) {
				$gateways[ $gid ] = wp_strip_all_tags( $gateway->get_method_title() ? $gateway->get_method_title() : $gid );
			}
		}
		$ctx    = array(
			'terms'    => is_array( $terms ) ? $terms : array(),
			'gateways' => $gateways,
			'shipping' => self::shipping_choices(),
		);
		$blocks = self::all();

		if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Thank-you content saved.', 'pagapress' ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'Show extra content on the thank-you page only when an order matches, e.g. download instructions for ebooks or care instructions for a category. Every matching block is shown, highest priority first. All filled-in conditions of a block must match; leave them empty to show the block after every order.', 'pagapress' ) . '</p>';
		echo '<p class="description" id="pagapress-cb-tags">' . esc_html__( 'HTML allowed (same as posts). Merge tags: {order_number}, {first_name}, {email}, {account_url}, {downloads_url}.', 'pagapress' ) . '</p>';
		echo '<p class="description" id="pagapress-cb-priority-help">' . esc_html__( 'Priority: higher numbers are shown first.', 'pagapress' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pagapress-cb-form">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::NONCE ) . '" />';
		echo '<div class="pagapress-cb-list" data-pagapress-cb-list>';
		$i = 0;
		foreach ( $blocks as $block ) {
			self::render_row( $i++, $block, $ctx );
		}
		// One empty row so a block can be added without JavaScript.
		self::render_row( $i, array(), $ctx );
		echo '</div>';
		echo '<template id="pagapress-cb-template">';
		self::render_row( '__i__', array(), $ctx );
		echo '</template>';
		echo '<p><button type="button" class="button" data-pagapress-cb-add data-next="' . esc_attr( (string) ( $i + 1 ) ) . '" hidden>' . esc_html__( 'Add another block', 'pagapress' ) . '</button></p>';
		submit_button( __( 'Save thank-you content', 'pagapress' ) );
		echo '</form>';
		?>
		<style>.pagapress-cb{border:1px solid #c3c4c7;background:#fff;padding:4px 16px 8px;margin:0 0 16px}.pagapress-cb__legend{font-weight:600;font-size:14px;padding:0 6px}</style>
		<script>
		( function () {
			var btn = document.querySelector( '[data-pagapress-cb-add]' );
			var tpl = document.getElementById( 'pagapress-cb-template' );
			var list = document.querySelector( '[data-pagapress-cb-list]' );
			if ( ! btn || ! tpl || ! list || ! tpl.content ) { return; }
			btn.hidden = false;
			btn.addEventListener( 'click', function () {
				var n = parseInt( btn.getAttribute( 'data-next' ), 10 ) || 0;
				var wrap = document.createElement( 'div' );
				wrap.innerHTML = tpl.innerHTML.replace( /__i__/g, String( n ) );
				var row = wrap.firstElementChild;
				list.appendChild( row );
				btn.setAttribute( 'data-next', String( n + 1 ) );
				if ( window.jQuery ) { window.jQuery( document.body ).trigger( 'wc-enhanced-select-init' ); }
				var first = row.querySelector( 'input[type="text"]' );
				if ( first ) { first.focus(); }
			} );
		} )();
		</script>
		<?php
	}
}
