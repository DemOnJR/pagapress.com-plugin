/**
 * PagaPress upsells (thank-you page): offer countdown, accept / dismiss, buy again, guest account.
 * Progressive enhancement: every form also works without JavaScript (wc-ajax POST + redirect).
 */
(function (window, document) {
	'use strict';

	var PagaPress = window.PagaPress;
	if (!PagaPress) { return; }
	var i18n = PagaPress.data('upsells').i18n || {};

	function fmt(sec) {
		var m = Math.floor(sec / 60), s = sec % 60;
		return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
	}

	function removeOffer(offer, message) {
		if (!offer) { return; }
		var heading = document.querySelector('.woocommerce-thankyou-order-received, .wc-block-order-confirmation-status, h1');
		offer.parentNode.removeChild(offer);
		if (message) { PagaPress.announce(message); }
		if (heading) {
			if (!heading.hasAttribute('tabindex')) { heading.setAttribute('tabindex', '-1'); }
			heading.focus();
		}
	}

	function countdown(offer) {
		var el = offer.querySelector('[data-pagapress-countdown]');
		if (!el) { return; }
		var left = parseInt(el.getAttribute('data-pagapress-countdown'), 10) || 0;
		var end = Date.now() + left * 1000;
		var warned = left <= 60;
		var timer = window.setInterval(function () {
			var sec = Math.max(0, Math.round((end - Date.now()) / 1000));
			el.textContent = fmt(sec);
			if (!warned && sec <= 60) {
				warned = true;
				PagaPress.announce(i18n.minute || '');
			}
			if (sec <= 0) {
				window.clearInterval(timer);
				removeOffer(offer, i18n.expired);
			}
		}, 1000);
	}

	function formData(form) {
		var data = {};
		Array.prototype.forEach.call(form.elements, function (el) {
			if (!el.name || el.disabled || el.name === 'nonce') { return; }
			if ((el.type === 'checkbox' || el.type === 'radio') && !el.checked) { return; }
			data[el.name] = el.value;
		});
		data.pagapress_js = 1;
		return data;
	}

	function busy(form, on) {
		var btn = form.querySelector('[type="submit"]');
		if (btn) {
			btn.disabled = on;
			btn.setAttribute('aria-busy', on ? 'true' : 'false');
		}
	}

	function message(form, text, isError) {
		var box = form.querySelector('[role="status"]');
		if (box) {
			box.textContent = text;
			box.classList.toggle('is-error', !!isError);
		}
		PagaPress.announce(text, !!isError);
	}

	document.addEventListener('submit', function (e) {
		var form = e.target;
		var endpoint = form && form.getAttribute ? form.getAttribute('data-pagapress-endpoint') : '';
		if (!endpoint || endpoint.indexOf('upsell_') !== 0) { return; }
		e.preventDefault();
		if (form.getAttribute('aria-busy') === 'true') { return; }
		form.setAttribute('aria-busy', 'true');
		busy(form, true);
		var offer = form.closest('[data-pagapress-upsell]');

		PagaPress.post(endpoint, formData(form)).then(function (data) {
			form.setAttribute('aria-busy', 'false');
			if (endpoint === 'upsell_dismiss') {
				removeOffer(offer, i18n.dismissed);
				return;
			}
			if (endpoint === 'upsell_account') {
				busy(form, false);
				Array.prototype.forEach.call(form.querySelectorAll('input:not([type="hidden"]), button'), function (el) { el.disabled = true; });
				message(form, data.message || '');
				return;
			}
			if (endpoint === 'upsell_accept') {
				PagaPress.announce(i18n.redirect || '');
				PagaPress.track('upsell_accept', { order_id: data.order_id }, false); // DOM event only; persisted server-side.
			}
			if (data.redirect) {
				window.location.href = data.redirect;
			}
		}).catch(function (err) {
			form.setAttribute('aria-busy', 'false');
			busy(form, false);
			var text = (err && err.message) || '';
			if (form.querySelector('[role="status"]')) {
				message(form, text, true);
			} else {
				var box = form.parentNode.querySelector('.pagapress-ty-error');
				if (!box) {
					box = document.createElement('p');
					box.className = 'pagapress-ty-error';
					box.setAttribute('role', 'alert');
					form.parentNode.insertBefore(box, form.nextSibling);
				}
				box.textContent = text;
			}
		});
	});

	/* ---------- next-order coupon: copy to clipboard ---------- */

	function legacyCopy(text) {
		var ta = document.createElement('textarea');
		ta.value = text;
		ta.setAttribute('readonly', '');
		ta.style.position = 'fixed';
		ta.style.opacity = '0';
		document.body.appendChild(ta);
		ta.select();
		var ok = false;
		try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
		document.body.removeChild(ta);
		return ok ? Promise.resolve() : Promise.reject(new Error('copy'));
	}

	function copy(btn) {
		var text = btn.getAttribute('data-pagapress-copy') || '';
		var box = btn.parentNode.querySelector('.pagapress-next-coupon__status');
		var p = (window.navigator.clipboard && window.isSecureContext)
			? window.navigator.clipboard.writeText(text).catch(function () { return legacyCopy(text); })
			: legacyCopy(text);
		p.then(function () {
			var label = i18n.copied || 'Copied';
			if (box) { box.textContent = ''; window.setTimeout(function () { box.textContent = label; }, 50); }
			btn.classList.add('is-copied');
			window.clearTimeout(btn._pagapressT);
			btn._pagapressT = window.setTimeout(function () {
				btn.classList.remove('is-copied');
				if (box) { box.textContent = ''; }
			}, 4000);
		}).catch(function () {
			// Could not copy: select the code so the customer can copy it manually.
			var code = btn.parentNode.querySelector('.pagapress-next-coupon__code');
			if (code && window.getSelection) {
				var range = document.createRange();
				range.selectNodeContents(code);
				var sel = window.getSelection();
				sel.removeAllRanges();
				sel.addRange(range);
			}
			if (box) { box.textContent = i18n.copyFailed || ''; }
		});
	}

	document.addEventListener('click', function (e) {
		var btn = e.target && e.target.closest ? e.target.closest('[data-pagapress-copy]') : null;
		if (btn) { e.preventDefault(); copy(btn); }
	});

	PagaPress.ready(function () {
		Array.prototype.forEach.call(document.querySelectorAll('[data-pagapress-upsell]'), countdown);
		Array.prototype.forEach.call(document.querySelectorAll('[data-pagapress-copy]'), function (b) { b.hidden = false; });
	});
})(window, document);
