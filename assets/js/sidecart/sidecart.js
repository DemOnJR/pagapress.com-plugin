/**
 * PagaPress side cart. Vanilla JS; jQuery is only used to listen to / trigger WooCommerce's own jQuery events.
 *
 * The drawer shell is printed by PHP; its contents arrive as the Woo fragment `div.pagapress-sc__contents`
 * (lazy: fetched via wc-ajax=get_refreshed_fragments on first open, cached in sessionStorage by cart hash).
 *
 * Drawer checkout mode: the Checkout button shows the REAL checkout page (`?pagapress_embed=1`) in an iframe
 * inside the drawer; assets/js/sidecart/embed.js runs inside it and breaks out to the top window when needed.
 */
(function (window, document) {
	'use strict';

	var PagaPress = window.PagaPress;
	if (!PagaPress) { return; }

	var data = PagaPress.data('sidecart');
	var i18n = data.i18n || {};
	var $ = window.jQuery;
	var FRAG = 'div.pagapress-sc__contents';
	var STORE = 'pagapress_sc_fragments';
	var UNLOCKED = 'pagapress_sc_unlocked';
	var root = null;
	var panel = null;
	var release = null;
	var isOpen = false;
	var selfAdd = false;
	var fetching = null;
	var suppressStoreUntil = 0;
	var qtyTimers = {};
	var wanted = {}; // Line key => the quantity the shopper asked for last.
	var sent = {}; // Line key => the quantity now being saved (-1: the line is being removed).
	var queue = Promise.resolve(); // One change at a time, so an older answer never overwrites a newer one.
	var shown = ''; // Cart hash of what the page shows.
	var statusTimer = null;
	var inside = null; // What had the focus last in the open side cart.
	var pulled = 0; // How often the focus was fetched back since it opened.
	var touched = 0; // When the shopper last pressed the mouse or the screen.

	// Drawer checkout state.
	var view = null;
	var frame = null;
	var inCheckout = false;
	var frameReady = false;
	var frameHash = null;
	var fallbackTimer = null;
	var reembeds = 0;
	var leaving = false;
	var cartTitle = '';
	var FALLBACK_MS = 20000;

	/* ---------- helpers ---------- */

	function wcEndpoint(name) {
		return (PagaPress.cfg.ajax || '').replace('%%endpoint%%', name);
	}

	function cookie(name) {
		var m = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '=([^;]*)'));
		return m ? decodeURIComponent(m[1]) : '';
	}

	function session(key, value) {
		try {
			if (value === undefined) { return JSON.parse(window.sessionStorage.getItem(key) || 'null'); }
			if (value === null) { window.sessionStorage.removeItem(key); return null; }
			window.sessionStorage.setItem(key, JSON.stringify(value));
		} catch (e) { /* storage unavailable */ }
		return null;
	}

	function trigger(name, args) {
		if ($) { $(document.body).trigger(name, args || []); }
	}

	function mobileBlocked() {
		return !data.mobile && window.matchMedia && window.matchMedia('(max-width: 767px)').matches;
	}

	/**
	 * Say what happened. Screen readers hear all of it; the screen shows only what the cart itself does not.
	 * @param {string} message
	 * @param {string} [kind] 'error' or 'note': stays under the title until the next change.
	 */
	function status(message, kind) {
		var el = root && root.querySelector('.pagapress-sc__status');
		if (!el) {
			if (message) { PagaPress.announce(message); }
			return;
		}
		window.clearTimeout(statusTimer);
		el.textContent = '';
		el.classList.toggle('pagapress-sr-only', !kind);
		el.classList.toggle('is-error', kind === 'error');
		if (!message) { return; }
		// Empty first: the same sentence a second time would not be read out.
		statusTimer = window.setTimeout(function () {
			el.textContent = message;
			if (kind && el.scrollIntoView) { el.scrollIntoView({ block: 'nearest' }); }
		}, 50);
	}

	function contents() {
		return document.querySelector(FRAG);
	}

	/** The copy of the cart that the browser keeps, if it shows this cart in the language of the page. */
	function kept(hash) {
		var copy = session(STORE);
		return copy && copy.fragments && copy.hash && copy.hash === hash && copy.lang === document.documentElement.lang ? copy.fragments : null;
	}

	/* ---------- focus ---------- */

	function focused() {
		var active = document.activeElement;
		return active && root && root.contains(active) ? active : null;
	}

	/** Where the focus goes when the part of the cart that had it was drawn again. */
	function focusAgain(was) {
		var find = function (key) {
			return key && root.querySelector('[data-focus-key="' + key.replace(/["\\]/g, '\\$&') + '"]:not([disabled])');
		};
		var key = was.getAttribute('data-focus-key') || '';
		var same = was.id ? document.getElementById(was.id) : null;
		// With the last piece in stock "+" is switched off: stay on the same line.
		return find(key) || (key.indexOf('inc-') === 0 && find('dec-' + key.slice(4))) || (same && root.contains(same) && !same.disabled && same) || root.querySelector('.pagapress-sc__title');
	}

	/** The page behind the open side cart must not take the focus: WooCommerce moves it to its notice half a second after loading. */
	function keepFocus(e) {
		var to = e.target;
		if (!isOpen || !root || !to || !to.closest) { return; }
		if (root.contains(to)) { inside = to; return; }
		// Another dialog keeps it, and so does what the shopper clicked themselves.
		if (to.closest('[role="dialog"], [aria-modal="true"]') || Date.now() - touched < 400 || ++pulled > 5) { return; }
		if (inside && root.contains(inside)) { inside.focus(); }
		if (!focused()) { titleEl().focus(); }
	}

	/* ---------- fragments ---------- */

	/**
	 * @param {Object} fragments
	 * @param {string} [hash]
	 * @param {Element} [was] What had the focus when the request left: a button that is off while it works loses it.
	 */
	function applyFragments(fragments, hash, was) {
		if (!fragments) { return; }
		var typed = root && root.querySelector('input[name="coupon"]');
		typed = typed ? typed.value : '';
		var from = focused() || (!document.activeElement || document.activeElement === document.body ? was : null);

		Object.keys(fragments).forEach(function (selector) {
			var nodes;
			try { nodes = document.querySelectorAll(selector); } catch (e) { return; }
			Array.prototype.forEach.call(nodes, function (node) { node.outerHTML = fragments[selector]; });
		});

		var coupon = root && root.querySelector('input[name="coupon"]');
		if (coupon && typed && !coupon.value) { coupon.value = typed; } // Half typed while a quantity was saved.

		shown = cookie('woocommerce_cart_hash');
		var keep = {};
		[FRAG, 'span.pagapress-sc-count', 'span.paga-cart-total'].forEach(function (k) { if (fragments[k] !== undefined) { keep[k] = fragments[k]; } });
		if (keep[FRAG]) { session(STORE, { hash: hash || cookie('woocommerce_cart_hash'), lang: document.documentElement.lang, fragments: keep }); }

		if (from && isOpen && document.activeElement !== from) {
			var target = focusAgain(from);
			if (target) { target.focus(); }
		}
		afterRender();
	}

	function afterRender() {
		var c = contents();
		if (c) { c.removeAttribute('aria-busy'); }
		Object.keys(sent).forEach(lockLine);
		Object.keys(wanted).forEach(function (key) {
			var row = lineEl(key);
			var input = row && row.querySelector('.pagapress-sc__qty-input');
			if (input && wanted[key] !== sent[key]) { input.value = String(wanted[key]); }
		});
		checkRewards();
		document.dispatchEvent(new CustomEvent('pagapress:sidecart-rendered'));
	}

	function fetchFragments() {
		if (fetching) { return fetching; }
		var fd = new FormData();
		fd.append('time', String(Date.now()));
		fetching = fetch(wcEndpoint('get_refreshed_fragments'), { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (json) {
				if (json && json.fragments) { applyFragments(json.fragments, json.cart_hash); }
			})
			.catch(function () {})
			.then(function () { fetching = null; });
		return fetching;
	}

	function ensureFilled() {
		var c = contents();
		if (!c || !c.hasAttribute('data-pending')) { return Promise.resolve(); }
		var hash = cookie('woocommerce_cart_hash');
		var fragments = kept(hash);
		if (fragments) {
			applyFragments(fragments, hash);
			return Promise.resolve();
		}
		return fetchFragments();
	}

	/* ---------- open / close ---------- */

	function setExpanded(value) {
		Array.prototype.forEach.call(document.querySelectorAll('.pagapress-sc-toggle'), function (b) {
			b.setAttribute('aria-expanded', value ? 'true' : 'false');
		});
	}

	function open() {
		if (!root || !data.drawer || mobileBlocked()) { return false; }
		if (isOpen) { return true; }
		isOpen = true;
		inside = null;
		pulled = 0;
		root.hidden = false;
		window.requestAnimationFrame(function () { root.classList.add('is-open'); });
		document.documentElement.classList.add('pagapress-sc-lock');
		setExpanded(true);
		release = PagaPress.trapFocus(panel);
		var title = root.querySelector('.pagapress-sc__title');
		if (title) { title.focus(); }
		ensureFilled();
		PagaPress.track('sidecart_open', { page: PagaPress.cfg.page || '' });
		document.dispatchEvent(new CustomEvent('pagapress:sidecart-open'));
		return true;
	}

	function close() {
		if (!isOpen) { return; }
		isOpen = false;
		status('');
		root.classList.remove('is-open');
		document.documentElement.classList.remove('pagapress-sc-lock');
		setExpanded(false);
		var done = function () {
			if (isOpen) { return; }
			root.hidden = true;
			if (inCheckout) { showCart(false); }
		};
		var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
		if (reduce) { done(); } else { window.setTimeout(done, 260); }
		if (release) { release(); release = null; }
		document.dispatchEvent(new CustomEvent('pagapress:sidecart-close'));
	}

	/* ---------- drawer checkout (iframe) ---------- */

	function drawerCheckout() {
		return data.checkoutMode === 'drawer' && !!data.embedUrl && !!root && !!root.querySelector('.pagapress-sc__checkout-view');
	}

	function titleEl() {
		return root && root.querySelector('.pagapress-sc__title');
	}

	function setCloseLabel(text) {
		var b = root && root.querySelector('.pagapress-sc__close');
		if (b && text) { b.setAttribute('aria-label', text); }
	}

	function frameWrap() {
		return view && view.querySelector('.pagapress-sc__frame-wrap');
	}

	function setFrameBusy(on) {
		var w = frameWrap();
		if (!w) { return; }
		w.setAttribute('aria-busy', on ? 'true' : 'false');
		w.classList.toggle('is-loading', !!on);
	}

	/** The checkout cannot be framed (X-Frame-Options / CSP / timeout): use the normal checkout page. */
	function fallbackToPage() {
		window.clearTimeout(fallbackTimer);
		leaving = true;
		window.location.href = data.checkoutUrl;
	}

	function markReady() {
		frameReady = true;
		reembeds = 0;
		window.clearTimeout(fallbackTimer);
		setFrameBusy(false);
		if (inCheckout) { status(i18n.checkoutReady); }
	}

	function loadFrame() {
		var wrap = frameWrap();
		if (!wrap) { return; }
		if (!frame) {
			frame = document.createElement('iframe');
			frame.className = 'pagapress-sc__frame';
			frame.name = 'pagapress-frame';
			frame.title = i18n.frameTitle || i18n.checkout || 'Checkout';
			frame.setAttribute('allow', 'payment *');
			frame.addEventListener('load', onFrameLoad);
			wrap.appendChild(frame);
		}
		frameReady = false;
		frameHash = cookie('woocommerce_cart_hash');
		setFrameBusy(true);
		frame.setAttribute('src', data.embedUrl);
		window.clearTimeout(fallbackTimer);
		fallbackTimer = window.setTimeout(function () {
			if (!frameReady && inCheckout && !leaving) { fallbackToPage(); }
		}, FALLBACK_MS);
	}

	function samePath(a, b) {
		try { return new URL(a, window.location.href).pathname === new URL(b, window.location.href).pathname; } catch (e) { return false; }
	}

	function onFrameLoad() {
		if (!frame || !frame.getAttribute('src') || leaving) { return; }
		var href = '';
		var isEmbed = false;
		try {
			href = frame.contentWindow.location.href;
			isEmbed = !!(frame.contentDocument && frame.contentDocument.body && frame.contentDocument.body.classList.contains('pagapress-embed'));
		} catch (err) {
			// Cross-origin document: a blocked frame (X-Frame-Options / CSP error page) or an offsite page that
			// embed.js could not intercept. Either way the drawer cannot show it: use the normal checkout page.
			fallbackToPage();
			return;
		}
		if (!href || href === 'about:blank') { return; }
		if (isEmbed) { markReady(); return; }
		if (samePath(href, data.checkoutUrl) && reembeds < 2) {
			// The checkout without our shell (e.g. after a login redirect): show it embedded again.
			reembeds++;
			frame.setAttribute('src', data.embedUrl);
			return;
		}
		// Any other page of the store (thank-you, order-pay, cart, account…) belongs in the top window.
		leaving = true;
		window.location.href = href;
	}

	function onMessage(e) {
		if (e.origin !== window.location.origin || !frame || e.source !== frame.contentWindow) { return; }
		var d = e.data;
		if (!d || d.type !== 'pagapress-embed') { return; }
		if (d.action === 'ready') { markReady(); }
		else if (d.action === 'escape') { close(); }
		else if (d.action === 'leave') { leaving = true; window.clearTimeout(fallbackTimer); }
		else if (d.action === 'unload') { frameReady = false; setFrameBusy(true); }
	}

	function showCheckout() {
		if (!drawerCheckout() || mobileBlocked()) { return false; }
		if (!isOpen && !open()) { return false; }
		view = root.querySelector('.pagapress-sc__checkout-view');
		inCheckout = true;
		root.classList.add('is-checkout');
		view.hidden = false;
		var t = titleEl();
		if (t) { t.textContent = i18n.checkout || 'Checkout'; }
		setCloseLabel(i18n.closeCheckout);
		if (!frame || !frameReady || cookie('woocommerce_cart_hash') !== frameHash) { loadFrame(); } else { status(i18n.checkoutReady); }
		if (t) { t.focus(); }
		document.dispatchEvent(new CustomEvent('pagapress:sidecart-checkout'));
		return true;
	}

	function showCart(refocus) {
		if (!inCheckout) { return; }
		inCheckout = false;
		root.classList.remove('is-checkout');
		if (view) { view.hidden = true; }
		var t = titleEl();
		if (t) { t.textContent = cartTitle; }
		setCloseLabel(i18n.closeCart);
		// The checkout may have changed the cart (coupons, quantities): refresh, and remember the state the frame shows.
		frameHash = cookie('woocommerce_cart_hash');
		fetchFragments();
		if (refocus) {
			var target = root.querySelector('[data-pagapress-sc-checkout]') || t;
			if (target) { target.focus(); }
			status(i18n.backToCart);
		}
	}

	/** Focus wrap at the end of the checkout view: Tab out of the iframe returns to the top of the dialog. */
	function onWrapFocus(e) {
		var fromInside = e.relatedTarget && root.contains(e.relatedTarget);
		if (fromInside && frame) {
			// Shift+Tab wrapped from the first control: go to the end of the dialog = into the checkout.
			try { frame.contentWindow.focus(); } catch (err) { frame.focus(); }
			return;
		}
		var closeBtn = root.querySelector('.pagapress-sc__close');
		if (closeBtn) { closeBtn.focus(); }
	}

	/* ---------- Buy now (product page) ---------- */

	function setBuyNowState(form, ok) {
		Array.prototype.forEach.call(form.querySelectorAll('.pagapress-buy-now'), function (b) {
			b.classList.toggle('disabled', !ok);
			b.setAttribute('aria-disabled', ok ? 'false' : 'true');
		});
	}

	function buyNow(btn, e) {
		if (btn._pagapressNative) { btn._pagapressNative = false; return; }
		var form = btn.form;
		if (!form) { return; }
		if (btn.getAttribute('aria-disabled') === 'true') {
			e.preventDefault();
			var p = window.wc_add_to_cart_variation_params;
			PagaPress.announce((p && p.i18n_make_a_selection_text) || i18n.chooseOptions || '', true);
			return;
		}
		if (btn.getAttribute('data-pagapress-buy-now') !== 'drawer' || !drawerCheckout() || mobileBlocked() || !window.fetch || !window.FormData) { return; }
		if (typeof form.checkValidity === 'function' && !form.checkValidity()) { return; } // Let the browser report it.
		e.preventDefault();
		var fd = new FormData(form);
		fd.set(btn.name, btn.value);
		btn.setAttribute('aria-busy', 'true');
		btn.disabled = true;
		var done = function () { btn.removeAttribute('aria-busy'); btn.disabled = false; };
		fetch(btn.formAction || form.action, { method: 'POST', body: fd, credentials: 'same-origin', redirect: 'manual' })
			.then(function (r) {
				// Success = Woo's add-to-cart handler redirected (to checkout). Anything else: let the page show why.
				if (r.type !== 'opaqueredirect' && !(r.status >= 300 && r.status < 400)) { throw new Error('buy-now'); }
				done();
				var c = contents();
				if (c) { c.setAttribute('data-pending', '1'); }
				session(STORE, null);
				return fetchFragments().then(function () {
					trigger('wc_fragment_refresh');
					if (!showCheckout()) { window.location.href = data.checkoutUrl; }
				});
			})
			.catch(function () {
				done();
				btn._pagapressNative = true;
				if (typeof form.requestSubmit === 'function') { form.requestSubmit(btn); } else { btn.click(); }
			});
	}

	/* ---------- cart actions ---------- */

	function afterCartChange() {
		suppressStoreUntil = Date.now() + 1500;
		var wc = window.wc;
		if (data.onCheckout) {
			PagaPress.refreshCheckout(PagaPress.cfg.isBlock ? { action: 'refresh' } : undefined);
			return;
		}
		if (wc && wc.blocksCheckout && typeof wc.blocksCheckout.extensionCartUpdate === 'function') {
			wc.blocksCheckout.extensionCartUpdate({ namespace: 'pagapress', data: { action: 'refresh' } });
		} else if (data.onCart && document.querySelector('form.woocommerce-cart-form')) {
			trigger('wc_update_cart');
		}
		// The answer already had the mini-carts of themes too. Asking WooCommerce's own script to fetch them again would draw
		// the side cart a second time and take the focus away.
		trigger('wc_fragments_refreshed');
	}

	/**
	 * @param {string} name
	 * @param {Object} payload
	 * @param {Function} [explain] Shows the reason of a failure in its own place; true when it did.
	 */
	function action(name, payload, explain) {
		var c = contents();
		var was = focused();
		if (c) { c.setAttribute('aria-busy', 'true'); }
		return PagaPress.post(name, payload)
			.then(function (res) {
				applyFragments(res.fragments, res.cart_hash, was);
				status(res.message || i18n.updated, res.show ? 'note' : '');
				afterCartChange();
				return res;
			})
			.catch(function (err) {
				var message = (err && err.message) || i18n.error;
				if (err && err.data && err.data.fragments) { applyFragments(err.data.fragments, err.data.cart_hash, was); }
				var c2 = contents();
				if (c2) { c2.removeAttribute('aria-busy'); }
				status(message, explain && explain(message) ? '' : 'error');
			});
	}

	function applyCoupon(code) {
		return action('sc_apply_coupon', { coupon: code }, function (message) {
			var form = root && root.querySelector('.pagapress-sc__coupon');
			var input = form && form.querySelector('input[name="coupon"]');
			if (!input) { return false; }
			var old = form.querySelector('.pagapress-sc__coupon-error');
			if (old) { old.parentNode.removeChild(old); }
			var p = document.createElement('p');
			p.className = 'pagapress-sc__coupon-error';
			p.id = 'pagapress-sc-coupon-error';
			p.textContent = message;
			form.appendChild(p);
			// The cart was drawn again: give back what they typed, to correct it.
			if (!input.value) { input.value = code; }
			input.setAttribute('aria-invalid', 'true');
			input.setAttribute('aria-describedby', p.id);
			return true;
		});
	}

	function lineEl(key) {
		return root && root.querySelector('.pagapress-sc__item[data-key="' + key + '"]');
	}

	/** While a line is being saved its buttons do nothing; they stay focusable. */
	function lockLine(key) {
		var row = lineEl(key);
		if (!row) { return; }
		Array.prototype.forEach.call(row.querySelectorAll('.pagapress-sc__step, .pagapress-sc__remove'), function (b) {
			b.setAttribute('aria-disabled', 'true');
		});
	}

	function unlockLine(key) {
		var row = lineEl(key);
		if (!row) { return; }
		Array.prototype.forEach.call(row.querySelectorAll('[aria-disabled]'), function (b) { b.removeAttribute('aria-disabled'); });
	}

	function inOrder(run) {
		queue = queue.then(run, run);
		return queue;
	}

	function saveQty(key) {
		if (sent[key] !== undefined || wanted[key] === undefined) { return; } // Sent again when the answer is in.
		var qty = wanted[key];
		sent[key] = qty;
		lockLine(key);
		inOrder(function () {
			return action('sc_update_qty', { cart_key: key, qty: qty });
		}).then(function () {
			delete sent[key];
			if (wanted[key] !== qty) { saveQty(key); return; }
			delete wanted[key];
			unlockLine(key);
		});
	}

	function removeLine(key) {
		if (sent[key] !== undefined) { return; }
		window.clearTimeout(qtyTimers[key]);
		delete wanted[key];
		sent[key] = -1;
		lockLine(key);
		inOrder(function () {
			return action('sc_remove', { cart_key: key });
		}).then(function () {
			delete sent[key];
			unlockLine(key);
		});
	}

	function scheduleQty(input) {
		var row = input.closest('.pagapress-sc__qty');
		var key = row && row.getAttribute('data-key');
		if (!key || sent[key] === -1) { return; }
		var qty = parseInt(input.value, 10);
		if (isNaN(qty)) { // Emptied, not zero: the product stays.
			input.value = wanted[key] !== undefined ? String(wanted[key]) : input.defaultValue;
			return;
		}
		wanted[key] = Math.max(0, qty);
		window.clearTimeout(qtyTimers[key]);
		qtyTimers[key] = window.setTimeout(function () { saveQty(key); }, 450);
	}

	function step(button) {
		if (button.getAttribute('aria-disabled') === 'true') { return; }
		var row = button.closest('.pagapress-sc__qty');
		var input = row && row.querySelector('.pagapress-sc__qty-input');
		if (!input) { return; }
		var max = parseInt(input.getAttribute('max'), 10) || Infinity;
		var next = Math.min(max, Math.max(0, (parseInt(input.value, 10) || 0) + Number(button.getAttribute('data-step'))));
		input.value = String(next);
		scheduleQty(input);
	}

	function addRecommendation(button) {
		if (button.getAttribute('aria-disabled') === 'true') { return; }
		var was = focused();
		var fd = new FormData();
		fd.append('product_id', button.getAttribute('data-product_id'));
		fd.append('quantity', '1');
		button.setAttribute('aria-busy', 'true');
		button.setAttribute('aria-disabled', 'true');
		fetch(wcEndpoint('add_to_cart'), { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (json) {
				if (!json || json.error) {
					if (json && json.product_url) { window.location.href = json.product_url; return; }
					throw new Error('add');
				}
				applyFragments(json.fragments, json.cart_hash, was);
				selfAdd = true;
				trigger('added_to_cart', [json.fragments, json.cart_hash, $ ? $(button) : null]);
				selfAdd = false;
				status(i18n.added);
				afterCartChange();
			})
			.catch(function () {
				button.removeAttribute('aria-busy');
				button.removeAttribute('aria-disabled');
				status(i18n.error, 'error');
			});
	}

	/* ---------- rewards ---------- */

	function checkRewards() {
		var bar = document.querySelector('.pagapress-sc__contents .pagapress-rewards, .pagapress-rewards--page');
		if (!bar || bar.hidden) { return; }
		var now = (bar.getAttribute('data-unlocked') || '').split(',').filter(Boolean);
		var before = session(UNLOCKED);
		session(UNLOCKED, now);
		if (!Array.isArray(before)) { return; } // first observation = baseline, no announcement.
		var titles = {};
		try { titles = JSON.parse(bar.getAttribute('data-titles') || '{}'); } catch (e) { titles = {}; }
		now.forEach(function (idx) {
			if (before.indexOf(idx) === -1) {
				PagaPress.announce((i18n.unlocked || '%s').replace('%s', titles[idx] || ''));
				PagaPress.track('reward_unlocked', { tier: idx });
			}
		});
	}

	/* ---------- always the current cart ---------- */

	/** The cart changed where this page could not see it (another tab, or the page came back from the browser's memory). */
	function refreshIfStale() {
		var now = cookie('woocommerce_cart_hash');
		if (now === shown) { return; }
		shown = now;
		if (!now) { session(STORE, null); }
		if (root || document.querySelector('.pagapress-sc-count, .pagapress-rewards--page')) { fetchFragments(); }
	}

	function onPageShow(e) {
		if (!e.persisted) { return; }
		leaving = false;
		Array.prototype.forEach.call(document.querySelectorAll('.pagapress-buy-now[aria-busy]'), function (b) {
			b.removeAttribute('aria-busy');
			b.disabled = false;
		});
		Array.prototype.forEach.call(document.querySelectorAll('.pagapress-sc__rec-add[aria-busy]'), function (b) {
			b.removeAttribute('aria-busy');
			b.removeAttribute('aria-disabled');
		});
		refreshIfStale();
	}

	function zeroCounts() {
		Array.prototype.forEach.call(document.querySelectorAll('.pagapress-sc-count'), function (n) { n.textContent = '0'; n.hidden = true; n.setAttribute('data-count', '0'); });
		Array.prototype.forEach.call(document.querySelectorAll('.paga-cart-total'), function (n) { n.textContent = ''; });
	}

	/* ---------- wiring ---------- */

	function onClick(e) {
		var t = e.target;
		if (!t || !t.closest) { return; }
		var bn = t.closest('[data-pagapress-buy-now]');
		if (bn) { buyNow(bn, e); return; }
		var opener = t.closest('.pagapress-open-cart, a[href$="#pagapress-cart"]');
		if (opener && (!root || !root.contains(opener))) {
			if (open()) { e.preventDefault(); }
			return;
		}
		if (!root || !root.contains(t)) { return; }
		if (t.closest('[data-pagapress-sc-close]')) { e.preventDefault(); close(); return; }
		if (t.closest('[data-pagapress-sc-back]')) { e.preventDefault(); showCart(true); return; }
		var co = t.closest('[data-pagapress-sc-checkout]');
		if (co && e.button === 0 && !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey && drawerCheckout() && showCheckout()) { e.preventDefault(); return; }
		var stepBtn = t.closest('.pagapress-sc__step');
		if (stepBtn) { step(stepBtn); return; }
		var rm = t.closest('.pagapress-sc__remove');
		if (rm) { removeLine(rm.getAttribute('data-key')); return; }
		var crm = t.closest('.pagapress-sc__coupon-remove');
		if (crm) { inOrder(function () { return action('sc_remove_coupon', { coupon: crm.getAttribute('data-coupon') }); }); return; }
		var rec = t.closest('.pagapress-sc__rec-add');
		if (rec) { addRecommendation(rec); }
	}

	function init() {
		root = document.getElementById('pagapress-sc');
		panel = root && root.querySelector('.pagapress-sc__panel');
		var tEl = titleEl();
		cartTitle = data.cartTitle || (tEl ? tEl.textContent : '');
		if (drawerCheckout()) {
			view = root.querySelector('.pagapress-sc__checkout-view');
			window.addEventListener('message', onMessage);
			var wrap = root.querySelector('[data-pagapress-sc-wrap]');
			if (wrap) { wrap.addEventListener('focus', onWrapFocus); }
		}
		// Buy now on variable products: mirror Woo's own "choose an option first" state.
		Array.prototype.forEach.call(document.querySelectorAll('.pagapress-buy-now--variable'), function (b) {
			var vid = b.form && b.form.querySelector('input[name="variation_id"]');
			if (b.form) { setBuyNowState(b.form, !!(vid && parseInt(vid.value, 10) > 0)); }
		});

		document.addEventListener('click', onClick);
		document.addEventListener('pointerdown', function () { touched = Date.now(); }, true);
		document.addEventListener('focusin', keepFocus);
		document.addEventListener('keydown', function (e) {
			if (isOpen && (e.key === 'Escape' || e.key === 'Esc')) { e.preventDefault(); close(); }
		});
		document.addEventListener('change', function (e) {
			if (e.target.classList && e.target.classList.contains('pagapress-sc__qty-input')) { scheduleQty(e.target); }
		});
		document.addEventListener('submit', function (e) {
			var form = e.target.closest && e.target.closest('.pagapress-sc__coupon');
			if (!form) { return; }
			e.preventDefault();
			var input = form.querySelector('input[name="coupon"]');
			if (input && input.value.trim()) {
				var code = input.value.trim();
				inOrder(function () { return applyCoupon(code); });
			}
		});
		// The bumps module asks us to apply its fragments so focus is preserved inside the drawer.
		document.addEventListener('pagapress:apply-fragments', function (e) {
			if (!e.detail || !e.detail.fragments) { return; }
			e.preventDefault();
			applyFragments(e.detail.fragments);
		});

		if ($) {
			$(document.body).on('added_to_cart', function (e, fragments, hash) {
				if (selfAdd) { return; }
				if (fragments && fragments[FRAG]) { applyFragments(fragments, hash); } else { fetchFragments(); }
				if (data.autoOpen) { open(); }
			});
			$(document.body).on('removed_from_cart wc_fragments_loaded', function () { afterRender(); });
			$(document.body).on('show_variation', 'form.variations_form', function (e, variation, purchasable) {
				setBuyNowState(this, purchasable !== false && !!(variation && variation.is_purchasable !== false && variation.is_in_stock !== false));
			});
			$(document.body).on('hide_variation reset_data', 'form.variations_form', function () { setBuyNowState(this, false); });
			$(document.body).on('updated_wc_div updated_cart_totals', PagaPress.debounce(fetchFragments, 300));
			// A new address can change the free shipping goal without changing the cart: forget the stored drawer.
			$(document.body).on('updated_checkout updated_shipping_method', function () { session(STORE, null); });
		}
		// Product blocks (All Products, Product Collection, Add to cart with options).
		document.body.addEventListener('wc-blocks_added_to_cart', function () {
			fetchFragments().then(function () { if (data.autoOpen) { open(); } });
		});

		// Cart/Checkout blocks: refresh our fragments (drawer + page bar) when the Store API cart changes.
		var wp = window.wp;
		if (wp && wp.data && typeof wp.data.subscribe === 'function' && (data.onCart || data.onCheckout)) {
			var last = '';
			var refresh = PagaPress.debounce(fetchFragments, 400);
			wp.data.subscribe(function () {
				var cart;
				try { cart = wp.data.select('wc/store/cart').getCartData(); } catch (err) { return; }
				if (!cart || !cart.totals) { return; }
				var to = cart.shippingAddress || {};
				var key = JSON.stringify([cart.items && cart.items.map(function (i) { return i.key + ':' + i.quantity; }), cart.totals.total_items, cart.totals.total_discount, to.country, to.state, to.postcode]);
				if (last && key !== last && Date.now() > suppressStoreUntil) { refresh(); }
				last = key;
			});
		}

		// Badge sync for cached pages: use the cached fragments when the cart hash matches, otherwise refresh lazily.
		var hash = cookie('woocommerce_cart_hash');
		var fragments = kept(hash);
		if (!hash && !cookie('woocommerce_items_in_cart')) {
			session(STORE, null);
			zeroCounts();
		} else if (fragments && fragments['span.pagapress-sc-count']) {
			['span.pagapress-sc-count', 'span.paga-cart-total'].forEach(function (selector) {
				if (fragments[selector] === undefined) { return; }
				Array.prototype.forEach.call(document.querySelectorAll(selector), function (n) { n.outerHTML = fragments[selector]; });
			});
		} else if (hash) {
			(window.requestIdleCallback || function (fn) { return window.setTimeout(fn, 1500); })(function () { fetchFragments(); });
		}

		shown = hash;
		window.addEventListener('pageshow', onPageShow);
		window.addEventListener('focus', refreshIfStale);
		document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') { refreshIfStale(); } });

		checkRewards();
		if (data.openOnLoad) { open(); }
	}

	PagaPress.ready(init);
	PagaPress.sidecart = { open: open, close: close, refresh: fetchFragments, openCheckout: showCheckout, showCart: function () { showCart(true); } };
})(window, document);
