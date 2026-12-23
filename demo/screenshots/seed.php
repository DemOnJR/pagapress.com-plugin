<?php
/**
 * Fills a throwaway copy of the demo shop with two months of made-up trade, for the screenshots: orders, order bumps,
 * promotions, recovered and abandoned carts, and deliveries. Run by run.sh (`wp eval-file`).
 */

use PagaPress\Install;
use PagaPress\Modules\Affiliates\Module as Affiliates;
use PagaPress\Modules\Analytics\Repository as Events;
use PagaPress\Modules\Bumps\Repository as Bumps;
use PagaPress\Modules\Delivery\Bookings;
use PagaPress\Modules\Delivery\Service as Delivery;
use PagaPress\Modules\Promotions\Orders as PromoOrders;
use PagaPress\Modules\Promotions\Repository as Promotions;
use PagaPress\Settings;

add_filter( 'pre_wp_mail', '__return_true' );
require dirname( __DIR__ ) . '/pagapress-demo.php';
if ( ! pagapress_demo_seed() ) {
	WP_CLI::error( 'The demo shop could not be set up.' );
}
mt_srand( 7 ); // The same shop every time.

$pick    = static function ( array $list ) {
	return $list[ mt_rand( 0, count( $list ) - 1 ) ];
};
$chance  = static function ( int $percent ): bool {
	return mt_rand( 1, 100 ) <= $percent;
};
$product = static function ( string $slug ): WC_Product {
	return wc_get_product( get_page_by_path( $slug, OBJECT, 'product' )->ID );
};
$people  = array(
	array( 'Giulia', 'Ferri', 'IT', 'Milano', 'Via Savona 18', '20144' ),
	array( 'Marco', 'Bassi', 'IT', 'Torino', 'Corso Francia 41', '10138' ),
	array( 'Elena', 'Conti', 'IT', 'Bologna', 'Via Zamboni 9', '40126' ),
	array( 'Jonas', 'Keller', 'DE', 'Köln', 'Aachener Straße 112', '50674' ),
	array( 'Lea', 'Hofmann', 'DE', 'Leipzig', 'Karl-Heine-Straße 60', '04229' ),
	array( 'Camille', 'Moreau', 'FR', 'Lyon', '14 rue Mercière', '69002' ),
	array( 'Hugo', 'Lambert', 'FR', 'Lille', '27 rue de Gand', '59800' ),
	array( 'Sanne', 'de Vries', 'NL', 'Utrecht', 'Oudegracht 201', '3511 NG' ),
	array( 'Inés', 'Navarro', 'ES', 'Valencia', 'Carrer de Sueca 33', '46006' ),
	array( 'Andrei', 'Popa', 'RO', 'Cluj-Napoca', 'Strada Horea 12', '400174' ),
	array( 'Marta', 'Sousa', 'PT', 'Porto', 'Rua do Almada 250', '4050-032' ),
	array( 'Clara', 'Winkler', 'AT', 'Wien', 'Neubaugasse 44', '1070' ),
);
$coffees = array( 'ethiopia-yirgacheffe', 'colombia-huila-decaf', 'brazil-cerrado' );
$gear    = array( 'ceramic-v60-dripper', 'gooseneck-kettle', 'aurora-enamel-mug' );
$bump    = array();
foreach ( Bumps::all() as $b ) {
	$bump[ (string) ( $b['title'] ?? '' ) ] = (int) $b['id'];
}
$filters_bump = $bump['Filters at checkout'];
$cart_bump    = $bump['Single origin in the side cart'];
$promo        = array();
foreach ( Promotions::all() as $rule ) {
	$promo[ $rule['type'] ] = $rule;
}
$events = new Events();
$event  = static function ( string $name, int $time, string $session, array $row = array() ) use ( $events ): void {
	$events->insert( $name, $row + array( 'session' => $session, 'order_id' => 0, 'object_id' => 0, 'value' => 0, 'meta' => array() ), gmdate( 'Y-m-d H:i:s', $time ) );
};
$tz       = wp_timezone();
$upcoming = array();
$recent   = array();

