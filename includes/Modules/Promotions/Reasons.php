<?php
/**
 * Why a promotion did not apply, or gave less than usual: the engine's codes as sentences for the shop owner.
 *
 * Unit-tested in tests/unit/PromotionsEngineTest.php.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

defined( 'ABSPATH' ) || exit;

final class Reasons {

	/**
	 * @param string $reason Codes of the engine, separated by commas.
	 * @param array  $trace  All entries, for the names of other promotions.
	 */
	public static function text( string $reason, array $trace = array() ): string {
		return implode( ' ', array_filter( array_map( static function ( $code ) use ( $trace ) { return self::sentence( $code, $trace ); }, explode( ',', $reason ) ) ) );
	}

	private static function sentence( string $code, array $trace ): string {
		list( $what, $more ) = array_pad( explode( ':', $code, 2 ), 2, '' );
		if ( 'exclusive_all' === $what || 'exclusive_phase' === $what ) {
			$names = array_column( $trace, 'name', 'id' );
			$name  = (string) ( $names[ (int) $more ] ?? '' );
			$name  = '' !== $name ? $name : '#' . (int) $more;
			return 'exclusive_all' === $what
				? sprintf( /* translators: %s: name of another promotion */ __( '"%s" allows no other discount.', 'paga' ), $name )
				: sprintf( /* translators: %s: name of another promotion */ __( '"%s" allows no other promotion of the same kind.', 'paga' ), $name );
		}
		if ( 'condition' === $what ) {
			$names = AdminPage::conditions();
			/* translators: %s: a condition, such as "The cart is worth" */
			return isset( $names[ $more ] ) ? sprintf( __( 'Its condition was not met: %s.', 'paga' ), $names[ $more ] ) : __( 'Its conditions were not met.', 'paga' );
		}
		switch ( 'schedule' === $what ? $more : $what ) {
			case 'scheduled':
				return __( 'It had not started yet.', 'paga' );
			case 'expired':
				return __( 'It had ended.', 'paga' );
			case 'off_day':
				return __( 'It does not run on that day of the week.', 'paga' );
			case 'off_hours':
				return __( 'It does not run at that hour.', 'paga' );
			case 'empty_cart':
			case 'no_matching_items':
				return __( 'The cart had none of its products.', 'paga' );
			case 'individual_use_coupon':
				return __( 'The shopper used a coupon that cannot be combined.', 'paga' );
			case 'quantity_not_reached':
				return __( 'There were too few items for it.', 'paga' );
			case 'no_effect':
				return __( 'It would not have made anything cheaper.', 'paga' );
			case 'not_best_price':
				return __( 'Another promotion gave a better price.', 'paga' );
			case 'not_first_match':
				return __( 'Another promotion has a higher place in the order.', 'paga' );
			case 'limit_total':
				return __( 'It had been used as often as it may be.', 'paga' );
			case 'limit_customer':
				return __( 'The shopper had already used it as often as one customer may.', 'paga' );
			case 'capped':
				return __( 'It reached the most it can take off one order.', 'paga' );
			case 'order_cap':
				return __( 'The limit for one order was reached.', 'paga' );
			case 'floor':
				return __( 'The lowest price an item may be sold for was reached.', 'paga' );
			case 'zeroed':
				return __( 'After the limits nothing was left of it.', 'paga' );
		}
		return '';
	}
}
