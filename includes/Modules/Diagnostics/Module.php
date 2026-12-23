<?php
/**
 * Diagnostics module: safe mode, bypass, hook inspector, conflict hints, system report, log viewer.
 *
 * Booted even in bypass/safe mode (Plugin::boot), so it only adds the admin banner on the front end.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Diagnostics;

use PagaPress\Assets;
use PagaPress\Context;
use PagaPress\Modules\AbstractModule;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	public function id(): string {
		return 'diagnostics';
	}

	public function title(): string {
		return __( 'Diagnostics', 'paga' );
	}

	public function description(): string {
		return __( 'Find out whether Paga or something else causes a problem, and switch Paga off safely.', 'paga' );
	}

	public function defaults(): array {
		return array(
			'safe_mode'     => false,
			'bypass_public' => false,
			'delete_data'   => false,
			'debug_log'     => false,
		);
	}

	public function fields(): array {
		return array(
			array(
				'key'   => 'safe_mode',
				'type'  => 'checkbox',
				'label' => __( 'Switch Paga off in the shop (safe mode)', 'paga' ),
				'help'  => __( 'Everybody gets the normal WooCommerce checkout. Your settings stay.', 'paga' ),
			),
			array(
				'key'   => 'bypass_public',
				'type'  => 'checkbox',
				'label' => __( 'Let anyone compare with the normal checkout', 'paga' ),
				'help'  => __( 'Whoever adds <code>?pagapress_bypass=1</code> to the checkout address sees it without Paga. Off: only shop managers can.', 'paga' ),
			),
			array(
				'key'   => 'debug_log',
				'type'  => 'checkbox',
				'label' => __( 'Keep a log for support', 'paga' ),
				'help'  => __( 'Writes what Paga does to WooCommerce &rarr; Status &rarr; Logs.', 'paga' ),
			),
			array(
				'type'  => 'heading',
				'label' => __( 'Deleting Paga', 'paga' ),
				'fold'  => true,
			),
			array(
				'key'   => 'delete_data',
				'type'  => 'checkbox',
				'label' => __( 'Also erase everything when the plugin is deleted', 'paga' ),
				'help'  => __( 'Settings, figures, order bumps, offers and most details Paga saved on orders, such as delivery dates, are removed for good.', 'paga' ),
			),
		);
	}

	/** Is Paga working in the shop. */
	public function status(): array {
		if ( $this->opt( 'safe_mode' ) ) {
			return array( array( 'warning', __( 'Safe mode is on, so shoppers get the normal WooCommerce checkout without Paga.', 'paga' ), \PagaPress\Admin\Admin::settings_url( 'diagnostics' ), __( 'Turn it off', 'paga' ) ) );
		}
		return array( array( 'on', __( 'Paga is working in the shop.', 'paga' ), '', '', __( 'On', 'paga' ) ) );
	}

	public function block_support(): string {
		return 'full';
	}

	public function enabled_by_default(): bool {
		return true;
	}

	public function boot(): void {
		CacheProbe::boot();
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_banner' ) );
		add_action( 'wp_footer', array( $this, 'render_banner' ), 50 );
		add_action( 'template_redirect', array( $this, 'maybe_capture_hooks' ), 1 );
	}

	public function admin_boot(): void {
		add_action( 'pagapress_admin_enqueue', array( $this, 'admin_enqueue' ) );
		add_filter( 'pagapress_overview_alerts', array( $this, 'overview_alerts' ) );
	}

	public function admin_pages(): array {
		return array(
			array(
				'slug'   => 'pagapress-diagnostics',
				'title'  => __( 'Diagnostics', 'paga' ),
				'render' => array( AdminPage::class, 'render' ),
			),
		);
	}

	private function show_banner(): bool {
		return ! is_admin() && Context::is_bypassed() && current_user_can( 'manage_woocommerce' );
	}

	public function enqueue_banner(): void {
		if ( $this->show_banner() ) {
			Assets::style( 'pagapress-diagnostics-banner', 'css/diagnostics/banner.css' );
		}
	}

	public function render_banner(): void {
		if ( ! $this->show_banner() ) {
			return;
		}
		$safe = (bool) $this->opt( 'safe_mode' );
		if ( $safe ) {
			$text = __( 'Paga safe mode is on — this is stock WooCommerce checkout for everyone.', 'paga' );
			$link = \PagaPress\Admin\Admin::settings_url( 'diagnostics' );
			$cta  = __( 'Diagnostics settings', 'paga' );
		} else {
			$text = __( 'Paga bypass active — this is stock WooCommerce checkout', 'paga' );
			$link = add_query_arg( 'pagapress_bypass', '0' ); // Also ends the cookie that keeps it on.
			$cta  = __( 'Exit bypass', 'paga' );
		}
		echo '<div class="pagapress-bypass-banner" role="region" aria-label="' . esc_attr__( 'Paga bypass', 'paga' ) . '"><span>' . esc_html( $text ) . '</span> <a href="' . esc_url( $link ) . '">' . esc_html( $cta ) . '</a></div>';
	}

	/** `?pagapress_inspect=<nonce>` on the front end: snapshot checkout hooks at the end of the page render. */
	public function maybe_capture_hooks(): void {
		if ( ! isset( $_GET['pagapress_inspect'] ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['pagapress_inspect'] ) ), 'pagapress_inspect' ) ) {
			return;
		}
		add_action(
			'wp_enqueue_scripts',
			static function () {
				Assets::style( 'pagapress-diagnostics-banner', 'css/diagnostics/banner.css' );
			}
		);
		add_action(
			'wp_footer',
			static function () {
				$url = remove_query_arg( 'pagapress_inspect', home_url( add_query_arg( array() ) ) );
				HookInspector::save_snapshot( $url );
				echo '<div class="pagapress-bypass-banner pagapress-bypass-banner--inspect" role="status"><span>' . esc_html__( 'Paga: checkout hooks captured.', 'paga' ) . '</span> <a href="' . esc_url( admin_url( 'admin.php?page=pagapress-diagnostics#pagapress-diag-hooks' ) ) . '">' . esc_html__( 'Back to diagnostics', 'paga' ) . '</a></div>';
			},
			PHP_INT_MAX - 10
		);
	}

	public function admin_enqueue( $hook ): void {
		if ( false === strpos( (string) $hook, 'pagapress-diagnostics' ) ) {
			return;
		}
		wp_enqueue_style( 'pagapress-diagnostics-admin', Assets::url( 'css/diagnostics/admin.css' ), array( 'pagapress-admin' ), Assets::version( 'css/diagnostics/admin.css' ) );
		wp_enqueue_script( 'pagapress-diagnostics-admin', Assets::url( 'js/diagnostics/admin.js' ), array(), Assets::version( 'js/diagnostics/admin.js' ), true );
		wp_localize_script(
			'pagapress-diagnostics-admin',
			'pagapressDiagnostics',
			array(
				'copied' => __( 'Copied to clipboard.', 'paga' ),
				'failed' => __( 'Copy failed. Select the text and press Ctrl+C.', 'paga' ),
			)
		);
	}

	/** Known conflicts, for the Overview. */
	public function overview_alerts( $alerts ): array {
		$alerts = (array) $alerts;
		$url    = admin_url( 'admin.php?page=pagapress-diagnostics' );
		foreach ( AdminPage::detected_conflicts() as $rule ) {
			if ( 'currency_switcher' === ( $rule['id'] ?? '' ) ) {
				continue; // The Overview says this itself, in full.
			}
			if ( 'warning' === ( $rule['severity'] ?? '' ) ) {
				/* translators: %s: conflict title */
				$alerts[] = array( 'warning', sprintf( __( 'Possible conflict: %s', 'paga' ), $rule['title'] ), $url . '#pagapress-diag-conflicts' );
			}
		}
		return $alerts;
	}
}