for ( $ago = 59; $ago >= 0; $ago-- ) {
	$day    = new DateTimeImmutable( "today -{$ago} days", $tz );
	$weight = in_array( $day->format( 'N' ), array( '6', '7' ), true ) ? 5 : 3;
	$count  = $weight + ( $ago < 30 ? 2 : 0 ) + mt_rand( 0, 2 );
	for ( $n = 0; $n < $count; $n++ ) {
		$time = $day->setTime( mt_rand( 8, 22 ), mt_rand( 0, 59 ) )->getTimestamp();
		if ( $time > time() - 600 ) {
			continue;
		}
		$who     = $pick( $people );
		$session = md5( "order $ago $n" );
		$order   = new WC_Order();
		$order->set_currency( 'EUR' );
		$order->set_created_via( 'checkout' );
		$order->set_date_created( $time );
		$address = array( 'first_name' => $who[0], 'last_name' => $who[1], 'country' => $who[2], 'city' => $who[3], 'address_1' => $who[4], 'postcode' => $who[5] );
		$order->set_address( $address + array( 'email' => sanitize_title( $who[0] ) . '.' . sanitize_title( $who[1] ) . '@example.com' ), 'billing' );
		$order->set_address( $address, 'shipping' );
		$gateway = $chance( 70 ) ? array( 'cod', 'Cash on delivery' ) : array( 'bacs', 'Direct bank transfer' );
		$order->set_payment_method( $gateway[0] );
		$order->set_payment_method_title( $gateway[1] );

		$saved = 0.0;
		$cups  = $chance( 45 ) ? 2 : 1;
		$bean  = $product( $pick( $coffees ) );
		$price = (float) $bean->get_price();
		$off   = $cups > 1 ? round( $price * $cups * 0.1, 2 ) : 0.0;
		$order->add_product( $bean, $cups, array( 'subtotal' => $price * $cups - $off, 'total' => $price * $cups - $off ) );
		if ( $chance( 38 ) ) {
			$order->add_product( $product( $pick( $gear ) ), 1 );
		}
		$took = array();
		foreach ( array( array( $filters_bump, 'paper-filters-100', 0.7, 31 ), array( $cart_bump, 'ethiopia-yirgacheffe', 0.85, 14 ) ) as $offer ) {
			if ( $chance( $offer[3] ) ) {
				$extra = $product( $offer[1] );
				$pay   = round( (float) $extra->get_price() * $offer[2], 2 );
				$item  = $order->get_item( $order->add_product( $extra, 1, array( 'subtotal' => $pay, 'total' => $pay ) ), false );
				$item->add_meta_data( '_pagapress_bump_id', $offer[0], true );
				$item->save();
				$took[ $offer[0] ] = $pay;
			}
		}
		$subtotal = array_sum( array_map( static function ( $item ) { return (float) $item->get_total(); }, $order->get_items() ) );
		$rate     = new WC_Order_Item_Shipping();
		$rate->set_props( array( 'method_title' => $subtotal >= 40 ? 'Free shipping' : 'Standard delivery', 'method_id' => $subtotal >= 40 ? 'free_shipping' : 'flat_rate', 'total' => $subtotal >= 40 ? 0 : 4.9 ) );
		$order->add_item( $rate );
		if ( $off > 0 ) {
			$rule = $promo['tiers'];
			$order->update_meta_data( PromoOrders::META, array( 'v' => 1, 'saved' => $off, 'items' => $off, 'coupons' => 0, 'shipping' => 0, 'sale' => 0, 'rules' => array( (int) $rule['id'] => array( 'name' => $rule['name'], 'label' => $rule['label'], 'phase' => 'item', 'type' => 'tiers', 'amount' => $off ) ), 'virtual' => array(), 'links' => array(), 'trace' => array(), 'currency' => 'EUR' ) );
			$order->update_meta_data( PromoOrders::TRACKED, $time );
		}
		$order->calculate_totals( false );
		$order->save();

		$id    = $order->get_id();
		$total = (float) $order->get_total();
		$event( 'checkout_view', $time - 300, $session );
		$event( 'step_view', $time - 240, $session, array( 'meta' => array( 'step' => 'shipping' ) ) );
		$event( 'step_view', $time - 120, $session, array( 'meta' => array( 'step' => 'payment' ) ) );
		$event( 'order_placed', $time, $session, array( 'order_id' => $id, 'value' => $total ) );
		$event( 'bump_view', $time - 120, $session, array( 'object_id' => $filters_bump ) );
		if ( $chance( 60 ) || isset( $took[ $cart_bump ] ) ) {
			$event( 'bump_view', $time - 400, $session, array( 'object_id' => $cart_bump ) );
		}
		foreach ( $took as $bump_id => $value ) {
			$event( 'bump_accept', $time - 100, $session, array( 'object_id' => $bump_id ) );
			$event( 'bump_revenue', $time, '', array( 'order_id' => $id, 'object_id' => $bump_id, 'value' => $value ) );
		}
		if ( $off > 0 ) {
			$event( 'promo_applied', $time, '', array( 'order_id' => $id, 'object_id' => (int) $promo['tiers']['id'], 'value' => $off ) );
		}
		$order->set_date_paid( $time );
		$order->set_status( $ago > 3 ? 'completed' : 'processing' );
		$order->save();
		if ( $ago < 4 ) {
			$upcoming[] = $order;
		}
		if ( $ago < 21 ) {
			$recent[] = array( $order, $who, $time );
		}
	}
	// Shoppers who looked at the checkout and left.
	for ( $n = 0; $n < (int) round( $count * 2.2 ); $n++ ) {
		$session = md5( "left $ago $n" );
		$time    = $day->setTime( mt_rand( 8, 22 ), mt_rand( 0, 59 ) )->getTimestamp();
		$event( 'checkout_view', $time, $session );
		if ( $chance( 62 ) ) {
			$event( 'step_view', $time + 60, $session, array( 'meta' => array( 'step' => 'shipping' ) ) );
			if ( $chance( 55 ) ) {
				$event( 'step_view', $time + 120, $session, array( 'meta' => array( 'step' => 'payment' ) ) );
				$event( 'bump_view', $time + 120, $session, array( 'object_id' => $filters_bump ) );
			}
		}
	}
}

