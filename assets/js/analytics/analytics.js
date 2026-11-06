/**
 * PagaPress analytics: optional GA4 ecommerce pushes to window.dataLayer.
 * begin_checkout (on load), add_shipping_info / add_payment_info (on change, classic + block), purchase (thank-you, once per order: guarded server-side).
 * Every push is also re-emitted as a DOM CustomEvent `pagapress:ga4`.
 */
(function (window, document) {
	'use strict';

	var PagaPress = window.PagaPress;
	if (!PagaPress) { return; }
	var cfg = PagaPress.data('analytics');
	if (!cfg.ga4) { return; }

	window.dataLayer = window.dataLayer || [];

	function clone(obj) {
		return JSON.parse(JSON.stringify(obj));
	}

	function push(payload) {
		window.dataLayer.push({ ecommerce: null });
		window.dataLayer.push(payload);
		try {
			document.dispatchEvent(new CustomEvent('pagapress:ga4', { detail: payload }));
		} catch (e) { /* old browsers */ }
	}

	function derived(eventName, extra) {
		var payload = clone(cfg.checkout);
		payload.event = eventName;
		Object.keys(extra).forEach(function (k) {
			if (extra[k]) { payload.ecommerce[k] = extra[k]; }
		});
		return payload;
	}

	function labelText(input) {
		var label = input.id ? document.querySelector('label[for="' + input.id + '"]') : null;
		if (!label && input.closest) { label = input.closest('label'); }
		var text = label ? (label.textContent || '').replace(/\s+/g, ' ').trim() : '';
		return text || input.value || '';
	}

	function isShipping(t) {
		return (t.name && t.name.indexOf('shipping_method') === 0) ||
			!!(t.closest && t.closest('.wc-block-components-shipping-rates-control'));
	}

	function isPayment(t) {
		return t.name === 'payment_method' || t.name === 'radio-control-wc-payment-method-options';
	}

	function checkedPayment() {
		var el = document.querySelector('input[name="payment_method"]:checked, input[name="radio-control-wc-payment-method-options"]:checked');
		return el ? el.value : '';
	}

	PagaPress.ready(function () {
		if (cfg.purchase) {
			push(cfg.purchase);
			return;
		}
		if (!cfg.checkout) { return; }

		push(cfg.checkout);

		var lastShipping = '';
		var lastPayment = '';

		function sendPayment(type) {
			if (!type || type === lastPayment) { return; }
			lastPayment = type;
			push(derived('add_payment_info', { payment_type: type }));
		}

		document.addEventListener('change', function (e) {
			var t = e.target;
			if (!t || t.type !== 'radio' && t.tagName !== 'SELECT' && t.type !== 'hidden') { return; }
			if (isShipping(t)) {
				var tier = labelText(t);
				if (tier && tier !== lastShipping) {
					lastShipping = tier;
					push(derived('add_shipping_info', { shipping_tier: tier }));
				}
			} else if (isPayment(t)) {
				sendPayment(t.value);
			}
		}, true);

		// If the customer never changed the preselected method, report it when they place the order.
		document.addEventListener('submit', function (e) {
			if (e.target && e.target.classList && e.target.classList.contains('checkout')) {
				sendPayment(checkedPayment());
			}
		}, true);
		document.addEventListener('click', function (e) {
			var btn = e.target && e.target.closest ? e.target.closest('.wc-block-components-checkout-place-order-button') : null;
			if (btn) { sendPayment(checkedPayment()); }
		}, true);
	});
})(window, document);
