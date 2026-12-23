<?php
/**
 * Order screen: change (or set, or remove) the delivery / pickup date and time slot of an order.
 *
 * The fields sit inside WooCommerce's order form, so they are saved with "Update". The merchant decides: a change
 * is never blocked by capacity or lead time, but an over-capacity slot is flagged in the order note.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Delivery;

defined( 'ABSPATH' ) || exit;

final class OrderEditor {

	/** Order meta: the order came in without a required date / time. Holds the wallet type, or NO_PICKER. */
	const META_MISSING = '_pagapress_delivery_missing';

	/** META_MISSING value: the date picker was not shown at checkout. */
	const NO_PICKER = 'no_picker';

	public function hooks(): void {
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( $this, 'render' ), 20 );
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save' ), 60 );
	}

	/**
	 * wc_get_orders() arguments that select the flagged orders. The two order storages take the condition
	 * differently: HPOS reads meta_query, legacy storage reads meta_key / meta_compare (and warns on meta_query).
	 */
	public static function missing_args(): array {
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		if ( $hpos ) {
			return array(
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Capped admin query.
					array(
						'key'     => self::META_MISSING,
						'compare' => 'EXISTS',
					),
				),
			);
		}
		return array(
			'meta_key'     => self::META_MISSING, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Capped admin query.
			'meta_compare' => 'EXISTS',
		);
	}

	/** @param \WC_Order $order Order. */
	public function render( $order ): void {
		if ( ! $order instanceof \WC_Order || ! current_user_can( AdminPage::CAP ) ) {
			return;
		}
		$meta    = Service::order_meta( $order );
		$current = empty( $meta['date'] ) ? '' : Schedule::target_value( (string) ( $meta['type'] ?? 'delivery' ), (string) ( $meta['location_id'] ?? '' ), (string) ( $meta['slot_id'] ?? '' ) );
		$groups  = self::groups();
		$known   = false;
		foreach ( $groups as $g ) {
			$known = $known || isset( $g['options'][ $current ] );
		}

		echo '<div class="pagapress-delivery-order-edit" style="clear:both;padding-top:12px;">';
		$missing = (string) $order->get_meta( self::META_MISSING );
		if ( '' !== $missing ) {
			$why = self::NO_PICKER === $missing
				? __( 'The date picker was not shown at checkout. Agree a delivery date and time with the customer and set it here.', 'paga' )
				: __( 'Paid with express pay before a delivery date or time was chosen. Agree one with the customer and set it here.', 'paga' );
			echo '<p class="pagapress-delivery-order-missing" style="color:#8a2424;"><strong>' . esc_html( $why ) . '</strong></p>';
		}
		echo '<p class="form-field form-field-wide"><label for="pagapress_delivery_date">' . esc_html__( 'Delivery / pickup date', 'paga' ) . '</label>';
		echo '<input type="date" id="pagapress_delivery_date" name="pagapress_delivery_date" value="' . esc_attr( (string) ( $meta['date'] ?? '' ) ) . '" /></p>';
		echo '<p class="form-field form-field-wide"><label for="pagapress_delivery_target">' . esc_html__( 'Method and time', 'paga' ) . '</label>';
		echo '<select id="pagapress_delivery_target" name="pagapress_delivery_target">';
		if ( '' !== $current && ! $known ) {
			// A slot or location that was removed from the editor since: keep it selectable so saving changes nothing.
			echo '<option value="' . esc_attr( $current ) . '" selected>' . esc_html__( 'Current choice (no longer offered)', 'paga' ) . '</option>';
		}
		foreach ( $groups as $g ) {
			echo '<optgroup label="' . esc_attr( $g['label'] ) . '">';
			foreach ( $g['options'] as $value => $label ) {
				echo '<option value="' . esc_attr( $value ) . '"' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</optgroup>';
		}
		echo '</select></p>';
		echo '<p class="description">' . esc_html__( 'Empty the date to remove the booking. Saved with the order; capacity is not enforced here.', 'paga' ) . '</p>';
		echo '<input type="hidden" name="pagapress_delivery_edit" value="1" /></div>';
	}

	/**
	 * Delivery and every enabled pickup location, each with "no time slot" and its slots.
	 *
	 * @return array[] [ ['label' => string, 'options' => [ value => label ]], … ]
	 */
	public static function groups(): array {
		$contexts = array( Service::ctx( 'delivery' ) );
		foreach ( Service::locations() as $l ) {
			$contexts[] = Service::ctx( 'pickup', '', $l['id'] );
		}
		$out = array();
		foreach ( $contexts as $ctx ) {
			$loc     = 'pickup' === $ctx['type'] ? Service::location( $ctx['location_id'] ) : null;
			$options = array( Schedule::target_value( $ctx['type'], $ctx['location_id'], '' ) => __( 'No time slot', 'paga' ) );
			foreach ( Service::rules( $ctx )['slots'] as $slot ) {
				$options[ Schedule::target_value( $ctx['type'], $ctx['location_id'], (string) $slot['id'] ) ] = Service::slot_label( $slot );
			}
			$out[] = array(
				/* translators: %s: location name. */
				'label'   => $loc ? sprintf( __( 'Pickup: %s', 'paga' ), $loc['name'] ) : __( 'Delivery', 'paga' ),
				'options' => $options,
			);
		}
		return $out;
	}

	/** @param int $order_id Order id (WooCommerce has verified the nonce and the capability). */
	public function save( $order_id ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- woocommerce_process_shop_order_meta runs after WooCommerce checked woocommerce_meta_nonce.
		if ( empty( $_POST['pagapress_delivery_edit'] ) || ! current_user_can( AdminPage::CAP ) ) {
			return;
		}
		$date   = isset( $_POST['pagapress_delivery_date'] ) ? sanitize_text_field( wp_unslash( $_POST['pagapress_delivery_date'] ) ) : '';
		$target = isset( $_POST['pagapress_delivery_target'] ) ? sanitize_text_field( wp_unslash( $_POST['pagapress_delivery_target'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order ) {
			self::apply( $order, $date, $target );
		}
	}

	/** Write the new date into the order and the bookings. */
	public static function store( \WC_Order $order, array $meta ): void {
		$order->update_meta_data( Service::META_KEY, $meta );
		Service::sync_plain_meta( $order, $meta );
		$order->delete_meta_data( self::META_MISSING );
		$order->save_meta_data();
		Bookings::reserve( (int) $order->get_id(), Service::booking_from_meta( $meta ) );
		if ( in_array( $order->get_status(), Module::release_statuses(), true ) ) {
			Bookings::set_status( (int) $order->get_id(), Bookings::RELEASED );
		}
		Service::flush_memo();
	}

	/**
	 * Set, change or remove the booking of an order.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $date   Y-m-d, '' to remove.
	 * @param string    $target Schedule::target_value().
	 * @return string 'unchanged' | 'removed' | 'changed' | 'invalid'.
	 */
	public static function apply( \WC_Order $order, string $date, string $target ): string {
		$order_id = (int) $order->get_id();
		$old      = Service::order_meta( $order );

		if ( '' === $date ) {
			if ( empty( $old['date'] ) ) {
				return 'unchanged';
			}
			$order->delete_meta_data( Service::META_KEY );
			Service::sync_plain_meta( $order, array() );
			$order->save_meta_data();
			Bookings::delete( $order_id );
			Service::flush_memo();
			$order->add_order_note( __( 'Delivery / pickup date removed.', 'paga' ), 0, true );
			do_action( 'pagapress_delivery_changed', $order_id, array(), $old, $order );
			return 'removed';
		}

		$t = Schedule::target( $target );
		if ( ! Config::is_date( $date ) || null === $t || ( 'pickup' === $t['type'] && ! Service::location( $t['location_id'] ) ) ) {
			return 'invalid';
		}
		if ( ! empty( $old['date'] ) && $old['date'] === $date && ( $old['type'] ?? 'delivery' ) === $t['type'] && (string) ( $old['location_id'] ?? '' ) === $t['location_id'] && (string) ( $old['slot_id'] ?? '' ) === $t['slot_id'] ) {
			// An order from before the plain metas gets them when it is saved.
			if ( '' === (string) $order->get_meta( '_paga_delivery_date' ) ) {
				Service::sync_plain_meta( $order, $old );
				$order->save_meta_data();
			}
			return 'unchanged';
		}
		$ctx = Service::ctx( $t['type'], '', $t['location_id'] );
		if ( '' !== $t['slot_id'] && ! Service::slot_def( $ctx, $t['slot_id'] ) ) {
			return 'invalid';
		}
		$meta = Service::build_meta(
			$ctx,
			array(
				'date'     => $date,
				'slot'     => $t['slot_id'],
				'location' => $t['location_id'],
			)
		);
		// The slot fee is part of what the customer paid: a change by the shop does not rewrite it.
		$meta['fee'] = isset( $old['fee'] ) ? (float) $old['fee'] : 0.0;

		$code = Service::engine( $ctx )->check( $date, $t['slot_id'], Service::now(), Service::booked( $ctx, $order_id ) );
		self::store( $order, $meta );

		$rows = array();
		foreach ( Service::display_rows( $meta ) as $row ) {
			$rows[] = $row[0] . ': ' . str_replace( "\n", ', ', $row[1] );
		}
		/* translators: %s: the new delivery details, e.g. "Delivery date: Monday, January 4, 2027; Delivery time: 09:00–12:00". */
		$note = sprintf( __( 'Delivery / pickup changed by the shop. %s', 'paga' ), implode( '; ', $rows ) );
		if ( in_array( $code, array( 'slot_full', 'day_full' ), true ) ) {
			$note .= ' ' . __( 'Note: this is now over capacity.', 'paga' );
		}
		// Too early for a slow product: the shop decides, so this only warns. Counted from the day of the order.
		$extra   = PrepDays::in_order( $order );
		$created = $order->get_date_created();
		if ( $extra['days'] > 0 && $created ) {
			$earliest = Service::engine( array_merge( $ctx, array( 'extra_days' => $extra['days'] ) ) )->earliest( new \DateTimeImmutable( '@' . $created->getTimestamp() ) )->format( 'Y-m-d' );
			if ( $date < $earliest ) {
				/* translators: 1: product name, 2: number of days, 3: date. */
				$note .= ' ' . sprintf( _n( 'Note: “%1$s” needs %2$d extra preparation day; the earliest date for this order was %3$s.', 'Note: “%1$s” needs %2$d extra preparation days; the earliest date for this order was %3$s.', $extra['days'], 'paga' ), $extra['name'], $extra['days'], Service::format_date( $earliest ) );
			}
		}
		$order->add_order_note( $note, 0, true );
		/**
		 * The delivery / pickup booking of an order was changed: by the shop on the order screen, or by the customer.
		 *
		 * @param int       $order_id Order id.
		 * @param array     $meta     New _pagapress_delivery meta ([] when removed).
		 * @param array     $old      Previous meta ([] when there was none).
		 * @param \WC_Order $order    Order.
		 */
		do_action( 'pagapress_delivery_changed', $order_id, $meta, $old, $order );
		return 'changed';
	}
}
