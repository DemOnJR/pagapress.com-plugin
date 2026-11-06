/**
 * PagaPress drawer checkout, inside the iframe (`?pagapress_embed=1`). Vanilla JS; jQuery only to listen to
 * WooCommerce's own `checkout_place_order_success` event on the classic form.
 *
 * - Breaks out to the top window when the checkout finishes (order-received), needs the order-pay page
 *   (3-D Secure, offsite flows) or redirects to another origin (PayPal, hosted payment pages).
 * - Never cancels Woo's own redirect: a gateway handler that returns false still wins.
 * - Tells the parent drawer it is ready, forwards Escape, and opens other links in the top window.
 */
(function (window, document) {
	'use strict';

	var PagaPress = window.PagaPress;
	var data = (PagaPress && PagaPress.data('sidecartEmbed')) || {};
	var endpoints = (data.endpoints || ['order-received', 'order-pay']).filter(Boolean);
	var origin = window.location.origin;
	var framed = false;
	try { framed = window.top !== window.self; } catch (e) { framed = true; }

	function strip(url) {
		try {
			var u = new URL(String(url), window.location.href);
			u.searchParams.delete('pagapress_embed');
			return u.href;
		} catch (e) { return String(url); }
	}

	// Opened directly (not in the drawer): show the normal checkout page instead.
	if (!framed) {
		window.location.replace(strip(window.location.href));
		return;
	}

	var parentWin = window.parent;
	var leaving = false;

	function post(action, extra) {
		var msg = { type: 'pagapress-embed', action: action };
		Object.keys(extra || {}).forEach(function (k) { msg[k] = extra[k]; });
		try { parentWin.postMessage(msg, origin); } catch (e) { /* parent gone */ }
	}

	function resolve(url) {
		try { return new URL(String(url), window.location.href); } catch (e) { return null; }
	}

	/** True when this URL must be shown in the top window rather than inside the drawer. */
	function needsTop(url) {
		var u = resolve(url);
		if (!u) { return false; }
		if (u.origin !== origin) { return true; }
		var path = u.pathname + u.search;
		return endpoints.some(function (ep) {
			var esc = ep.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
			return new RegExp('(/' + esc + '(/|$))|([?&]' + esc + '=)').test(path);
		});
	}

	function breakOut(url) {
		if (leaving) { return; }
		leaving = true;
		var target = String(url);
		post('leave', { url: target });
		try { window.top.location.href = target; } catch (e) { window.location.href = target; }
	}

	/* ---------- classic checkout: Woo's success event (fires before its own redirect) ---------- */

	function bindClassic() {
		var $ = window.jQuery;
		if (!$) { return; }
		// Bound late (on load) so gateway handlers that cancel the redirect run first; we respect them.
		$('form.checkout').on('checkout_place_order_success', function (e, result) {
			if (e.isDefaultPrevented() || e.result === false) { return; }
			if (result && result.redirect && needsTop(result.redirect)) { breakOut(result.redirect); }
		});
	}

	/* ---------- Checkout block: watch the checkout store for a completed checkout ---------- */

	function bindBlock() {
		var wp = window.wp;
		if (!wp || !wp.data || typeof wp.data.subscribe !== 'function') { return; }
		var unsubscribe = wp.data.subscribe(function () {
			var store;
			try { store = wp.data.select('wc/store/checkout'); } catch (e) { return; }
			if (!store || typeof store.isComplete !== 'function' || !store.isComplete()) { return; }
			var url = typeof store.getRedirectUrl === 'function' ? store.getRedirectUrl() : '';
			if (url && needsTop(url)) {
				if (typeof unsubscribe === 'function') { unsubscribe(); }
				breakOut(url);
			}
		});
	}

	/* ---------- links and keys ---------- */

	document.addEventListener('click', function (e) {
		var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
		if (!a || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
		var href = a.getAttribute('href') || '';
		if (!href || href.charAt(0) === '#' || /^(javascript|mailto|tel):/i.test(href) || (a.target && a.target !== '_self')) { return; }
		var u = resolve(a.href);
		if (!u) { return; }
		var here = resolve(window.location.href);
		if (u.origin === origin && here && u.pathname === here.pathname) { return; } // Same checkout page (e.g. login/coupon toggles).
		e.preventDefault();
		breakOut(strip(u.href));
	}, false);

	document.addEventListener('keydown', function (e) {
		if (e.key !== 'Escape' && e.key !== 'Esc') { return; }
		// Let open selects / gateway modals handle their own Escape first.
		var active = document.activeElement;
		if (e.defaultPrevented || (active && /^(SELECT)$/.test(active.tagName))) { return; }
		post('escape');
	});

	window.addEventListener('pagehide', function () {
		if (!leaving) { post('unload'); }
	});

	function ready() {
		bindClassic();
		bindBlock();
		post('ready', { url: window.location.href, page: (PagaPress && PagaPress.cfg.page) || '' });
	}

	if (document.readyState === 'complete') { ready(); } else { window.addEventListener('load', ready); }
})(window, document);
