<?php
/**
 * One email to a shopper whose order was placed but not paid: the card was refused, or they never came back from the
 * payment page. It leads to the same order, so nothing has to be filled in again.
 *
 * Looks at the orders of the last day every 5 minutes (see Dispatcher), so nothing is stored for orders that are paid at
 * once, and an order is asked everything again right before the email goes out.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

use PagaPress\OrderStats;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class Payments {

	/** Order meta: when the email went out (Unix time). */
	const SENT = '_pagapress_pay_reminder_sent';
	/** Order meta: why no email goes out, or how often sending failed. */
	const STATE = '_pagapress_pay_reminder';
	const LOCK  = 'pagapress_rc_pay_lock';
	const TRIES = 3;
	/** Emails in one hour. More failed payments than this is somebody trying out stolen cards. */
	const PER_HOUR = 50;
	/** Different email addresses with failed payments from one IP address in a day, before it looks like that too. */
	const PER_IP = 5;

	const UNPAID = array( 'pending', 'failed' );

	/** @var Services */
	private $s;

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	/** Minutes between the order and the email. */
	public function minutes(): int {
		return max( 10, (int) $this->s->opt( 'pay_minutes', 30 ) );
	}

	/** Send what is due. @return int Emails sent. */
	public function run(): int {
		if ( ! $this->s->opt( 'pay_enabled', false ) || ! function_exists( 'wc_get_orders' ) || ! $this->lock() ) {
			return 0;
		}
		$sent = 0;
		try {
			$since = Services::now() - DAY_IN_SECONDS - $this->minutes() * MINUTE_IN_SECONDS;
			for ( $page = 1; $page <= 5 && $sent < 20; $page++ ) {
				$orders = wc_get_orders( array( 'type' => 'shop_order', 'status' => self::UNPAID, 'date_created' => '>=' . $since, 'orderby' => 'date', 'order' => 'ASC', 'limit' => 50, 'paged' => $page ) );
				foreach ( $orders as $order ) {
					if ( $sent < 20 && 'sent' === $this->handle( $order ) ) {
						++$sent;
					}
				}
				if ( count( $orders ) < 50 ) {
					break;
				}
			}
		} finally {
			delete_option( self::LOCK );
		}
		return $sent;
	}

	/** Two runs at the same time would send the email twice. */
	private function lock(): bool {
		if ( add_option( self::LOCK, Services::now(), '', false ) ) {
			return true;
		}
		if ( Services::now() - (int) get_option( self::LOCK ) < 10 * MINUTE_IN_SECONDS ) {
			return false;
		}
		delete_option( self::LOCK );
		return add_option( self::LOCK, Services::now(), '', false );
	}

	/** @return string sent | wait | done | failed | the reason why not. */
	public function handle( \WC_Order $order ): string {
		$state = (string) $order->get_meta( self::STATE );
		if ( $order->get_meta( self::SENT ) || ( '' !== $state && ! ctype_digit( $state ) ) ) {
			return 'done';
		}
		$facts  = $this->facts( $order );
		$reason = self::reason( $facts );
		if ( '' === $reason ) {
			$reason = $this->shop_reason( $order );
		}
		if ( '' === $reason && ! apply_filters( 'pagapress_recovery_payment_reminder', true, $order ) ) {
			$reason = 'filtered';
		}
		if ( 'wait' === $reason ) {
			return 'wait';
		}
		if ( '' !== $reason ) {
			$order->update_meta_data( self::STATE, $reason );
			$order->save_meta_data();
			return $reason;
		}

		// Counted before it is sent: when the site stops in the middle, one try is lost, and nobody gets it twice.
		$tries = (int) $state + 1;
		$order->update_meta_data( self::STATE, (string) $tries );
		$order->save_meta_data();
		$result = $this->send( $order );
		if ( ! $result['ok'] ) {
			Services::log( sprintf( 'Payment reminder for order #%d failed (attempt %d): %s', $order->get_id(), $tries, $result['error'] ), 'warning' );
			if ( $tries >= self::TRIES ) {
				$order->update_meta_data( self::STATE, 'mail_failed' );
				$order->save_meta_data();
			}
			return 'failed';
		}
		$order->update_meta_data( self::SENT, Services::now() );
		$order->delete_meta_data( self::STATE );
		$order->save_meta_data();
		$order->add_order_note( __( 'The customer got an email with a link to pay for this order.', 'paga' ) );
		$this->count_hour();
		update_option( Dispatcher::LAST_SEND, Services::now(), false );
		do_action( 'pagapress_recovery_payment_reminder_sent', $order );
		return 'sent';
	}

	/** What the decision needs to know of the order itself. */
	private function facts( \WC_Order $order ): array {
		$changed = $order->get_date_modified() ? $order->get_date_modified() : $order->get_date_created();
		return array(
			'via'     => (string) $order->get_created_via(),
			'unpaid'  => $order->has_status( self::UNPAID ) && $order->needs_payment(),
			'email'   => (bool) is_email( $order->get_billing_email() ),
			'quiet'   => $changed ? Services::now() - $changed->getTimestamp() : 0,
			'minutes' => $this->minutes(),
			'hour'    => $this->hour_count() >= (int) apply_filters( 'pagapress_recovery_payment_reminders_per_hour', self::PER_HOUR ),
		);
	}

	/**
	 * Why the order gets no email: '' (it does), 'wait' (not yet), or a reason that stays. Pure.
	 *
	 * @param array $f via, unpaid, email, quiet (seconds since the last change), minutes, hour (enough sent this hour).
	 */
	public static function reason( array $f ): string {
		if ( ! in_array( $f['via'], array( 'checkout', 'store-api' ), true ) ) {
			return 'not_checkout'; // Made by the shop, a subscription or an after-purchase offer: those have their own ways.
		}
		if ( ! $f['email'] ) {
			return 'no_email';
		}
		if ( ! $f['unpaid'] ) {
			return 'wait';
		}
		if ( $f['quiet'] < $f['minutes'] * 60 || $f['hour'] ) {
			return 'wait'; // Still trying to pay, or too many at once.
		}
		return '';
	}

	/** What only the shop's data can tell: bought again since, opted out, sold out, or a card tester. */
	private function shop_reason( \WC_Order $order ): string {
		$email = (string) $order->get_billing_email();
		if ( $this->s->repo()->is_suppressed( $email, 'email' ) ) {
			return 'suppressed';
		}
		$created = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
		$who     = array( array( 'billing_email' => $email ) );
		if ( $order->get_customer_id() ) {
			$who[] = array( 'customer_id' => $order->get_customer_id() );
		}
		foreach ( $who as $by ) {
			$later = wc_get_orders( $by + array( 'type' => 'shop_order', 'status' => array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft', 'wc-cancelled' ) ), 'date_created' => '>=' . $created, 'limit' => 5 ) );
			foreach ( $later as $other ) {
				if ( $other->get_id() !== $order->get_id() && $other->get_id() > $order->get_id() ) {
					return 'ordered'; // Paid with another order, or tried again: the newest one gets the email.
				}
			}
		}
		foreach ( $order->get_items() as $item ) {
			$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;
			if ( ! $product || ! $product->is_in_stock() || ( $product->managing_stock() && ! $product->backorders_allowed() && $product->get_stock_quantity() < $item->get_quantity() ) ) {
				return 'stock';
			}
		}
		$ip = (string) $order->get_customer_ip_address();
		if ( '' !== $ip ) {
			$emails = array();
			foreach ( wc_get_orders( array( 'type' => 'shop_order', 'status' => self::UNPAID, 'customer_ip_address' => $ip, 'date_created' => '>=' . ( Services::now() - DAY_IN_SECONDS ), 'limit' => 50 ) ) as $other ) {
				$emails[ strtolower( (string) $other->get_billing_email() ) ] = true;
			}
			if ( count( $emails ) > (int) apply_filters( 'pagapress_recovery_payment_reminders_per_ip', self::PER_IP ) ) {
				return 'many_from_one_place';
			}
		}
		return '';
	}

	private static function hour_key(): string {
		return 'pagapress_rc_pay_' . gmdate( 'YmdH' );
	}

	private function hour_count(): int {
		return (int) get_transient( self::hour_key() );
	}

	private function count_hour(): void {
		set_transient( self::hour_key(), $this->hour_count() + 1, HOUR_IN_SECONDS );
	}

	// ------------------------------------------------------------- The email.

	/** @return array{ok:bool,error:string} */
	private function send( \WC_Order $order ): array {
		$cart     = (int) $order->get_meta( Conversion::ORDER_META_CART );
		$cart     = $cart ? $this->s->repo()->find( $cart ) : null;
		$locale   = (string) apply_filters( 'pagapress_recovery_locale', $cart ? (string) $cart['locale'] : '', $cart ? $cart : array() );
		$switched = '' !== $locale && $locale !== determine_locale() && switch_to_locale( $locale );
		try {
			$email = $this->build( $this->vars( $order ), $locale );
			return $this->s->emails()->deliver( (string) $order->get_billing_email(), $email['subject'], $email['html'] );
		} catch ( \Throwable $e ) {
			return array( 'ok' => false, 'error' => $e->getMessage() );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/** The email with an example order, to one address. @return array{ok:bool,error:string} */
	public function send_test( string $to ): array {
		$email = $this->build(
			$this->tags(
				array(
					'first_name'   => __( 'Alex', 'paga' ),
					'order_number' => '1234',
					'order_total'  => wc_price( 59 ),
					'order_items'  => MergeTags::items_table( array( array( 'name' => __( 'Sample product', 'paga' ), 'qty' => 2, 'price' => wc_price( 59 ), 'sku' => '', 'meta' => '', 'image' => wc_placeholder_img_src( 'woocommerce_thumbnail' ) ) ), array( 'show_images' => (bool) $this->s->opt( 'show_images', true ) ) ),
				),
				add_query_arg( 'paga_pay', 'test', wc_get_checkout_url() )
			),
			''
		);
		/* translators: %s: email subject */
		return $this->s->emails()->deliver( $to, sprintf( __( '[Test] %s', 'paga' ), $email['subject'] ), $email['html'] );
	}

	private function vars( \WC_Order $order ): array {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			/** @var \WC_Order_Item_Product $item */
			$product = $item->get_product();
			$image   = $product && $product->get_image_id() ? wp_get_attachment_image_url( (int) $product->get_image_id(), 'woocommerce_thumbnail' ) : '';
			$items[] = array(
				'name'  => $item->get_name(),
				'qty'   => (int) $item->get_quantity(),
				'price' => $order->get_formatted_line_subtotal( $item ),
				'sku'   => $product ? (string) $product->get_sku() : '',
				'meta'  => trim( wp_strip_all_tags( wc_display_item_meta( $item, array( 'before' => '', 'after' => '', 'separator' => ', ', 'echo' => false, 'autop' => false ) ) ) ),
				'image' => (string) $image,
			);
		}
		$name = (string) $order->get_billing_first_name();
		return $this->tags(
			array(
				'first_name'   => '' !== $name ? $name : __( 'there', 'paga' ),
				'order_number' => $order->get_order_number(),
				'order_total'  => $order->get_formatted_order_total(),
				'order_items'  => MergeTags::items_table( $items, array( 'show_sku' => (bool) $this->s->opt( 'show_sku', false ), 'show_images' => (bool) $this->s->opt( 'show_images', true ) ) ),
			),
			$order->get_checkout_payment_url()
		);
	}

	private function tags( array $vars, string $url ): array {
		$vars['pay_link']   = $url;
		$vars['pay_button'] = MergeTags::button( $url, __( 'Pay for my order', 'paga' ), (string) ( $this->s->opt( 'button_color' ) ? $this->s->opt( 'button_color' ) : '#1f6feb' ) );
		$vars['store_name'] = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		return $vars;
	}

	/** @return array{subject:string,html:string} */
	private function build( array $vars, string $locale ): array {
		$subject = MergeTags::render_text( Settings::text( 'recovery', 'pay_subject', $locale ), $vars );
		$text    = Settings::text( 'recovery', 'pay_body', $locale );
		if ( false === strpos( $text, '{pay_button}' ) && false === strpos( $text, '{pay_link}' ) ) {
			$text .= "\n\n{pay_button}"; // The email is no use without it.
		}
		$body = MergeTags::render( MergeTags::unwrap_blocks( wpautop( wp_kses_post( $text ) ) ), $vars, true );
		return array(
			'subject' => $subject,
			'html'    => (string) apply_filters( 'pagapress_recovery_payment_email_html', WC()->mailer()->wrap_message( $subject, $body ), $vars ),
		);
	}

	// ------------------------------------------------------------ Statistics.

	/**
	 * What the emails brought, for the orders made in a range.
	 *
	 * @param string $from Start, UTC "Y-m-d H:i:s".
	 * @param string $to   End, UTC.
	 * @return array{sent:int,paid:int,revenue:float}
	 */
	public function stats( string $from, string $to ): array {
		$out    = array( 'sent' => 0, 'paid' => 0, 'revenue' => 0.0 );
		$page   = 0;
		do {
			$orders = wc_get_orders( array( 'type' => 'shop_order', 'status' => array_keys( wc_get_order_statuses() ), 'meta_key' => self::SENT, 'meta_compare' => 'EXISTS', 'date_created' => Services::ts( $from ) . '...' . Services::ts( $to ), 'limit' => 200, 'paged' => ++$page, 'orderby' => 'ID', 'order' => 'ASC' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One admin screen, limited to the range.
			foreach ( $orders as $order ) {
				++$out['sent'];
				$paid = $order->get_date_paid();
				if ( $paid && $paid->getTimestamp() >= (int) $order->get_meta( self::SENT ) && OrderStats::order_counts( $order ) ) {
					++$out['paid'];
					$out['revenue'] += OrderStats::order_net( $order );
				}
			}
		} while ( count( $orders ) >= 200 );
		return $out;
	}

	/** Minutes after which WooCommerce itself cancels an unpaid order; 0 when it never does. */
	public static function cancelled_after(): int {
		return 'yes' === get_option( 'woocommerce_manage_stock' ) ? max( 0, (int) get_option( 'woocommerce_hold_stock_minutes', 0 ) ) : 0;
	}
}
