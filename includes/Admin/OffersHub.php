<?php
/**
 * PagaPress → Offers → All offers: every order bump and after-purchase offer in one list with the same columns,
 * for the same date range, plus a short guide to which kind of offer fits which goal.
 *
 * @package PagaPress
 */

namespace PagaPress\Admin;

defined( 'ABSPATH' ) || exit;

final class OffersHub {

	/**
	 * Add range figures to offer rows (pure).
	 *
	 * @param array $items Rows with at least type ('bump'|'upsell') and id.
	 * @param array $by    ToolStats::by_object() result for the *_view, *_accept and *_revenue events.
	 * @return array Rows with shown, accepted, rate, orders, revenue, sorted by revenue then accepts.
	 */
	public static function with_stats( array $items, array $by ): array {
		foreach ( $items as &$row ) {
			$p               = $row['type'];
			$id              = (int) $row['id'];
			$row['shown']    = (int) ( $by[ $p . '_view' ][ $id ]['count'] ?? 0 );
			$row['accepted'] = (int) ( $by[ $p . '_accept' ][ $id ]['count'] ?? 0 );
			$row['rate']     = ToolStats::rate( $row['accepted'], $row['shown'] );
			$row['orders']   = (int) ( $by[ $p . '_revenue' ][ $id ]['count'] ?? 0 );
			$row['revenue']  = round( (float) ( $by[ $p . '_revenue' ][ $id ]['sum'] ?? 0 ), 2 );
		}
		unset( $row );
		usort(
			$items,
			static function ( $a, $b ) {
				return array( $b['revenue'], $b['accepted'], $b['shown'] ) <=> array( $a['revenue'], $a['accepted'], $a['shown'] );
			}
		);
		return $items;
	}

	/** Bumps and after-purchase offers of the tools that are on, without figures. */
	private static function items( array $enabled ): array {
		$items = array();
		$now   = time();
		if ( in_array( 'bumps', $enabled, true ) && class_exists( '\PagaPress\Modules\Bumps\Repository' ) ) {
			$slots = \PagaPress\Modules\Bumps\AdminPage::slot_labels();
			foreach ( \PagaPress\Modules\Bumps\Repository::all() as $bump ) {
				$c = $bump['config'];
				if ( ! $c['active'] ) {
					$status = __( 'Inactive', 'pagapress' );
				} elseif ( ! \PagaPress\Modules\Bumps\BumpConfig::in_schedule( $c, $now ) ) {
					$status = $c['start'] && $now < $c['start'] ? __( 'Scheduled', 'pagapress' ) : __( 'Ended', 'pagapress' );
				} else {
					$status = __( 'Active', 'pagapress' );
				}
				$items[] = array(
					'type'   => 'bump',
					'id'     => (int) $bump['id'],
					'title'  => $bump['title'] ? $bump['title'] : ( $c['headline'] ? $c['headline'] : __( '(no title)', 'pagapress' ) ),
					'where'  => $slots[ $c['slot'] ] ?? $c['slot'],
					'status' => $status,
					'url'    => add_query_arg( array( 'page' => 'pagapress-bumps', 'tab' => 'bumps', 'action' => 'edit', 'id' => (int) $bump['id'] ), admin_url( 'admin.php' ) ),
				);
			}
		}
		if ( in_array( 'upsells', $enabled, true ) && class_exists( '\PagaPress\Modules\Upsells\Offers' ) ) {
			$posts = get_posts(
				array(
					'post_type'      => \PagaPress\Modules\Upsells\Offers::CPT,
					'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
					'posts_per_page' => 100,
					'no_found_rows'  => true,
				)
			);
			foreach ( $posts as $post ) {
				$status  = get_post_status_object( $post->post_status );
				$items[] = array(
					'type'   => 'upsell',
					'id'     => (int) $post->ID,
					'title'  => $post->post_title ? $post->post_title : __( '(no title)', 'pagapress' ),
					'where'  => __( 'Thank-you page', 'pagapress' ),
					'status' => 'publish' === $post->post_status ? __( 'Active', 'pagapress' ) : ( $status ? $status->label : $post->post_status ),
					'url'    => (string) get_edit_post_link( $post->ID, 'raw' ),
				);
			}
		}
		return $items;
	}

