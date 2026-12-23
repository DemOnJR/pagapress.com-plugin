/**
 * PagaPress cart recovery: checkout contact capture (classic + block checkout).
 *
 * One debounced, change-detected, serialized save to wc-ajax=pagapress_rc_capture. Delegated listeners on
 * document survive block re-renders. Adds the consent notice/checkbox, SMS consent, a honeypot and an
 * accessible "did you mean …?" typo suggestion under the email field. The notice ends in "Don't save my cart": it is
 * remembered in a cookie (and on the server in the session), so it holds on cached pages too.
 */
(function (window, document) {
	'use strict';

	var PagaPress = window.PagaPress;
	if (!PagaPress) { return; }
	var cfg = PagaPress.data('recovery');
	var i18n = cfg.i18n || {};
	var consent = cfg.consent || { mode: 'notice' };
	var sms = cfg.sms || {};
	var loadedAt = Date.now();

	var EMAIL = ['#billing_email', 'form.wc-block-checkout__form #email', '.wc-block-checkout #email', 'input#email[type="email"]'];
	var PHONE = ['#billing_phone', '#billing-phone', '#shipping-phone'];
	var FIRST = ['#billing_first_name', '#billing-first_name', '#shipping-first_name'];
	var LAST = ['#billing_last_name', '#billing-last_name', '#shipping-last_name'];
	var ALL = EMAIL.concat(PHONE, FIRST, LAST).join(',');

	var lastSent = null;
	var inFlight = false;
	var queued = false;
	var queuedForce = false;
	var retryTimer = null;
	var cookie = cfg.cookie || { name: 'pagapress_rc_optout', path: '/' };
	var optedOut = !!cfg.optedOut || document.cookie.indexOf(cookie.name + '=1') !== -1;
	var optQueued = false; // A choice made while a save was on its way: sent right after it.

	function find(list) {
		for (var i = 0; i < list.length; i++) {
			var el = document.querySelector(list[i]);
			if (el) { return el; }
		}
		return null;
	}

	function val(list) {
		var el = find(list);
		return el ? String(el.value || '').trim() : '';
	}

	function looksLikeEmail(v) {
		return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v);
	}

	function source() {
		return document.querySelector('#billing_email') ? 'checkout' : 'block';
	}

	function payload() {
		var cb = document.getElementById('pagapress-rc-consent');
		var smsCb = document.getElementById('pagapress-rc-sms-consent');
		var hp = document.getElementById('pagapress-rc-hp');
		return {
			email: val(EMAIL).toLowerCase(),
			phone: cfg.phone ? val(PHONE) : '',
			first_name: val(FIRST),
			last_name: val(LAST),
			consent: consent.mode === 'checkbox' ? (cb && cb.checked ? 1 : 0) : 1,
			sms_consent: smsCb ? (smsCb.checked ? 1 : 0) : '', // Empty = no checkbox on the page: consent stays as it is.
			hp: hp ? hp.value : '',
			source: source()
		};
	}

	/** @param {boolean} force Save even without an email or phone (a consent box was unticked). */
	function save(force) {
		force = force === true;
		if (optedOut) { return; }
		var data = payload();
		var hasContact = looksLikeEmail(data.email) || (data.phone.replace(/\D/g, '').length >= 6);
		if (!hasContact && !force) { return; }
		var signature = JSON.stringify(data);
		if (signature === lastSent) { return; }
		if (inFlight) { queued = true; queuedForce = queuedForce || force; return; }

		var elapsed = Date.now() - loadedAt;
		var min = (cfg.minFill || 0) * 1000;
		if (elapsed < min) {
			window.clearTimeout(retryTimer);
			retryTimer = window.setTimeout(function () { save(force); }, min - elapsed + 50);
			return;
		}

		inFlight = true;
		data.t = elapsed;
		PagaPress.post('rc_capture', data).then(function (res) {
			res = res || {};
			if (res.retry) {
				window.clearTimeout(retryTimer);
				retryTimer = window.setTimeout(save, 1500);
			} else {
				lastSent = signature;
			}
			showSuggestion(res.suggestion || '');
		}).catch(function () {
			/* Network/session error: try again on the next change. */
		}).then(function () {
			inFlight = false;
			if (optQueued) { optQueued = false; queued = queuedForce = false; sendChoice(); return; }
			if (queued) { var f = queuedForce; queued = queuedForce = false; save(f); }
		});
	}

	var debouncedSave = PagaPress.debounce(save, cfg.debounce || 900);

	// ----- "Don't save my cart" (notice mode) -----

	function setCookie(on) {
		// The server sets the lasting one; this covers requests made before it answers.
		document.cookie = cookie.name + '=' + (on ? '1' : '; max-age=0') + '; path=' + cookie.path + '; samesite=lax';
	}

	function sendChoice() {
		var wanted = optedOut;
		inFlight = true;
		PagaPress.post('rc_optout', wanted ? {} : { undo: 1 }).then(function () {
			lastSent = null;
		}).catch(function () {
			// Nothing changed on the server: show the choice as it was.
			optedOut = !wanted;
			setCookie(optedOut);
			renderNotice(true);
			PagaPress.announce((window.pagapressFront && window.pagapressFront.i18n.error) || '');
		}).then(function () {
			inFlight = false;
			if (optQueued) { optQueued = false; sendChoice(); return; }
			if (!optedOut) { save(); }
		});
	}

	function choose(out) {
		if (out === optedOut) { return; }
		optedOut = out;
		window.clearTimeout(retryTimer);
		showSuggestion('');
		setCookie(out);
		renderNotice(true);
		if (inFlight) { optQueued = true; } else { sendChoice(); }
	}

	/** The notice under the email field, in its present state. */
	function renderNotice(focus) {
		var box = document.getElementById('pagapress-rc-consent-wrap');
		if (!box || consent.mode !== 'notice') { return; }
		box.textContent = '';
		var button = document.createElement('button');
		button.type = 'button';
		button.className = 'pagapress-rc-optout';
		button.textContent = optedOut ? (i18n.undo || '') : (i18n.optOut || '');
		button.addEventListener('click', function () { choose(!optedOut); });
		var words = document.createElement('span');
		words.textContent = optedOut ? (i18n.optedOut || '') : (consent.text || '');
		box.appendChild(words);
		box.appendChild(document.createTextNode(' '));
		box.appendChild(button);
		if (focus) { button.focus(); }
		var sms = document.getElementById('pagapress-rc-sms-wrap');
		if (sms) { sms.hidden = optedOut; }
	}

	// ----- UI (consent, sms consent, honeypot, suggestion) -----

	function emailWrap(input) {
		return input.closest('#billing_email_field') || input.closest('.wc-block-components-text-input') || input.parentNode;
	}

	/** Starts where the field above it starts: form rows have some padding, and the theme decides how much. */
	function inset(node, row) {
		node.style.paddingInlineStart = window.getComputedStyle(row).paddingInlineStart;
	}

	/** Whether the node still belongs to the row: after it, with no other form row in between. */
	function follows(row, node) {
		for (var el = row.nextElementSibling; el; el = el.nextElementSibling) {
			if (el === node) { return true; }
			if (el.classList.contains('form-row')) { return false; }
		}
		return false;
	}

	/** Two half-width rows sit side by side: nothing goes between them, or the second drops to a line of its own. */
	function lastOfPair(row) {
		if (!row || !row.classList.contains('form-row-first')) { return row; }
		for (var el = row.nextElementSibling; el; el = el.nextElementSibling) {
			if (el.classList.contains('form-row')) { return el.classList.contains('form-row-last') ? el : row; }
		}
		return row;
	}

	/**
	 * WooCommerce re-sorts the classic form rows by moving them to the end of their wrapper, which leaves our elements
	 * behind. Bring them back after their row. Nothing is touched while they are there.
	 */
	function keepAfter(row, nodes) {
		if (!row || nodes.every(function (node) { return follows(row, node); })) { return; }
		var active = document.activeElement;
		var after = row;
		var hadFocus = false;
		nodes.forEach(function (node) {
			hadFocus = hadFocus || node.contains(active);
			row.parentNode.insertBefore(node, after.nextSibling);
			after = node;
		});
		if (hadFocus && document.activeElement !== active) { active.focus({ preventScroll: true }); }
	}

	/** Classic checkout only: the Checkout block keeps its own order. */
	function placeUi() {
		var hp = document.getElementById('pagapress-rc-hp');
		// Phone first: where both go after the same row, the email's own notice ends up nearest to it.
		keepAfter(lastOfPair(document.getElementById('billing_phone_field')), [document.getElementById('pagapress-rc-sms-wrap')].filter(Boolean));
		keepAfter(lastOfPair(document.getElementById('billing_email_field')), [
			document.getElementById('pagapress-rc-hint'),
			document.getElementById('pagapress-rc-consent-wrap'),
			hp && hp.parentNode
		].filter(Boolean));
	}

	function ensureUi() {
		var input = find(EMAIL);
		if (!input) { return; }
		var wrap = emailWrap(input);
		if (!wrap || !wrap.parentNode) { return; }

		if (!document.getElementById('pagapress-rc-hint')) {
			var hint = document.createElement('div');
			hint.id = 'pagapress-rc-hint';
			hint.className = 'pagapress-rc-hint';
			hint.setAttribute('aria-live', 'polite');
			inset(hint, wrap);
			wrap.parentNode.insertBefore(hint, wrap.nextSibling);
			var described = (input.getAttribute('aria-describedby') || '').split(' ').filter(Boolean);
			if (described.indexOf('pagapress-rc-hint') === -1) {
				described.push('pagapress-rc-hint');
				input.setAttribute('aria-describedby', described.join(' '));
			}
		}
		var anchor = document.getElementById('pagapress-rc-hint');

		if (consent.mode !== 'none' && !document.getElementById('pagapress-rc-consent-wrap')) {
			var box = document.createElement('div');
			box.id = 'pagapress-rc-consent-wrap';
			box.className = 'pagapress-rc-consent' + (consent.mode === 'notice' ? ' pagapress-rc-consent--notice' : '');
			inset(box, wrap);
			if (consent.mode === 'checkbox') {
				var cb = document.createElement('input');
				cb.type = 'checkbox';
				cb.id = 'pagapress-rc-consent';
				cb.checked = !!consent.given;
				var label = document.createElement('label');
				label.htmlFor = 'pagapress-rc-consent';
				label.textContent = consent.checkbox || '';
				box.appendChild(cb);
				box.appendChild(label);
				cb.addEventListener('change', function () { consent.given = cb.checked; lastSent = null; save(!cb.checked); });
			} else {
				box.setAttribute('aria-live', 'polite');
			}
			anchor.parentNode.insertBefore(box, anchor.nextSibling);
			renderNotice(false);
		}

		if (!document.getElementById('pagapress-rc-hp')) {
			var hp = document.createElement('div');
			hp.className = 'pagapress-rc-hp';
			hp.setAttribute('aria-hidden', 'true');
			hp.innerHTML = '<label for="pagapress-rc-hp">Leave empty</label><input type="text" id="pagapress-rc-hp" name="pagapress_rc_hp" tabindex="-1" autocomplete="off">';
			anchor.parentNode.insertBefore(hp, anchor.nextSibling);
		}

		if (sms.enabled && cfg.phone && !document.getElementById('pagapress-rc-sms-wrap')) {
			var phone = find(PHONE);
			var pwrap = phone && (phone.closest('#billing_phone_field') || phone.closest('.wc-block-components-text-input') || phone.parentNode);
			if (pwrap && pwrap.parentNode) {
				var s = document.createElement('div');
				s.id = 'pagapress-rc-sms-wrap';
				s.className = 'pagapress-rc-consent';
				inset(s, pwrap);
				var scb = document.createElement('input');
				scb.type = 'checkbox';
				scb.id = 'pagapress-rc-sms-consent';
				scb.checked = !!sms.given;
				var sl = document.createElement('label');
				sl.htmlFor = 'pagapress-rc-sms-consent';
				sl.textContent = sms.text || '';
				s.appendChild(scb);
				s.appendChild(sl);
				s.hidden = optedOut;
				pwrap.parentNode.insertBefore(s, pwrap.nextSibling);
				scb.addEventListener('change', function () { sms.given = scb.checked; save(!scb.checked); });
			}
		}

		placeUi();
	}

	function setInputValue(input, value) {
		var proto = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value');
		if (proto && proto.set) { proto.set.call(input, value); } else { input.value = value; }
		input.dispatchEvent(new Event('input', { bubbles: true }));
		input.dispatchEvent(new Event('change', { bubbles: true }));
	}

	function showSuggestion(suggestion) {
		var hint = document.getElementById('pagapress-rc-hint');
		if (!hint) { return; }
		hint.textContent = '';
		if (!suggestion) { return; }
		var parts = String(i18n.didYouMean || 'Did you mean %s?').split('%s');
		var btn = document.createElement('button');
		btn.type = 'button';
		btn.className = 'pagapress-rc-suggest';
		btn.textContent = suggestion;
		btn.setAttribute('aria-label', (i18n.useIt || 'Use suggested address') + ': ' + suggestion);
		btn.addEventListener('click', function () {
			var input = find(EMAIL);
			if (input) {
				setInputValue(input, suggestion);
				input.focus();
			}
			hint.textContent = '';
			save();
		});
		hint.appendChild(document.createTextNode(parts[0] || ''));
		hint.appendChild(btn);
		hint.appendChild(document.createTextNode(parts[1] || ''));
	}

	// ----- Wiring -----

	function onField(e) {
		var t = e.target;
		if (!t || !t.matches || !t.matches(ALL)) { return; }
		if (t.matches(EMAIL.join(',')) && e.type === 'input') { showSuggestion(''); }
		if (e.type === 'input') { debouncedSave(); } else { save(); }
	}

	PagaPress.ready(function () {
		ensureUi();
		document.addEventListener('input', onField, true);
		document.addEventListener('change', onField, true);
		document.addEventListener('focusout', onField, true);
		if (window.MutationObserver) {
			// Block checkout renders/re-renders asynchronously: keep our UI attached (cheap, debounced).
			var mo = new MutationObserver(PagaPress.debounce(ensureUi, 250));
			mo.observe(document.body, { childList: true, subtree: true });
		}
		if (window.jQuery) {
			// Later, so that it runs after WooCommerce has sorted the rows on the same events.
			window.jQuery(document.body).on('country_to_state_changing updated_checkout', function () {
				window.setTimeout(ensureUi, 0);
			});
		}
		// Prefilled fields (returning customers, browser autofill).
		window.setTimeout(save, Math.max(1500, (cfg.minFill || 0) * 1000 + 200));
	});
})(window, document);
