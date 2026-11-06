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
				'rows'       => Rest::rows(),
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
		echo '<div class="wrap pagapress-admin pagapress-promo-admin">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Promotions', 'pagapress' ) . '</h1> ';
		echo '<button type="button" class="page-title-action" id="pagapress-promo-new">' . esc_html__( 'Add promotion', 'pagapress' ) . '</button>';
		echo '<hr class="wp-header-end" />';
		echo '<p class="description">' . esc_html__( 'Automatic discounts, evaluated in this order: item price → quantity tiers → buy X get Y → cart discount → shipping → gifts. Lower priority numbers run first inside a phase. When several item rules match a line, the best price for the customer wins. Caps and the margin floor apply last.', 'pagapress' ) . '</p>';
		echo '<div id="pagapress-promo-notice" role="status" aria-live="polite"></div>';
		echo '<div id="pagapress-promo-app"><p>' . esc_html__( 'Loading…', 'pagapress' ) . '</p></div>';
		echo '<noscript><p>' . esc_html__( 'The promotions editor needs JavaScript.', 'pagapress' ) . '</p></noscript>';
		echo '</div>';
	}
}
