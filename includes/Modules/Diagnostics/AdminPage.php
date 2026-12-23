<?php
/**
 * Admin page `pagapress-diagnostics`.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Diagnostics;

use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class AdminPage {

	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		echo '<div class="pagapress-diagnostics">';
		$module = \PagaPress\Plugin::instance()->module( 'diagnostics' );
		\PagaPress\Admin\Status::render( $module ? $module->status() : array() );

		self::bypass();
		self::conflicts();
		self::report();
		self::log();
		self::hooks();
		echo '</div>';
	}

	private static function checkout_url(): string {
		return function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/' );
	}

	private static function bypass(): void {
		echo '<h2 id="pagapress-diag-bypass">' . esc_html__( 'Compare with the normal checkout', 'paga' ) . '</h2>';
		if ( Settings::get( 'diagnostics', 'safe_mode', false ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Safe mode is ON: every Paga front-end feature is disabled and customers see the stock WooCommerce checkout.', 'paga' ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'Open the checkout without anything of Paga, to see whether Paga causes a problem. Only shop managers can, unless the settings let anyone.', 'paga' ) . '</p>';
		echo '<p><a class="button button-primary" target="_blank" rel="noopener" href="' . esc_url( add_query_arg( 'pagapress_bypass', '1', self::checkout_url() ) ) . '">' . esc_html__( 'Open the checkout without Paga', 'paga' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'paga' ) . '</span></a> ';
		echo '<a class="button" href="' . esc_url( \PagaPress\Admin\Admin::settings_url( 'diagnostics' ) ) . '">' . esc_html__( 'Safe mode and other settings', 'paga' ) . '</a></p>';
	}

	/** Known conflicts with this site's plugins and settings. */
	public static function detected_conflicts(): array {
		$server = array();
		foreach ( array( 'HTTP_CF_RAY', 'HTTP_CF_CONNECTING_IP' ) as $key ) {
			if ( isset( $_SERVER[ $key ] ) ) {
				$server[ $key ] = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
			}
		}
		$detector = new ConflictDetector(
			array(
				'plugins'   => SystemReport::active_plugins(),
				'option'    => static function ( $name ) {
					return get_option( $name );
				},
				'constants' => array( 'WP_CACHE' => defined( 'WP_CACHE' ) && WP_CACHE ),
				'server'    => $server,
			)
		);
		$found = $detector->detect( ConflictRules::all() );
		// Amounts typed in Paga are not converted by a currency switcher.
		$currency = \PagaPress\Modules\Promotions\CurrencySwitchers::problem();
		if ( '' !== $currency ) {
			$found[] = array(
				'id'              => 'currency_switcher',
				'severity'        => 'warning',
				'title'           => __( 'Currency switcher and fixed amounts', 'paga' ),
				'advice'          => $currency,
				'matched_plugins' => array(),
			);
		}
		return $found;
	}

	private static function conflicts(): void {
		echo '<h2 id="pagapress-diag-conflicts">' . esc_html__( 'Known conflicts', 'paga' ) . '</h2>';
		$found = self::detected_conflicts();
		if ( ! $found ) {
			echo '<p>' . esc_html__( 'None found with your plugins and settings.', 'paga' ) . '</p>';
		} else {
			echo '<ul class="pagapress-diag-hints">';
			foreach ( $found as $rule ) {
				$names = array();
				foreach ( $rule['matched_plugins'] as $slug ) {
					$names[] = ConflictRules::CHECKOUT_REPLACERS[ $slug ] ?? $slug;
				}
				echo '<li class="pagapress-diag-hint pagapress-diag-hint--' . esc_attr( $rule['severity'] ?? 'info' ) . '"><strong>' . esc_html( ( 'warning' === ( $rule['severity'] ?? '' ) ? __( 'Warning:', 'paga' ) : __( 'Note:', 'paga' ) ) . ' ' . $rule['title'] ) . '</strong>';
				if ( $names ) {
					echo ' <span class="description">(' . esc_html( implode( ', ', $names ) ) . ')</span>';
				}
				echo '<p>' . esc_html( $rule['advice'] ) . '</p></li>';
			}
			echo '</ul>';
		}

		// On-demand page-cache test.
		$test_url = wp_nonce_url( add_query_arg( 'pagapress_cache_test', '1', admin_url( 'admin.php?page=pagapress-diagnostics' ) ), 'pagapress_cache_test' ) . '#pagapress-diag-conflicts';
		if ( isset( $_GET['pagapress_cache_test'] ) && check_admin_referer( 'pagapress_cache_test' ) ) {
			$result = self::cache_test();
			echo '<div class="notice inline ' . esc_attr( $result['ok'] ? 'notice-success' : 'notice-error' ) . '"><p>' . esc_html( $result['message'] ) . '</p></div>';
		}
		echo '<p><a class="button" href="' . esc_url( $test_url ) . '">' . esc_html__( 'Test checkout caching', 'paga' ) . '</a> <span class="description">' . esc_html__( 'Requests the checkout page twice as a logged-out visitor and checks that each answer is new.', 'paga' ) . '</span></p>';
	}

	/** @return array{ok:bool,message:string} */
	private static function cache_test(): array {
		$url      = self::checkout_url(); // Same URL twice, so a page cache can answer the second request.
		$markers  = array( 'paga' . wp_generate_password( 20, false ), 'paga' . wp_generate_password( 20, false ) );
		$response = null;
		foreach ( $markers as $marker ) {
			set_transient( CacheProbe::TRANSIENT, $marker, MINUTE_IN_SECONDS );
			$response = wp_remote_get(
				$url,
				array(
					'timeout'     => 10,
					'redirection' => 0, // Following a redirect would test another page, such as the cart.
					'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, applied as core does for loopback requests.
					'cookies'     => array(),
					'headers'     => array( CacheProbe::HEADER => $marker ),
				)
			);
		}
		delete_transient( CacheProbe::TRANSIENT );
		if ( is_wp_error( $response ) ) {
			/* translators: %s: error message */
			return array( 'ok' => false, 'message' => sprintf( __( 'Could not request the checkout page: %s', 'paga' ), $response->get_error_message() ) );
		}
		$headers = wp_remote_retrieve_headers( $response );
		$headers = is_object( $headers ) && method_exists( $headers, 'getAll' ) ? $headers->getAll() : (array) $headers;

		list( $verdict, $detail ) = ConflictDetector::cache_verdict( (int) wp_remote_retrieve_response_code( $response ), $headers, wp_remote_retrieve_body( $response ), $markers[0], $markers[1] );
		switch ( $verdict ) {
			case 'fresh':
				return array( 'ok' => true, 'message' => __( 'The checkout page is not cached: it was built anew for each request.', 'paga' ) );
			case 'cached':
				$detail = '' !== $detail ? $detail : __( 'the answer was an earlier copy of the page', 'paga' );
				/* translators: %s: how the cache was recognised, such as a response header. */
				return array( 'ok' => false, 'message' => sprintf( __( 'The checkout page is served from a cache (%s). Exclude cart, checkout and my-account from page caching.', 'paga' ), $detail ) );
			case 'redirect':
				/* translators: %s: URL */
				return array( 'ok' => false, 'message' => sprintf( __( 'The checkout could not be tested, because it redirects visitors to %s.', 'paga' ), $detail ) );
			case 'error':
				/* translators: %s: HTTP status, such as "HTTP 403". */
				return array( 'ok' => false, 'message' => sprintf( __( 'The checkout could not be tested, because it answered with %s. A firewall, a password or maintenance mode may be blocking the request.', 'paga' ), $detail ) );
		}
		return array( 'ok' => false, 'message' => __( 'Could not tell whether the checkout is cached: the page came back without the test marker. It may come from an older cached copy. Clear your page cache and test again.', 'paga' ) );
	}

	private static function hooks(): void {
		$snapshot = HookInspector::snapshot();
		$fresh    = $snapshot && time() - (int) $snapshot['time'] < 10 * MINUTE_IN_SECONDS; // Just captured: show what was asked for.
		echo '<details class="pagapress-fold"' . ( $fresh ? ' open' : '' ) . '><summary><h2 class="pagapress-fold__title">' . esc_html__( 'Hook inspector, for developers', 'paga' ) . '</h2></summary>';
		self::hook_table( $snapshot );
		echo '</details>';
	}

	/** @param array|null $snapshot The hooks captured on the checkout page, if any. */
	private static function hook_table( $snapshot ): void {
		echo '<p id="pagapress-diag-hooks">' . esc_html__( 'Every callback attached to the key checkout hooks, with its priority and the plugin or theme it comes from. Third-party callbacks on the same hooks are the usual cause of checkout conflicts. Paga never removes them.', 'paga' ) . '</p>';

		$capture = add_query_arg( 'pagapress_inspect', wp_create_nonce( 'pagapress_inspect' ), self::checkout_url() );
		echo '<p><a class="button" target="_blank" rel="noopener" href="' . esc_url( $capture ) . '">' . esc_html__( 'Capture hooks on the checkout page', 'paga' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'paga' ) . '</span></a> ';
		echo '<span class="description">' . esc_html__( 'Many plugins only register checkout hooks on the front end. Open this link (add a product to the cart first), then reload this page.', 'paga' ) . '</span></p>';

		if ( $snapshot ) {
			/* translators: 1: date, 2: URL */
			echo '<p><strong>' . esc_html( sprintf( __( 'Showing the front-end snapshot from %1$s (%2$s).', 'paga' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $snapshot['time'] ), $snapshot['url'] ) ) . '</strong></p>';
			$hooks = $snapshot['hooks'];
		} else {
			echo '<p><strong>' . esc_html__( 'Showing hooks registered in this admin request (no front-end snapshot yet).', 'paga' ) . '</strong></p>';
			$hooks = HookInspector::collect();
		}

		if ( ! $hooks ) {
			echo '<p>' . esc_html__( 'No callbacks found.', 'paga' ) . '</p>';
			return;
		}
		$types = array(
			'core'        => __( 'WordPress', 'paga' ),
			'woocommerce' => __( 'WooCommerce', 'paga' ),
			'self'        => __( 'Paga', 'paga' ),
			'plugin'      => __( 'Plugin', 'paga' ),
			'mu-plugin'   => __( 'Must-use plugin', 'paga' ),
			'theme'       => __( 'Theme', 'paga' ),
			'other'       => __( 'Other', 'paga' ),
			'unknown'     => __( 'Unknown', 'paga' ),
		);
		echo '<table class="widefat striped pagapress-diag-hooks"><caption class="screen-reader-text">' . esc_html__( 'Callbacks on checkout hooks', 'paga' ) . '</caption><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Hook', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Priority', 'paga' ) . '</th><th scope="col">' . esc_html__( 'Callback', 'paga' ) . '</th><th scope="col">' . esc_html__( 'From', 'paga' ) . '</th><th scope="col">' . esc_html__( 'File', 'paga' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $hooks as $hook => $rows ) {
			foreach ( $rows as $row ) {
				$third = in_array( $row['type'], array( 'plugin', 'mu-plugin', 'theme' ), true );
				echo '<tr' . ( $third ? ' class="pagapress-diag-third"' : '' ) . '>';
				echo '<td><code>' . esc_html( $hook ) . '</code></td>';
				echo '<td>' . esc_html( (string) $row['priority'] ) . '</td>';
				echo '<td><code>' . esc_html( $row['callback'] ) . '</code></td>';
				echo '<td><span class="pagapress-badge">' . esc_html( $types[ $row['type'] ] ?? $row['type'] ) . '</span> ' . esc_html( $row['source'] ) . '</td>';
				echo '<td>' . esc_html( $row['file'] ? $row['file'] . ':' . $row['line'] : '—' ) . '</td>';
				echo '</tr>';
			}
		}
		echo '</tbody></table>';
	}

	private static function report(): void {
		echo '<h2 id="pagapress-diag-report">' . esc_html__( 'Report for support', 'paga' ) . '</h2>';
		$text = ReportFormatter::to_text( SystemReport::sections() );
		echo '<p><label for="pagapress-diag-report-text">' . esc_html__( 'Asking for help? Copy this into your message. It has your site’s address, versions and settings, and nothing about customers.', 'paga' ) . '</label></p>';
		echo '<textarea id="pagapress-diag-report-text" class="large-text code" rows="10" readonly>' . esc_textarea( $text ) . '</textarea>';
		echo '<p><button type="button" class="button button-primary" data-pagapress-copy="pagapress-diag-report-text">' . esc_html__( 'Copy to clipboard', 'paga' ) . '</button> <span class="pagapress-diag-copied" role="status" aria-live="polite"></span></p>';
	}

	private static function log(): void {
		echo '<h2 id="pagapress-diag-log">' . esc_html__( 'Log (last 200 lines)', 'paga' ) . '</h2>';
		if ( ! Logger::enabled() ) {
			echo '<p class="description">' . esc_html__( 'No log is being kept. Turn on "Keep a log for support" in the settings.', 'paga' ) . '</p>';
		}
		$lines = LogReader::last_lines( 200 );
		if ( ! $lines ) {
			echo '<p>' . esc_html__( 'No Paga log entries yet.', 'paga' ) . '</p>';
		} else {
			echo '<pre class="pagapress-diag-log" tabindex="0" aria-label="' . esc_attr__( 'Paga log', 'paga' ) . '">' . esc_html( implode( "\n", $lines ) ) . '</pre>';
		}
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=wc-status&tab=logs&source=pagapress' ) ) . '">' . esc_html__( 'Open in WooCommerce → Status → Logs', 'paga' ) . '</a></p>';
	}
}
