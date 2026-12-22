/**
 * PagaPress conditional checkout fields (classic checkout) and the shorter form for downloads and services.
 * Mirrors includes/Modules/Fields/RuleEvaluator.php. The server re-evaluates on submit and never
 * requires a field that is hidden by its conditions.
 */
(function (window, document) {
	'use strict';

	var K = window.PagaPress;
	if (!K) { return; }
	var data = K.data('fields');
	var conditions = data.conditions || {};
	var facts = data.facts || { products: [], categories: [], subtotal: 0 };
	var TRUTHY = ['1', 'yes', 'on', 'true'];

	function list(v) {
		if (typeof v === 'string') { v = v.split(','); }
		return (Array.isArray(v) ? v : [v]).map(function (x) { return String(x === null || x === undefined ? '' : x).trim(); }).filter(Boolean);
	}

	function value(name) {
		var els = document.querySelectorAll('[name="' + name + '"], [name="' + name + '[]"]');
		if (!els.length) { return ''; }
		var el = els[0];
		if (el.type === 'radio') {
			var checked = Array.prototype.filter.call(els, function (r) { return r.checked; })[0];
			return checked ? checked.value : '';
		}
		if (el.type === 'checkbox') {
			return Array.prototype.filter.call(els, function (c) { return c.checked; }).map(function (c) { return c.value; }).join(',');
		}
		return String(el.value || '').trim();
	}

	function equals(actual, expected) {
		actual = String(actual).trim().toLowerCase();
		expected = String(expected === undefined ? '' : expected).trim().toLowerCase();
		if (TRUTHY.indexOf(actual) !== -1 && TRUTHY.indexOf(expected) !== -1) { return true; }
		return actual === expected;
	}

	function rule(r) {
		var op = r.operator;
		switch (r.type) {
			case 'field':
				var actual = value(r.field);
				if (op === 'empty') { return actual === ''; }
				if (op === 'not_empty') { return actual !== ''; }
				if (op === 'not_equals') { return !equals(actual, r.value); }
				return equals(actual, r.value);
			case 'country':
				var c = value(r.field || 'billing_country').toUpperCase();
				var inList = c !== '' && list(r.value).map(function (x) { return x.toUpperCase(); }).indexOf(c) !== -1;
				return op === 'not_in' ? !inList : inList;
			case 'cart_product':
			case 'cart_category':
				var have = (r.type === 'cart_product' ? facts.products : facts.categories) || [];
				have = have.map(Number);
				var hit = list(r.value).map(Number).some(function (id) { return have.indexOf(id) !== -1; });
				return op === 'not_contains' ? !hit : hit;
			case 'subtotal':
				var sub = Number(facts.subtotal || 0);
				var lim = Number(r.value || 0);
				return op === 'lt' ? sub < lim : sub >= lim;
		}
		return true;
	}

	function visible(c) {
		if (!c || !Array.isArray(c.rules) || !c.rules.length) { return true; }
		var results = c.rules.map(rule);
		return c.match === 'any' ? results.indexOf(true) !== -1 : results.indexOf(false) === -1;
	}

	function apply() {
		Object.keys(conditions).forEach(function (key) {
			var row = document.getElementById(key + '_field');
			if (!row) { return; }
			var show = visible(conditions[key]);
			var wasHidden = row.classList.contains('pagapress-cond-hidden');
			row.classList.toggle('pagapress-cond-hidden', !show);
			row.hidden = !show;
			if (!show) {
				row.classList.remove('woocommerce-invalid', 'woocommerce-invalid-required-field');
				var err = row.querySelector('.checkout-inline-error-message');
				if (err) { err.remove(); }
			}
			if (wasHidden === show) {
				try {
					document.dispatchEvent(new CustomEvent('pagapress:field_toggle', { detail: { key: key, visible: show } }));
				} catch (e) { /* noop */ }
			}
		});
	}

	function readFacts() {
		var el = document.querySelector('.pagapress-fields-facts');
		if (!el) { return; }
		try { facts = JSON.parse(el.getAttribute('data-facts') || '{}'); } catch (e) { /* keep previous */ }
	}

	/** Address rows a cart of downloads and services does without: shown again as soon as something needs shipping. */
	function applyDigital() {
		var flag = document.querySelector('.pagapress-digital-flag');
		if (!flag) { return; }
		var digital = flag.getAttribute('data-digital') === '1';
		Array.prototype.forEach.call(document.querySelectorAll('.pagapress-digital-row'), function (row) {
			row.classList.toggle('pagapress-digital-hidden', digital);
		});
	}

	/** The Checkout block builds its form from data printed with the page: load it again when a shipped item turns up. */
	function watchBlockCart() {
		var wp = window.wp && window.wp.data;
		if (!wp || !wp.subscribe) { return; }
		var stop = wp.subscribe(function () {
			var cart = wp.select('wc/store/cart');
			var all = cart && cart.getCartData ? cart.getCartData() : null;
			var ours = all && all.extensions ? all.extensions['pagapress-fields'] : null;
			// An emptied cart is the order just placed (or removed goods): WooCommerce moves on by itself.
			if (ours && ours.digital === false && all.itemsCount > 0) {
				stop();
				window.location.reload();
			}
		});
	}

	K.ready(function () {
		if (data.blockDigital) { watchBlockCart(); return; }
		var form = document.querySelector('form.checkout');
		if (!form) { return; }
		readFacts();
		applyDigital();
		apply();
		form.addEventListener('change', apply);
		form.addEventListener('input', K.debounce(apply, 120));
		if (window.jQuery) {
			window.jQuery(document.body).on('updated_checkout country_to_state_changed', function () {
				readFacts();
				applyDigital();
				// Woo's address-i18n may re-show rows after a country change; re-apply afterwards.
				window.setTimeout(apply, 0);
			});
		}
	});

	K.fieldsVisible = visible;
})(window, document);
