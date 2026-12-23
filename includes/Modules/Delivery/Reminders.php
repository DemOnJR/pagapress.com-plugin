<?php
/**
 * A reminder by email before the delivery or pickup, once for each date.
 *
 * Every hour, between 10:00 and 20:00 shop time, the bookings of the coming day(s) are looked through.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Delivery;

use PagaPress\Modules\Recovery\MergeTags;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class Reminders {

	const HOOK  = 'pagapress_delivery_reminders';
	const GROUP = 'pagapress';
	/** Order meta: the date the customer was reminded of; "date|n" after n failed tries. */
	const META  = '_pagapress_delivery_reminded';
	const TRIES = 3;
	const BATCH = 50;

	/** Orders in these statuses are not waiting for a delivery that is certain. */
	const NOT = array( 'pending', 'on-hold', 'failed', 'cancelled', 'refunded', 'completed', 'checkout-draft', 'trash', 'auto-draft' );

	public function hooks(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'init', array( $this, 'schedule' ), 20 );
	}

	/** On when reminders are on, gone when they are off. Looked at once an hour, or right after the setting changed. */
	public function schedule(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		$on   = (bool) Settings::get( 'delivery', 'reminder_enabled' );
		$seen = $on ? 'on' : 'off';
		if ( get_transient( 'pagapress_delivery_reminders_checked' ) === $seen ) {
			return;
		}
		set_transient( 'pagapress_delivery_reminders_checked', $seen, HOUR_IN_SECONDS );
		$has = as_has_scheduled_action( self::HOOK, array(), self::GROUP );
		if ( $on && ! $has ) {
			as_schedule_recurring_action( time() + 60, HOUR_IN_SECONDS, self::HOOK, array(), self::GROUP );
		} elseif ( ! $on && $has ) {
			as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
		}
	}

	/** @return int Emails sent. */
	public function run(): int {
		$now = Service::now();
		if ( ! Settings::get( 'delivery', 'reminder_enabled' ) || ! self::good_hour( (int) $now->format( 'G' ) ) ) {
			return 0;
		}
		$days = max( 1, (int) Settings::get( 'delivery', 'reminder_days' ) );
		$sent = 0;
		$did  = 0;
		foreach ( Bookings::in_range( $now->modify( '+1 day' )->format( 'Y-m-d' ), $now->modify( '+' . $days . ' days' )->format( 'Y-m-d' ) ) as $row ) {
			$order = wc_get_order( (int) $row['order_id'] );
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			$result = $this->remind( $order );
			$sent  += 'sent' === $result ? 1 : 0;
			$did   += in_array( $result, array( 'sent', 'failed' ), true ) ? 1 : 0;
			if ( $did >= self::BATCH ) {
				as_enqueue_async_action( self::HOOK, array(), self::GROUP );
				break;
			}
		}
		return $sent;
	}

	/** Nobody wants this at night. Pure. */
	public static function good_hour( int $hour ): bool {
		return $hour >= 10 && $hour < 20;
	}

	/**
	 * Whether to remind now. Pure.
	 *
	 * @param string $date     Date of the delivery.
	 * @param string $reminded What the order remembers (see META).
	 * @param string $ordered  Day of the order: who ordered today needs no reminder today.
	 * @param string $today    Today.
	 */
	public static function due( string $date, string $reminded, string $ordered, string $today ): bool {
		list( $for, $tries ) = array_pad( explode( '|', $reminded, 2 ), 2, '' );
		if ( $for === $date && ( '' === $tries || (int) $tries >= self::TRIES ) ) {
			return false;
		}
		return $date > $today && $ordered < $today;
	}

	/** @return string sent | failed | skip. */
	public function remind( \WC_Order $order ): string {
		$meta     = Service::order_meta( $order );
		$date     = (string) ( $meta['date'] ?? '' );
		$reminded = (string) $order->get_meta( self::META );
		$created  = $order->get_date_created() ? wp_date( 'Y-m-d', $order->get_date_created()->getTimestamp(), Service::tz() ) : '';
		if ( '' === $date || $order->has_status( self::NOT ) || ! is_email( $order->get_billing_email() ) || ! self::due( $date, $reminded, $created, Service::today() ) ) {
			return 'skip';
		}
		/**
		 * Whether to remind the customer of this order.
		 *
		 * @param bool      $send  True.
		 * @param \WC_Order $order Order.
		 * @param array     $meta  Delivery details.
		 */
		if ( ! apply_filters( 'pagapress_delivery_send_reminder', true, $order, $meta ) ) {
			return 'skip';
		}
		// Written first: when the site stops in the middle, nobody gets it twice.
		$order->update_meta_data( self::META, $date );
		$order->save_meta_data();
		$mail = $this->build( $order, $meta );
		if ( WC()->mailer()->send( $order->get_billing_email(), $mail['subject'], $mail['html'] ) ) {
			$order->add_order_note( __( 'The customer was reminded of the date by email.', 'paga' ) );
			return 'sent';
		}
		$tries = 0 === strpos( $reminded, $date . '|' ) ? (int) substr( $reminded, strlen( $date ) + 1 ) : 0;
		$order->update_meta_data( self::META, $date . '|' . ( $tries + 1 ) );
		$order->save_meta_data();
		if ( $tries + 1 >= self::TRIES ) {
			$order->add_order_note( __( 'The reminder of the date could not be sent by email.', 'paga' ) );
		}
		return 'failed';
	}

	/** @return array{subject:string,html:string} */
	private function build( \WC_Order $order, array $meta ): array {
		$rows = '';
		foreach ( Service::display_rows( $meta ) as $row ) {
			$rows .= '<strong>' . esc_html( $row[0] ) . ':</strong> ' . nl2br( esc_html( $row[1] ) ) . '<br />';
		}
		$name = (string) $order->get_billing_first_name();
		$vars = array(
			'first_name'       => '' !== $name ? $name : __( 'there', 'paga' ),
			'order_number'     => $order->get_order_number(),
			'delivery_date'    => Service::format_date( (string) $meta['date'] ),
			'delivery_details' => '<p style="margin:0 0 16px;">' . $rows . '</p>',
			'change_button'    => Customer::open_until( $order ) ? MergeTags::button( Customer::url( $order ), __( 'Change the date', 'paga' ) ) : '',
			'store_name'       => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
		);
		$text = MergeTags::unwrap_blocks( wpautop( wp_kses_post( Settings::text( 'delivery', 'reminder_body' ) ) ) );
		if ( '' === $vars['change_button'] ) {
			$text = str_replace( '{change_button}', '', $text );
		}
		$subject = MergeTags::render_text( Settings::text( 'delivery', 'reminder_subject' ), $vars );
		return array(
			'subject' => $subject,
			'html'    => WC()->mailer()->wrap_message( $subject, MergeTags::render( $text, $vars, true ) ),
		);
	}
}
