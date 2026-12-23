/**
 * PagaPress order bumps (front). Vanilla JS; jQuery only to trigger/listen to Woo's own events.
 *
 * - Classic checkout / side cart: wc-ajax=pagapress_bump_toggle, then PagaPress.refreshCheckout() (update_checkout).
 * - Checkout block: PagaPress.refreshCheckout({action:'bump_toggle', bump_id, add}) (Store API extensionCartUpdate),
 *   then re-render the slot inside the order summary (markup owned by us, re-mounted when React re-renders).
 */
(function (window, document) {
	'use strict';

	var PagaPress = window.PagaPress;
	if (!PagaPress) { return; }

	var data = PagaPress.data('bumps');
	var i18n = data.i18n || {};
	var $ = window.jQuery;
	var blockHtml = data.blockHtml || '';
	var blockSlot = null;
	var seenKey = 'pagapress_bump_seen_';
	var pendingViews = [];
	var refocus = ''; // The offer the shopper is at while WooCommerce draws the checkout again.

	function trigger(name, args) {
		if ($) { $(document.body).trigger(name, args || []); }
	}

	function store(key, value) {
		try {
			if (value === undefined) { return window.sessionStorage.getItem(key); }
			window.sessionStorage.setItem(key, value);
		} catch (e) { /* private mode */ }
		return null;
	}

	/** Replace elements by selector => html (same contract as Woo fragments). Side cart may take over (focus). */
	function applyFragments(fragments) {
		if (!fragments) { return; }
		var ev;
		try {
			ev = new CustomEvent('pagapress:apply-fragments', { detail: { fragments: fragments }, cancelable: true });
		} catch (e) { ev = null; }
		if (ev && !document.dispatchEvent(ev)) { return; } // handled by the side cart
		Object.keys(fragments).forEach(function (selector) {
			var nodes;
			try { nodes = document.querySelectorAll(selector); } catch (e) { return; }
			Array.prototype.forEach.call(nodes, function (node) { node.outerHTML = fragments[selector]; });
		});
		trigger('wc_fragments_refreshed');
	}

	function slotOf(input) {
		var slot = input.closest('.pagapress-bump-slot');
		return slot ? slot.getAttribute('data-slot') : '';
	}

	function setBusy(input, busy) {
		var card = input.closest('.pagapress-bump');
		input.disabled = busy;
		if (card) {
			card.setAttribute('aria-busy', busy ? 'true' : 'false');
			card.classList.toggle('is-checked', input.checked);
		}
	}

	/* ---------- Size or colour ---------- */

	var chosen = {}; // Bump id => what the shopper picked before ticking: the checkout is drawn again in between.

	function selectOf(el) {
		var card = el.closest('.pagapress-bump');
		return card ? card.querySelector('.pagapress-choice__select') : null;
	}

	function restoreChoices() {
		Array.prototype.forEach.call(document.querySelectorAll('.pagapress-bump .pagapress-choice__select'), function (select) {
			var card = select.closest('.pagapress-bump');
			var value = chosen[card.getAttribute('data-bump-id')];
			if (!value || card.querySelector('.pagapress-bump__input').checked || select.value) { return; }
			select.value = value;
			if (select.selectedIndex < 0) { select.selectedIndex = 0; } // Sold out meanwhile.
		});
	}

	/** Another size of an offer that is in the cart already takes its place; before that, it is only remembered. */
	function pick(select) {
		var card = select.closest('.pagapress-bump');
		var input = card && card.querySelector('.pagapress-bump__input');
		if (!input) { return; }
		chosen[card.getAttribute('data-bump-id')] = select.value;
		select.removeAttribute('aria-invalid');
		if (input.checked && select.value) { toggle(input, select); }
	}

	function toggle(input, from) {
		var select = selectOf(input);
		if (input.checked && select && !select.value) {
			input.checked = false;
			select.setAttribute('aria-invalid', 'true');
			select.focus();
			PagaPress.announce(i18n.choose, true);
			return;
		}
		var id = input.getAttribute('data-bump-id');
		var add = input.checked;
		var slot = slotOf(input);
		var at = from || input;
		var focusId = at.id;
		var hadFocus = document.activeElement === at;
		var choice = add && select ? select.value : '';
		setBusy(input, true);

		// A disabled box loses the focus: give it back, so that the keyboard stays where it was.
		var release = function () {
			setBusy(input, false);
			if (hadFocus && (!document.activeElement || document.activeElement === document.body)) { at.focus({ preventScroll: true }); }
		};

		var done = function (message) {
			PagaPress.announce(message || (add ? i18n.added : i18n.removed));
			document.dispatchEvent(new CustomEvent('pagapress:bump-toggled', { detail: { bump_id: id, add: add, slot: slot } }));
		};
		var fail = function (err) {
			input.checked = from ? true : !add;
			release();
			PagaPress.announce((err && err.message) || i18n.error, true);
		};

		// Checkout block (order summary slot): Store API update callback.
		if (data.isBlockCheckout && slot !== 'side_cart') {
			Promise.resolve(PagaPress.refreshCheckout({ action: 'bump_toggle', bump_id: Number(id), add: add, choice: choice }))
				.then(function () { return renderBlockSlot(focusId); })
				.then(function () {
					// The Store API does not say that an offer was refused (sold out, other plugins): the new box does.
					var now = document.getElementById(input.id);
					var list = now && selectOf(now);
					if (now && (now.checked !== add || (add && list && list.value !== choice))) { throw new Error(i18n.refused); }
					done();
				})
				.catch(fail);
			return;
		}

		PagaPress.post('bump_toggle', { bump_id: id, add: add ? 1 : 0, choice: choice, source: slot || 'checkout', fragments: slot === 'side_cart' || !data.onCheckout ? 1 : 0 })
			.then(function (res) {
				release();
				if (res && res.fragments) { applyFragments(res.fragments); }
				if (data.onCheckout) {
					refocus = hadFocus && slot !== 'side_cart' ? focusId : '';
					// Classic: update_checkout re-renders review + our slots; block: refresh Store API cart.
					PagaPress.refreshCheckout(data.isBlockCheckout ? { action: 'refresh' } : undefined);
					if (data.isBlockCheckout) { renderBlockSlot(); }
				} else if (window.wc && window.wc.blocksCheckout && typeof window.wc.blocksCheckout.extensionCartUpdate === 'function') {
					window.wc.blocksCheckout.extensionCartUpdate({ namespace: 'pagapress', data: { action: 'refresh' } });
				} else if ($ && document.querySelector('form.woocommerce-cart-form')) {
					trigger('wc_update_cart');
				}
				trigger('pagapress_bump_toggled', [id, add]);
				done(res && res.message);
			})
			.catch(fail);
	}

	/* ---------- Checkout block mounting ---------- */

	function isVisible(node) {
		return node.getClientRects().length > 0 && window.getComputedStyle(node).visibility !== 'hidden';
	}

	/** The order summary the shopper sees: WooCommerce renders two, and hides one of them depending on the screen. */
	function summaryTarget() {
		var selectors = (data.blockTargets || [
			'.wp-block-woocommerce-checkout-order-summary-block',
			'.wc-block-components-checkout-order-summary__content',
			'.wc-block-checkout__sidebar'
		]);
		var first = null;
		for (var i = 0; i < selectors.length; i++) {
			var nodes = document.querySelectorAll(selectors[i]);
			for (var n = 0; n < nodes.length; n++) {
				if (isVisible(nodes[n])) { return nodes[n]; }
				first = first || nodes[n];
			}
		}
		return first;
	}

	function mountBlockSlot() {
		if (!data.isBlockCheckout) { return; }
		var target = summaryTarget();
		if (!target) { return; }
		if (!blockSlot) {
			var holder = document.createElement('div');
			holder.innerHTML = blockHtml || '<div class="pagapress-bump-slot" data-slot="block"></div>';
			blockSlot = holder.firstElementChild;
			var source = document.querySelector('.pagapress-bumps-block-source');
			if (source) { source.parentNode.removeChild(source); }
		}
		if (!target.contains(blockSlot)) {
			target.appendChild(blockSlot);
			observeViews();
		}
	}

	function renderBlockSlot(focusId) {
		return PagaPress.post('bump_render', { slot: 'block' }).then(function (res) {
			if (!res || typeof res.html !== 'string') { return; }
			var holder = document.createElement('div');
			holder.innerHTML = res.html;
			var fresh = holder.firstElementChild;
			if (!fresh) { return; }
			var hadFocus = blockSlot && blockSlot.contains(document.activeElement);
			focusId = focusId || (hadFocus && document.activeElement.id);
			if (blockSlot && blockSlot.parentNode) {
				blockSlot.parentNode.replaceChild(fresh, blockSlot);
			}
			blockSlot = fresh;
			mountBlockSlot();
			if (focusId) {
				var el = document.getElementById(focusId);
				if (el) { el.focus(); }
			}
			restoreChoices();
			observeViews();
		});
	}

	function watchBlockCart() {
		var wp = window.wp;
		if (!wp || !wp.data || typeof wp.data.subscribe !== 'function') { return; }
		var last = '';
		var refresh = PagaPress.debounce(function () { renderBlockSlot(); }, 400);
		wp.data.subscribe(function () {
			var cart;
			try { cart = wp.data.select('wc/store/cart').getCartData(); } catch (e) { return; }
			if (!cart || !cart.items) { return; }
			var key = JSON.stringify([
				cart.items.map(function (i) { return i.key + ':' + i.quantity; }),
				(cart.coupons || []).map(function (c) { return c.code; }),
				cart.billingAddress && cart.billingAddress.country,
				cart.totals && cart.totals.total_items
			]);
			if (last && key !== last) { refresh(); }
			last = key;
		});
	}

	/* ---------- View tracking (once per bump per browser session) ---------- */

	var io = null;

	function flushViews() {
		var ids = pendingViews.splice(0);
		if (!ids.length) { return; }
		var analytics = PagaPress.cfg.modules && PagaPress.cfg.modules.analytics && PagaPress.cfg.modules.analytics.enabled;
		ids.forEach(function (id) { PagaPress.track('bump_view', { bump_id: id }, !!analytics); });
		if (!analytics) {
			PagaPress.post('bump_view', { bump_ids: ids.join(',') }).catch(function () {});
		}
	}
	var flushLater = PagaPress.debounce(flushViews, 800);

	function seen(card) {
		var id = card.getAttribute('data-bump-id');
		if (!id || store(seenKey + id)) { return; }
		store(seenKey + id, '1');
		pendingViews.push(id);
		flushLater();
	}

	function observeViews() {
		var cards = document.querySelectorAll('.pagapress-bump:not([data-pagapress-observed])');
		Array.prototype.forEach.call(cards, function (card) {
			card.setAttribute('data-pagapress-observed', '1');
			if (!('IntersectionObserver' in window)) { seen(card); return; }
			if (!io) {
				io = new IntersectionObserver(function (entries) {
					entries.forEach(function (entry) {
						if (entry.isIntersecting) { seen(entry.target); io.unobserve(entry.target); }
					});
				}, { threshold: 0.5 });
			}
			io.observe(card);
		});
	}

	/* ---------- Wiring ---------- */

	document.addEventListener('change', function (e) {
		var input = e.target;
		if (input && input.classList && input.classList.contains('pagapress-bump__input')) {
			toggle(input);
		} else if (input && input.classList && input.classList.contains('pagapress-choice__select') && input.closest('.pagapress-bump')) {
			pick(input);
		}
	});

	// Whole card is clickable (the checkbox + label remain the accessible control).
	document.addEventListener('click', function (e) {
		var card = e.target.closest && e.target.closest('.pagapress-bump');
		if (!card || e.target.closest('input,label,a,button,select')) { return; }
		var input = card.querySelector('.pagapress-bump__input');
		if (input && !input.disabled) { input.click(); }
	});

	PagaPress.ready(function () {
		observeViews();
		if (data.isBlockCheckout) {
			mountBlockSlot();
			// Class changes too: opening the summary at the top of a phone hides the one above the order button.
			var mo = new MutationObserver(PagaPress.debounce(mountBlockSlot, 50));
			mo.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });
			window.addEventListener('resize', PagaPress.debounce(mountBlockSlot, 150));
			watchBlockCart();
		}
		if ($) {
			$(document.body).on('updated_checkout wc_fragments_refreshed wc_fragments_loaded added_to_cart', function () { restoreChoices(); observeViews(); });
			$(document.body).on('updated_checkout', function () {
				var el = refocus && document.getElementById(refocus);
				if (el && (!document.activeElement || document.activeElement === document.body)) { el.focus({ preventScroll: true }); }
				refocus = '';
			});
		}
		document.addEventListener('pagapress:sidecart-rendered', function () { restoreChoices(); observeViews(); });
	});

	PagaPress.bumps = { applyFragments: applyFragments, renderBlockSlot: renderBlockSlot, observe: observeViews };
})(window, document);
