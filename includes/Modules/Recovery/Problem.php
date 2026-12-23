<?php
/**
 * Why a message could not be sent, in words a shop owner understands (pure, no WordPress state).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Recovery;

defined( 'ABSPATH' ) || exit;

final class Problem {

	/**
	 * The plain sentence for a mail system's or text service's message, '' when the reason is not one we know.
	 *
	 * @param string $error   What the mail system said.
	 * @param string $channel 'email' or 'sms'.
	 */
	public static function reason( string $error, string $channel = 'email' ): string {
		if ( 'sms' === $channel ) {
			if ( preg_match( '/authenticat|20003|401/i', $error ) ) {
				return __( 'The text message service did not accept your account details. Check them in the settings.', 'paga' );
			}
			return '';
		}
		// Order matters: the first match wins, and the narrow ones come first.
		if ( preg_match( '/could not authenticate|authentication (failed|unsuccessful|required)|username and password not accepted|\b535\b/i', $error ) ) {
			return __( 'The mail server did not accept the user name or password. Check your mail (SMTP) settings.', 'paga' );
		}
		if ( preg_match( '/connect\(\) failed|could not connect|connection (timed out|refused)|failed to connect/i', $error ) ) {
			return __( 'The mail server could not be reached. Check your mail (SMTP) settings or ask your host.', 'paga' );
		}
		if ( preg_match( '/could not instantiate mail function/i', $error ) ) {
			return __( 'Your server could not send email. An SMTP plugin usually solves this.', 'paga' );
		}
		if ( preg_match( '/invalid address:?\s*\(from\)|from address failed|sender (address )?(rejected|not verified)|domain is not verified/i', $error ) ) {
			return __( 'The sender address of your shop emails was refused. Check WooCommerce → Settings → Emails.', 'paga' );
		}
		if ( preg_match( '/rate limit|quota|too many (messages|emails|requests)|limit exceeded/i', $error ) ) {
			return __( 'Your mail service refused to send more emails for now (its sending limit).', 'paga' );
		}
		if ( preg_match( '/recipients? failed|invalid address:?\s*\(to\)|user unknown|mailbox (unavailable|not found)|no such user/i', $error ) ) {
			return __( 'The mail server did not accept the shopper\'s email address.', 'paga' );
		}
		if ( preg_match( '/wp_mail\(\) returned false/i', $error ) ) {
			return __( 'WordPress could not send the email and did not say why. An SMTP plugin usually shows the reason.', 'paga' );
		}
		return '';
	}

	/** The system's own words with everything personal or secret taken out: addresses, links, keys, tokens, numbers. */
	public static function clean( string $error ): string {
		$text = trim( (string) preg_replace( '/\s+/', ' ', strip_tags( $error ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Pure function, also used without WordPress.
		$text = (string) preg_replace(
			array(
				'#\b[a-z][a-z0-9+.\-]*://\S+#i', // Links.
				'/[^\s<>()\[\]"\',;:]+@[^\s<>()\[\]"\',;:]+/', // Email addresses.
				'/\b(api[\s_\-]?key|key|token|secret|password|passwd|pwd|authorization|bearer|basic)\b(\s*[=:]\s*|\s+)(?=\S*[0-9_\-=+\/])\S+/i',
				'/\b(?=[A-Za-z0-9_\-+\/=]*\d)[A-Za-z0-9_\-+\/=]{16,}/', // Long codes with digits.
				'/\b\d{1,3}(\.\d{1,3}){3}\b/', // IP addresses.
				'/\+?\d[\d \-]{7,}\d/', // Phone numbers.
			),
			array( '…', '…', '$1 …', '…', '…', '…' ),
			$text
		);
		if ( function_exists( 'mb_substr' ) ) {
			return mb_strlen( $text ) > 200 ? mb_substr( $text, 0, 200 ) . '…' : $text;
		}
		return strlen( $text ) > 200 ? substr( $text, 0, 200 ) . '…' : $text;
	}

	/** The plain reason when we know it, else the cleaned words. */
	public static function describe( string $error, string $channel = 'email' ): string {
		$plain = self::reason( $error, $channel );
		if ( '' !== $plain ) {
			return $plain;
		}
		$own = self::clean( $error );
		return '' !== $own ? $own : __( 'No reason was given.', 'paga' );
	}
}