// Cart recovery: carts at every stage, some of them brought back by a reminder.
global $wpdb;
$carts    = $wpdb->prefix . 'pagapress_carts';
$messages = $wpdb->prefix . 'pagapress_cart_messages';
$wpdb->query( "DELETE FROM {$carts}" );
$gmt   = static function ( int $time ): string {
	return gmdate( 'Y-m-d H:i:s', $time );
};
$cart  = static function ( array $who, string $status, int $time, array $more = array() ) use ( $wpdb, $carts, $gmt, $pick, $product, $coffees, $gear, $event ): int {
	static $n = 0;
	$items    = array();
	foreach ( array( array( $pick( $coffees ), mt_rand( 1, 3 ) ), array( $pick( $gear ), 1 ) ) as $line ) {
		$p       = $product( $line[0] );
		$price   = (float) $p->get_price();
		$items[] = array( 'product_id' => $p->get_id(), 'variation_id' => 0, 'quantity' => $line[1], 'variation' => array(), 'data' => array(), 'name' => $p->get_name(), 'sku' => $p->get_sku(), 'image' => (string) wp_get_attachment_image_url( $p->get_image_id(), 'woocommerce_thumbnail' ), 'meta' => '', 'categories' => $p->get_category_ids(), 'line_subtotal' => $price * $line[1], 'line_total' => $price * $line[1] );
	}
	$total = array_sum( array_column( $items, 'line_total' ) );
	$wpdb->insert(
		$carts,
		$more + array(
			'session_key'       => 'shot-' . ( ++$n ),
			'email'             => sanitize_title( $who[0] ) . '.' . sanitize_title( $who[1] ) . '@example.com',
			'first_name'        => $who[0],
			'last_name'         => $who[1],
			'cart_contents'     => wp_json_encode( $items ),
			'cart_hash'         => md5( wp_json_encode( $items ) . $n ),
			'coupons'           => '[]',
			'totals'            => wp_json_encode( array( 'subtotal' => $total, 'subtotal_tax' => 0, 'discount' => 0, 'shipping' => 0, 'tax' => 0, 'total' => $total ) ),
			'total'             => $total,
			'currency'          => 'EUR',
			'locale'            => 'en_US',
			'country'           => $who[2],
			'status'            => $status,
			'consent_source'    => 'notice',
			'consent_gmt'       => $gmt( $time ),
			'last_activity_gmt' => $gmt( $time ),
			'abandoned_at_gmt'  => $gmt( $time + 900 ),
			'created_gmt'       => $gmt( $time - 600 ),
			'updated_gmt'       => $gmt( $time ),
		)
	);
	$id = (int) $wpdb->insert_id;
	$event( 'cart_abandoned', $time + 900, '', array( 'object_id' => $id, 'value' => $total ) );
	return $id;
};
$sent = static function ( int $cart_id, int $steps, int $time, bool $clicked ) use ( $wpdb, $messages, $gmt ): void {
	foreach ( array( HOUR_IN_SECONDS, DAY_IN_SECONDS, 3 * DAY_IN_SECONDS ) as $i => $after ) {
		if ( $i < $steps ) {
			$wpdb->insert( $messages, array( 'cart_id' => $cart_id, 'step' => $i + 1, 'channel' => 'email', 'status' => 'sent', 'attempts' => 1, 'scheduled_gmt' => $gmt( $time + $after ), 'sent_gmt' => $gmt( $time + $after ), 'clicked_gmt' => $clicked && $i === $steps - 1 ? $gmt( $time + $after + 1200 ) : null, 'created_gmt' => $gmt( $time ) ) );
		}
	}
};
for ( $i = 0; $i < 26; $i++ ) {
	$time = time() - mt_rand( 5, 27 ) * DAY_IN_SECONDS - mt_rand( 0, 40000 );
	$sent( $cart( $pick( $people ), 'lost', $time, array( 'next_step' => 4 ) ), 3, $time, false );
}
foreach ( array_slice( array_filter( $recent, static function ( $r ) { return (float) $r[0]->get_total() > 25; } ), 0, 60 ) as $i => $r ) {
	if ( 0 !== $i % 5 ) {
		continue;
	}
	$start = $r[2] - DAY_IN_SECONDS - 5400;
	$total = (float) $r[0]->get_total();
	$sent( $cart( $r[1], 'recovered', $start, array( 'order_id' => $r[0]->get_id(), 'order_total' => $total, 'total' => $total, 'next_step' => 3 ) ), 0 === $i % 2 ? 2 : 1, $start, true );
	$event( 'cart_recovered', $r[2], '', array( 'order_id' => $r[0]->get_id(), 'value' => $total ) );
}
foreach ( array( 0.6, 1.4, 3, 5, 9, 22, 30, 47 ) as $i => $hours ) {
	$time = time() - (int) ( $hours * HOUR_IN_SECONDS );
	$done = $hours > 24 ? 2 : ( $hours > 1.5 ? 1 : 0 );
	$next = $time + array( HOUR_IN_SECONDS, DAY_IN_SECONDS, 3 * DAY_IN_SECONDS )[ $done ] + 900;
	$sent( $cart( $people[ $i ], 'abandoned', $time, array( 'next_step' => $done + 1, 'next_send_gmt' => $gmt( $next ) ) ), $done, $time, false );
}

