/**
 * PagaPress cart recovery: optional email capture popup (exit intent / after add to cart).
 * Accessible dialog (role=dialog, aria-modal, focus trap, Esc, focus restore), frequency capped.
 */
(function (window, document) {
	'use strict';

	var PagaPress = window.PagaPress;
	if (!PagaPress) { return; }
	var cfg = PagaPress.data('recovery');
	var popupCfg = cfg.popup || {};
	var i18n = cfg.i18n || {};
	var KEY = 'pagapress_rc_popup_seen';
	var root, dialog, release = null, opened = false, loadedAt = Date.now();
	var cartCount = Number(cfg.cartCount || 0);

	function store() {
		try { return window.localStorage; } catch (e) { return null; }
	}

	function recentlySeen() {
		var s = store();
		if (!s) { return false; }
		var days = Number(popupCfg.frequency || 0);
		var seen = Number(s.getItem(KEY) || 0);
		if (!seen) { return false; }
		if (days <= 0) {
			try { return !!window.sessionStorage.getItem(KEY); } catch (e) { return false; }
		}
		return Date.now() - seen < days * 86400000;
	}

	// "Don't save my cart" at checkout: asked in the browser, because shop pages may come from a cache.
	function saidNo() {
		var cookie = cfg.cookie || {};
		return !!cfg.optedOut || document.cookie.indexOf((cookie.name || 'pagapress_rc_optout') + '=1') !== -1;
	}

	function markSeen() {
		var s = store();
		try {
			if (s) { s.setItem(KEY, String(Date.now())); }
			window.sessionStorage.setItem(KEY, '1');
		} catch (e) { /* private mode */ }
	}

	function open() {
		if (opened || !root || cfg.known || saidNo() || recentlySeen()) { return; }
		opened = true;
		markSeen();
		root.hidden = false;
		document.documentElement.classList.add('pagapress-rc-popup-open');
		release = PagaPress.trapFocus(dialog);
		var email = root.querySelector('input[type="email"]');
		if (email) { email.focus(); }
		PagaPress.track('recovery_popup_view', {}, false);
	}

	function close() {
		if (!root || root.hidden) { return; }
		root.hidden = true;
		document.documentElement.classList.remove('pagapress-rc-popup-open');
		if (release) { release(); release = null; }
	}

	function hint(text, node) {
		var h = root.querySelector('.pagapress-rc-hint');
		if (!h) { return; }
		h.textContent = '';
		if (node) { h.appendChild(node); } else { h.textContent = text || ''; }
	}

	function submit(e) {
		e.preventDefault();
		var form = e.target;
		var email = String(form.email.value || '').trim().toLowerCase();
		if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(email)) {
			form.email.setAttribute('aria-invalid', 'true');
			hint(i18n.invalid || 'Please enter a valid email address.');
			form.email.focus();
			return;
		}
		form.email.removeAttribute('aria-invalid');
		var consentBox = form.querySelector('input[name="consent"]');
		if (consentBox && !consentBox.checked) {
			hint(i18n.tickBox || 'Please tick the box so we can save your cart.');
			consentBox.focus();
			return;
		}
		var btn = form.querySelector('button[type="submit"]');
		btn.setAttribute('aria-busy', 'true');
		btn.disabled = true;
		PagaPress.post('rc_capture', {
			email: email,
			consent: consentBox ? (consentBox.checked ? 1 : 0) : 1,
			hp: form.pagapress_rc_hp ? form.pagapress_rc_hp.value : '',
			t: Date.now() - loadedAt,
			source: 'popup'
		}).then(function (res) {
			res = res || {};
			if (res.suggestion && res.suggestion !== email) {
				var wrap = document.createElement('span');
				var parts = String(i18n.didYouMean || 'Did you mean %s?').split('%s');
				var b = document.createElement('button');
				b.type = 'button';
				b.className = 'pagapress-rc-suggest';
				b.textContent = res.suggestion;
				b.setAttribute('aria-label', (i18n.useIt || 'Use suggested address') + ': ' + res.suggestion);
				b.addEventListener('click', function () { form.email.value = res.suggestion; hint(''); form.email.focus(); });
				wrap.appendChild(document.createTextNode(parts[0] || ''));
				wrap.appendChild(b);
				wrap.appendChild(document.createTextNode(parts[1] || ''));
				hint('', wrap);
				if (!res.stored) { return; }
			}
			if (!res.stored) {
				var sorry = i18n.notSaved || 'We could not save your cart.';
				hint(sorry);
				PagaPress.announce(sorry);
				return;
			}
			hint(i18n.saved || 'Your cart is saved.');
			PagaPress.announce(i18n.saved || 'Your cart is saved.');
			cfg.known = true;
			window.setTimeout(close, 1400);
		}).catch(function (err) {
			hint((err && err.message) || '');
		}).then(function () {
			btn.removeAttribute('aria-busy');
			btn.disabled = false;
		});
	}

	function armExitIntent() {
		var coarse = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
		if (!coarse) {
			document.addEventListener('mouseout', function (e) {
				if (!e.relatedTarget && e.clientY <= 0 && cartCount > 0) { open(); }
			});
			return;
		}
		var timer;
		function reset() {
			window.clearTimeout(timer);
			timer = window.setTimeout(function () { if (cartCount > 0) { open(); } }, 30000);
		}
		['touchstart', 'scroll', 'keydown'].forEach(function (ev) { window.addEventListener(ev, reset, { passive: true }); });
		reset();
	}

	function onAdded() {
		cartCount = Math.max(1, cartCount + 1);
		var t = popupCfg.trigger;
		if (t === 'add_to_cart' || t === 'both') { window.setTimeout(open, 700); }
	}

	PagaPress.ready(function () {
		root = document.getElementById('pagapress-rc-popup');
		if (!root || cfg.known) { return; }
		dialog = root.querySelector('[role="dialog"]');
		root.addEventListener('click', function (e) {
			if (e.target.closest('[data-pagapress-rc-close]')) { close(); }
		});
		root.addEventListener('keydown', function (e) {
			if (e.key === 'Escape') { e.preventDefault(); close(); }
		});
		root.querySelector('form').addEventListener('submit', submit);

		var trig = popupCfg.trigger || 'exit';
		if (trig === 'exit' || trig === 'both') { armExitIntent(); }
		if (window.jQuery) { window.jQuery(document.body).on('added_to_cart', onAdded); }
		document.body.addEventListener('wc-blocks_added_to_cart', onAdded);
	});
})(window, document);
