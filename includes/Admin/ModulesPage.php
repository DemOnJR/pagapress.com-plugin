<?php
/**
 * PagaPress → Modules: a card per tool with an on/off switch, where the tool lives in the menu, and how it works
 * with the WooCommerce Checkout block. Saves through the shared settings handler (tab "modules").
 *
 * @package PagaPress
 */

namespace PagaPress\Admin;

use PagaPress\Plugin;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class ModulesPage {

	public static function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notice after redirect.
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Modules saved. The menu now shows the tools that are on.', 'paga' ) . '</p></div>';
		}
		$block   = \PagaPress\Context::is_block_checkout();
		$support = array(
			'full'    => __( 'Works with the Checkout block and the classic checkout', 'paga' ),
			'partial' => __( 'Partly works with the Checkout block', 'paga' ),
			'none'    => __( 'Classic checkout only', 'paga' ),
		);
		$pages = Hub::pages();
		$where = array();
		foreach ( $pages as $page ) {
			foreach ( $page['tabs'] as $tab ) {
				if ( 'texts' === $tab['key'] ) {
					continue; // It names several tools but is not where any of them lives.
				}
				foreach ( $tab['modules'] as $m ) {
					$where[ $m ] = $where[ $m ] ?? $page['title'];
				}
			}
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pagapress-settings-form">';
		wp_nonce_field( 'pagapress_save_settings' );
		echo '<input type="hidden" name="action" value="pagapress_save_settings" /><input type="hidden" name="tab" value="modules" />';
		echo '<p>' . esc_html__( 'Switching a tool off never touches WooCommerce\'s own checkout, so your store keeps working.', 'paga' ) . '</p>';
		if ( $block ) {
			echo '<p class="description">' . esc_html__( 'Your checkout page uses the WooCommerce Checkout block.', 'paga' ) . '</p>';
		}
		echo '<ul class="pagapress-modules-grid">';
		foreach ( Plugin::instance()->modules() as $id => $module ) {
			$on  = Settings::module_enabled( $id );
			$fid = 'pagapress-module-' . $id;
			echo '<li class="pagapress-module' . ( $on ? ' is-on' : '' ) . '">';
			echo '<div class="pagapress-module__head"><label for="' . esc_attr( $fid ) . '" class="pagapress-module__title">' . esc_html( $module->title() ) . '</label>';
			echo '<input type="checkbox" role="switch" class="pagapress-switch" id="' . esc_attr( $fid ) . '" name="modules[' . esc_attr( $id ) . ']" value="1" ' . checked( $on, true, false ) . ' aria-describedby="' . esc_attr( $fid ) . '-desc" /></div>';
			echo '<p id="' . esc_attr( $fid ) . '-desc" class="pagapress-module__desc">' . esc_html( $module->description() ) . '</p>';
			echo '<p class="pagapress-module__meta">';
			if ( isset( $where[ $id ] ) ) {
				/* translators: %s: admin page title */
				echo '<span>' . esc_html( sprintf( __( 'In the menu: %s', 'paga' ), $where[ $id ] ) ) . '</span>';
			}
			if ( isset( $support[ $module->block_support() ] ) ) {
				echo '<span>' . esc_html( $support[ $module->block_support() ] ) . '</span>';
			}
			echo '</p></li>';
		}
		echo '</ul>';
		submit_button( __( 'Save modules', 'paga' ) );
		echo '</form>';
	}
}
