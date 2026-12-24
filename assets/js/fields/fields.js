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
	var hidden = {};
	var TRUTHY = ['1', 'yes', 'on', 'true'];

	function list(v) {
		if (typeof v === 'string') { v = v.split(','); }
		return (Array.isArray(v) ? v : [v]).map(function (x) { return String(x === null || x === undefined ? '' : x).trim(); }).filter(Boolean);
	}

	/** The answer the server will see: that of a hidden field is empty, and without another address shipping is billing. */
	function value(name) {
		if (hidden[name]) { return ''; }
		if (name.indexOf('shipping_') === 0) {
			var elsewhere = document.querySelector('#ship-to-different-address-checkbox');
			var billing = 'billing_' + name.slice(9);
			if (elsewhere && !elsewhere.checked && document.querySelector('[name="' + billing + '"]')) { return value(billing); }
		}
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

	/** A field can depend on another one that is hidden itself: repeat until nothing changes. */
	function decide() {
		var keys = Object.keys(conditions);
		hidden = {};
		for (var round = 0; round <= keys.length; round++) {
			var next = {};
			keys.forEach(function (key) { if (hidden[key] || !visible(conditions[key])) { next[key] = true; } });
			var same = Object.keys(next).length === Object.keys(hidden).length;
			hidden = next;
			if (same) { return; }
		}
	}

	function apply() {
		decide();
		Object.keys(conditions).forEach(function (key) {
			var row = document.getElementById(key + '_field');
			if (!row) { return; }
			var show = !hidden[key];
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

	/** WooCommerce has one label for the city of both addresses. Where the shop set them apart, give each its own again. */
	function applyOwn() {
		var own = data.own || {};
		Object.keys(own).forEach(function (key) {
			var row = document.getElementById(key + '_field');
			var label = row && row.querySelector('label');
			var input = document.getElementById(key);
			if (!label) { return; }
			var set = own[key];
			if (set.label) {
				Array.prototype.slice.call(label.childNodes).forEach(function (n) { if (n.nodeType === 3) { label.removeChild(n); } });
				label.insertBefore(document.createTextNode(set.label + '\u00a0'), label.firstChild);
			}
			if (set.placeholder && input && input.tagName === 'INPUT') { input.placeholder = set.placeholder; }
			if (set.required === undefined) { return; }
			var must = set.required && row.style.display !== 'none'; // Not where the country does not have this field.
			var mark = label.querySelector('.required, .optional');
			row.classList.toggle('validate-required', must);
			if (input && must) { input.setAttribute('aria-required', 'true'); } else if (input) { input.removeAttribute('aria-required'); }
			if (mark && mark.classList.contains(must ? 'required' : 'optional')) { return; }
			if (mark) { label.removeChild(mark); }
			mark = document.createElement('span');
			mark.className = must ? 'required' : 'optional';
			mark.textContent = must ? '*' : data.optional;
			if (must) { mark.setAttribute('aria-hidden', 'true'); }
			label.appendChild(mark);
		});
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
			window.jQuery(document.body).on('country_to_state_changing', function () { window.setTimeout(applyOwn, 0); });
			window.setTimeout(applyOwn, 0);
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
