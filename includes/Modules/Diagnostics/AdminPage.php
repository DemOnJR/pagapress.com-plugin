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

		echo '<nav aria-label="' . esc_attr__( 'Diagnostics sections', 'pagapress' ) . '"><ul class="pagapress-diag-toc">';
		foreach ( array(
			'pagapress-diag-bypass'    => __( 'Bypass', 'pagapress' ),
			'pagapress-diag-conflicts' => __( 'Conflict hints', 'pagapress' ),
			'pagapress-diag-hooks'     => __( 'Hook inspector', 'pagapress' ),
			'pagapress-diag-report'    => __( 'System report', 'pagapress' ),
			'pagapress-diag-log'       => __( 'Log', 'pagapress' ),
		) as $anchor => $label ) {
			echo '<li><a href="#' . esc_attr( $anchor ) . '">' . esc_html( $label ) . '</a></li>';
		}
		echo '</ul></nav>';

		self::bypass();
		self::conflicts();
		self::hooks();
		self::report();
		self::log();
		echo '</div>';
	}

	private static function checkout_url(): string {
		return function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/' );
	}

	private static function bypass(): void {
		echo '<h2 id="pagapress-diag-bypass">' . esc_html__( 'Bypass', 'pagapress' ) . '</h2>';
		if ( Settings::get( 'diagnostics', 'safe_mode', false ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Safe mode is ON: every PagaPress front-end feature is disabled and customers see the stock WooCommerce checkout.', 'pagapress' ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'Open the checkout without any PagaPress feature (stock WooCommerce) to check whether a problem is caused by PagaPress. Only shop managers can use the bypass unless "public bypass" is enabled in the settings.', 'pagapress' ) . '</p>';
		echo '<p><a class="button button-primary" target="_blank" rel="noopener" href="' . esc_url( add_query_arg( 'pagapress_bypass', '1', self::checkout_url() ) ) . '">' . esc_html__( 'Open checkout in bypass mode', 'pagapress' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'pagapress' ) . '</span></a> ';
		echo '<a class="button" href="' . esc_url( \PagaPress\Admin\Admin::settings_url( 'diagnostics' ) ) . '">' . esc_html__( 'Safe mode & diagnostics settings', 'pagapress' ) . '</a></p>';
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
		return $detector->detect( ConflictRules::all() );
	}

	private static function conflicts(): void {
		echo '<h2 id="pagapress-diag-conflicts">' . esc_html__( 'Conflict hints', 'pagapress' ) . '</h2>';
		$found = self::detected_conflicts();
		if ( ! $found ) {
			echo '<p>' . esc_html__( 'No known conflicts detected.', 'pagapress' ) . '</p>';
		} else {
			echo '<ul class="pagapress-diag-hints">';
			foreach ( $found as $rule ) {
				$names = array();
				foreach ( $rule['matched_plugins'] as $slug ) {
					$names[] = ConflictRules::CHECKOUT_REPLACERS[ $slug ] ?? $slug;
				}
				echo '<li class="pagapress-diag-hint pagapress-diag-hint--' . esc_attr( $rule['severity'] ?? 'info' ) . '"><strong>' . esc_html( ( 'warning' === ( $rule['severity'] ?? '' ) ? __( 'Warning:', 'pagapress' ) : __( 'Note:', 'pagapress' ) ) . ' ' . $rule['title'] ) . '</strong>';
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
		echo '<p><a class="button" href="' . esc_url( $test_url ) . '">' . esc_html__( 'Test checkout caching', 'pagapress' ) . '</a> <span class="description">' . esc_html__( 'Requests the checkout page twice as a logged-out visitor and looks for cache HIT headers.', 'pagapress' ) . '</span></p>';
	}

	/** @return array{ok:bool,message:string} */
	private static function cache_test(): array {
		$url  = self::checkout_url(); // Same URL twice, so a page cache can produce a HIT on the second request.
		$args = array(
			'timeout'     => 10,
			'redirection' => 3,
			'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, applied as core does for loopback requests.
			'cookies'     => array(),
		);
		wp_remote_get( $url, $args );
		$response = wp_remote_get( $url, $args );
		if ( is_wp_error( $response ) ) {
			/* translators: %s: error message */
			return array( 'ok' => false, 'message' => sprintf( __( 'Could not request the checkout page: %s', 'pagapress' ), $response->get_error_message() ) );
		}
		$headers = wp_remote_retrieve_headers( $response );
		$headers = is_object( $headers ) && method_exists( $headers, 'getAll' ) ? $headers->getAll() : (array) $headers;
		$hit     = ConflictDetector::cache_hit_header( $headers );
		if ( $hit ) {
			/* translators: %s: header */
			return array( 'ok' => false, 'message' => sprintf( __( 'The checkout (or the page it redirects to) appears to be served from a cache (%s). Exclude cart, checkout and my-account from page caching.', 'pagapress' ), $hit ) );
		}
		return array( 'ok' => true, 'message' => __( 'No cache HIT headers found on the checkout page.', 'pagapress' ) );
	}

	private static function hooks(): void {
		echo '<h2 id="pagapress-diag-hooks">' . esc_html__( 'Hook inspector', 'pagapress' ) . '</h2>';
		echo '<p>' . esc_html__( 'Every callback attached to the key checkout hooks, with its priority and the plugin or theme it comes from. Third-party callbacks on the same hooks are the usual cause of checkout conflicts. PagaPress never removes them.', 'pagapress' ) . '</p>';

		$capture = add_query_arg( 'pagapress_inspect', wp_create_nonce( 'pagapress_inspect' ), self::checkout_url() );
		echo '<p><a class="button" target="_blank" rel="noopener" href="' . esc_url( $capture ) . '">' . esc_html__( 'Capture hooks on the checkout page', 'pagapress' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'pagapress' ) . '</span></a> ';
		echo '<span class="description">' . esc_html__( 'Many plugins only register checkout hooks on the front end. Open this link (add a product to the cart first), then reload this page.', 'pagapress' ) . '</span></p>';

		$snapshot = HookInspector::snapshot();
		if ( $snapshot ) {
			/* translators: 1: date, 2: URL */
			echo '<p><strong>' . esc_html( sprintf( __( 'Showing the front-end snapshot from %1$s (%2$s).', 'pagapress' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $snapshot['time'] ), $snapshot['url'] ) ) . '</strong></p>';
			$hooks = $snapshot['hooks'];
		} else {
			echo '<p><strong>' . esc_html__( 'Showing hooks registered in this admin request (no front-end snapshot yet).', 'pagapress' ) . '</strong></p>';
			$hooks = HookInspector::collect();
		}

		if ( ! $hooks ) {
			echo '<p>' . esc_html__( 'No callbacks found.', 'pagapress' ) . '</p>';
			return;
		}
		$types = array(
			'core'        => __( 'WordPress', 'pagapress' ),
			'woocommerce' => __( 'WooCommerce', 'pagapress' ),
			'self'        => __( 'PagaPress', 'pagapress' ),
			'plugin'      => __( 'Plugin', 'pagapress' ),
			'mu-plugin'   => __( 'Must-use plugin', 'pagapress' ),
			'theme'       => __( 'Theme', 'pagapress' ),
			'other'       => __( 'Other', 'pagapress' ),
			'unknown'     => __( 'Unknown', 'pagapress' ),
		);
		echo '<table class="widefat striped pagapress-diag-hooks"><caption class="screen-reader-text">' . esc_html__( 'Callbacks on checkout hooks', 'pagapress' ) . '</caption><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Hook', 'pagapress' ) . '</th><th scope="col">' . esc_html__( 'Priority', 'pagapress' ) . '</th><th scope="col">' . esc_html__( 'Callback', 'pagapress' ) . '</th><th scope="col">' . esc_html__( 'From', 'pagapress' ) . '</th><th scope="col">' . esc_html__( 'File', 'pagapress' ) . '</th>';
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
		echo '<h2 id="pagapress-diag-report">' . esc_html__( 'System report', 'pagapress' ) . '</h2>';
		$text = ReportFormatter::to_text( SystemReport::sections() );
		echo '<p><label for="pagapress-diag-report-text">' . esc_html__( 'Copy this report into support requests.', 'pagapress' ) . '</label></p>';
		echo '<textarea id="pagapress-diag-report-text" class="large-text code" rows="18" readonly>' . esc_textarea( $text ) . '</textarea>';
		echo '<p><button type="button" class="button button-primary" data-pagapress-copy="pagapress-diag-report-text">' . esc_html__( 'Copy to clipboard', 'pagapress' ) . '</button> <span class="pagapress-diag-copied" role="status" aria-live="polite"></span></p>';
	}

	private static function log(): void {
		echo '<h2 id="pagapress-diag-log">' . esc_html__( 'Log (last 200 lines)', 'pagapress' ) . '</h2>';
		if ( ! Logger::enabled() ) {
			echo '<p class="description">' . esc_html__( 'Debug logging is off. Turn on "Debug log" in the diagnostics settings to record PagaPress activity.', 'pagapress' ) . '</p>';
		}
		$lines = LogReader::last_lines( 200 );
		if ( ! $lines ) {
			echo '<p>' . esc_html__( 'No PagaPress log entries yet.', 'pagapress' ) . '</p>';
		} else {
			echo '<pre class="pagapress-diag-log" tabindex="0" aria-label="' . esc_attr__( 'PagaPress log', 'pagapress' ) . '">' . esc_html( implode( "\n", $lines ) ) . '</pre>';
		}
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=wc-status&tab=logs&source=pagapress' ) ) . '">' . esc_html__( 'Open in WooCommerce → Status → Logs', 'pagapress' ) . '</a></p>';
	}
}
