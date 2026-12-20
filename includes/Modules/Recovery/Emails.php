<?php
/**
 * Email rendering (WooCommerce template + styles) and delivery.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

defined( 'ABSPATH' ) || exit;

final class Emails {

	/** @var Services */
	private $s;

	/** @var string Last wp_mail error. */
	private $mail_error = '';

	public function __construct( Services $s ) {
		$this->s = $s;
	}

	/**
	 * Merge-tag values for a cart.
	 *
	 * @param array  $cart          Hydrated cart.
	 * @param string $recovery_url  Recovery link.
	 * @param string $unsub_url     Unsubscribe link.
	 * @param array  $coupon        ['code' => string, 'expires' => int] or empty.
	 */
	public function vars( array $cart, string $recovery_url, string $unsub_url, array $coupon = array() ): array {
		$currency = (string) ( $cart['currency'] ?: get_woocommerce_currency() );
		$vars     = array(
			'first_name'       => '' !== (string) $cart['first_name'] ? (string) $cart['first_name'] : __( 'there', 'paga' ),
			'cart_items'       => $this->items_html( $cart ),
			'cart_total'       => wc_price( (float) $cart['total'], array( 'currency' => $currency ) ),
			'recovery_link'    => $recovery_url,
			'unsubscribe_link' => $unsub_url,
			'coupon_code'      => (string) ( $coupon['code'] ?? '' ),
			'coupon_expiry'    => ! empty( $coupon['expires'] ) ? wp_date( wc_date_format(), (int) $coupon['expires'] ) : '',
			'store_name'       => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'checkout_button'  => MergeTags::button( $recovery_url, (string) $this->s->opt( 'button_text', __( 'Complete my order', 'paga' ) ), (string) ( $this->s->opt( 'button_color' ) ?: '#1f6feb' ) ),
		);
		return (array) apply_filters( 'pagapress_recovery_merge_tags', $vars, $cart );
	}

	/** Item table honoring the store's cart tax display (incl/excl) and the SKU option. */
	public function items_html( array $cart ): string {
		$incl     = 'incl' === get_option( 'woocommerce_tax_display_cart', 'excl' );
		$currency = (string) ( $cart['currency'] ?: get_woocommerce_currency() );
		$items    = array();
		foreach ( (array) $cart['cart_contents'] as $item ) {
			$price   = (float) ( $item['line_subtotal'] ?? 0 ) + ( $incl ? (float) ( $item['line_subtotal_tax'] ?? 0 ) : 0 );
			$items[] = array(
				'name'  => (string) ( $item['name'] ?? '' ),
				'qty'   => (int) round( (float) ( $item['quantity'] ?? 1 ) ),
				'price' => wc_price( $price, array( 'currency' => $currency ) ),
				'sku'   => (string) ( $item['sku'] ?? '' ),
				'meta'  => (string) ( $item['meta'] ?? '' ),
				'image' => (string) ( $item['image'] ?? '' ),
			);
		}
		$tax_note = '';
		if ( function_exists( 'wc_tax_enabled' ) && wc_tax_enabled() && WC()->countries ) {
			/* translators: %s: "tax" or "VAT" */
			$tax_note = $incl ? sprintf( __( 'Prices include %s.', 'paga' ), WC()->countries->tax_or_vat() ) : sprintf( /* translators: %s: "tax" or "VAT" */ __( 'Prices exclude %s.', 'paga' ), WC()->countries->tax_or_vat() );
		}
		$html = MergeTags::items_table(
			$items,
			array(
				'show_sku'    => (bool) $this->s->opt( 'show_sku', false ),
				'show_images' => (bool) $this->s->opt( 'show_images', true ),
				'tax_note'    => $tax_note,
			)
		);
		return (string) apply_filters( 'pagapress_recovery_cart_items_html', $html, $cart, $items );
	}

	/**
	 * Build subject + wrapped HTML for a step.
	 *
	 * @return array{subject: string, html: string}
	 */
	public function build( array $cart, array $step, array $vars ): array {
		$step    = $this->translate_step( $step, (string) $cart['locale'] );
		$subject = MergeTags::render_text( (string) $step['subject'], $vars );
		$heading = MergeTags::render_text( '' !== (string) $step['heading'] ? (string) $step['heading'] : (string) $step['subject'], $vars );
		$body    = (string) $step['body'];
		if ( ! preg_match( '/<(p|div|table|h[1-6]|ul|ol)\b/i', $body ) ) {
			$body = wpautop( $body );
		}
		$body = MergeTags::render( $body, $vars, true );
		if ( false === strpos( (string) $step['body'], '{unsubscribe_link}' ) && '' !== (string) $vars['unsubscribe_link'] ) {
			$body .= '<p style="font-size:12px;color:#777;margin-top:24px;">' . sprintf(
				/* translators: %s: unsubscribe link */
				esc_html__( 'Don\'t want these reminders? %s', 'paga' ),
				'<a href="' . esc_url( (string) $vars['unsubscribe_link'] ) . '">' . esc_html__( 'Unsubscribe', 'paga' ) . '</a>'
			) . '</p>';
		}
		$body = MergeTags::preheader( MergeTags::render_text( (string) $step['preheader'], $vars ) ) . $body;
		$html = WC()->mailer()->wrap_message( $heading, $body );
		return array(
			'subject' => (string) apply_filters( 'pagapress_recovery_email_subject', $subject, $cart, $step ),
			'html'    => (string) apply_filters( 'pagapress_recovery_email_html', $html, $cart, $step ),
		);
	}

	/**
	 * Send through WooCommerce's mailer (From name/address, CSS inlining, woocommerce_mail_content).
	 *
	 * @return array{ok: bool, error: string}
	 */
	/**
	 * Readable plain-text version of an HTML email: links become "text (url)", block tags become line breaks.
	 * Pure string function (unit-tested).
	 */
	public static function to_plain_text( string $html ): string {
		$text = preg_replace( '#<(style|script|head)[^>]*>.*?</\1>#si', '', $html );
		// Hidden preheaders (display:none) and their invisible filler characters don't belong in plain text.
		$text = preg_replace( '#<(span|div)[^>]*style=(["\'])[^"\']*display:\s*none[^"\']*\2[^>]*>.*?</\1>#si', '', (string) $text );
		$text = preg_replace( '/[\x{034F}\x{200B}-\x{200D}\x{2060}\x{FEFF}\x{00AD}]/u', '', (string) $text );
		// Source whitespace in HTML is insignificant; structure comes from the tags below.
		$text = preg_replace( '/\s+/u', ' ', (string) $text );
		$text = preg_replace_callback(
			'#<a\s[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)</a>#si',
			static function ( $m ) {
				$label = wp_strip_all_tags( $m[3] );
				$url   = html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' );
				return ( '' === $label || $label === $url ) ? $url : $label . ' (' . $url . ')';
			},
			(string) $text
		);
		$text = preg_replace( '#<\s*(br|/p|/div|/h[1-6]|/tr|/li|/table)[^>]*>#i', "\n", (string) $text );
		$text = preg_replace( '#<\s*(td|th)[^>]*>#i', "\t", (string) $text );
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( "/[ \t\x{00A0}]+/u", ' ', $text );
		$text = preg_replace( "/ *\n */", "\n", (string) $text );
		$text = preg_replace( "/\n{3,}/", "\n\n", (string) $text );
		return trim( (string) $text );
	}

	public function deliver( string $to, string $subject, string $html, string $unsub_url = '' ): array {
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( '' !== $unsub_url ) {
			$headers[] = 'List-Unsubscribe: <' . esc_url_raw( $unsub_url ) . '>';
			$headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
		}
		$headers = (array) apply_filters( 'pagapress_recovery_email_headers', $headers, $to );

		$this->mail_error = '';
		$catch            = function ( $error ) {
			if ( is_wp_error( $error ) ) {
				$this->mail_error = $error->get_error_message();
			}
		};
		// multipart/alternative: add a plain-text part (spam filters penalise HTML-only mail).
		$alt = (bool) apply_filters( 'pagapress_recovery_email_plain_text', true, $to );
		$set_alt = static function ( $phpmailer ) use ( $html ) {
			if ( empty( $phpmailer->AltBody ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$phpmailer->AltBody = self::to_plain_text( $html ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			}
		};
		add_action( 'wp_mail_failed', $catch );
		if ( $alt ) {
			add_action( 'phpmailer_init', $set_alt, 99 );
		}
		try {
			$ok = (bool) WC()->mailer()->send( $to, $subject, $html, implode( "\r\n", $headers ) . "\r\n" );
		} catch ( \Throwable $e ) {
			$ok               = false;
			$this->mail_error = $e->getMessage();
		}
		remove_action( 'wp_mail_failed', $catch );
		remove_action( 'phpmailer_init', $set_alt, 99 );
		return array(
			'ok'    => $ok,
			'error' => $ok ? '' : ( '' !== $this->mail_error ? $this->mail_error : __( 'wp_mail() returned false', 'paga' ) ),
		);
	}

	/**
	 * Build a step with sample data (test email and the editor's live preview).
	 *
	 * @return array{subject: string, html: string, preheader: string}
	 */
	public function sample( array $step, string $to ): array {
		$cart = array(
			'id'            => 0,
			'email'         => $to,
			'first_name'    => __( 'Alex', 'paga' ),
			'total'         => 59.0,
			'currency'      => get_woocommerce_currency(),
			'locale'        => get_locale(),
			'country'       => '',
			'cart_contents' => array(
				array(
					'name'              => __( 'Sample product', 'paga' ),
					'quantity'          => 2,
					'sku'               => 'SAMPLE-1',
					'meta'              => __( 'Color: Blue', 'paga' ),
					'line_subtotal'     => 49.0,
					'line_subtotal_tax' => 0,
					'image'             => function_exists( 'wc_placeholder_img_src' ) ? wc_placeholder_img_src( 'woocommerce_thumbnail' ) : '',
				),
			),
		);
		$vars = $this->vars(
			$cart,
			add_query_arg( 'pagapress_rc', 'test', home_url( '/' ) ),
			add_query_arg( 'pagapress_unsub', 'test', home_url( '/' ) ),
			! empty( $step['coupon'] ) ? array( 'code' => 'BACK-TEST1234', 'expires' => Services::now() + 3 * DAY_IN_SECONDS ) : array()
		);
		$email              = $this->build( $cart, $step, $vars );
		$email['preheader'] = MergeTags::render_text( (string) ( $step['preheader'] ?? '' ), $vars );
		return $email;
	}

	/**
	 * A step as it will look in the inbox: sample data, WooCommerce email template and inlined styles.
	 *
	 * @return array{subject: string, html: string, preheader: string}
	 */
	public function preview( array $step ): array {
		$user  = wp_get_current_user();
		$email = $this->sample( array_merge( Sequence::blank_step(), $step ), $user && $user->user_email ? $user->user_email : 'alex@example.com' );
		if ( class_exists( '\WC_Email' ) ) {
			$wc            = new \WC_Email();
			$email['html'] = (string) apply_filters( 'woocommerce_mail_content', $wc->style_inline( $email['html'] ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook, applied for compatibility.
		}
		return $email;
	}

	/** Send step $n to $to with sample data (admin "send test email"). */
	public function send_test( string $to, int $n = 1 ): array {
		$steps = $this->s->steps();
		$email = $this->sample( $steps[ max( 1, min( Sequence::MAX_STEPS, $n ) ) ], $to );
		/* translators: %s: email subject */
		return $this->deliver( $to, sprintf( __( '[Test] %s', 'paga' ), $email['subject'] ), $email['html'], '' );
	}

	/** Owner alert for a high-value abandoned cart. */
	public function owner_alert( array $cart ): void {
		$to = (string) $this->s->opt( 'owner_alert_email', '' );
		$to = is_email( $to ) ? $to : (string) get_option( 'admin_email' );
		if ( ! $to ) {
			return;
		}
		$total = wc_price( (float) $cart['total'], array( 'currency' => (string) $cart['currency'] ) );
		/* translators: 1: cart total, 2: shopper email */
		$subject = sprintf( __( 'High-value cart abandoned: %1$s by %2$s', 'paga' ), wp_strip_all_tags( html_entity_decode( $total, ENT_QUOTES ) ), (string) $cart['email'] );
		$body    = '<p>' . sprintf(
			/* translators: 1: name/email, 2: total */
			esc_html__( '%1$s left a cart worth %2$s. You may want to follow up personally.', 'paga' ),
			esc_html( trim( $cart['first_name'] . ' ' . $cart['last_name'] ) ?: $cart['email'] ),
			wp_kses_post( $total )
		) . '</p>';
		$body   .= '<p>' . esc_html__( 'Email:', 'paga' ) . ' ' . esc_html( (string) $cart['email'] ) . ( $cart['phone'] ? ' &middot; ' . esc_html__( 'Phone:', 'paga' ) . ' ' . esc_html( (string) $cart['phone'] ) : '' ) . '</p>';
		$body   .= $this->items_html( $cart );
		$body   .= '<p><a href="' . esc_url( admin_url( 'admin.php?page=pagapress-recovery&tab=carts&cart=' . (int) $cart['id'] ) ) . '">' . esc_html__( 'View cart in Paga', 'paga' ) . '</a></p>';
		$html    = WC()->mailer()->wrap_message( __( 'High-value cart abandoned', 'paga' ), $body );
		$this->deliver( $to, $subject, $html );
	}

	/** Translate merchant-entered step strings (WPML String Translation / Polylang). */
	public function translate_step( array $step, string $locale ): array {
		$n = (int) ( $step['number'] ?? 0 );
		foreach ( array( 'subject', 'preheader', 'heading', 'body', 'sms_body' ) as $field ) {
			$value = (string) ( $step[ $field ] ?? '' );
			if ( '' === $value ) {
				continue;
			}
			$name = 'recovery_step_' . $n . '_' . $field;
			if ( function_exists( 'pll_translate_string' ) && $locale ) {
				$lang  = function_exists( 'pll_languages_list' ) ? $this->pll_slug_for_locale( $locale ) : '';
				$value = $lang ? pll_translate_string( $value, $lang ) : $value;
			}
			if ( has_filter( 'wpml_translate_single_string' ) ) {
				$lang  = (string) apply_filters( 'wpml_current_language', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook (third-party API), not a hook defined by this plugin.
				$value = (string) apply_filters( 'wpml_translate_single_string', $value, 'pagapress', $name, $lang ?: null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook (third-party API), not a hook defined by this plugin.
			}
			$step[ $field ] = $value;
		}
		return (array) apply_filters( 'pagapress_recovery_step', $step, $locale );
	}

	/** Register step strings for translation (admin). */
	public function register_strings(): void {
		foreach ( $this->s->steps() as $n => $step ) {
			if ( empty( $step['enabled'] ) ) {
				continue;
			}
			foreach ( array( 'subject', 'preheader', 'heading', 'body', 'sms_body' ) as $field ) {
				$value = (string) $step[ $field ];
				if ( '' === $value ) {
					continue;
				}
				$name = 'recovery_step_' . $n . '_' . $field;
				if ( function_exists( 'pll_register_string' ) ) {
					pll_register_string( $name, $value, 'Paga', 'body' === $field );
				}
				do_action( 'wpml_register_single_string', 'pagapress', $name, $value ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own public hook (third-party API), not a hook defined by this plugin.
			}
		}
	}

	private function pll_slug_for_locale( string $locale ): string {
		$locales = (array) pll_languages_list( array( 'fields' => 'locale' ) );
		$slugs   = (array) pll_languages_list( array( 'fields' => 'slug' ) );
		$i       = array_search( $locale, $locales, true );
		return false === $i ? '' : (string) ( $slugs[ $i ] ?? '' );
	}
}
