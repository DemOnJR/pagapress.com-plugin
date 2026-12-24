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
		\PagaPress\Admin\Fields::enqueue_pickers();
		wp_enqueue_style( 'pagapress-promotions-admin', PAGAPRESS_URL . 'assets/css/promotions/admin.css', array(), \PagaPress\Assets::version( 'css/promotions/admin.css' ) );
		wp_enqueue_script( 'pagapress-promotions-admin', PAGAPRESS_URL . 'assets/js/promotions/admin.js', array( 'jquery', 'wc-enhanced-select', 'pagapress-admin' ), \PagaPress\Assets::version( 'js/promotions/admin.js' ), true );

		$roles = array( array( 'id' => 'guest', 'name' => __( 'Guest (not logged in)', 'paga' ) ) );
		foreach ( wp_roles()->get_names() as $id => $name ) {
			$roles[] = array( 'id' => $id, 'name' => translate_user_role( $name ) );
		}
		$methods = array();
		foreach ( \PagaPress\Modules\Upsells\ThankYouContent::shipping_choices() as $id => $name ) {
			$methods[] = array( 'id' => $id, 'name' => $name );
		}
		$countries = array();
		if ( function_exists( 'WC' ) && WC()->countries ) {
			foreach ( WC()->countries->get_countries() as $code => $name ) {
				$countries[] = array( 'id' => $code, 'name' => html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ) );
			}
		}
		global $wp_locale;
		$weekdays = array();
		for ( $i = 1; $i <= 7; $i++ ) {
			$weekdays[] = $wp_locale->get_weekday( $i % 7 ); // Monday first, as rules store them.
		}
		$error = get_option( 'pagapress_promotions_last_error' );
		wp_localize_script(
			'pagapress-promotions-admin',
			'pagapressPromotions',
			array(
				'rest'      => esc_url_raw( rest_url( 'pagapress/v1/promotions' ) ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
				'rows'      => Rest::rows( \PagaPress\Admin\ToolStats::days( $_GET ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display filter.
				'days'      => \PagaPress\Admin\ToolStats::days( $_GET ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display filter.
				'templates' => RuleSchema::templates(),
				'roles'     => $roles,
				'methods'   => $methods,
				'countries' => $countries,
				'weekdays'  => $weekdays,
				'currency'  => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES ),
				'timezone'  => wp_timezone_string(),
				'linkBase'  => home_url( '/' ),
				'pretty'    => (bool) \PagaPress\Settings::get( 'promotions', 'pretty_links' ) ? home_url( '/' . trim( (string) \PagaPress\Settings::get( 'promotions', 'pretty_base', 'go' ), '/' ) . '/' ) : '',
				'error'     => is_array( $error ) && ( time() - (int) $error['time'] ) < DAY_IN_SECONDS ? $error : null,
				'i18n'      => self::texts(),
			)
		);
	}

	/** The conditions of a promotion, as the editor names them. */
	public static function conditions(): array {
		return array(
			'subtotal'    => __( 'The cart is worth', 'paga' ),
			'item_count'  => __( 'The number of items', 'paga' ),
			'products'    => __( 'The cart has products', 'paga' ),
			'categories'  => __( 'The cart has categories', 'paga' ),
			'role'        => __( 'The customer is', 'paga' ),
			'logged_in'   => __( 'Logged in', 'paga' ),
			'first_order' => __( 'This is their first order', 'paga' ),
			'order_count' => __( 'Orders before this one', 'paga' ),
			'total_spent' => __( 'Spent before', 'paga' ),
			'country'     => __( 'Billing country', 'paga' ),
			'coupon'      => __( 'A coupon', 'paga' ),
			'promo_link'  => __( 'They came from a promotion link', 'paga' ),
		);
	}

	/** Every text the editor's script shows. */
	private static function texts(): array {
		return array(
			// Messages.
			'saved'           => __( 'Promotion saved.', 'paga' ),
			'deleted'         => __( 'Promotion deleted.', 'paga' ),
			'needName'        => __( 'Give the promotion a name.', 'paga' ),
			'confirm'         => __( 'Delete this promotion? Its figures are kept.', 'paga' ),
			'discard'         => __( 'Leave without saving your changes?', 'paga' ),
			'replace'         => __( 'Replace what you have entered with this example?', 'paga' ),
			'error'           => __( 'Something went wrong. Please try again.', 'paga' ),
			/* translators: %s: error message */
			'skipped'         => __( 'Promotions were skipped for a cart because of an error: %s', 'paga' ),
			// The list.
			'empty'           => __( 'No promotions yet. Add your first automatic discount: your shoppers do not need a code.', 'paga' ),
			'addEmpty'        => __( 'Start from nothing', 'paga' ),
			'colName'         => __( 'Promotion', 'paga' ),
			'colKind'         => __( 'Kind', 'paga' ),
			'colStatus'       => __( 'Status', 'paga' ),
			'colWhen'         => __( 'When', 'paga' ),
			'colOrders'       => __( 'Orders', 'paga' ),
			'colDiscount'     => __( 'Discount given', 'paga' ),
			'colTotals'       => __( 'Order totals', 'paga' ),
			'colActions'      => __( 'Actions', 'paga' ),
			'figures'         => __( 'Orders: paid orders that got the promotion. Discount given: what it took off them. Order totals: the full value of those orders, not extra sales it caused.', 'paga' ),
			'broken'          => __( 'Not working', 'paga' ),
			/* translators: %s: name shoppers see */
			'shopName'        => __( 'Your name for it: %s', 'paga' ),
			'edit'            => __( 'Edit', 'paga' ),
			'pause'           => __( 'Pause', 'paga' ),
			'resume'          => __( 'Resume', 'paga' ),
			'del'             => __( 'Delete', 'paga' ),
			/* translators: %s: promotion name */
			'editNamed'       => __( 'Edit %s', 'paga' ),
			/* translators: %s: promotion name */
			'delNamed'        => __( 'Delete %s', 'paga' ),
			'states'          => array(
				'active'    => __( 'Running', 'paga' ),
				'paused'    => __( 'Paused', 'paga' ),
				'scheduled' => __( 'Starts later', 'paga' ),
				'expired'   => __( 'Ended', 'paga' ),
				'waiting'   => __( 'Waiting for its days or hours', 'paga' ),
				'used'      => __( 'Used up', 'paga' ),
			),
			'kinds'           => array(
				'product'  => __( 'Lower product prices', 'paga' ),
				'tiers'    => __( 'Buy more, pay less', 'paga' ),
				'bogo'     => __( 'Buy X, get Y', 'paga' ),
				'cart'     => __( 'Discount on the cart', 'paga' ),
				'shipping' => __( 'Free or cheaper shipping', 'paga' ),
				'gift'     => __( 'Free gift', 'paga' ),
			),
			// Templates.
			'gallery'         => __( 'Start from an example', 'paga' ),
			/* translators: %s: currency symbol */
			'galleryHelp'     => __( 'Pick one, change what you like (amounts are examples in %s), then save.', 'paga' ),
			'use'             => __( 'Use this example', 'paga' ),
			/* translators: %s: example name */
			'useNamed'        => __( 'Use the example: %s', 'paga' ),
			// The editor.
			'back'            => __( 'All promotions', 'paga' ),
			'newTitle'        => __( 'New promotion', 'paga' ),
			/* translators: %s: promotion name */
			'editTitle'       => __( 'Edit: %s', 'paga' ),
			'create'          => __( 'Create promotion', 'paga' ),
			'update'          => __( 'Save promotion', 'paga' ),
			'cancel'          => __( 'Cancel', 'paga' ),
			'secWhat'         => __( 'The offer', 'paga' ),
			'label'           => __( 'Name shoppers see', 'paga' ),
			'labelHelp'       => __( 'Shown in the cart, on the order and in emails.', 'paga' ),
			'kind'            => __( 'What it does', 'paga' ),
			'status'          => __( 'Status', 'paga' ),
			'on'              => __( 'Active', 'paga' ),
			'off'             => __( 'Paused', 'paga' ),
			'secDiscount'     => __( 'The discount', 'paga' ),
			'discountType'    => __( 'Kind of discount', 'paga' ),
			'percentOff'      => __( 'Percentage off', 'paga' ),
			'amountOff'       => __( 'Amount off', 'paga' ),
			'fixedPrice'      => __( 'Fixed price', 'paga' ),
			'value'           => __( 'How much', 'paga' ),
			'discountHelp'    => __( 'For product prices, amounts are per item. For the cart, they are off the whole cart.', 'paga' ),
			'secTiers'        => __( 'Quantities and discounts', 'paga' ),
			'mode'            => __( 'How the discount counts', 'paga' ),
			'modeBulk'        => __( 'All items get the best discount reached', 'paga' ),
			'modeTiered'      => __( 'Each group of items gets its own discount', 'paga' ),
			'count'           => __( 'Which items are counted together', 'paga' ),
			'countLine'       => __( 'The same product with the same options', 'paga' ),
			'countProduct'    => __( 'The same product, all options together', 'paga' ),
			'countSet'        => __( 'All matching products together', 'paga' ),
			'fromQty'         => __( 'From this many', 'paga' ),
			'adjust'          => __( 'Discount', 'paga' ),
			'amount'          => __( 'How much', 'paga' ),
			'amountEach'      => __( 'Amount off each', 'paga' ),
			'unitPrice'       => __( 'Price for each', 'paga' ),
			'addTier'         => __( 'Add a quantity', 'paga' ),
			'remove'          => __( 'Remove', 'paga' ),
			'secBogo'         => __( 'Buy X, get Y', 'paga' ),
			'buyQty'          => __( 'The shopper buys', 'paga' ),
			'getQty'          => __( 'And gets', 'paga' ),
			'getFrom'         => __( 'Gets which products', 'paga' ),
			'same'            => __( 'The same ones (the cheapest is discounted)', 'paga' ),
			'other'           => __( 'Other products', 'paga' ),
			'otherHelp'       => __( 'Shoppers put these in the cart themselves, then the discount appears. To add a present for them, choose "Free gift" as the kind of promotion.', 'paga' ),
			'getProducts'     => __( 'Products they get', 'paga' ),
			'getCats'         => __( 'Categories they get', 'paga' ),
			'reward'          => __( 'Discount on what they get', 'paga' ),
			'free'            => __( 'Free', 'paga' ),
			'maxApps'         => __( 'Times it can count in one cart', 'paga' ),
			'maxAppsHelp'     => __( '0 = no limit.', 'paga' ),
			'secShipping'     => __( 'Shipping', 'paga' ),
			'shipKind'        => __( 'Shipping becomes', 'paga' ),
			'shipFree'        => __( 'Free', 'paga' ),
			'shipPercent'     => __( 'Cheaper by a percentage', 'paga' ),
			'percentage'      => __( 'Percentage', 'paga' ),
			'methods'         => __( 'Only these shipping methods (none ticked = all except local pickup)', 'paga' ),
			'secGift'         => __( 'The gift', 'paga' ),
			'gift'            => __( 'Gift product', 'paga' ),
			'giftHelp'        => __( 'A simple product, or one option of a product with options.', 'paga' ),
			'giftQty'         => __( 'How many', 'paga' ),
			'secProducts'     => __( 'On which products', 'paga' ),
			'onlyProducts'    => __( 'Only these products', 'paga' ),
			'onlyHelp'        => __( 'Leave empty for all products.', 'paga' ),
			'onlyCats'        => __( 'Only these categories', 'paga' ),
			'catsHelp'        => __( 'Categories inside them count too.', 'paga' ),
			'leaveOut'        => __( 'Leave some products out', 'paga' ),
			'exProducts'      => __( 'Not these products', 'paga' ),
			'exCats'          => __( 'Not these categories', 'paga' ),
			'exSale'          => __( 'Not products already on sale', 'paga' ),
			'searchProducts'  => __( 'Search for a product…', 'paga' ),
			'searchCats'      => __( 'Search for a category…', 'paga' ),
			'searchCountries' => __( 'Choose countries…', 'paga' ),
			'secWhen'         => __( 'When', 'paga' ),
			/* translators: %s: time zone */
			'whenHelp'        => __( 'Leave empty to run all the time. Times are your shop\'s (%s).', 'paga' ),
			'starts'          => __( 'Starts', 'paga' ),
			'ends'            => __( 'Ends', 'paga' ),
			'days'            => __( 'Only on these days (none ticked = every day)', 'paga' ),
			'from'            => __( 'Each day from', 'paga' ),
			'until'           => __( 'Each day until', 'paga' ),
			'overnight'       => __( 'Hours such as 22:00 to 02:00 belong to the day they start.', 'paga' ),
			'secLimits'       => __( 'How often', 'paga' ),
			'limitTotal'      => __( 'Orders that can have it, in total', 'paga' ),
			'limitCustomer'   => __( 'Orders of one customer that can have it', 'paga' ),
			'limitHelp'       => __( 'Leave empty for no limit. Orders count from the moment you set one; cancelled and failed orders do not count.', 'paga' ),
			'secWho'          => __( 'For whom', 'paga' ),
			'everyone'        => __( 'Everybody gets it.', 'paga' ),
			'whoHelp'         => __( 'All conditions of a group must be true. With several groups, one group is enough.', 'paga' ),
			'addCondition'    => __( 'Add a condition', 'paga' ),
			'addAnd'          => __( 'And also…', 'paga' ),
			'addOr'           => __( 'Or else…', 'paga' ),
			'or'              => __( 'Or', 'paga' ),
			'condition'       => __( 'Condition', 'paga' ),
			'compare'         => __( 'How to compare', 'paga' ),
			'condValue'       => __( 'Value', 'paga' ),
			'yes'             => __( 'Yes', 'paga' ),
			'no'              => __( 'No', 'paga' ),
			'codes'           => __( 'Codes', 'paga' ),
			'codesAny'        => __( 'Codes (empty = any coupon)', 'paga' ),
			'needValue'       => __( 'Fill in every condition, or remove it.', 'paga' ),
			'conditions'      => self::conditions(),
			'ops'             => array(
				'gte'     => __( 'at least', 'paga' ),
				'gt'      => __( 'more than', 'paga' ),
				'lte'     => __( 'at most', 'paga' ),
				'lt'      => __( 'less than', 'paga' ),
				'eq'      => __( 'exactly', 'paga' ),
				'any'     => __( 'any of', 'paga' ),
				'all'     => __( 'all of', 'paga' ),
				'none'    => __( 'none of', 'paga' ),
				'present' => __( 'is applied', 'paga' ),
				'absent'  => __( 'is not applied', 'paga' ),
				'is'      => __( 'is', 'paga' ),
				'with'    => __( 'with the code', 'paga' ),
				'without' => __( 'without the code', 'paga' ),
			),
			'secLooks'        => __( 'How it looks', 'paga' ),
			'badge'           => __( 'Label on products', 'paga' ),
			'badgeHelp'       => __( 'Such as "2 for 1", on product pages and in the shop. For product prices, quantities and buy X get Y.', 'paga' ),
			'badgePlaceholder' => __( '2 for 1', 'paga' ),
			'countdown'       => __( 'Count down to the end date', 'paga' ),
			'table'           => __( 'Show a price table for the quantities', 'paga' ),
			'more'            => __( 'More options', 'paga' ),
			'internal'        => __( 'Your own name for it', 'paga' ),
			'internalHelp'    => __( 'Only you see it. Leave empty to use the name shoppers see.', 'paga' ),
			'priority'        => __( 'Place in the order', 'paga' ),
			'priorityHelp'    => __( 'Promotions of the same kind run from the lowest number.', 'paga' ),
			'stack'           => __( 'With other promotions', 'paga' ),
			'stackable'       => __( 'Combines with them', 'paga' ),
			'exclusivePhase'  => __( 'No other promotion of the same kind', 'paga' ),
			'exclusiveAll'    => __( 'No other discount (shipping and gifts still apply)', 'paga' ),
			'stackHelp'       => 'first' === \PagaPress\Settings::get( 'promotions', 'line_strategy' )
				? __( 'With "No other discount", the others stop as soon as this one takes something off.', 'paga' )
				: __( 'With "No other discount", shoppers get what is better for them: this promotion alone, or the others without it.', 'paga' ),
			/* translators: %s: currency symbol */
			'maxDiscount'     => __( 'Most it can take off one order (%s)', 'paga' ),
			'noLimit'         => __( 'No limit', 'paga' ),
			'individual'      => __( 'Also with coupons that cannot be combined', 'paga' ),
			'individualHelp'  => __( 'Cart discounts and buy X get Y stop while such a coupon is applied, unless ticked.', 'paga' ),
			'exSubs'          => __( 'Not subscription products', 'paga' ),
			/* translators: %d: promotion number */
			'number'          => __( 'Promotion number: %d', 'paga' ),
			/* translators: %s: address */
			'link'            => __( 'Promotion link: %s', 'paga' ),
		);
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$module = \PagaPress\Plugin::instance()->module( Module::ID );
		// Header, tabs and the "Add promotion" button (#pagapress-promo-new) come from the shared admin shell.
		echo '<div class="pagapress-promo-admin">';
		// Hidden by the script while one promotion is edited, so that the screen has one job.
		echo '<div id="pagapress-promo-overview">';
		foreach ( \PagaPress\Admin\Status::of( $module ) as $item ) {
			// "See the promotions" points at this very screen.
			if ( isset( $item[2] ) && admin_url( 'admin.php?page=' . self::SLUG ) === $item[2] ) {
				unset( $item[2], $item[3] );
			}
			\PagaPress\Admin\Status::render( array( $item ) );
		}
		$this->render_stats();
		echo '</div>';
		echo '<div id="pagapress-promo-notice" role="status" aria-live="polite"></div>';
		echo '<div id="pagapress-promo-app"><p>' . esc_html__( 'Loading…', 'paga' ) . '</p></div>';
		echo '<noscript><p>' . esc_html__( 'The promotions editor needs JavaScript.', 'paga' ) . '</p></noscript>';
		echo '</div>';
	}

	/** Range switch and cards: how many orders got a discount and what it cost (from the usage table). */
	private function render_stats(): void {
		$ts   = \PagaPress\Admin\ToolStats::class;
		$days = $ts::days( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display filter.
		$r    = $ts::range( $days, time(), wp_timezone() );
		$c    = Repository::totals( $r['from'], $r['to'] );
		$v    = Repository::totals( $r['prev_from'], $r['prev_to'] );
		$avg  = static function ( array $t ): float {
			return $t['orders'] > 0 ? $t['discount'] / $t['orders'] : 0.0;
		};
		\PagaPress\Admin\Shell::range_picker( $days, array( 'page' => self::SLUG ) );
		\PagaPress\Admin\Shell::cards(
			array(
				$ts::card( __( 'Orders with a discount', 'paga' ), number_format_i18n( $c['orders'] ), $c['orders'], $v['orders'], __( 'Paid orders that got at least one promotion', 'paga' ) ),
				$ts::card( __( 'Discount given', 'paga' ), $ts::money( $c['discount'] ), $c['discount'], $v['discount'], __( 'What the promotions took off those orders', 'paga' ) ),
				$ts::card( __( 'Average discount', 'paga' ), $ts::money( $avg( $c ) ), $avg( $c ), $avg( $v ), __( 'Discount given, divided by those orders', 'paga' ) ),
				$ts::card( __( 'Order totals', 'paga' ), $ts::money( $c['order_totals'] ), $c['order_totals'], $v['order_totals'], __( 'Full value of those orders, not extra sales the discount caused', 'paga' ) ),
			),
			__( 'Discount results', 'paga' ),
			$days
		);
		$ts::currency_note();
		/* translators: %d: number of days */
		echo '<h2>' . esc_html( sprintf( __( 'Promotions (figures for the last %d days)', 'paga' ), $days ) ) . '</h2>';
	}
}
