<?php
/**
 * What shoppers see: the button on their order, the link on every page, and the page with the form.
 *
 * Works without scripts and without signing in. A withdrawal is never refused because it seems late or because its
 * order was not found: the shop gets it and decides.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Withdrawal;

use PagaPress\Assets;
use PagaPress\ClientIp;
use PagaPress\Modules\Guard\Limiter;
use PagaPress\Multilingual;
use PagaPress\Settings;
use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

final class Page {

	const SHORTCODE = 'pagapress_withdrawal';
	/** Option: the page with the form. */
	const OPTION = 'pagapress_withdrawal_page';
	/** Query arg: the order. */
	const ARG = 'paga_withdraw';
	/** Query arg: the withdrawal that was just sent. */
	const DONE   = 'paga_withdrawn';
	const ACTION = 'pagapress_withdraw';
	/** Per visitor and hour, without a link of an order. */
	const LIMIT = 20;

	/** @var array What was typed, and what is wrong with it. */
	private $form = array();

	/** @var int[] Orders whose button is on this page already. */
	private $printed = array();

	public function hooks(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'render' ) );
		add_action( 'template_redirect', array( $this, 'handle' ), 5 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'order_button' ), 20 );
		add_action( 'woocommerce_thankyou', array( $this, 'thankyou_button' ), 30 );
		add_action( 'woocommerce_email_order_meta', array( $this, 'email_link' ), 30, 3 );
		add_action( 'wp_footer', array( $this, 'footer_link' ), 5 );
	}

	/* ------------------------------------------------------------------
	 * The page
	 * ---------------------------------------------------------------- */

	/** Its id while it can be opened, in the language of the visitor; 0 otherwise. */
	public static function id(): int {
		$id = (int) get_option( self::OPTION );
		if ( ! $id || 'publish' !== get_post_status( $id ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own filter; Polylang answers it too.
		$here = (int) apply_filters( 'wpml_object_id', $id, 'page', true );
		return $here && 'publish' === get_post_status( $here ) ? $here : $id;
	}

	/** Address of the page, for an order when one is given; '' without a page. */
	public static function url( ?\WC_Order $order = null ): string {
		$id  = self::id();
		$url = $id ? (string) get_permalink( $id ) : '';
		return '' !== $url && $order ? add_query_arg( self::ARG, Orders::ref( $order ), $url ) : $url;
	}

	/** Make the page once; again only when asked. */
	public static function make( bool $again = false ): void {
		if ( ! $again && ! add_option( self::OPTION, 0, '', false ) ) {
			return;
		}
		$id = wp_insert_post(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'post_title'     => __( 'Withdraw from a contract', 'paga' ),
				'post_content'   => "<!-- wp:shortcode -->\n[" . self::SHORTCODE . "]\n<!-- /wp:shortcode -->",
				'comment_status' => 'closed',
			)
		);
		update_option( self::OPTION, is_wp_error( $id ) ? 0 : (int) $id, false );
	}

	private static function label(): string {
		$text = Settings::text( Module::ID, 'button' );
		return '' !== trim( $text ) ? $text : __( 'Withdraw from contract here', 'paga' );
	}

	/* ------------------------------------------------------------------
	 * Ways to it
	 * ---------------------------------------------------------------- */

	/** In the colour of the text around it: a theme's link colour can be unreadable on a dark checkout design. */
	public function footer_link(): void {
		$url = Settings::get( Module::ID, 'footer_link' ) ? self::url() : '';
		if ( '' !== $url ) {
			echo '<p class="pagapress-withdrawal-link" style="margin:0;padding:12px;text-align:center;"><a style="color:inherit;text-decoration:underline;" href="' . esc_url( $url ) . '">' . esc_html( self::label() ) . '</a></p>';
		}
	}

	/** @param mixed $order Order. */
	public function order_button( $order ): void {
		if ( ! $order instanceof \WC_Order || isset( $this->printed[ $order->get_id() ] ) ) {
			return;
		}
		$this->printed[ $order->get_id() ] = 1;
		$sent = Requests::of_order( $order->get_id() );
		$open = 'open' === Orders::state( $order ) && self::has_open_line( $order );
		$url  = $open ? self::url( $order ) : '';
		if ( ! $sent && '' === $url ) {
			return;
		}
		Assets::style( 'pagapress-withdrawal', 'css/withdrawal/withdrawal.css' );
		Templates::render(
			'withdrawal/button',
			array(
				'url'   => $url,
				'label' => self::label(),
				'sent'  => array_map( array( Mail::class, 'when' ), $sent ),
			)
		);
	}

	/** Block themes' confirmation page does not run the order details template. */
	public function thankyou_button( $order_id ): void {
		$this->order_button( wc_get_order( (int) $order_id ) );
	}

	/**
	 * @param mixed $order         Order.
	 * @param bool  $sent_to_admin Email to the shop.
	 * @param bool  $plain_text    Plain text.
	 */
	public function email_link( $order, $sent_to_admin = false, $plain_text = false ): void {
		if ( $sent_to_admin || ! $order instanceof \WC_Order || 'open' !== Orders::state( $order ) || ! self::has_open_line( $order ) ) {
			return;
		}
		$url = self::url( $order );
		if ( '' === $url ) {
			return;
		}
		if ( $plain_text ) {
			echo "\n" . esc_html( self::label() ) . ': ' . esc_url_raw( $url ) . "\n\n";
			return;
		}
		echo '<p><a href="' . esc_url( $url ) . '">' . esc_html( self::label() ) . '</a></p>';
	}

	private static function has_open_line( \WC_Order $order ): bool {
		return in_array( 'open', array_column( Orders::lines( $order ), 'state' ), true );
	}

	/* ------------------------------------------------------------------
	 * The form
	 * ---------------------------------------------------------------- */

	private static function done_token( array $r ): string {
		return $r['id'] . '.' . substr( hash_hmac( 'sha256', 'withdrawn|' . $r['id'] . '|' . $r['unique_key'], wp_salt( 'auth' ) ), 0, 32 );
	}

	private static function shop_email(): string {
		return (string) get_option( 'woocommerce_email_from_address', get_option( 'admin_email' ) );
	}

	/** The shortcode. */
	public function render(): string {
		Assets::style( 'pagapress-withdrawal', 'css/withdrawal/withdrawal.css' );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Signed values that only choose what is shown.
		$done = isset( $_GET[ self::DONE ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::DONE ] ) ) : '';
		$ref  = isset( $_GET[ self::ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::ARG ] ) ) : '';
		// phpcs:enable
		$sent = '' !== $done ? Requests::get( Rules::number_of( $done ) ) : null;
		if ( $sent && hash_equals( self::done_token( $sent ), $done ) ) {
			return Templates::render( 'withdrawal/done', array( 'rows' => Mail::rows( $sent ), 'email' => $sent['email'], 'mailed' => (bool) $sent['mailed'] ), false );
		}
		$order = Orders::by_ref( $this->form['ref'] ?? $ref );
		$state = $order ? Orders::state( $order ) : '';
		$lines = $order ? Orders::lines( $order ) : array();
		$notes = array(
			'closed' => __( 'This order was not paid, or it is already cancelled or refunded, so there is nothing to withdraw from.', 'paga' ),
			'none'   => __( 'The law gives no right of withdrawal for what is in this order, for example because it was made to measure or spoils quickly.', 'paga' ),
			'late'   => __( 'The time to withdraw from this order may be over. You can still send this, and we will check it.', 'paga' ),
		);
		if ( $order && 'closed' !== $state && 'none' !== $state && ! in_array( 'open', array_column( $lines, 'state' ), true ) ) {
			$state          = 'sent';
			$notes['sent'] = __( 'You already withdrew from this order. The confirmation is in your email.', 'paga' );
		}
		$confirm = Settings::text( Module::ID, 'confirm' );
		return Templates::render(
			'withdrawal/form',
			array(
				'order'   => $order,
				'lines'   => $lines,
				'state'   => $state,
				'note'    => $notes[ $state ] ?? '',
				'closed'  => in_array( $state, array( 'closed', 'none', 'sent' ), true ),
				'orders'  => $order ? array() : self::own_orders(),
				'values'  => $this->form['values'] ?? array(
					'name'  => $order ? $order->get_formatted_billing_full_name() : '',
					'email' => $order ? $order->get_billing_email() : '',
					'order' => '',
					'items' => array_keys( $lines ),
					'qty'   => array(),
					'note'  => '',
				),
				'errors'  => $this->form['errors'] ?? array(),
				'message' => $this->form['message'] ?? '',
				'ref'     => $order ? Orders::ref( $order ) : '',
				'once'    => wp_generate_password( 20, false ),
				'action'  => self::ACTION,
				'confirm' => '' !== trim( $confirm ) ? $confirm : __( 'Confirm withdrawal', 'paga' ),
				'contact' => self::shop_email(),
			),
			false
		);
	}

	/** Who is signed in picks an order instead of typing: order number and date => address. */
	private static function own_orders(): array {
		$out = array();
		foreach ( get_current_user_id() ? wc_get_orders( array( 'customer_id' => get_current_user_id(), 'limit' => 20, 'type' => 'shop_order' ) ) : array() as $order ) {
			if ( 'open' === Orders::state( $order ) && self::has_open_line( $order ) && count( $out ) < 10 ) {
				/* translators: 1: order number, 2: date */
				$out[ self::url( $order ) ] = sprintf( __( 'Order %1$s of %2$s', 'paga' ), $order->get_order_number(), wc_format_datetime( $order->get_date_created() ) );
			}
		}
		return $out;
	}

	/** The form was sent, or the page is shown: neither may come from a cache. */
	public function handle(): void {
		if ( self::id() && is_page( self::id() ) ) {
			defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The constant all cache plugins read.
			nocache_headers();
		}
		if ( ! isset( $_POST[ self::ACTION ] ) ) {
			return;
		}
		$text = static function ( string $key, int $max ): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked below; what was typed is kept when the form is too old.
			return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? Rules::plain( sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ), $max ) : '';
		};
		$values = array(
			'name'  => str_replace( "\n", ' ', $text( 'paga_name', 200 ) ),
			'email' => isset( $_POST['paga_email'] ) ? sanitize_email( wp_unslash( $_POST['paga_email'] ) ) : '',
			'order' => str_replace( "\n", ' ', $text( 'paga_order', 100 ) ),
			'items' => isset( $_POST['paga_items'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['paga_items'] ) ) : array(),
			'qty'   => isset( $_POST['paga_qty'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['paga_qty'] ) ) : array(),
			'note'  => $text( 'paga_note', 1000 ),
		);
		$ref    = isset( $_POST['paga_ref'] ) ? sanitize_text_field( wp_unslash( $_POST['paga_ref'] ) ) : '';
		$nonce  = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		$order  = Orders::by_ref( $ref );
		$errors = array();
		$say    = '';
		if ( ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			$say = __( 'This page was open for a long time. Nothing was sent yet: please press the button once more.', 'paga' );
		} elseif ( ! empty( $_POST['paga_url'] ) ) {
			$say = __( 'Nothing was sent yet: please leave the hidden field empty and press the button once more.', 'paga' );
		}
		$key = Rules::key( isset( $_POST['paga_once'] ) ? sanitize_text_field( wp_unslash( $_POST['paga_once'] ) ) : '', $ref, $values );
		$row = '' === $say ? Requests::by_key( $key ) : null; // The same form again, such as a double click: show the first one.
		if ( '' === $say && ! $row ) {
			$errors = $this->check( $values, $order );
			$row    = $errors ? null : $this->send( $values, $order, $key );
		}
		if ( is_string( $row ) ) {
			$say = $row;
		} elseif ( is_array( $row ) ) {
			wp_safe_redirect( add_query_arg( self::DONE, self::done_token( $row ), '' !== self::url() ? self::url() : home_url( '/' ) ) );
			exit;
		}
		$this->form = array( 'values' => $values, 'errors' => $errors, 'message' => $say, 'ref' => $ref );
	}

	/** Field => what is wrong. */
	private function check( array $values, ?\WC_Order $order ): array {
		$errors = array();
		if ( '' === $values['name'] ) {
			$errors['name'] = __( 'Please enter your name.', 'paga' );
		}
		if ( ! is_email( $values['email'] ) ) {
			$errors['email'] = __( 'Please enter a valid email address. The confirmation goes there.', 'paga' );
		}
		if ( ! $order && '' === $values['order'] ) {
			$errors['order'] = __( 'Please enter the number of your order.', 'paga' );
		}
		if ( $order && ! self::chosen( $values, $order ) ) {
			$errors['items'] = __( 'Please choose at least one item.', 'paga' );
		}
		return $errors;
	}

	/** Lines of the order that were ticked: id => [ text, quantity ]. */
	private static function chosen( array $values, \WC_Order $order ): array {
		$out = array();
		foreach ( Orders::lines( $order ) as $id => $line ) {
			if ( 'open' === $line['state'] && in_array( $id, $values['items'], true ) ) {
				$qty = Rules::quantity( (string) ( $values['qty'][ $id ] ?? '' ), $line['left'] );
				if ( $qty > 0 ) {
					$out[ $id ] = array( Orders::text( $qty, $line['name'] ), $qty );
				}
			}
		}
		return $out;
	}

	/** @return array|string The withdrawal, or why it could not be taken. */
	private function send( array $values, ?\WC_Order $order, string $key ) {
		if ( $order && in_array( Orders::state( $order ), array( 'closed', 'none' ), true ) ) {
			return __( 'This order cannot be withdrawn from.', 'paga' );
		}
		if ( ! $order && ! self::allowed( $values['email'] ) ) {
			/* translators: %s: email address of the shop */
			return sprintf( __( 'Too many were sent from here in a short time. Please write to %s instead: that counts just as well.', 'paga' ), self::shop_email() );
		}
		$items = $order ? self::chosen( $values, $order ) : array();
		$found = $order ? $order : Orders::find( $values['order'], $values['email'] );
		$row   = Requests::add(
			array(
				'key'        => $key,
				'order_id'   => $found ? $found->get_id() : 0,
				'order_text' => $order ? $order->get_order_number() : $values['order'],
				'name'       => $values['name'],
				'email'      => $values['email'],
				'items'      => $items,
				'note'       => $values['note'],
			)
		);
		if ( ! $row ) {
			/* translators: %s: email address of the shop */
			return sprintf( __( 'That did not work. Please try again, or write to %s.', 'paga' ), self::shop_email() );
		}
		if ( $row['fresh'] ) {
			Mail::confirm( $row );
			$away = Multilingual::to_shop_language(); // The shop reads its own language, whatever the customer speaks.
			Mail::tell_shop( $row );
			if ( $found ) {
				$what = $row['items'] ? implode( ', ', $row['items'] ) : ( '' !== $row['note'] ? $row['note'] : __( 'The whole order', 'paga' ) );
				/* translators: %s: items */
				$found->add_order_note( sprintf( __( 'The customer withdrew from the contract: %s', 'paga' ), $what ) );
			}
			if ( $away ) {
				restore_previous_locale();
			}
			/**
			 * A customer withdrew. Nothing was refunded or cancelled.
			 *
			 * @param array          $row   id, order_id (0 = not found), order_text, name, email, items, note, time.
			 * @param \WC_Order|null $order Order.
			 */
			do_action( 'pagapress_withdrawal_received', $row, $found );
		}
		return $row;
	}

	/** Each one sends an email to an address anybody can type, so there is a limit. */
	private static function allowed( string $email ): bool {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( Settings::get( 'guard', 'behind_proxy' ) ) {
			/** This filter is documented in includes/Modules/Guard/Module.php */
			$ip = ClientIp::behind_proxy( array_map( 'sanitize_text_field', wp_unslash( array_filter( $_SERVER, 'is_string' ) ) ), (array) apply_filters( 'pagapress_guard_trusted_proxies', array() ) );
		}
		// All visitors behind a proxy the shop did not tell us about look like one, so that one may send more.
		$most = ! Settings::get( 'guard', 'behind_proxy' ) && Limiter::looks_proxied( array_map( 'sanitize_text_field', wp_unslash( array_filter( $_SERVER, 'is_string' ) ) ) ) ? 10 * self::LIMIT : self::LIMIT;
		$key  = 'pagapress_wd_' . substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 32 );
		$seen = get_transient( $key );
		$seen = is_array( $seen ) && $seen[1] > time() ? $seen : array( 0, time() + HOUR_IN_SECONDS ); // How many, and until when they count.
		if ( $seen[0] >= $most || Requests::recent( $email ) >= 5 ) {
			return false;
		}
		set_transient( $key, array( $seen[0] + 1, $seen[1] ), max( 1, $seen[1] - time() ) );
		return true;
	}
}