	public static function render( array $enabled ): void {
		$types = array(
			'bump'   => __( 'Order bump', 'pagapress' ),
			'upsell' => __( 'After-purchase offer', 'pagapress' ),
		);
		self::guide( $enabled );

		$items = self::items( $enabled );
		$dated = ToolStats::available();
		$days  = ToolStats::days( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display filter.
		$by    = array();
		if ( $dated ) {
			$events = array( 'bump_view', 'bump_accept', 'bump_revenue', 'upsell_view', 'upsell_accept', 'upsell_revenue' );
			$p      = ToolStats::period( $events, $days );
			$c      = $p['cur'];
			$v      = $p['prev'];
			$sum    = static function ( array $t, string $suffix, string $field = 'count' ): float {
				return ToolStats::get( $t, 'bump_' . $suffix, $field ) + ToolStats::get( $t, 'upsell_' . $suffix, $field );
			};
			Shell::range_picker( $days, array( 'page' => 'pagapress-bumps', 'tab' => 'all' ) );
			$rate_c = ToolStats::rate( $sum( $c, 'accept' ), $sum( $c, 'view' ) );
			$rate_v = ToolStats::rate( $sum( $v, 'accept' ), $sum( $v, 'view' ) );
			Shell::cards(
				array(
					ToolStats::card( __( 'Offers shown', 'pagapress' ), number_format_i18n( $sum( $c, 'view' ) ), $sum( $c, 'view' ), $sum( $v, 'view' ) ),
					ToolStats::card( __( 'Accepted', 'pagapress' ), number_format_i18n( $sum( $c, 'accept' ) ), $sum( $c, 'accept' ), $sum( $v, 'accept' ) ),
					ToolStats::card( __( 'Accept rate', 'pagapress' ), ToolStats::pct( $rate_c ), (float) $rate_c, (float) $rate_v, __( 'Accepted ÷ shown, all offers', 'pagapress' ) ),
					ToolStats::card( __( 'Revenue added', 'pagapress' ), ToolStats::money( $sum( $c, 'revenue', 'sum' ) ), $sum( $c, 'revenue', 'sum' ), $sum( $v, 'revenue', 'sum' ), __( 'Bump lines + paid after-purchase orders', 'pagapress' ) ),
				),
				__( 'All offer results', 'pagapress' ),
				$days
			);
			$by = ToolStats::by_object( $events, $p['range']['from'], $p['range']['to'] );
		} else {
			ToolStats::unavailable_note();
		}
		$rows = self::with_stats( $items, $by );

		/* translators: %d: number of days */
		echo '<h2>' . esc_html( $dated ? sprintf( __( 'All offers (figures for the last %d days)', 'pagapress' ), $days ) : __( 'All offers', 'pagapress' ) ) . '</h2>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No offers yet. Pick a kind above to create your first one.', 'pagapress' ) . '</p>';
			return;
		}
		$cols = array( __( 'Offer', 'pagapress' ), __( 'Kind', 'pagapress' ), __( 'Shown in', 'pagapress' ), __( 'Status', 'pagapress' ) );
		if ( $dated ) {
			$cols = array_merge( $cols, array( __( 'Shown', 'pagapress' ), __( 'Accepted', 'pagapress' ), __( 'Accept rate', 'pagapress' ), __( 'Orders', 'pagapress' ), __( 'Revenue added', 'pagapress' ) ) );
		}
		echo '<table class="widefat striped pagapress-offers-all"><thead><tr>';
		foreach ( $cols as $col ) {
			echo '<th scope="col">' . esc_html( $col ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr><th scope="row"><a href="' . esc_url( $r['url'] ) . '">' . esc_html( $r['title'] ) . '</a></th>';
			echo '<td>' . esc_html( $types[ $r['type'] ] ) . '</td><td>' . esc_html( $r['where'] ) . '</td><td>' . esc_html( $r['status'] ) . '</td>';
			if ( $dated ) {
				echo '<td>' . esc_html( number_format_i18n( $r['shown'] ) ) . '</td><td>' . esc_html( number_format_i18n( $r['accepted'] ) ) . '</td><td>' . esc_html( ToolStats::pct( $r['rate'] ) ) . '</td><td>' . esc_html( number_format_i18n( $r['orders'] ) ) . '</td><td>' . esc_html( ToolStats::money( $r['revenue'] ) ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Revenue added is the bump line (excluding tax) for order bumps, and the paid linked order for after-purchase offers.', 'pagapress' ) . '</p>';
	}

	/** Which kind of offer fits which goal, each with a button to create one. */
	private static function guide( array $enabled ): void {
		$kinds = array();
		if ( in_array( 'bumps', $enabled, true ) ) {
			$kinds[] = array( __( 'Order bump', 'pagapress' ), __( 'A tick-box add-on in the checkout or side cart, added to the order they are placing. Best for small, related extras.', 'pagapress' ), admin_url( 'admin.php?page=pagapress-bumps&tab=bumps&action=new' ), __( 'Add order bump', 'pagapress' ) );
		}
		if ( in_array( 'upsells', $enabled, true ) ) {
			$kinds[] = array( __( 'After-purchase offer', 'pagapress' ), __( 'One offer on the thank-you page, after they paid. Accepting creates a linked order. Best for a bigger item, since it cannot put the first order at risk.', 'pagapress' ), admin_url( 'post-new.php?post_type=' . \PagaPress\Modules\Upsells\Offers::CPT ), __( 'Add offer', 'pagapress' ) );
			$kinds[] = array( __( 'Next-order coupon', 'pagapress' ), __( 'A coupon given after the order to bring the customer back. Set up under Settings.', 'pagapress' ), admin_url( 'admin.php?page=pagapress-bumps&tab=settings' ), __( 'Set up coupon', 'pagapress' ) );
		}
		if ( in_array( 'promotions', $enabled, true ) ) {
			$kinds[] = array( __( 'Automatic discount', 'pagapress' ), __( 'A sale, quantity tier, buy X get Y or free shipping applied by itself in the cart. Lives under Discounts.', 'pagapress' ), admin_url( 'admin.php?page=pagapress-promotions' ), __( 'Open Discounts', 'pagapress' ) );
		}
		if ( ! $kinds ) {
			return;
		}
		echo '<details class="pagapress-guide"><summary>' . esc_html__( 'Which kind of offer do I need?', 'pagapress' ) . '</summary><ul class="pagapress-tools">';
		foreach ( $kinds as $k ) {
			echo '<li class="pagapress-tool pagapress-guide__item"><div><strong class="pagapress-tool__title">' . esc_html( $k[0] ) . '</strong><span class="pagapress-tool__desc">' . esc_html( $k[1] ) . '</span><a class="button" href="' . esc_url( $k[2] ) . '">' . esc_html( $k[3] ) . '</a></div></li>';
		}
		echo '</ul></details>';
	}
}
