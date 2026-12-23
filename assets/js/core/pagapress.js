/**
 * PagaPress core front-end helpers. Vanilla JS, no dependencies.
 * Exposes window.PagaPress. Data comes from window.pagapressFront (see includes/Assets.php).
 */
(function (window, document) {
	'use strict';

	var cfg = window.pagapressFront || {};
	var liveRegion = null;

	function endpoint(name) {
		return (cfg.ajax || '').replace('%%endpoint%%', 'pagapress_' + name);
	}

	/** Flatten nested objects into form fields: {a:{b:1}} -> a[b]=1 */
	function appendForm(fd, data, prefix) {
		Object.keys(data || {}).forEach(function (key) {
			var value = data[key];
			var name = prefix ? prefix + '[' + key + ']' : key;
			if (value !== null && typeof value === 'object' && !(value instanceof File)) {
				appendForm(fd, value, name);
			} else if (value !== undefined && value !== null) {
				fd.append(name, value);
			}
		});
	}

	/**
	 * Run a Store API cart update without losing the address. WooCommerce copies the address of the answer into the
	 * form when it believes that everything typed was already sent. An answer to a request that left before the
	 * shopper's last keystrokes then empties those fields: put them back (WooCommerce sends them again by itself).
	 * @param {Function} update Starts the update, returns its promise.
	 */
	function keepingAddress(update) {
		var data = window.wp && window.wp.data;
		var cart = data && typeof data.subscribe === 'function' && data.select('wc/store/cart');
		if (!cart || typeof cart.getCustomerData !== 'function' || typeof cart.getCartTotals !== 'function') { return update(); }
		var address = cart.getCustomerData();
		var totals = cart.getCartTotals();
		var lost = { shippingAddress: {}, billingAddress: {} };
		var stop = data.subscribe(function () {
			var nextAddress = cart.getCustomerData();
			var nextTotals = cart.getCartTotals();
			// New totals in the same step: this address came with an answer, the shopper did not type it.
			if (nextAddress !== address && nextTotals !== totals) {
				Object.keys(lost).forEach(function (type) {
					var before = address[type] || {};
					var after = nextAddress[type] || {};
					Object.keys(before).forEach(function (field) {
						if (before[field] && !after[field]) { lost[type][field] = before[field]; }
					});
				});
			}
			address = nextAddress;
			totals = nextTotals;
		});
		return Promise.resolve(update()).then(function (result) {
			stop();
			var store = data.dispatch('wc/store/cart');
			if (Object.keys(lost.shippingAddress).length) { store.setShippingAddress(lost.shippingAddress); }
			if (Object.keys(lost.billingAddress).length) { store.setBillingAddress(lost.billingAddress); }
			return result;
		}, function (error) {
			stop();
			throw error;
		});
	}

	var PagaPress = {
		cfg: cfg,

		endpoint: endpoint,

		/**
		 * POST to a pagapress wc-ajax endpoint. Resolves with response.data, rejects with {message}.
		 * @param {string} name endpoint suffix (without pagapress_)
		 * @param {Object} data
		 * @returns {Promise<any>}
		 */
		post: function (name, data, _retried) {
			var fd = new FormData();
			appendForm(fd, data || {});
			fd.append('nonce', cfg.nonce || '');
			return fetch(endpoint(name), { method: 'POST', body: fd, credentials: 'same-origin' })
				.then(function (r) {
					// 403 = stale nonce (e.g. HTML served from a page cache older than the nonce lifetime):
					// fetch a fresh nonce once and retry transparently.
					if (r.status === 403 && !_retried && name !== 'nonce') {
						return PagaPress.refreshNonce().then(function () { return { retry: true }; });
					}
					return r.json().catch(function () { return { success: false }; });
				})
				.then(function (json) {
					if (json && json.retry) { return PagaPress.post(name, data, true); }
					if (json && json.success) { return json.data; }
					var msg = (json && json.data && json.data.message) || (cfg.i18n && cfg.i18n.error) || 'Error';
					throw { message: msg, data: json && json.data };
				});
		},

		/** Replace the page nonce with a fresh one (see Ajax::handle_nonce). */
		refreshNonce: function () {
			return fetch(endpoint('nonce'), { method: 'POST', credentials: 'same-origin', cache: 'no-store' })
				.then(function (r) { return r.json(); })
				.then(function (json) { if (json && json.success && json.data.nonce) { cfg.nonce = json.data.nonce; } })
				.catch(function () {});
		},

		/**
		 * Ask WooCommerce to re-render the checkout/cart after we changed the cart.
		 * Classic: triggers jQuery 'update_checkout' + fragment refresh. Block: extensionCartUpdate.
		 * @param {Object} [blockData] data passed to our Store API update callback (namespace 'pagapress').
		 */
		refreshCheckout: function (blockData) {
			var wc = window.wc;
			if (cfg.isBlock && wc && wc.blocksCheckout && typeof wc.blocksCheckout.extensionCartUpdate === 'function') {
				return keepingAddress(function () {
					return wc.blocksCheckout.extensionCartUpdate({ namespace: 'pagapress', data: blockData || { action: 'refresh' } });
				});
			}
			if (window.jQuery) {
				window.jQuery(document.body).trigger('update_checkout');
				window.jQuery(document.body).trigger('wc_fragment_refresh');
			}
			return Promise.resolve();
		},

		/** Fire a DOM CustomEvent `pagapress:<name>` and (optionally) persist server-side. */
		track: function (event, props, persist) {
			props = props || {};
			try {
				document.dispatchEvent(new CustomEvent('pagapress:' + event, { detail: props }));
			} catch (e) { /* old browsers */ }
			if (persist !== false && cfg.modules && cfg.modules.analytics && cfg.modules.analytics.enabled) {
				PagaPress.post('track', { event: event, props: props }).catch(function () {});
			}
		},

		/** Announce a message to screen readers (polite aria-live region). */
		announce: function (message, assertive) {
			if (!liveRegion) {
				liveRegion = document.createElement('div');
				liveRegion.className = 'pagapress-sr-only';
				liveRegion.setAttribute('aria-live', 'polite');
				liveRegion.setAttribute('aria-atomic', 'true');
				document.body.appendChild(liveRegion);
			}
			liveRegion.setAttribute('aria-live', assertive ? 'assertive' : 'polite');
			liveRegion.textContent = '';
			window.setTimeout(function () { liveRegion.textContent = message; }, 50);
		},

		/**
		 * Trap focus inside a dialog element. Returns a release() function that restores focus.
		 * @param {HTMLElement} el
		 */
		trapFocus: function (el) {
			var previous = document.activeElement;
			var selector = 'a[href],button:not([disabled]),input:not([disabled]):not([type="hidden"]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';
			function onKey(e) {
				if (e.key !== 'Tab') { return; }
				var items = Array.prototype.filter.call(el.querySelectorAll(selector), function (n) { return n.offsetParent !== null; });
				if (!items.length) { e.preventDefault(); return; }
				var first = items[0], last = items[items.length - 1];
				var active = document.activeElement;
				// A title or the dialog itself can have the focus without being in the list: going back from there leaves the dialog too.
				var atStart = active === first || !!(first.compareDocumentPosition(active) & window.Node.DOCUMENT_POSITION_PRECEDING);
				if (e.shiftKey && atStart) { e.preventDefault(); last.focus(); }
				else if (!e.shiftKey && active === last) { e.preventDefault(); first.focus(); }
			}
			el.addEventListener('keydown', onKey);
			var firstFocusable = el.querySelector(selector);
			(firstFocusable || el).focus();
			return function release() {
				el.removeEventListener('keydown', onKey);
				if (previous && typeof previous.focus === 'function') { previous.focus(); }
			};
		},

		/** Format a number as store currency (matches wc_price formatting). */
		price: function (amount) {
			var c = cfg.currency || { symbol: '', decimals: 2, decimal: '.', thousand: ',', format: '%1$s%2$s' };
			var fixed = Number(amount || 0).toFixed(c.decimals);
			var parts = fixed.split('.');
			parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, c.thousand);
			var num = parts.join(c.decimals > 0 ? c.decimal : '');
			return c.format.replace('%1$s', c.symbol).replace('%2$s', num).replace(/&nbsp;/g, ' ');
		},

		/** Debounce helper. */
		debounce: function (fn, wait) {
			var t;
			return function () {
				var ctx = this, args = arguments;
				window.clearTimeout(t);
				t = window.setTimeout(function () { fn.apply(ctx, args); }, wait);
			};
		},

		/** Run when DOM is ready. */
		ready: function (fn) {
			if (document.readyState !== 'loading') { fn(); } else { document.addEventListener('DOMContentLoaded', fn); }
		},

		/** Module data shortcut. */
		data: function (module) {
			return (cfg.modules && cfg.modules[module]) || {};
		}
	};

	window.PagaPress = PagaPress;
})(window, document);
