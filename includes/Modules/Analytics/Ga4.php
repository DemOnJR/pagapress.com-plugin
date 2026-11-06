<?php
/**
 * Pure GA4 ecommerce payload builders (dataLayer format).
 *
 * Input lines are plain arrays so this is testable without WooCommerce:
 * ['id'=>int,'sku'=>string,'name'=>string,'price'=>float (unit),'qty'=>int,'category'=>string,'variant'=>string].
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Analytics;

defined( 'ABSPATH' ) || exit;

final class Ga4 {

	/**
	 * @param array $lines Line arrays.
	 * @return array GA4 items.
	 */
	public static function items( array $lines ): array {
		$items = array();
		foreach ( $lines as $index => $line ) {
			$sku  = isset( $line['sku'] ) ? trim( (string) $line['sku'] ) : '';
			$item = array(
				'item_id'   => '' !== $sku ? $sku : (string) ( $line['id'] ?? '' ),
				'item_name' => (string) ( $line['name'] ?? '' ),
				'price'     => round( (float) ( $line['price'] ?? 0 ), 2 ),
				'quantity'  => max( 1, (int) ( $line['qty'] ?? 1 ) ),
				'index'     => (int) $index,
			);
			if ( ! empty( $line['category'] ) ) {
				$item['item_category'] = (string) $line['category'];
			}
			if ( ! empty( $line['variant'] ) ) {
				$item['item_variant'] = (string) $line['variant'];
			}
			$items[] = $item;
		}
		return $items;
	}

	/** Sum of price × quantity of GA4 items. */
	public static function value( array $items ): float {
		$total = 0.0;
		foreach ( $items as $item ) {
			$total += (float) $item['price'] * (int) $item['quantity'];
		}
		return round( $total, 2 );
	}

	/**
	 * Generic ecommerce event (begin_checkout, add_shipping_info, add_payment_info).
	 *
	 * @param string $event    GA4 event name.
	 * @param string $currency ISO currency.
	 * @param array  $lines    Line arrays.
	 * @param array  $extra    Extra ecommerce keys (coupon, shipping_tier, payment_type).
	 */
	public static function event( string $event, string $currency, array $lines, array $extra = array() ): array {
		$items = self::items( $lines );
		return array(
			'event'     => $event,
			'ecommerce' => array_merge(
				array(
					'currency' => $currency,
					'value'    => self::value( $items ),
					'items'    => $items,
				),
				array_filter(
					$extra,
					static function ( $v ) {
						return '' !== $v && null !== $v;
					}
				)
			),
		);
	}

	/**
	 * Purchase event.
	 *
	 * @param array $order ['id'=>..,'currency'=>..,'total'=>..,'tax'=>..,'shipping'=>..,'coupon'=>..,'lines'=>[...]].
	 */
	public static function purchase( array $order ): array {
		$ecommerce = array(
			'transaction_id' => (string) ( $order['id'] ?? '' ),
			'currency'       => (string) ( $order['currency'] ?? '' ),
			'value'          => round( (float) ( $order['total'] ?? 0 ), 2 ),
			'tax'            => round( (float) ( $order['tax'] ?? 0 ), 2 ),
			'shipping'       => round( (float) ( $order['shipping'] ?? 0 ), 2 ),
			'items'          => self::items( (array) ( $order['lines'] ?? array() ) ),
		);
		if ( ! empty( $order['coupon'] ) ) {
			$ecommerce['coupon'] = (string) $order['coupon'];
		}
		return array(
			'event'     => 'purchase',
			'ecommerce' => $ecommerce,
		);
	}
}
