/**
 * PagaPress address autocomplete — ARIA 1.2 combobox (input + listbox + aria-activedescendant).
 * Works on the classic checkout (#billing_address_1) and the Checkout block (#billing-address_1);
 * block inputs are React-controlled, so values are set with the native value setter and real
 * input/change events. The popup lives in <body> so React-owned DOM is never modified.
 */
(function (window, document) {
	'use strict';

	var K = window.PagaPress;
	if (!K) { return; }
	var cfg = K.data('address');
	var i18n = cfg.i18n || {};
	var uid = 0;

	function fmt(s, v) { return String(s || '').replace(/%[sd]/, v); }
	function digits(s) { return String(s || '').replace(/\D/g, '').length; }

	/* ------------------------------------------------------------------
	 * Field access (classic ids use "_", block ids use "-")
	 * ---------------------------------------------------------------- */

	function field(section, name, block) {
		return document.getElementById(section + (block ? '-' : '_') + name);
	}

	function isShown(el) {
		return !!(el && (el.offsetWidth || el.offsetHeight || el.getClientRects().length || (el.tagName === 'SELECT' && el.classList.contains('select2-hidden-accessible'))));
	}

	function setNative(el, value) {
		if (!el) { return false; }
		var proto = el.tagName === 'SELECT' ? window.HTMLSelectElement.prototype : (el.tagName === 'TEXTAREA' ? window.HTMLTextAreaElement.prototype : window.HTMLInputElement.prototype);
		if (el.tagName === 'SELECT') {
			var has = Array.prototype.some.call(el.options, function (o) { return o.value === value; });
			if (!has) { return false; }
		}
		var desc = Object.getOwnPropertyDescriptor(proto, 'value');
		if (desc && desc.set) { desc.set.call(el, value); } else { el.value = value; }
		el.dispatchEvent(new Event('input', { bubbles: true }));
		el.dispatchEvent(new Event('change', { bubbles: true }));
		return true;
	}

	function currentCountry(section, block) {
		var el = field(section, 'country', block);
		return el && el.value ? String(el.value).toUpperCase() : '';
	}

	/**
	 * @param {boolean} clearUnit Empty the apartment field when the new address has none.
	 */
	function fill(section, block, fields, clearUnit) {
		var done = [];
		function set(name, value) {
			if (value === undefined || value === null || value === '') { return; }
			var el = field(section, name, block);
			if (!el) { return; }
			if (name === 'state' && !isShown(el)) { return; }
			if (setNative(el, String(value))) { done.push(name); }
		}
		set('postcode', fields.postcode);
		set('city', fields.city);
		set('state', fields.state);
		set('address_1', fields.address_1);

		var unit = fields.address_2 || '';
		var a2 = field(section, 'address_2', block);
		if (unit && !a2 && block) {
			// Block checkout hides address_2 behind a toggle: open it, then fill.
			var form = (field(section, 'address_1', block) || document).closest('.wc-block-components-address-form') || document;
			var toggle = form.querySelector('.wc-block-components-address-form__address_2-toggle');
			if (toggle) {
				toggle.click();
				window.setTimeout(function () { set('address_2', unit); }, 60);
			}
		} else if (unit) {
			set('address_2', unit);
		} else if (clearUnit && a2 && a2.value) {
			setNative(a2, '');
		}

		if (!block && window.jQuery) {
			window.jQuery(document.body).trigger('update_checkout');
		}
		try {
			document.dispatchEvent(new CustomEvent('pagapress:address_filled', { detail: { section: section, fields: fields, block: block } }));
		} catch (e) { /* noop */ }
		return done;
	}

	/* ------------------------------------------------------------------
	 * Which address the apartment field belongs to
	 * ---------------------------------------------------------------- */

	function norm(s) { return String(s || '').trim().replace(/\s+/g, ' ').toLowerCase(); }

	/**
	 * Does the apartment in the form belong to another address than the one just chosen?
	 * An apartment typed before the street, or while typing this street, is kept.
	 *
	 * @param {Object} owner  Street and postcode in the form when the apartment was entered.
	 * @param {Object} fields Chosen address.
	 * @param {string} query  What the customer typed to find it.
	 */
	function unitIsStale(owner, fields, query) {
		var street = norm(owner.street);
		if (!street) { return false; }
		var pc = norm(owner.postcode).replace(/ /g, '');
		var next = norm(fields.postcode).replace(/ /g, '');
		if (pc && next && pc !== next) { return true; }
		return norm(fields.address_1) !== street && norm(query).indexOf(street) !== 0;
	}

	/* ------------------------------------------------------------------
	 * Providers
	 * ---------------------------------------------------------------- */

	function uuid() {
		if (window.crypto && window.crypto.randomUUID) { return window.crypto.randomUUID(); }
		return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
			var r = Math.random() * 16 | 0;
			return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
		});
	}

	var Photon = {
		attribution: function (el) {
			el.appendChild(document.createTextNode('© '));
			var a = document.createElement('a');
			a.href = 'https://www.openstreetmap.org/copyright';
			a.target = '_blank';
			a.rel = 'noopener noreferrer';
			a.textContent = i18n.osm || 'OpenStreetMap contributors';
			el.appendChild(a);
		},
		search: function (q, country) {
			return K.post('address_search', { q: q, country: country }).then(function (d) { return (d && d.results) || []; });
		},
		resolve: function (item) { return Promise.resolve({ fields: item.fields, number: item.number }); }
	};

	var Google = {
		token: null,
		attribution: function (el) { el.textContent = i18n.google || 'powered by Google'; },
		search: function (q, country) {
			if (!Google.token) { Google.token = uuid(); }
			var body = {
				input: q,
				sessionToken: Google.token,
				languageCode: cfg.lang || 'en',
				includedPrimaryTypes: ['street_address', 'premise', 'subpremise', 'route']
			};
			if (country) { body.includedRegionCodes = [country.toLowerCase()]; }
			return fetch('https://places.googleapis.com/v1/places:autocomplete', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', 'X-Goog-Api-Key': cfg.googleKey },
				body: JSON.stringify(body)
			}).then(function (r) { return r.json(); }).then(function (json) {
				return ((json && json.suggestions) || []).filter(function (s) { return s.placePrediction; }).slice(0, cfg.maxResults || 6).map(function (s, i) {
					var p = s.placePrediction;
					var sf = p.structuredFormat || {};
					return {
						id: 'g' + i,
						placeId: p.placeId,
						main: (sf.mainText && sf.mainText.text) || (p.text && p.text.text) || '',
						secondary: (sf.secondaryText && sf.secondaryText.text) || ''
					};
				});
			});
		},
		resolve: function (item, q, country) {
			var url = 'https://places.googleapis.com/v1/places/' + encodeURIComponent(item.placeId) + '?sessionToken=' + encodeURIComponent(Google.token || '') + '&languageCode=' + encodeURIComponent(cfg.lang || 'en');
			Google.token = null; // A session ends with the details request.
			return fetch(url, { headers: { 'X-Goog-Api-Key': cfg.googleKey, 'X-Goog-FieldMask': 'addressComponents' } })
				.then(function (r) { return r.json(); })
				.then(function (place) {
					return K.post('address_format', { components: JSON.stringify((place && place.addressComponents) || []), q: q, country: country });
				})
				.then(function (d) { return d; });
		}
	};

	var provider = cfg.provider === 'google' && cfg.googleKey ? Google : Photon;

	/* ------------------------------------------------------------------
	 * Combobox
	 * ---------------------------------------------------------------- */

	function Combobox(input, section, block) {
		uid += 1;
		this.input = input;
		this.section = section;
		this.block = block;
		this.items = [];
		this.active = -1;
		this.seq = 0;
		this.id = 'pagapress-addr-' + uid;
		this.unit = { value: '', street: '', postcode: '' };
		this.build();
		this.bind();
		this.trackUnit();
	}

	/** Remember the address in the form whenever the apartment has changed. */
	Combobox.prototype.trackUnit = function () {
		var a2 = field(this.section, 'address_2', this.block);
		var value = a2 ? a2.value : '';
		if (value === this.unit.value) { return; }
		var pc = field(this.section, 'postcode', this.block);
		this.unit = { value: value, street: this.input.value, postcode: pc ? pc.value : '' };
	};

	Combobox.prototype.build = function () {
		var input = this.input;
		this.popup = document.createElement('div');
		this.popup.className = 'pagapress-addr';
		this.popup.hidden = true;
		this.list = document.createElement('ul');
		this.list.className = 'pagapress-addr__list';
		this.list.id = this.id + '-list';
		this.list.setAttribute('role', 'listbox');
		this.list.setAttribute('aria-label', i18n.listLabel || 'Address suggestions');
		this.foot = document.createElement('div');
		this.foot.className = 'pagapress-addr__attribution';
		provider.attribution(this.foot);
		this.popup.appendChild(this.list);
		this.popup.appendChild(this.foot);
		document.body.appendChild(this.popup);

		input.setAttribute('role', 'combobox');
		input.setAttribute('aria-autocomplete', 'list');
		input.setAttribute('aria-expanded', 'false');
		input.setAttribute('aria-controls', this.list.id);
		input.setAttribute('data-pagapress-address', '1');
	};

	Combobox.prototype.bind = function () {
		var self = this;
		var input = this.input;
		var run = K.debounce(function () { self.search(); }, 260);

		input.addEventListener('input', function (e) {
			// The house number was asked for: the hint goes as soon as one more digit is there, or the street is cleared.
			if (self.hint && (input.value === '' || digits(input.value) > self.digits)) { self.dropHint(); }
			// Ignore our own fills and values set programmatically by other scripts.
			if (self.filling || e.isTrusted === false) { return; }
			run();
		});
		// Delegated: the Checkout block adds and removes the apartment field.
		this.onUnit = function (e) {
			if (!self.filling && e.target === field(self.section, 'address_2', self.block)) { self.trackUnit(); }
		};
		document.addEventListener('input', this.onUnit);
		document.addEventListener('change', this.onUnit);
		input.addEventListener('focus', function () { self.trackUnit(); });
		input.addEventListener('keydown', function (e) { self.onKey(e); });
		input.addEventListener('blur', function () { window.setTimeout(function () { self.close(); }, 150); });
		this.list.addEventListener('mousedown', function (e) { e.preventDefault(); }); // keep focus in the input
		this.list.addEventListener('click', function (e) {
			var li = e.target.closest('[role="option"]');
			if (li) { self.choose(parseInt(li.getAttribute('data-index'), 10)); }
		});
		this.reposition = this.position.bind(this);
	};

	Combobox.prototype.country = function () {
		var c = currentCountry(this.section, this.block);
		var allowed = (cfg.allowed && cfg.allowed[this.section]) || [];
		if (c && allowed.length && allowed.indexOf(c) === -1) { return null; }
		return c;
	};

	Combobox.prototype.search = function () {
		var self = this;
		var q = String(this.input.value || '').trim();
		var country = this.country();
		if (document.activeElement !== this.input) { return; }
		if (q.length < (cfg.minChars || 3) || country === null) { this.close(); return; }
		var seq = ++this.seq;
		this.input.setAttribute('aria-busy', 'true');
		provider.search(q, country).then(function (items) {
			if (seq !== self.seq || document.activeElement !== self.input) { return; } // They went on to the next field.
			self.query = q;
			self.render(items || []);
		}).catch(function () {
			if (seq === self.seq) { self.close(); }
		}).then(function () {
			if (seq === self.seq) { self.input.removeAttribute('aria-busy'); }
		});
	};

	Combobox.prototype.render = function (items) {
		var self = this;
		this.items = items;
		this.active = -1;
		this.list.textContent = '';
		this.input.removeAttribute('aria-activedescendant');
		if (!items.length) {
			this.close();
			K.announce(i18n.noResults || '');
			return;
		}
		items.forEach(function (item, i) {
			var li = document.createElement('li');
			li.id = self.id + '-opt-' + i;
			li.className = 'pagapress-addr__option';
			li.setAttribute('role', 'option');
			li.setAttribute('aria-selected', 'false');
			li.setAttribute('data-index', String(i));
			var main = document.createElement('span');
			main.className = 'pagapress-addr__main';
			main.textContent = item.main;
			li.appendChild(main);
			if (item.secondary) {
				var sec = document.createElement('span');
				sec.className = 'pagapress-addr__secondary';
				sec.textContent = ', ' + item.secondary;
				li.appendChild(sec);
			}
			self.list.appendChild(li);
		});
		this.open();
		K.announce(fmt(i18n.results, items.length));
	};

	Combobox.prototype.open = function () {
		this.popup.hidden = false;
		this.input.setAttribute('aria-expanded', 'true');
		this.position();
		window.addEventListener('scroll', this.reposition, true);
		window.addEventListener('resize', this.reposition);
	};

	Combobox.prototype.close = function () {
		if (this.popup.hidden) { return; }
		this.popup.hidden = true;
		this.active = -1;
		this.input.setAttribute('aria-expanded', 'false');
		this.input.removeAttribute('aria-activedescendant');
		window.removeEventListener('scroll', this.reposition, true);
		window.removeEventListener('resize', this.reposition);
	};

	Combobox.prototype.position = function () {
		if (!document.body.contains(this.input)) { this.destroy(); return; }
		var r = this.input.getBoundingClientRect();
		this.popup.style.top = (r.bottom + window.pageYOffset + 2) + 'px';
		var width = Math.max(r.width, 260);
		// Right-to-left shops: the list starts where the field starts, on the right.
		var left = window.getComputedStyle(this.input).direction === 'rtl' ? r.right - width : r.left;
		this.popup.style.left = (left + window.pageXOffset) + 'px';
		this.popup.style.width = width + 'px';
		this.popup.dir = window.getComputedStyle(this.input).direction;
	};

	Combobox.prototype.highlight = function (i) {
		var opts = this.list.children;
		if (!opts.length) { return; }
		if (i < 0) { i = opts.length - 1; }
		if (i >= opts.length) { i = 0; }
		if (this.active > -1 && opts[this.active]) { opts[this.active].setAttribute('aria-selected', 'false'); }
		this.active = i;
		opts[i].setAttribute('aria-selected', 'true');
		this.input.setAttribute('aria-activedescendant', opts[i].id);
		if (opts[i].scrollIntoView) { opts[i].scrollIntoView({ block: 'nearest' }); }
	};

	Combobox.prototype.onKey = function (e) {
		var open = !this.popup.hidden;
		switch (e.key) {
			case 'ArrowDown':
				if (!open) {
					if (this.items.length) { this.open(); if (!e.altKey) { this.highlight(0); } } else { this.search(); }
				} else {
					this.highlight(this.active + 1);
				}
				e.preventDefault();
				break;
			case 'ArrowUp':
				if (open) { this.highlight(this.active - 1); e.preventDefault(); }
				break;
			case 'Enter':
				if (open && this.active > -1) {
					e.preventDefault();
					e.stopPropagation();
					this.choose(this.active);
				}
				break;
			case 'Escape':
				if (open) { e.preventDefault(); e.stopPropagation(); this.close(); }
				break;
			case 'Tab':
				this.close();
				break;
		}
	};

	Combobox.prototype.choose = function (i) {
		var self = this;
		var item = this.items[i];
		if (!item) { return; }
		this.close();
		var q = this.query || this.input.value;
		var country = this.country() || '';
		provider.resolve(item, q, country).then(function (found) {
			var fields = found && found.fields;
			if (!fields) { return; }
			self.dropHint();
			self.filling = true;
			fill(self.section, self.block, fields, unitIsStale(self.unit, fields, q));
			self.filling = false;
			// The apartment now in the form, if any, belongs to this address.
			self.unit.value = null;
			self.trackUnit();
			self.input.focus();
			var said = fmt(i18n.filled, [fields.address_1, fields.postcode, fields.city].filter(Boolean).join(', '));
			if (found.number) {
				self.askNumber(found.number === 'before');
				said += ' ' + (i18n.addNumber || '');
			}
			K.announce(said);
		}).catch(function (err) {
			self.filling = false;
			if (err && err.message) { K.announce(err.message, true); }
		});
	};

	/** A hint under the street field, with the cursor where the number is written. Never stops the order. */
	Combobox.prototype.askNumber = function (before) {
		var input = this.input;
		var host = this.block ? (input.closest('.wc-block-components-text-input') || input) : input;
		this.hint = document.createElement('span');
		this.hint.className = 'pagapress-addr-hint';
		this.hint.id = this.id + '-hint';
		this.hint.textContent = i18n.addNumber || '';
		host.parentNode.insertBefore(this.hint, host.nextSibling);
		this.digits = digits(input.value);
		// The number comes after the street: leave a space, or it sticks to the name ("Via Roma12").
		if (!before && !/\s$/.test(input.value)) { setNative(input, input.value + ' '); }
		var at = before ? 0 : input.value.length;
		if (before && input.value.charAt(0) !== ' ') {
			setNative(input, ' ' + input.value);
		}
		// Linked last: WooCommerce's classic checkout drops aria-describedby on every input event.
		var described = (input.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
		input.setAttribute('aria-describedby', described.concat(this.hint.id).join(' '));
		input.setSelectionRange(at, at);
	};

	Combobox.prototype.dropHint = function () {
		if (!this.hint) { return; }
		var id = this.hint.id;
		var rest = (this.input.getAttribute('aria-describedby') || '').split(/\s+/).filter(function (x) { return x && x !== id; });
		if (rest.length) { this.input.setAttribute('aria-describedby', rest.join(' ')); } else { this.input.removeAttribute('aria-describedby'); }
		if (this.hint.parentNode) { this.hint.parentNode.removeChild(this.hint); }
		this.hint = null;
	};

	Combobox.prototype.destroy = function () {
		this.close();
		this.dropHint();
		document.removeEventListener('input', this.onUnit);
		document.removeEventListener('change', this.onUnit);
		if (this.popup.parentNode) { this.popup.parentNode.removeChild(this.popup); }
	};

	/* ------------------------------------------------------------------
	 * Postcode → city
	 * ---------------------------------------------------------------- */

	var autoCity = {};

	function onPostcode(input, section, block) {
		var city = field(section, 'city', block);
		var country = currentCountry(section, block);
		var pc = String(input.value || '').trim();
		if (!city || !country || pc.length < 3) { return; }
		var key = section + (block ? '-b' : '');
		if (city.value && city.value !== autoCity[key]) { return; } // never overwrite what the customer typed
		K.post('address_postcode', { postcode: pc, country: country }).then(function (d) {
			if (!d || !d.city) { return; }
			var c = field(section, 'city', block);
			if (!c || (c.value && c.value !== autoCity[key])) { return; }
			setNative(c, d.city);
			autoCity[key] = d.city;
			var st = field(section, 'state', block);
			if (d.state && st && !st.value && isShown(st)) { setNative(st, d.state); }
			if (!block && window.jQuery) { window.jQuery(document.body).trigger('update_checkout'); }
			K.announce(fmt(i18n.cityFilled, d.city));
		}).catch(function () { /* silent */ });
	}

	/* ------------------------------------------------------------------
	 * Attach (and re-attach after React re-renders)
	 * ---------------------------------------------------------------- */

	var boxes = [];

	function scan() {
		(cfg.sections || []).forEach(function (section) {
			[false, true].forEach(function (block) {
				var input = field(section, 'address_1', block);
				if (input && !input.getAttribute('data-pagapress-address')) {
					boxes.push(new Combobox(input, section, block));
				}
				if (cfg.postcodeCity) {
					var pc = field(section, 'postcode', block);
					if (pc && !pc.getAttribute('data-pagapress-postcode')) {
						pc.setAttribute('data-pagapress-postcode', '1');
						pc.addEventListener('change', function () { onPostcode(pc, section, block); });
					}
				}
			});
		});
		boxes = boxes.filter(function (b) {
			if (!document.body.contains(b.input)) { b.destroy(); return false; }
			return true;
		});
	}

	K.ready(function () {
		scan();
		if (window.MutationObserver) {
			var pending = false;
			new MutationObserver(function () {
				if (pending) { return; }
				pending = true;
				window.requestAnimationFrame(function () { pending = false; scan(); });
			}).observe(document.body, { childList: true, subtree: true });
		}
	});

	K.addressFill = fill;
})(window, document);
