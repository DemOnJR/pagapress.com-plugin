/**
 * PagaPress promotions on the Cart and Checkout blocks:
 * - "You saved $X" row in the order-meta slot, from Store API extension data `pagapress-promotions`.
 * - Readable labels for PagaPress virtual coupon codes (checkout filter `coupons`).
 * Line strikethrough is native in the blocks (price < regular price).
 */
(function (wp, wc) {
	'use strict';

	if (!wp || !wc || !wc.blocksCheckout || !wp.plugins || !wp.element || !wp.data) { return; }

	var el = wp.element.createElement;
	var NS = 'pagapress-promotions';
	var Slot = wc.blocksCheckout.ExperimentalOrderMeta;

	function useData() {
		return wp.data.useSelect(function (select) {
			var store = select('wc/store/cart');
			var cart = store && store.getCartData ? store.getCartData() : null;
			return (cart && cart.extensions && cart.extensions[NS]) || null;
		}, []);
	}

	function Saved() {
		var d = useData();
		var show = !!(d && d.show && Number(d.saved) > 0);
		return el(
			'div',
			{ className: 'pagapress-promo-saved-wrap', 'aria-live': 'polite' },
			show ? el(
				'div',
				{ className: 'wc-block-components-totals-item pagapress-promo-saved' },
				el('span', { className: 'wc-block-components-totals-item__label' }, d.label),
				el('span', { className: 'wc-block-components-totals-item__value' }, el('strong', null, d.saved_formatted))
			) : null
		);
	}

	if (Slot) {
		wp.plugins.registerPlugin('pagapress-promotions', {
			scope: 'woocommerce-checkout',
			render: function () { return el(Slot, null, el(Saved)); }
		});
	}

	if (typeof wc.blocksCheckout.registerCheckoutFilters === 'function') {
		wc.blocksCheckout.registerCheckoutFilters(NS, {
			coupons: function (coupons, extensions) {
				var ext = extensions && extensions[NS] ? extensions : null;
				if (!ext) {
					// The totals coupon list calls this filter without extensions: read them from the cart store.
					var store = wp.data.select('wc/store/cart');
					var cart = store && store.getCartData ? store.getCartData() : null;
					ext = (cart && cart.extensions) || {};
				}
				var labels = (ext[NS] && ext[NS].coupon_labels) || {};
				return (coupons || []).map(function (c) {
					return c && labels[c.code] ? Object.assign({}, c, { label: labels[c.code] }) : c;
				});
			}
		});
	}
})(window.wp, window.wc);
