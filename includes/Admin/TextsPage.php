<?php
/**
 * Checkout design → Texts: the texts shoppers see most, one box each, in the order shoppers meet them.
 *
 * @package PagaPress
 */

namespace PagaPress\Admin;

use PagaPress\Settings;
use PagaPress\Texts;

defined( 'ABSPATH' ) || exit;

final class TextsPage {

	/** The tools whose texts are here, in the order shoppers meet them: module => [ heading, on the classic checkout only ]. */
	private static function groups(): array {
		return array(
			'sidecart' => array( __( 'Side cart', 'paga' ), false ),
			'checkout' => array( __( 'Checkout', 'paga' ), true ),
			'delivery' => array( __( 'Delivery & pickup', 'paga' ), false ),
			'upsells'  => array( __( 'Offer after the purchase', 'paga' ), false ),
		);
	}

	/** Id => [ module, what it is, the standard text in the reader's language ]. */
	private static function rows(): array {
		return array(
			'cart_empty'       => array( 'sidecart', __( 'When the cart is empty', 'paga' ), __( 'Your cart is empty.', 'paga' ) ),
			'cart_shop'        => array( 'sidecart', __( 'Button back to the shop', 'paga' ), __( 'Continue shopping', 'paga' ) ),
			/* translators: 1: amount, 2: reward, for example "free shipping" */
			'reward_more'      => array( 'sidecart', __( 'Rewards bar, on the way', 'paga' ), __( 'Spend %1$s more to unlock %2$s', 'paga' ) ),
			'reward_all'       => array( 'sidecart', __( 'Rewards bar, all reached', 'paga' ), __( 'You have unlocked all rewards!', 'paga' ) ),
			'cart_note'        => array( 'sidecart', __( 'Line under the total', 'paga' ), __( 'Shipping and taxes are calculated at checkout.', 'paga' ) ),
			'cart_checkout'    => array( 'sidecart', __( 'Checkout button', 'paga' ), __( 'Checkout', 'paga' ) ),
			'cart_view'        => array( 'sidecart', __( 'Cart page button', 'paga' ), __( 'View cart', 'paga' ) ),
			'step_information' => array( 'checkout', __( 'First step', 'paga' ), __( 'Information', 'paga' ) ),
			'step_shipping'    => array( 'checkout', __( 'Second step', 'paga' ), __( 'Shipping', 'paga' ) ),
			'step_payment'     => array( 'checkout', __( 'Last step', 'paga' ), __( 'Payment', 'paga' ) ),
			/* translators: %s: next step name. */
			'step_next'        => array( 'checkout', __( 'Button to the next step', 'paga' ), __( 'Continue to %s', 'paga' ) ),
			'summary_title'    => array( 'checkout', __( 'Heading of the order summary', 'paga' ), __( 'Your order', 'paga' ) ),
			'summary_show'     => array( 'checkout', __( 'Phones: open the summary', 'paga' ), __( 'Show order summary', 'paga' ) ),
			'summary_hide'     => array( 'checkout', __( 'Phones: close the summary', 'paga' ), __( 'Hide order summary', 'paga' ) ),
			'coupon'           => array( 'checkout', __( 'Link to the coupon box', 'paga' ), __( 'Have a coupon?', 'paga' ) ),
			'delivery_date'    => array( 'delivery', __( 'Heading for a delivery', 'paga' ), __( 'Delivery date', 'paga' ) ),
			'pickup_date'      => array( 'delivery', __( 'Heading for a pickup', 'paga' ), __( 'Pickup date', 'paga' ) ),
			'offer_yes'        => array( 'upsells', __( 'Button to accept', 'paga' ), __( 'Yes, add it to my order', 'paga' ) ),
			'offer_no'         => array( 'upsells', __( 'Button to decline', 'paga' ), __( 'No thanks', 'paga' ) ),
		);
	}

	public static function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Notices after the redirect.
		if ( isset( $_GET['lost'] ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'The texts were saved, except those that lost a word in braces, such as {step}: they stay as they were. Paga puts the real name or amount there.', 'paga' ) . '</p></div>';
		} elseif ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Texts saved.', 'paga' ) . '</p></div>';
		}
		// phpcs:enable
		echo '<p class="description">' . esc_html__( 'Write a text your way, for example "View basket". An empty box shows the standard text, in the language of your shop. The texts of one offer, field, popup or email are on their own screens.', 'paga' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pagapress-settings-form pagapress-texts">';
		wp_nonce_field( 'pagapress_save_settings' );
		echo '<input type="hidden" name="action" value="pagapress_save_settings" /><input type="hidden" name="tab" value="' . esc_attr( Texts::KEY ) . '" />';
		$own = Texts::own();
		foreach ( self::groups() as $module => $group ) {
			if ( ! Settings::module_enabled( $module ) ) {
				continue;
			}
			echo '<h2>' . esc_html( $group[0] );
			if ( $group[1] ) {
				Fields::classic_tag();
			}
			echo '</h2><table class="form-table" role="presentation">';
			foreach ( self::rows() as $id => $row ) {
				if ( $row[0] === $module ) {
					self::row( $id, $row[1], Texts::for_owner( $id, $row[2] ), $own[ $id ] ?? '' );
				}
			}
			echo '</table>';
		}
		submit_button( __( 'Save texts', 'paga' ) );
		echo '</form>';
	}

	private static function row( string $id, string $label, string $standard, string $own ): void {
		$words = array_keys( Texts::WORDS[ $id ] ?? array() );
		$dom   = 'pagapress-text-' . $id;
		$help  = '';
		$check = '';
		if ( $words ) {
			/* translators: %s: one or more words in braces, for example {step} */
			$help  = sprintf( __( 'Keep %s in the text.', 'paga' ), wp_sprintf( '%l', $words ) );
			$check = ' pattern="' . esc_attr( implode( '', array_map( static function ( $word ) { return '(?=.*' . str_replace( array( '{', '}' ), array( '\{', '\}' ), $word ) . ')'; }, $words ) ) . '.*' ) . '" title="' . esc_attr( $help ) . '" aria-describedby="' . esc_attr( $dom ) . '-help"';
		}
		echo '<tr><th scope="row"><label for="' . esc_attr( $dom ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<input type="text" class="regular-text" id="' . esc_attr( $dom ) . '" name="texts[' . esc_attr( $id ) . ']" value="' . esc_attr( $own ) . '" placeholder="' . esc_attr( $standard ) . '" maxlength="' . (int) Texts::MAX . '"' . $check . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $check is built from escaped parts.
		echo $help ? '<p class="description" id="' . esc_attr( $dom ) . '-help">' . esc_html( $help ) . '</p>' : '';
		echo '</td></tr>';
	}

	/**
	 * Save the form (Admin::save() has checked the nonce and the capability).
	 *
	 * @param array $raw Id => text, as sent.
	 * @return bool False when a text was left as it was, because a word in braces was missing.
	 */
	public static function save( array $raw ): bool {
		$standard = array();
		$shown    = array();
		foreach ( self::rows() as $id => $row ) {
			$standard[ $id ] = Texts::for_owner( $id, $row[2] );
			if ( Settings::module_enabled( $row[0] ) ) {
				$shown[] = $id;
			}
		}
		list( $keep, $lost ) = Texts::sanitize( $raw, $standard );
		// Texts of tools that are off were not in the form and are kept, like those that could not be saved.
		$forget = array_diff( $shown, array_keys( $keep ), $lost );
		Settings::update_module( Texts::KEY, $keep, $forget );
		return ! $lost;
	}
}
