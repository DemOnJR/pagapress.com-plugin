<?php
/**
 * Customers change the delivery / pickup date of their own order: in My Account, on the order confirmation page, and
 * through the link in their emails when they have no account.
 *
 * Only dates and times that are offered at checkout too, in the same place and at the same fee, so nothing has to be
 * paid or refunded. The shop gets an email about every change.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Delivery;

use PagaPress\Settings;
use PagaPress\Templates;

defined( 'ABSPATH' ) || exit;

final class Customer {

	/** Query arg of the link in emails. */
	const ARG = 'paga_date';
	/** Query arg: how the last change went. */
	const RESULT = 'paga_date_result';
	const ACTION = 'pagapress_delivery_change';
	/** Dates in the list: more is not a choice anybody reads. */
	const MAX_DATES = 60;

	public function hooks(): void {
		add_action( 'template_redirect', array( $this, 'handle' ), 5 );
		add_filter( 'woocommerce_order_email_verification_required', array( $this, 'verified_by_link' ), 10, 2 );
	}

	/* ------------------------------------------------------------------
	 * Who may change what, until when
	 * ---------------------------------------------------------------- */

	/** The last moment for a change. Pure. */
	public static function closes( string $date, string $start, int $hours, \DateTimeZone $tz ): \DateTimeImmutable {
		$at = new \DateTimeImmutable( $date . ' ' . ( preg_match( '/^\d{2}:\d{2}$/', $start ) ? $start : '00:00' ), $tz );
		return $at->setTimestamp( $at->getTimestamp() - max( 0, $hours ) * HOUR_IN_SECONDS );
	}

	/** The last moment for this order; null when its date cannot be changed (any more). */
	public static function open_until( \WC_Order $order ): ?\DateTimeImmutable {
		$meta = Service::order_meta( $order );
		if ( ! Settings::get( 'delivery', 'change_enabled' ) || empty( $meta['date'] ) || ! Config::is_date( (string) $meta['date'] ) ) {
			return null;
		}
		/**
		 * Order statuses in which customers may change their date.
		 *
		 * @param string[]  $statuses Without the wc- prefix.
		 * @param \WC_Order $order    Order.
		 */
		if ( ! $order->has_status( (array) apply_filters( 'pagapress_delivery_change_statuses', array( 'pending', 'on-hold', 'processing' ), $order ) ) ) {
			return null;
		}
		$until = self::closes( (string) $meta['date'], (string) ( $meta['slot_start'] ?? '' ), (int) Settings::get( 'delivery', 'change_hours' ), Service::tz() );
		return $until > Service::now() ? $until : null;
	}

	/** The same rules as at checkout, for what is in this order. */
	private static function context( \WC_Order $order, array $meta ): array {
		$place = (string) ( $meta['location_id'] ?? '' );
		$type  = 'pickup' === ( $meta['type'] ?? '' ) ? 'pickup' : 'delivery';
		$ctx   = Service::order_context( $order, array( 'location' => $place ) );
		if ( $type !== $ctx['type'] || $place !== $ctx['location_id'] ) {
			$extra             = PrepDays::in_order( $order );
			$ctx               = Service::ctx( $type, '', $place );
			$ctx['extra_days'] = $extra['days'];
			$ctx['extra_name'] = $extra['name'];
		}
		return $ctx;
	}

	/**
	 * What can be chosen instead: [ [ 'label' => date, 'options' => [ 'Y-m-d|slot' => label ] ], … ].
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function choices( \WC_Order $order ): array {
		$meta = Service::order_meta( $order );
		$ctx  = self::context( $order, $meta );
		if ( 'pickup' === $ctx['type'] && ! Service::location( $ctx['location_id'] ) ) {
			return array();
		}
		$now  = $meta['date'] . '|' . ( $meta['slot_id'] ?? '' );
		$fee  = round( (float) ( $meta['fee'] ?? 0 ), 2 );
		$out  = array();
		$uses = Service::uses_slots( $ctx );
		foreach ( Service::available_dates( $ctx, (int) $order->get_id() ) as $d ) {
			$options = array();
			if ( ! $uses ) {
				$options[ $d['date'] . '|' ] = Service::format_date( $d['date'] );
			}
			foreach ( $uses ? $d['slots'] : array() as $slot ) {
				if ( round( Service::fee_for( $ctx, array( 'date' => $d['date'], 'slot' => $slot['id'], 'location' => $ctx['location_id'] ) ), 2 ) === $fee ) {
					$options[ $d['date'] . '|' . $slot['id'] ] = Service::slot_text( $slot );
				}
			}
			unset( $options[ $now ] );
			if ( $options ) {
				$out[] = array( 'label' => $uses ? Service::format_date( $d['date'] ) : '', 'options' => $options );
			}
			if ( count( $out ) >= self::MAX_DATES ) {
				break;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------
	 * The link
	 * ---------------------------------------------------------------- */

	private static function token( \WC_Order $order ): string {
		return substr( hash_hmac( 'sha256', 'delivery-date|' . $order->get_id() . '|' . $order->get_order_key(), wp_salt( 'auth' ) ), 0, 32 );
	}

	/** Where the customer changes the date: the order in My Account, or the confirmation page for guests. */
	public static function url( \WC_Order $order ): string {
		$url = $order->get_customer_id() ? $order->get_view_order_url() : add_query_arg( self::ARG, self::token( $order ), $order->get_checkout_order_received_url() );
		return $url . '#paga-delivery';
	}

	/** The link came by email to the address of the order, so asking for that address again proves nothing more. */
	public function verified_by_link( $required, $order = null ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The value is itself a signed token.
		$token = isset( $_GET[ self::ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::ARG ] ) ) : '';
		return $required && '' !== $token && $order instanceof \WC_Order && ! $order->get_customer_id() && self::open_until( $order ) && hash_equals( self::token( $order ), $token ) ? false : $required;
	}

	/* ------------------------------------------------------------------
	 * Form
	 * ---------------------------------------------------------------- */

	/** The form below the delivery details; '' when there is nothing to change. */
	public static function form( \WC_Order $order ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a message.
		$result = isset( $_GET[ self::RESULT ] ) ? sanitize_key( wp_unslash( $_GET[ self::RESULT ] ) ) : '';
		$until  = self::open_until( $order );
		if ( ! $until && '' === $result ) {
			return '';
		}
		$choices = $until ? self::choices( $order ) : array();
		$notes   = array(
			'changed' => array( 'status', __( 'Your new date is saved.', 'paga' ) ),
			'taken'   => array( 'alert', __( 'That date or time has just been taken. Please choose another one.', 'paga' ) ),
			'late'    => array( 'alert', __( 'It is too late to change the date of this order. Please contact us.', 'paga' ) ),
			'expired' => array( 'alert', __( 'That did not work. Please try again.', 'paga' ) ),
		);
		return Templates::render(
			'delivery/change-date',
			array(
				'order'   => $order,
				'choices' => $choices,
				/* translators: %s: date and time */
				'until'   => $until ? sprintf( __( 'You can change it until %s.', 'paga' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $until->getTimestamp(), Service::tz() ) ) : '',
				'message' => $notes[ $result ] ?? array(),
				'open'    => isset( $_GET[ self::ARG ] ) && 'changed' !== $result, // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only opens the list.
				'token'   => self::token( $order ),
				'action'  => self::ACTION,
			),
			false
		);
	}

	/** The form was sent. */
	public function handle(): void {
		if ( ! isset( $_POST[ self::ACTION ], $_POST['order'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked below.
			return;
		}
		$order = wc_get_order( absint( $_POST['order'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked below.
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked below.
		if ( ! $order instanceof \WC_Order || ! hash_equals( self::token( $order ), $token ) || ( $order->get_customer_id() && get_current_user_id() !== $order->get_customer_id() ) ) {
			return;
		}
		$nonce  = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		$choice = isset( $_POST['choice'] ) ? sanitize_text_field( wp_unslash( $_POST['choice'] ) ) : '';
		$result = wp_verify_nonce( $nonce, self::ACTION . $order->get_id() ) ? self::change( $order, $choice ) : 'expired';
		$url    = explode( '#', self::url( $order ) );
		nocache_headers();
		wp_safe_redirect( add_query_arg( self::RESULT, $result, $url[0] ) . '#paga-delivery' );
		exit;
	}

	/**
	 * Move the order to another date.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $choice "Y-m-d|slot id".
	 * @return string changed | taken | late.
	 */
	public static function change( \WC_Order $order, string $choice ): string {
		if ( ! self::open_until( $order ) ) {
			return 'late';
		}
		$old = Service::order_meta( $order );
		$ctx = self::context( $order, $old );
		list( $date, $slot ) = array_pad( explode( '|', $choice, 2 ), 2, '' );
		if ( ! Config::is_date( $date ) || ! Bookings::lock( 'pickup' === $ctx['type'] ? 'pickup' : 'delivery', (string) $ctx['location_id'], $date ) ) {
			return 'taken';
		}
		try {
			Service::flush_memo();
			$offered = false;
			foreach ( self::choices( $order ) as $group ) {
				$offered = $offered || isset( $group['options'][ $choice ] );
			}
			if ( ! $offered ) {
				return 'taken';
			}
			$meta        = Service::build_meta( $ctx, array( 'date' => $date, 'slot' => $slot, 'location' => $ctx['location_id'] ) );
			$meta['fee'] = (float) ( $old['fee'] ?? 0 );
			OrderEditor::store( $order, $meta );
		} finally {
			Bookings::unlock_all();
		}
		$new = self::in_words( $meta );
		// A note to the customer: WooCommerce emails it to them, and My Account shows it.
		/* translators: %s: the new delivery details, e.g. "Delivery date: Monday, January 4, 2027; Delivery time: 09:00–12:00" */
		$order->add_order_note( sprintf( __( 'You changed your date. %s', 'paga' ), $new ), 1 );
		self::tell_shop( $order, self::in_words( $old ), $new );
		/** This action is documented in OrderEditor::apply(). */
		do_action( 'pagapress_delivery_changed', (int) $order->get_id(), $meta, $old, $order );
		return 'changed';
	}

	private static function in_words( array $meta ): string {
		$rows = array();
		foreach ( Service::display_rows( $meta ) as $row ) {
			$rows[] = $row[0] . ': ' . str_replace( "\n", ', ', $row[1] );
		}
		return implode( '; ', $rows );
	}

	private static function tell_shop( \WC_Order $order, string $old, string $new ): void {
		$settings = (array) get_option( 'woocommerce_new_order_settings', array() );
		$to       = ! empty( $settings['recipient'] ) ? (string) $settings['recipient'] : (string) get_option( 'admin_email' );
		/* translators: %s: order number */
		$subject = sprintf( __( 'Order %s: the customer chose another date', 'paga' ), $order->get_order_number() );
		$body    = '<p><strong>' . esc_html__( 'New', 'paga' ) . '</strong><br />' . esc_html( $new ) . '</p><p><strong>' . esc_html__( 'Before', 'paga' ) . '</strong><br />' . esc_html( $old ) . '</p><p><a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html__( 'Open the order', 'paga' ) . '</a></p>';
		WC()->mailer()->send( (string) apply_filters( 'pagapress_delivery_changed_recipient', $to, $order ), $subject, WC()->mailer()->wrap_message( $subject, $body ) );
	}
}
