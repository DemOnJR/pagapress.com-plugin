<?php
/**
 * PagaPress → Promotions (page `pagapress-promotions`): rule list with status, schedule, usage and revenue impact,
 * plus a vanilla-JS editor (assets/js/promotions/admin.js) talking to the REST API in Rest.php.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

defined( 'ABSPATH' ) || exit;

final class AdminPage {

	const SLUG = 'pagapress-promotions';

	public function hooks(): void {
		add_action( 'pagapress_admin_enqueue', array( $this, 'enqueue' ) );
	}

	public function enqueue( $hook ): void {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'pagapress-promotions-admin', PAGAPRESS_URL . 'assets/css/promotions/admin.css', array(), \PagaPress\Assets::version( 'css/promotions/admin.css' ) );
		wp_enqueue_script( 'pagapress-promotions-admin', PAGAPRESS_URL . 'assets/js/promotions/admin.js', array(), \PagaPress\Assets::version( 'js/promotions/admin.js' ), true );

		$cats = array();
		foreach ( (array) get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => 500 ) ) as $t ) {
			if ( $t instanceof \WP_Term ) {
				$cats[] = array( 'id' => $t->term_id, 'name' => $t->name );
			}
		}
		$roles = array( array( 'id' => 'guest', 'name' => __( 'Guest (not logged in)', 'pagapress' ) ) );
		foreach ( wp_roles()->get_names() as $id => $name ) {
			$roles[] = array( 'id' => $id, 'name' => translate_user_role( $name ) );
		}
		$methods = array();
		if ( function_exists( 'WC' ) && WC()->shipping() ) {
			foreach ( WC()->shipping()->get_shipping_methods() as $id => $m ) {
				$methods[] = array( 'id' => $id, 'name' => $m->get_method_title() );
			}
		}
		$error = get_option( 'pagapress_promotions_last_error' );
		wp_localize_script(
			'pagapress-promotions-admin',
			'pagapressPromotions',
			array(
				'rest'       => esc_url_raw( rest_url( 'pagapress/v1/promotions' ) ),
				'nonce'      => wp_create_nonce( 'wp_rest' ),
				'rows'       => Rest::rows( \PagaPress\Admin\ToolStats::days( $_GET ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display filter.
				'days'       => \PagaPress\Admin\ToolStats::days( $_GET ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display filter.
				'templates'  => RuleSchema::templates(),
				'categories' => $cats,
				'roles'      => $roles,
				'methods'    => $methods,
				'currency'   => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES ),
				'timezone'   => wp_timezone_string(),
				'linkBase'   => home_url( '/' ),
				'pretty'     => (bool) \PagaPress\Settings::get( 'promotions', 'pretty_links' ) ? home_url( '/' . trim( (string) \PagaPress\Settings::get( 'promotions', 'pretty_base', 'go' ), '/' ) . '/' ) : '',
				'error'      => is_array( $error ) && ( time() - (int) $error['time'] ) < DAY_IN_SECONDS ? $error : null,
				'i18n'       => array(
					'saved'   => __( 'Promotion saved.', 'pagapress' ),
					'deleted' => __( 'Promotion deleted.', 'pagapress' ),
					'confirm' => __( 'Delete this promotion? Its usage history is kept.', 'pagapress' ),
					'error'   => __( 'Something went wrong. Please try again.', 'pagapress' ),
				),
			)
		);
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		// Header, tabs and the "Add promotion" button (#pagapress-promo-new) come from the shared admin shell.
		echo '<div class="pagapress-promo-admin">';
		echo '<p class="description">' . esc_html__( 'Automatic discounts, evaluated in this order: item price → quantity tiers → buy X get Y → cart discount → shipping → gifts. Lower priority numbers run first inside a phase. When several item rules match a line, the best price for the customer wins. Caps and the margin floor apply last.', 'pagapress' ) . '</p>';
		$this->render_stats();
		echo '<div id="pagapress-promo-notice" role="status" aria-live="polite"></div>';
		echo '<div id="pagapress-promo-app"><p>' . esc_html__( 'Loading…', 'pagapress' ) . '</p></div>';
		echo '<noscript><p>' . esc_html__( 'The promotions editor needs JavaScript.', 'pagapress' ) . '</p></noscript>';
		echo '</div>';
	}

	/** Range switch and cards: how many orders got a discount and what it cost (from the usage table). */
	private function render_stats(): void {
		$ts   = \PagaPress\Admin\ToolStats::class;
		$days = $ts::days( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display filter.
		$r    = $ts::range( $days, time(), $ts::offset() );
		$c    = Repository::totals( $r['from'], $r['to'] );
		$v    = Repository::totals( $r['prev_from'], $r['prev_to'] );
		$avg  = static function ( array $t ): float {
			return $t['orders'] > 0 ? $t['discount'] / $t['orders'] : 0.0;
		};
		\PagaPress\Admin\Shell::range_picker( $days, array( 'page' => self::SLUG ) );
		\PagaPress\Admin\Shell::cards(
			array(
				$ts::card( __( 'Orders with a discount', 'pagapress' ), number_format_i18n( $c['orders'] ), $c['orders'], $v['orders'] ),
				$ts::card( __( 'Discount given', 'pagapress' ), $ts::money( $c['discount'] ), $c['discount'], $v['discount'], __( 'What these promotions cost you', 'pagapress' ) ),
				$ts::card( __( 'Average discount', 'pagapress' ), $ts::money( $avg( $c ) ), $avg( $c ), $avg( $v ), __( 'Per order with a discount', 'pagapress' ) ),
				$ts::card( __( 'Order totals', 'pagapress' ), $ts::money( $c['order_totals'] ), $c['order_totals'], $v['order_totals'], __( 'Full value of these orders, not extra revenue caused by the discount', 'pagapress' ) ),
			),
			__( 'Discount results', 'pagapress' ),
			$days
		);
		/* translators: %d: number of days */
		echo '<h2>' . esc_html( sprintf( __( 'Promotions (figures for the last %d days)', 'pagapress' ), $days ) ) . '</h2>';
	}
}