// Deliveries of the coming days.
$slots = array( array( 'morning', '09:00', '12:00' ), array( 'afternoon', '14:00', '17:00' ) );
foreach ( $upcoming as $i => $order ) {
	$date = new DateTimeImmutable( 'tomorrow', $tz );
	$date = $date->modify( '+' . ( $i % 4 ) . ' days' );
	while ( '7' === $date->format( 'N' ) || in_array( $date->format( 'm-d' ), array( '12-25', '12-26' ), true ) ) {
		$date = $date->modify( '+1 day' );
	}
	$slot = $slots[ $i % 2 ];
	$wpdb->insert( Bookings::table(), array( 'order_id' => $order->get_id(), 'type' => 'delivery', 'location_id' => '', 'date' => $date->format( 'Y-m-d' ), 'slot_id' => $slot[0], 'status' => Bookings::RESERVED, 'created' => gmdate( 'Y-m-d H:i:s' ) ) );
	$order->update_meta_data( Delivery::META_KEY, array( 'type' => 'delivery', 'date' => $date->format( 'Y-m-d' ), 'slot_id' => $slot[0], 'slot_label' => '', 'slot_start' => $slot[1], 'slot_end' => $slot[2], 'location_id' => '', 'location_label' => '', 'location_address' => '', 'fee' => 0, 'timezone' => wp_timezone_string() ) );
	$order->save_meta_data();
}
// Affiliates: four partners with a code of their own, and commissions on recent orders.
Settings::set_module_enabled( 'affiliates', true );
Install::create_tables();
$service  = ( new Affiliates() )->services();
$partners = array(
	array( 'Nadia Rossetti', 'nadia', 'active', 12, 'NADIA10' ),
	array( 'Brew Notes', 'brew-notes', 'active', 10, 'BREWNOTES' ),
	array( 'Tomasz Zielinski', 'tomasz', 'active', 10, 'TOMASZ10' ),
	array( 'Café Atlas', 'cafe-atlas', 'pending', 10, '' ),
);
foreach ( $partners as $i => $partner ) {
	$user = wp_insert_user( array( 'user_login' => $partner[1], 'user_pass' => wp_generate_password(), 'user_email' => $partner[1] . '@example.com', 'display_name' => $partner[0], 'role' => 'customer' ) );
	$aff  = $service->repo()->insert_affiliate( array( 'user_id' => $user, 'slug' => $partner[1], 'status' => $partner[2], 'rate_type' => 'percent', 'rate' => $partner[3], 'payout_email' => $partner[1] . '@example.com', 'created_at' => $gmt( time() - ( 70 - 22 * $i ) * DAY_IN_SECONDS ) ) );
	if ( 'active' !== $partner[2] ) {
		continue;
	}
	$service->link_coupon( $aff, $partner[4] );
	foreach ( $recent as $n => $r ) {
		if ( $i === $n % 9 ) {
			$base = (float) $r[0]->get_total() - (float) $r[0]->get_shipping_total();
			$paid = round( $base * $partner[3] / 100, 2 );
			$service->repo()->insert_referral( array( 'affiliate_id' => $aff, 'order_id' => $r[0]->get_id(), 'medium' => $n % 2 ? 'link' : 'coupon', 'coupon_code' => $n % 2 ? '' : strtolower( $partner[4] ), 'base_amount' => $base, 'original_amount' => $paid, 'amount' => $paid, 'order_total' => (float) $r[0]->get_total(), 'currency' => 'EUR', 'status' => $r[2] < time() - 5 * DAY_IN_SECONDS ? 'approved' : 'pending' ) );
		}
	}
}
// The date picker inside the Shipping step, and a shop that is open: WooCommerce closes a new shop, and the demo's own answer
// ("it is open") would keep the option from being saved.
Settings::update_module( 'delivery', array( 'position' => 'after_customer_details' ) );
remove_filter( 'pre_option_woocommerce_coming_soon', 'pagapress_demo_no' );
update_option( 'woocommerce_coming_soon', 'no' );
WP_CLI::success( count( wc_get_orders( array( 'limit' => -1, 'return' => 'ids' ) ) ) . ' orders, ' . $wpdb->get_var( "SELECT COUNT(*) FROM {$carts}" ) . ' carts' );
