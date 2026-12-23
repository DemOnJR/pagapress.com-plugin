/**
 * PagaPress delivery & pickup picker.
 *
 * Classic checkout: shows the slots of the chosen date, keeps focus across Woo's update_order_review fragment
 * re-render, refreshes totals only when the slot fee changes, native date input fallback (fetches slots).
 * Checkout block: progressive enhancement of WooCommerce's additional-field selects. Disables unavailable
 * dates / full slots, shows "3 left" + fee, and syncs the choice to the session (slot fee) via extensionCartUpdate.
 * The server always re-validates capacity when the order is placed.
 */
(function (window, document) {
	'use strict';

	var K = window.PagaPress;
	if (!K) { return; }
	var data = K.data('delivery');
	var i18n = data.i18n || {};

	function sprintf(str) {
		var args = Array.prototype.slice.call(arguments, 1);
		var i = 0;
		return String(str || '').replace(/%(\d+\$)?([sd])/g, function (m, pos) {
			var idx = pos ? parseInt(pos, 10) - 1 : i++;
			return args[idx] !== undefined ? String(args[idx]) : '';
		});
	}

	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (text !== undefined && text !== null) { n.textContent = text; }
		return n;
	}

	/* ------------------------------------------------------------------
	 * Classic checkout
	 * ---------------------------------------------------------------- */

	function initClassic() {
		var $ = window.jQuery;
		var lastFocus = null;

		function root() { return document.querySelector('.pagapress-delivery'); }

		function checkedFee(r) {
			var input = r.querySelector('input[name="pagapress_delivery_slot"]:checked:not(:disabled)');
			return input ? parseFloat(input.getAttribute('data-fee') || '0') || 0 : 0;
		}

		function appliedFee(r) {
			if (r.getAttribute('data-applied-fee') === null) {
				r.setAttribute('data-applied-fee', String(checkedFee(r)));
			}
			return parseFloat(r.getAttribute('data-applied-fee')) || 0;
		}

		function refresh(r, focusId) {
			lastFocus = focusId || (document.activeElement && document.activeElement.id) || null;
			if (r) { r.setAttribute('aria-busy', 'true'); }
			K.refreshCheckout();
		}

		function maybeRefresh(r, focusId) {
			var fee = checkedFee(r);
			if (Math.abs(fee - appliedFee(r)) > 0.0001) {
				r.setAttribute('data-applied-fee', String(fee));
				refresh(r, focusId);
			}
		}

		function showSlots(r, date, announce) {
			var groups = r.querySelectorAll('.pagapress-delivery__slots[data-date]');
			var active = null;
			Array.prototype.forEach.call(groups, function (fs) {
				var on = fs.getAttribute('data-date') === date;
				fs.hidden = !on;
				fs.disabled = !on;
				if (on) { active = fs; }
			});
			var hint = r.querySelector('[data-pagapress-slot-hint]');
			if (hint) { hint.hidden = !!date; }
			if (!announce || !date) { return; }
			var input = r.querySelector('input[name="pagapress_delivery_date"][value="' + date + '"]');
			var long = (input && input.getAttribute('data-long')) || date;
			var count = active ? active.querySelectorAll('input[name="pagapress_delivery_slot"]:not([value=""])').length : 0;
			if (active) {
				K.announce(count ? sprintf(i18n.slotsFor, count, long) : sprintf(i18n.noSlots, long));
			}
		}

		function renderNativeSlots(r, res) {
			var box = r.querySelector('[data-pagapress-native-slots]');
			if (!box) { return; }
			box.textContent = '';
			if (!res || !res.valid) { return; }
			var fs = el('fieldset', 'pagapress-delivery__group pagapress-delivery__slots');
			fs.setAttribute('data-date', res.date);
			var legend = el('legend', 'pagapress-delivery__legend', i18n.chooseSlot);
			if (data.slotRequired && res.slots.length) {
				var star = el('abbr', 'required', '*');
				star.title = i18n.required;
				legend.appendChild(document.createTextNode(' '));
				legend.appendChild(star);
			}
			fs.appendChild(legend);
			if (!res.slots.length) {
				fs.appendChild(el('p', 'pagapress-delivery__empty', sprintf(i18n.noSlots, res.date)));
			}
			var wrap = el('div', 'pagapress-delivery__options');
			res.slots.forEach(function (s) {
				var id = 'pagapress-delivery-slot-' + res.date + '-' + s.id;
				var label = el('label', 'pagapress-delivery__option pagapress-delivery__slot');
				label.setAttribute('for', id);
				var input = el('input');
				input.type = 'radio';
				input.name = 'pagapress_delivery_slot';
				input.id = id;
				input.value = s.id;
				input.setAttribute('data-fee', String(s.fee || 0));
				input.checked = !!s.checked;
				label.appendChild(input);
				label.appendChild(el('span', 'pagapress-delivery__slot-label', s.label));
				if (s.remaining || s.fee_text) {
					var meta = el('span', 'pagapress-delivery__slot-meta');
					if (s.remaining) { meta.appendChild(el('span', 'pagapress-delivery__left', s.remaining)); }
					if (s.fee_text) { meta.appendChild(el('span', 'pagapress-delivery__fee', s.fee_text)); }
					label.appendChild(meta);
				}
				wrap.appendChild(label);
			});
			fs.appendChild(wrap);
			box.appendChild(fs);
			K.announce(res.slots.length ? sprintf(i18n.slotsFor, res.slots.length, res.date) : sprintf(i18n.noSlots, res.date));
		}

		/** The browser's date field lets any day be typed: only the days in its list can be chosen. */
		function dateAllowed(input) {
			try { return JSON.parse(input.getAttribute('data-dates') || '[]').indexOf(input.value) !== -1; } catch (e) { return false; }
		}

		function nativeDate(r, input) {
			var msg = document.getElementById('pagapress-delivery-date-msg');
			var value = input.value;
			if (value && !dateAllowed(input)) {
				input.setAttribute('aria-invalid', 'true');
				if (msg) { msg.textContent = i18n.unavailable; }
				K.announce(i18n.unavailable, true);
				renderNativeSlots(r, null);
				maybeRefresh(r);
				return;
			}
			input.removeAttribute('aria-invalid');
			if (msg) { msg.textContent = ''; }
			if (!value || !r.querySelector('[data-pagapress-native-slots]')) { maybeRefresh(r); return; }
			var loc = r.querySelector('input[name="pagapress_delivery_location"]:checked');
			K.announce(i18n.loading);
			K.post('delivery_slots', { date: value, location: loc ? loc.value : '' })
				.then(function (res) { renderNativeSlots(r, res); maybeRefresh(r, input.id); })
				.catch(function (err) { K.announce((err && err.message) || '', true); });
		}

		/** The first question of the picker that needs an answer and has none, or has one that cannot be chosen. */
		function unanswered(r) {
			var native = r.querySelector('input[type="date"][name="pagapress_delivery_date"]');
			if (native && (native.value ? !dateAllowed(native) : native.getAttribute('aria-required') === 'true')) {
				return native.closest('.pagapress-delivery__native') || native;
			}
			return Array.prototype.filter.call(r.querySelectorAll('fieldset:not([hidden])'), function (fs) {
				return fs.querySelector('legend .required') && !fs.querySelector('input:checked:not([value=""])');
			})[0] || null;
		}

		function missingText(group) {
			var cls = group.classList;
			var native = group.querySelector('input[type="date"]');
			if (native && native.value) { return i18n.unavailable; }
			return cls.contains('pagapress-delivery__locations') ? i18n.noLocation : (cls.contains('pagapress-delivery__slots') ? i18n.noTime : i18n.noDate);
		}

		function clearMissing(r) {
			var old = r.querySelector('.pagapress-delivery__missing');
			if (old) { old.remove(); }
		}

		// Checkout in steps, with the picker inside one: ask for the date before going on.
		document.addEventListener('pagapress:leave_step', function (e) {
			var r = root();
			if (!r || r.hidden || !e.detail.panel.contains(r)) { return; }
			clearMissing(r);
			var group = unanswered(r);
			if (!group) { return; }
			e.preventDefault();
			var text = missingText(group);
			var input = group.querySelector('input');
			var line = group.querySelector('.pagapress-delivery__msg'); // The browser's date field has a line for messages.
			if (line) {
				line.textContent = text;
				group.classList.remove('woocommerce-validated');
				if (input) { input.setAttribute('aria-invalid', 'true'); }
			} else {
				var legend = group.querySelector('legend');
				group.insertBefore(el('p', 'pagapress-delivery__msg pagapress-delivery__missing', text), legend ? legend.nextSibling : null);
			}
			K.announce(text, true);
			if (input) { input.focus(); }
		});

		// ...and show in the last step what was chosen, or what is still to choose after a change of shipping method.
		document.addEventListener('pagapress:recap', function (e) {
			var r = root();
			if (!r || r.hidden || !r.closest('[data-pagapress-panel="shipping"]')) { return; }
			var title = r.querySelector('.pagapress-delivery__title');
			var group = unanswered(r);
			if (group) {
				e.detail.rows.push([title ? title.textContent : '', missingText(group), 'shipping']);
				return;
			}
			var date = r.querySelector('input[type="date"][name="pagapress_delivery_date"], input[name="pagapress_delivery_date"]:checked');
			if (!date || !date.value) { return; }
			var slot = r.querySelector('input[name="pagapress_delivery_slot"]:checked:not([value=""]):not(:disabled)');
			var place = r.querySelector('input[name="pagapress_delivery_location"]:checked');
			var text = [
				place ? place.closest('label').querySelector('strong') : null,
				slot ? slot.closest('label').querySelector('.pagapress-delivery__slot-label') : null
			].map(function (n) { return n ? n.textContent.trim() : ''; });
			var long = date.getAttribute('data-long') || new Date(date.value + 'T12:00').toLocaleDateString(document.documentElement.lang || undefined, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
			e.detail.rows.push([title ? title.textContent : '', [text[0], long, text[1]].filter(Boolean).join(', '), 'shipping']);
		});

		document.addEventListener('change', function (e) {
			var t = e.target;
			var r = t && t.closest ? t.closest('.pagapress-delivery') : null;
			if (!r) { return; }
			clearMissing(r);
			if (t.name === 'pagapress_delivery_location') {
				refresh(r, t.id); // Other location = other dates: let Woo re-render the fragment.
			} else if (t.name === 'pagapress_delivery_date') {
				if (t.type === 'date') {
					nativeDate(r, t);
				} else {
					showSlots(r, t.value, true);
					maybeRefresh(r, t.id);
				}
			} else if (t.name === 'pagapress_delivery_slot') {
				maybeRefresh(r, t.id);
			}
		});

		if ($) {
			$(document.body).on('update_checkout', function () {
				var a = document.activeElement;
				if (a && a.id && a.closest && a.closest('.pagapress-delivery')) { lastFocus = a.id; }
			});
			$(document.body).on('updated_checkout', function () {
				var r = root();
				if (r) {
					r.removeAttribute('aria-busy');
					r.setAttribute('data-applied-fee', String(checkedFee(r)));
				}
				if (lastFocus) {
					var f = document.getElementById(lastFocus);
					if (f && typeof f.focus === 'function') { f.focus(); }
					lastFocus = null;
				}
			});
			// A capacity error from the server: bring the picker into view for keyboard / SR users.
			$(document.body).on('checkout_error', function () {
				var err = document.querySelector('.woocommerce-NoticeGroup-checkout [data-id="pagapress-delivery"], .woocommerce-error [data-id="pagapress-delivery"]');
				var r = root();
				if (err && r) {
					r.scrollIntoView({ block: 'center' });
					K.refreshCheckout(); // The dates on screen are the ones that were just refused.
				}
			});
		}

		K.ready(function () {
			var r = root();
			if (r) { appliedFee(r); }
		});
	}

	/* ------------------------------------------------------------------
	 * Checkout block
	 * ---------------------------------------------------------------- */

	function initBlock() {
		var f = data.fields || {};
		var state = { dates: null, slots: null, why: '', type: '', sent: '', message: '' };
		var pending = null;
		var again = null; // A load asked for while one was under way.

		function sel(fieldId) {
			if (!fieldId) { return null; }
			var dashed = fieldId.replace('/', '-');
			return document.querySelector('select[id$="' + fieldId + '"], select[id$="' + dashed + '"], select[name="' + fieldId + '"]');
		}

		function hint(select) {
			var wrap = select.closest('.wc-block-components-select-input, .wc-block-components-select, .wc-block-components-form-row') || select.parentNode;
			var id = select.id + '-pagapress-hint';
			var h = document.getElementById(id);
			if (!h) {
				h = el('p', 'pagapress-delivery-hint');
				h.id = id;
				h.setAttribute('aria-live', 'polite');
				wrap.parentNode.insertBefore(h, wrap.nextSibling);
				var by = select.getAttribute('aria-describedby');
				select.setAttribute('aria-describedby', (by ? by + ' ' : '') + id);
			}
			return h;
		}

		// Only when the text changes: writing it again would wake the observer below and repeat it to screen readers.
		function say(node, text) {
			if (node.textContent !== (text || '')) { node.textContent = text || ''; }
		}

		// Disable a list while there is nothing in it to choose; enable only what was disabled here.
		function lock(select, on) {
			if (on && !select.disabled) {
				select.disabled = true;
				select.setAttribute('data-pagapress-locked', '1');
			} else if (!on && select.getAttribute('data-pagapress-locked')) {
				select.disabled = false;
				select.removeAttribute('data-pagapress-locked');
			}
		}

		function apply() {
			var d = sel(f.date), s = sel(f.slot);
			if (d && state.dates) {
				Array.prototype.forEach.call(d.options, function (o) {
					o.disabled = !!o.value && state.dates.indexOf(o.value) === -1;
					// The list also holds days for slower products: hide what is outside this cart's days.
					o.hidden = !!o.value && (!state.dates.length || o.value < state.dates[0] || o.value > state.dates[state.dates.length - 1]);
				});
				// A date chosen before stays open to change: the order would be refused with it.
				lock(d, !state.dates.length && !d.value);
				var gone = !!d.value && state.dates.length > 0 && state.dates.indexOf(d.value) === -1;
				var why = gone ? (d.value === state.sent && state.message) || i18n.unavailable : state.why;
				say(hint(d), state.type === 'none' ? '' : why);
			}
			if (s && state.dates) { lock(s, !state.dates.length && !s.value); }
			if (s && state.slots) {
				var byId = {};
				state.slots.forEach(function (x) { byId[x.id] = x; });
				Array.prototype.forEach.call(s.options, function (o) {
					o.disabled = !!o.value && !byId[o.value];
				});
				var sh = hint(s);
				var cur = s.value ? byId[s.value] : null;
				if (s.value && !cur && d && state.dates && state.dates.indexOf(d.value) !== -1) {
					say(sh, i18n.full);
				} else if (cur) {
					say(sh, [cur.remaining, cur.fee_text].filter(Boolean).join(' · '));
				} else {
					say(sh, '');
				}
			}
		}

		function load(announce) {
			var d = sel(f.date), s = sel(f.slot), l = sel(f.location);
			if (!d) { return; }
			var payload = { date: d.value || '', slot: s ? s.value : '', location: l ? l.value : '' };
			if (pending) {
				again = { announce: announce || !!(again && again.announce) };
				return;
			}
			function next() {
				var queued = again;
				pending = null;
				again = null;
				if (queued) { load(queued.announce); }
			}
			pending = K.post('delivery_slots', payload).then(function (res) {
				state.dates = (res.dates || []).map(function (x) { return x.date; });
				state.slots = payload.date ? (res.slots || []) : null;
				state.why = res.why || '';
				state.type = res.type || '';
				state.sent = payload.date;
				state.message = res.message || '';
				apply();
				if (announce && res.valid && s) {
					K.announce(state.slots && state.slots.length ? sprintf(i18n.slotsFor, state.slots.length, d.options[d.selectedIndex] ? d.options[d.selectedIndex].text : payload.date) : sprintf(i18n.noSlots, payload.date));
				}
				next();
			}).catch(next);
		}

		/** What the dates depend on: the items in the cart and the chosen shipping rate. null while that is not known. */
		function cartKey() {
			var store = window.wp && window.wp.data;
			var cart = store && store.select('wc/store/cart');
			if (!cart || typeof cart.getCartData !== 'function') { return null; }
			// A rate the shopper just clicked is shown before the server has saved it.
			if (typeof cart.isShippingRateBeingSelected === 'function' && cart.isShippingRateBeingSelected()) { return null; }
			var now = cart.getCartData() || {};
			var items = (now.items || []).map(function (item) { return item.key + ':' + item.quantity; });
			var rates = [];
			(now.shippingRates || []).forEach(function (pack) {
				(pack.shipping_rates || []).forEach(function (rate) {
					if (rate.selected) { rates.push(rate.rate_id); }
				});
			});
			return items.join(',') + '|' + rates.join(',');
		}

		// An added offer or another shipping method can change the dates: ask again.
		function watchCart() {
			var store = window.wp && window.wp.data;
			if (!store || typeof store.subscribe !== 'function') { return; }
			var last = cartKey();
			var timer = null;
			store.subscribe(function () {
				var key = cartKey();
				if (key === null || key === last) { return; }
				last = key;
				window.clearTimeout(timer);
				timer = window.setTimeout(function () { load(false); }, 300);
			});
		}

		function sync() {
			var d = sel(f.date), s = sel(f.slot), l = sel(f.location);
			K.refreshCheckout({ action: 'delivery_select', date: d ? d.value : '', slot: s ? s.value : '', location: l ? l.value : '' });
		}

		document.addEventListener('change', function (e) {
			var t = e.target;
			if (!t || t.tagName !== 'SELECT') { return; }
			if (t === sel(f.date) || t === sel(f.location)) {
				load(true);
				sync();
			} else if (t === sel(f.slot)) {
				apply();
				sync();
			}
		}, true);

		// Shipping method / location may have changed elsewhere: refresh availability when the shopper reaches our fields.
		document.addEventListener('focusin', function (e) {
			var t = e.target;
			if (t && t.tagName === 'SELECT' && (t === sel(f.date) || t === sel(f.slot))) { load(false); }
		});

		var t = null;
		var obs = new MutationObserver(function () {
			window.clearTimeout(t);
			t = window.setTimeout(function () {
				if (!sel(f.date)) { return; }
				if (state.dates === null) { load(false); } else { apply(); }
			}, 150);
		});
		K.ready(function () {
			var target = document.querySelector('.wp-block-woocommerce-checkout') || document.body;
			obs.observe(target, { childList: true, subtree: true });
			watchCart();
			if (sel(f.date)) { load(false); }
		});
	}

	if (data.mode === 'block') { initBlock(); } else { initClassic(); }
})(window, document);
