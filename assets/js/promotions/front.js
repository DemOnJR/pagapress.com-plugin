/**
 * PagaPress promotions: messages after a promotion link, the email address of guests at the classic checkout and
 * countdowns on product badges (`.pagapress-promo-countdown[data-end]`).
 * The server-rendered text ("Ends <date>") stays as the accessible fallback; the live timer is aria-hidden
 * so screen readers are not spammed every second.
 */
(function (window, document) {
	'use strict';

	var PagaPress = window.PagaPress;
	var data = (PagaPress && PagaPress.data('promotions')) || {};
	var i18n = data.i18n || {};
	var nodes = [];

	function fmt(tpl, parts) {
		return tpl.replace(/%(\d)\$s/g, function (m, n) { return String(parts[Number(n) - 1]); });
	}

	function pad(n) { return n < 10 ? '0' + n : String(n); }

	function tick() {
		var now = Math.floor(Date.now() / 1000);
		nodes.forEach(function (n) {
			var left = n.end - now;
			if (left <= 0) {
				n.live.textContent = i18n.ended || '';
				n.el.classList.add('is-ended');
				return;
			}
			var d = Math.floor(left / 86400);
			var h = Math.floor((left % 86400) / 3600);
			var m = Math.floor((left % 3600) / 60);
			var s = left % 60;
			n.live.textContent = d > 0 ? fmt(i18n.left || '%1$sd %2$sh %3$sm %4$ss', [d, pad(h), pad(m), pad(s)]) : fmt(i18n.short || '%1$sh %2$sm %3$ss', [pad(h), pad(m), pad(s)]);
		});
	}

	/** One-time promo-link notice from the pagapress_promo_notice cookie (works on cached landing pages). */
	function linkNotice() {
		var name = data.noticeCookie || 'pagapress_promo_notice';
		var match = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
		if (!match) { return; }
		document.cookie = name + '=; Max-Age=0; path=/';
		var msg;
		try { msg = JSON.parse(decodeURIComponent(match[1])); } catch (e) { return; }
		if (!msg || !msg.m) { return; }
		// Already printed by WooCommerce on an uncached page?
		var printed = Array.prototype.some.call(document.querySelectorAll('.woocommerce-message, .woocommerce-error, .wc-block-components-notice-banner'), function (n) {
			return n.textContent.indexOf(msg.m) !== -1;
		});
		if (printed) { return; }
		var box = document.createElement('div');
		box.className = 'pagapress-promo-toast' + (msg.ok ? '' : ' pagapress-promo-toast--error');
		box.setAttribute('role', msg.ok ? 'status' : 'alert');
		var text = document.createElement('p');
		text.textContent = msg.m;
		var close = document.createElement('button');
		close.type = 'button';
		close.className = 'pagapress-promo-toast__close';
		close.setAttribute('aria-label', i18n.dismiss || 'Dismiss');
		close.textContent = '×';
		close.addEventListener('click', function () { box.parentNode.removeChild(box); });
		box.appendChild(text);
		box.appendChild(close);
		document.body.appendChild(box);
		window.setTimeout(function () { if (box.parentNode) { box.parentNode.removeChild(box); } }, 12000);
	}

	/**
	 * Whether a guest gets a discount for first orders depends on the email address: work the order out again when it changes.
	 * WooCommerce does that by itself for the address only.
	 */
	function watchEmail() {
		if (!data.askEmail || !window.jQuery) { return; }
		document.addEventListener('change', function (e) {
			if (e.target.id === 'billing_email' && e.target.value && e.target.checkValidity()) { window.jQuery(document.body).trigger('update_checkout'); }
		});
	}

	function init() {
		linkNotice();
		watchEmail();
		Array.prototype.forEach.call(document.querySelectorAll('.pagapress-promo-countdown[data-end]'), function (el) {
			var end = parseInt(el.getAttribute('data-end'), 10);
			if (!end) { return; }
			var sr = document.createElement('span');
			sr.className = 'pagapress-sr-only';
			sr.textContent = el.textContent.trim();
			var live = document.createElement('span');
			live.setAttribute('aria-hidden', 'true');
			el.textContent = '';
			el.appendChild(sr);
			el.appendChild(live);
			nodes.push({ el: el, end: end, live: live });
		});
		if (!nodes.length) { return; }
		tick();
		window.setInterval(tick, 1000);
	}

	if (PagaPress) { PagaPress.ready(init); } else { document.addEventListener('DOMContentLoaded', init); }
})(window, document);
