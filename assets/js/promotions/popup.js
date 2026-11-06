/**
 * PagaPress welcome / exit-intent coupon popup. Accessible dialog (role=dialog, aria-modal, focus trap, Esc,
 * focus restore), frequency-capped in localStorage, never shown again once a code was claimed.
 * Claims via wc-ajax=pagapress_promo_popup; the coupon is applied server-side, then cart fragments / the block
 * checkout are refreshed.
 */
(function (window, document) {
	'use strict';

	var PagaPress = window.PagaPress;
	if (!PagaPress) { return; }
	var cfg = (PagaPress.data('promotions') || {}).popup || {};
	var i18n = cfg.i18n || {};
	var STORE = 'pagapress_promo_popup';
	var root, dialog, release = null, openedAt = 0, shown = false, timer = null;

	function memory(value) {
		try {
			if (value === undefined) { return JSON.parse(window.localStorage.getItem(STORE) || '{}') || {}; }
			window.localStorage.setItem(STORE, JSON.stringify(value));
		} catch (e) { /* private mode */ }
		return {};
	}

	function allowed() {
		var m = memory();
		if (m.claimed) { return false; }
		var days = Number(cfg.frequency || 0);
		if (m.seen && days > 0 && Date.now() - m.seen < days * 86400000) { return false; }
		if (m.seen && days === 0 && window.sessionStorage && sessionStorage.getItem(STORE)) { return false; }
		return true;
	}

	function open() {
		if (shown || !allowed()) { return; }
		shown = true;
		var m = memory();
		m.seen = Date.now();
		memory(m);
		try { sessionStorage.setItem(STORE, '1'); } catch (e) { /* ignore */ }
		root.hidden = false;
		openedAt = Date.now();
		document.documentElement.classList.add('pagapress-promo-popup-open');
		release = PagaPress.trapFocus(dialog);
		var email = root.querySelector('#pagapress-promo-popup-email');
		if (email) { email.focus(); }
		PagaPress.track('promo_popup_view', {}, false);
	}

	function close() {
		if (root.hidden) { return; }
		root.hidden = true;
		document.documentElement.classList.remove('pagapress-promo-popup-open');
		if (release) { release(); release = null; }
	}

	function error(msg) {
		var box = root.querySelector('.pagapress-promo-popup__error');
		box.textContent = msg || '';
		var input = root.querySelector('#pagapress-promo-popup-email');
		if (input) { input.setAttribute('aria-invalid', msg ? 'true' : 'false'); }
	}

	function submit(e) {
		e.preventDefault();
		var form = e.target;
		var email = form.email.value.trim();
		if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) { error(i18n.invalid); form.email.focus(); return; }
		var consent = form.consent;
		if (consent && !consent.checked) { error(i18n.consent); consent.focus(); return; }
		error('');
		var btn = form.querySelector('.pagapress-promo-popup__submit');
		btn.setAttribute('aria-busy', 'true');
		btn.disabled = true;
		PagaPress.post('promo_popup', {
			email: email,
			hp: form.hp ? form.hp.value : '',
			t: Date.now() - openedAt,
			consent: consent && consent.checked ? 1 : 0
		}).then(function (data) {
			var m = memory();
			m.claimed = 1;
			memory(m);
			form.hidden = true;
			var done = root.querySelector('.pagapress-promo-popup__done');
			done.hidden = false;
			root.querySelector('.pagapress-promo-popup__message').textContent = data.message || '';
			var code = root.querySelector('.pagapress-promo-popup__code');
			code.textContent = data.code || '';
			code.parentNode.hidden = !data.code;
			PagaPress.announce(data.message || '');
			var close = done.querySelector('[data-pagapress-promo-close]');
			if (close) { close.focus(); }
			PagaPress.refreshCheckout();
			if (window.jQuery) { window.jQuery(document.body).trigger('wc_fragment_refresh'); }
		}).catch(function (err) {
			error((err && err.message) || '');
			form.email.focus();
		}).then(function () {
			btn.removeAttribute('aria-busy');
			btn.disabled = false;
		});
	}

	function init() {
		root = document.getElementById('pagapress-promo-popup');
		if (!root || !allowed()) { return; }
		dialog = root.querySelector('[role="dialog"]');
		root.addEventListener('click', function (e) {
			if (e.target.closest('[data-pagapress-promo-close]')) { close(); }
		});
		root.addEventListener('keydown', function (e) {
			if (e.key === 'Escape') { e.preventDefault(); close(); }
		});
		root.querySelector('form').addEventListener('submit', submit);

		var trigger = cfg.trigger || 'exit';
		var delay = Math.max(0, Number(cfg.delay || 0)) * 1000;
		var touch = window.matchMedia && window.matchMedia('(hover: none)').matches;
		if (trigger === 'first_visit' || trigger === 'both' || (trigger === 'exit' && touch)) {
			timer = window.setTimeout(open, delay);
		}
		if ((trigger === 'exit' || trigger === 'both') && !touch) {
			document.addEventListener('mouseout', function (e) {
				if (!e.relatedTarget && e.clientY <= 0) { window.clearTimeout(timer); open(); }
			});
		}
	}

	PagaPress.ready(init);
})(window, document);
