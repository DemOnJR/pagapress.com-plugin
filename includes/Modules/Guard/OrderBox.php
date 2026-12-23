<?php
/**
 * The "Block customer" box on the order screen, and the buttons of the protection screen (admin-post.php).
 *
 * The buttons are links with a nonce: a form cannot sit inside the order's own form.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Guard;

defined( 'ABSPATH' ) || exit;

final class OrderBox {

	const BLOCK   = 'pagapress_guard_block';
	const UNBLOCK = 'pagapress_guard_unblock';
	const REMOVE  = 'pagapress_guard_remove';
	const LET_IN  = 'pagapress_guard_let_in';

	const CAP = 'manage_woocommerce';

	public function hooks(): void {
		add_action( 'add_meta_boxes', array( $this, 'add' ), 30 );
		add_action( 'admin_post_' . self::BLOCK, array( $this, 'block' ) );
		add_action( 'admin_post_' . self::UNBLOCK, array( $this, 'unblock' ) );
		add_action( 'admin_post_' . self::REMOVE, array( $this, 'remove' ) );
		add_action( 'admin_post_' . self::LET_IN, array( $this, 'let_in' ) );
	}

	/** An admin-post link that only works for the thing it was made for. */
	public static function url( string $action, string $id ): string {
		return wp_nonce_url( add_query_arg( array( 'action' => $action, 'item' => $id ), admin_url( 'admin-post.php' ) ), $action . '_' . $id );
	}

	/** Check permission and nonce, and return the item the link was made for. */
	private function item( string $action ): string {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'paga' ) );
		}
		$item = isset( $_GET['item'] ) ? sanitize_key( wp_unslash( $_GET['item'] ) ) : '';
		check_admin_referer( $action . '_' . $item );
		return $item;
	}

	private static function back( string $fallback ): void {
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : $fallback );
		exit;
	}

	public function add(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		foreach ( array_unique( array( $screen, 'shop_order' ) ) as $id ) {
			add_meta_box( 'pagapress-guard-block', __( 'Block customer', 'paga' ), array( $this, 'render' ), $id, 'side', 'default' );
		}
	}

	/** @param mixed $post_or_order Post (classic orders) or order (HPOS). */
	public function render( $post_or_order ): void {
		$order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( $post_or_order instanceof \WP_Post ? $post_or_order->ID : 0 );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$email = (string) $order->get_billing_email();
		$phone = (string) $order->get_billing_phone();
		if ( ! Blocklist::usable( $email, $phone ) ) {
			echo '<p>' . esc_html__( 'This order has no email address or phone number to block.', 'paga' ) . '</p>';
			return;
		}
		$entry = Blocklist::find( Blocklist::all(), $email, $phone );
		if ( $entry ) {
			/* translators: %s: date */
			echo '<p><strong>' . esc_html( sprintf( __( 'Blocked since %s', 'paga' ), wp_date( get_option( 'date_format' ), (int) ( $entry['time'] ?? time() ) ) ) ) . '</strong><br />' . esc_html__( 'New online orders with this email or phone are refused.', 'paga' ) . '</p>';
			echo '<p><a class="button" href="' . esc_url( self::url( self::UNBLOCK, (string) $order->get_id() ) ) . '">' . esc_html__( 'Unblock', 'paga' ) . '</a></p>';
			return;
		}
		echo '<p>' . esc_html__( 'Refuse new online orders with the email or phone of this order.', 'paga' ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( self::url( self::BLOCK, (string) $order->get_id() ) ) . '">' . esc_html__( 'Block this customer', 'paga' ) . '</a></p>';
	}

	private static function note( $order, string $blocked ): void {
		$user = wp_get_current_user();
		$name = $user && $user->display_name ? $user->display_name : __( 'a shop manager', 'paga' );
		$order->add_order_note( sprintf( 'block' === $blocked ? /* translators: %s: name of the staff member */ __( 'Customer blocked from ordering online by %s.', 'paga' ) : /* translators: %s: name of the staff member */ __( 'Customer unblocked by %s.', 'paga' ), $name ), 0, true );
	}

	public function block(): void {
		$order = wc_get_order( absint( $this->item( self::BLOCK ) ) );
		if ( $order instanceof \WC_Order && Blocklist::add( (string) $order->get_billing_email(), (string) $order->get_billing_phone(), (int) $order->get_id(), time() ) ) {
			self::note( $order, 'block' );
		}
		self::back( $order instanceof \WC_Order ? $order->get_edit_order_url() : admin_url() );
	}

	public function unblock(): void {
		$order = wc_get_order( absint( $this->item( self::UNBLOCK ) ) );
		if ( $order instanceof \WC_Order && Blocklist::unblock( (string) $order->get_billing_email(), (string) $order->get_billing_phone() ) ) {
			self::note( $order, 'unblock' );
		}
		self::back( $order instanceof \WC_Order ? $order->get_edit_order_url() : admin_url() );
	}

	/** "Remove" in the list of blocked customers. */
	public function remove(): void {
		foreach ( Blocklist::remove( $this->item( self::REMOVE ) ) as $entry ) {
			$order = wc_get_order( (int) ( $entry['order'] ?? 0 ) );
			if ( $order instanceof \WC_Order ) {
				self::note( $order, 'unblock' );
			}
		}
		self::screen( 'removed' );
	}

	public function let_in(): void {
		$who = $this->item( self::LET_IN );
		if ( preg_match( '/^[a-f0-9]{32}$/', $who ) ) {
			Module::forget( $who );
		}
		self::screen( 'let_in' );
	}

	/** Back to the protection screen with a notice. */
	private static function screen( string $done ): void {
		$args = array(
			'page' => 'pagapress-guard',
			'done' => $done,
		);
		$back = (string) wp_get_referer();
		parse_str( (string) wp_parse_url( $back, PHP_URL_QUERY ), $query );
		if ( isset( $query['days'] ) && is_string( $query['days'] ) ) {
			$args['days'] = absint( $query['days'] );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}
}
