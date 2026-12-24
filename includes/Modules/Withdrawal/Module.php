<?php
/**
 * Withdrawals: the online function to withdraw from a contract that shops selling to consumers in the EU must offer
 * since 19 June 2026 (Article 11a of Directive 2011/83/EU, added by Directive (EU) 2023/2673).
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Withdrawal;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use PagaPress\Assets;
use PagaPress\Modules\AbstractModule;
use PagaPress\Settings;

defined( 'ABSPATH' ) || exit;

final class Module extends AbstractModule {

	const ID   = 'withdrawal';
	const SLUG = 'pagapress-withdrawals';

	public function id(): string {
		return self::ID;
	}

	public function title(): string {
		return __( 'Withdrawals', 'paga' );
	}

	public function description(): string {
		return __( 'The withdrawal button for shops that sell to consumers in the EU: a link on every page and on orders, a short form, a confirmation by email, and a list for you.', 'paga' );
	}

	public function enabled_by_default(): bool {
		return false;
	}

	public function defaults(): array {
		return array(
			'footer_link'        => true,
			'days'               => 30,
			'exclude_products'   => array(),
			'exclude_categories' => array(),
			'button'             => __( 'Withdraw from contract here', 'paga' ),
			'confirm'            => __( 'Confirm withdrawal', 'paga' ),
		);
	}

	public function texts(): array {
		return array( 'button', 'confirm' );
	}

	public function fields(): array {
		return array(
			array( 'type' => 'heading', 'label' => __( 'Where shoppers find it', 'paga' ), 'help' => __( 'The button is on each order (My Account, order confirmation and emails). Customers without an account use the page. Mention the page in your terms too: the law asks for that.', 'paga' ) ),
			array( 'key' => 'footer_link', 'type' => 'checkbox', 'label' => __( 'Link at the bottom of every page', 'paga' ), 'help' => __( 'Untick it only if you put the page in your own menu or footer: it must be easy to find.', 'paga' ) ),
			array( 'key' => 'days', 'type' => 'number', 'min' => 14, 'max' => 400, 'label' => __( 'Show the button on an order until', 'paga' ), 'after' => __( 'days after it was completed', 'paga' ), 'help' => __( 'Customers have at least 14 days from the day the goods arrive. Your shop does not know that day, so leave some room.', 'paga' ) ),
			array( 'type' => 'heading', 'label' => __( 'Without a right of withdrawal', 'paga' ), 'fold' => true, 'help' => __( 'For example goods made to measure, food that spoils quickly, or tickets for a date. If you are not sure, leave this empty.', 'paga' ) ),
			array( 'key' => 'exclude_products', 'type' => 'products', 'label' => __( 'Products', 'paga' ) ),
			array( 'key' => 'exclude_categories', 'type' => 'categories', 'label' => __( 'Categories', 'paga' ) ),
			array( 'type' => 'heading', 'label' => __( 'Words on the buttons', 'paga' ), 'fold' => true, 'help' => __( 'The law wants these words in the language of your shop, or others that are just as clear. In Germany: "Vertrag widerrufen" and "Widerruf bestätigen".', 'paga' ) ),
			array( 'key' => 'button', 'type' => 'text', 'label' => __( 'Button that opens the form', 'paga' ) ),
			array( 'key' => 'confirm', 'type' => 'text', 'label' => __( 'Button that sends it', 'paga' ) ),
		);
	}

	public function tables( string $prefix, string $collate ): array {
		return array( Requests::schema( $prefix, $collate ) );
	}

	public function status(): array {
		if ( ! Page::id() ) {
			return array( array( 'warning', __( 'The page with the form is missing or not published, so nobody can withdraw.', 'paga' ), AdminPage::url( 'page' ), __( 'Make the page', 'paga' ) ) );
		}
		$out = array( array( 'on', $this->opt( 'footer_link' ) ? __( 'Shoppers find it at the bottom of every page and on their orders.', 'paga' ) : __( 'Shoppers find it on their orders. The link at the bottom of every page is off, so put the page in your menu.', 'paga' ), Page::url(), __( 'See the page', 'paga' ) ) );
		// WooCommerce has a plain form of its own since 11.1, off by default: two forms would mean two lists.
		if ( class_exists( FeaturesUtil::class ) && FeaturesUtil::feature_is_enabled( 'order_withdrawal' ) ) {
			$out[] = array( 'warning', __( 'WooCommerce\'s own withdrawal form is on too. What customers send there is not in this list. Switch one of the two off.', 'paga' ), admin_url( 'admin.php?page=wc-settings&tab=advanced&section=features' ), __( 'WooCommerce features', 'paga' ) );
		}
		return $out;
	}

	public function admin_pages(): array {
		return array( array( 'slug' => self::SLUG, 'title' => __( 'Withdrawals', 'paga' ), 'render' => array( AdminPage::class, 'render' ) ) );
	}

	/** Not in boot(): it is a legal duty, so it also works in safe mode, and it touches neither cart nor checkout. */
	public function boot_stats(): void {
		( new Privacy() )->hooks();
		if ( Settings::module_enabled( self::ID ) ) {
			( new Page() )->hooks();
			return;
		}
		// The page stays when the tool is off: say what to do instead of showing a bare [shortcode].
		add_shortcode(
			Page::SHORTCODE,
			static function () {
				/* translators: %s: email address */
				return '<p>' . esc_html( sprintf( __( 'To withdraw from an order, please write to %s.', 'paga' ), get_option( 'woocommerce_email_from_address', get_option( 'admin_email' ) ) ) ) . '</p>';
			}
		);
	}

	public function admin_boot(): void {
		add_action( 'admin_init', array( $this, 'make_page' ) );
		add_action( 'admin_post_' . AdminPage::ACTION, array( AdminPage::class, 'act' ) );
		add_filter( 'pagapress_overview_alerts', array( $this, 'overview_alerts' ) );
		add_action( 'pagapress_admin_enqueue', array( $this, 'enqueue_admin' ) );
	}

	public function make_page(): void {
		if ( ! wp_doing_ajax() && current_user_can( 'manage_woocommerce' ) && false === get_option( Page::OPTION ) ) {
			Page::make();
		}
	}

	public function enqueue_admin( $hook ): void {
		if ( false !== strpos( (string) $hook, self::SLUG ) ) {
			wp_enqueue_style( 'pagapress-withdrawal-admin', Assets::url( 'css/withdrawal/admin.css' ), array( 'pagapress-admin' ), Assets::version( 'css/withdrawal/admin.css' ) );
		}
	}

	public function overview_alerts( $alerts ): array {
		$alerts = (array) $alerts;
		$new    = Requests::count( 'new' );
		if ( $new ) {
			/* translators: %d: number of withdrawals */
			$alerts[] = array( 'warning', sprintf( _n( '%d customer withdrew from an order. Please deal with it.', '%d withdrawals from orders are waiting for you.', $new, 'paga' ), $new ), admin_url( 'admin.php?page=' . self::SLUG ) );
		}
		if ( ! Page::id() ) {
			$alerts[] = array( 'warning', __( 'The page where customers withdraw from an order is missing.', 'paga' ), admin_url( 'admin.php?page=' . self::SLUG ) );
		}
		return $alerts;
	}
}
