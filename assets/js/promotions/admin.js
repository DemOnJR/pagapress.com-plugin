/**
 * Paga → Promotions admin: the list and the editor (plain JavaScript, REST pagapress/v1/promotions).
 * Data and every text: window.pagapressPromotions. Products and categories are chosen with WooCommerce's search boxes.
 */
(function (window, document) {
	'use strict';

	var cfg = window.pagapressPromotions || {};
	var t = cfg.i18n || {};
	var $ = window.jQuery;
	var D = window.pagapressDecimal;
	var app = document.getElementById('pagapress-promo-app');
	var notice = document.getElementById('pagapress-promo-notice');
	var overview = document.getElementById('pagapress-promo-overview');
	var addButton = document.getElementById('pagapress-promo-new');
	if (!app) { return; }

	var rows = cfg.rows || [];
	var uid = 0;
	var dirty = false;

	/* Condition type => how to compare and what is typed or chosen. */
	var CONDITIONS = {
		subtotal: { ops: ['gte', 'gt', 'lte', 'lt', 'eq'], input: 'amount' },
		item_count: { ops: ['gte', 'gt', 'lte', 'lt', 'eq'], input: 'number' },
		products: { ops: ['any', 'all', 'none'], input: 'products' },
		categories: { ops: ['any', 'none'], input: 'categories' },
		role: { ops: ['any', 'none'], input: 'roles' },
		logged_in: { ops: ['is'], input: 'bool' },
		first_order: { ops: ['is'], input: 'bool' },
		order_count: { ops: ['gte', 'gt', 'lte', 'lt', 'eq'], input: 'number' },
		total_spent: { ops: ['gte', 'gt', 'lte', 'lt', 'eq'], input: 'amount' },
		country: { ops: ['any', 'none'], input: 'countries' },
		coupon: { ops: ['present', 'absent'], input: 'codes' },
		promo_link: { ops: ['present', 'absent'], input: 'codes', opText: { present: 'with', absent: 'without' } }
	};
	var TYPES = ['product', 'tiers', 'bogo', 'cart', 'shipping', 'gift'];

	/* ---------- helpers ---------- */

	function h(tag, attrs, children) {
		var el = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			var v = attrs[k];
			if (v === null || v === undefined || v === false) { return; }
			if (k === 'text') { el.textContent = v; } else if (k === 'on') {
				Object.keys(v).forEach(function (ev) { el.addEventListener(ev, v[ev]); });
			} else if (k === 'checked' || k === 'selected' || k === 'value') { el[k] = v; } else { el.setAttribute(k, v === true ? '' : v); }
		});
		(Array.isArray(children) ? children : [children]).forEach(function (c) {
			if (c === null || c === undefined || c === false) { return; }
			el.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
		});
		return el;
	}
	function fill(text, value) { return String(text).replace(/%[sd]/, function () { return value; }); }
	function id(p) { uid += 1; return 'kp-' + (p || 'f') + '-' + uid; }
	function say(msg, type) {
		notice.innerHTML = '';
		if (!msg) { return; }
		notice.appendChild(h('div', { 'class': 'notice inline notice-' + (type || 'success') }, h('p', { text: msg })));
	}
	// cfg.rest is "…/wp-json/pagapress/v1/promotions" or, without pretty permalinks, "…?rest_route=/pagapress/v1/promotions":
	// a query string in path must then be joined with "&".
	function endpoint(path) {
		path = path || '';
		var q = path.indexOf('?');
		if (q === -1) { return cfg.rest + path; }
		return cfg.rest + path.slice(0, q) + (cfg.rest.indexOf('?') === -1 ? '?' : '&') + path.slice(q + 1);
	}
	function api(method, path, body) {
		return fetch(endpoint(path), {
			method: method,
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
			body: body ? JSON.stringify(body) : undefined
		}).then(function (r) {
			return r.json().then(function (j) { if (!r.ok) { throw j; } return j; });
		});
	}
	function parseList(s) { return String(s || '').split(/[\s,;]+/).map(function (x) { return x.trim(); }).filter(Boolean); }

	function field(label, control, help) {
		var fid = control.id || id('c');
		control.id = fid;
		var wrap = h('div', { 'class': 'kp-field' }, [h('label', { 'for': fid, text: label }), control]);
		if (help) {
			var hid = fid + '-help';
			control.setAttribute('aria-describedby', hid);
			wrap.appendChild(h('p', { 'class': 'description', id: hid, text: help }));
		}
		return wrap;
	}
	function checkField(label, box, help) {
		box.id = box.id || id('c');
		var wrap = h('div', { 'class': 'kp-field kp-field--check' }, [box, h('label', { 'for': box.id, text: label })]);
		if (help) {
			var hid = box.id + '-help';
			box.setAttribute('aria-describedby', hid);
			wrap.appendChild(h('p', { 'class': 'description', id: hid, text: help }));
		}
		return wrap;
	}
	function select(options, value, attrs) {
		var s = h('select', attrs || {});
		options.forEach(function (o) {
			s.appendChild(h('option', { value: o[0], text: o[1], selected: String(value) === String(o[0]) }));
		});
		return s;
	}
	function input(type, value, attrs) {
		var a = attrs || {};
		a.type = type;
		var el = h('input', a);
		if (type === 'checkbox') { el.checked = !!value; } else { el.value = value === undefined || value === null ? '' : value; }
		return el;
	}
	/** A box for an amount or percentage, and the number in it. */
	function decimal(value, attrs) { return input('text', D.show(value), D.attrs(Object.assign({ 'class': 'small-text pagapress-decimal' }, attrs || {}))); }
	function amount(el) { return D.parse(el.value) || 0; }
	function checks(legend, options, values) {
		var fs = h('fieldset', { 'class': 'kp-checks' }, h('legend', { 'class': 'screen-reader-text', text: legend }));
		options.forEach(function (o) {
			var cid = id('chk');
			fs.appendChild(h('span', { 'class': 'kp-check' }, [
				h('input', { type: 'checkbox', id: cid, value: String(o.id), checked: (values || []).map(String).indexOf(String(o.id)) !== -1 }),
				h('label', { 'for': cid, text: o.name })
			]));
		});
		return fs;
	}
	function checkedValues(fs) {
		return Array.prototype.filter.call(fs.querySelectorAll('input[type=checkbox]'), function (c) { return c.checked; }).map(function (c) { return c.value; });
	}

	/* ---------- search boxes ---------- */

	function chosen(el) {
		return Array.prototype.filter.call(el.options, function (o) { return o.selected && o.value !== ''; }).map(function (o) { return o.value; });
	}

	/**
	 * A WooCommerce search box for products or categories.
	 * @param {string} kind  'products' or 'categories'.
	 * @param {Object} names id => name of what is chosen now.
	 */
	function searchBox(kind, ids, names, multiple, label) {
		var products = kind === 'products';
		var el = h('select', {
			'class': products ? 'wc-product-search' : 'wc-category-search',
			multiple: multiple ? 'multiple' : null,
			style: 'width: 26em; max-width: 100%',
			'data-placeholder': products ? t.searchProducts : t.searchCats,
			'data-allow_clear': 'true',
			'data-action': products ? 'woocommerce_json_search_products_and_variations' : null,
			'data-return_id': products ? null : 'id',
			'data-minimum_input_length': products ? null : '1',
			'aria-label': label
		});
		if (!multiple) { el.appendChild(h('option', { value: '' })); }
		(ids || []).forEach(function (x) {
			if (!Number(x)) { return; }
			el.appendChild(h('option', { value: String(x), text: (names || {})[x] || ('#' + x), selected: true }));
		});
		return el;
	}

	function picker(kind, label, ids, names, help) {
		var el = searchBox(kind, ids, names, true, label);
		var wrap = field(label, el, help);
		wrap.getValue = function () { return chosen(el).map(Number); };
		return wrap;
	}

	function countryBox(values, label) {
		var el = h('select', { 'class': 'wc-enhanced-select', multiple: 'multiple', style: 'width: 26em; max-width: 100%', 'data-placeholder': t.searchCountries, 'aria-label': label });
		(cfg.countries || []).forEach(function (c) {
			el.appendChild(h('option', { value: c.id, text: c.name, selected: (values || []).indexOf(c.id) !== -1 }));
		});
		return el;
	}

	// Called after search boxes are in the page: turns the plain selects into search boxes.
	function dress() {
		if ($) { $(document.body).trigger('wc-enhanced-select-init'); }
	}

	/* ---------- list ---------- */

	function overviewShown(on) {
		if (overview) { overview.hidden = !on; }
		if (addButton) { addButton.hidden = !on; }
	}

	function renderList() {
		dirty = false;
		overviewShown(true);
		app.innerHTML = '';
		if (cfg.error) {
			app.appendChild(h('div', { 'class': 'notice notice-warning inline' }, h('p', { text: fill(t.skipped, cfg.error.message) })));
		}
		if (!rows.length) {
			app.appendChild(h('div', { 'class': 'kp-empty' }, [
				h('p', { text: t.empty }),
				h('button', { type: 'button', 'class': 'button button-primary', text: t.addEmpty, on: { click: function () { edit(null); } } })
			]));
			app.appendChild(gallery(function () { return true; }));
			return;
		}
		var table = h('table', { 'class': 'widefat striped kp-table' });
		var head = h('tr');
		[t.colName, t.colKind, t.colStatus, t.colWhen, t.colOrders, t.colDiscount, t.colTotals].forEach(function (c) {
			head.appendChild(h('th', { scope: 'col', text: c }));
		});
		head.appendChild(h('th', { scope: 'col' }, h('span', { 'class': 'screen-reader-text', text: t.colActions })));
		table.appendChild(h('thead', {}, head));
		var body = h('tbody');
		rows.forEach(function (row) {
			var r = row.rule;
			var shown = r.label || r.name;
			var pill = row.problem && row.state === 'active' ? ['warn', t.broken] : [row.state, t.states[row.state] || row.state];
			var cell = function (label, children) { return h('td', { 'data-label': label }, children); };
			var tr = h('tr');
			tr.appendChild(h('td', { 'class': 'kp-table__name' }, [
				h('strong', {}, h('a', { href: '#', text: shown, on: { click: function (e) { e.preventDefault(); edit(r, row.names); } } })),
				r.name && r.name !== shown ? h('div', { 'class': 'description', text: fill(t.shopName, r.name) }) : null
			]));
			tr.appendChild(cell(t.colKind, t.kinds[r.type] || r.type));
			tr.appendChild(cell(t.colStatus, [
				h('span', { 'class': 'kp-pill kp-pill--' + pill[0], text: pill[1] }),
				row.problem ? h('div', { 'class': 'description', text: row.problem }) : null,
				row.used ? h('div', { 'class': 'description', text: row.used }) : null
			]));
			tr.appendChild(cell(t.colWhen, row.when || ''));
			tr.appendChild(cell(t.colOrders, String(row.stats.orders)));
			tr.appendChild(cell(t.colDiscount, row.money.discount));
			tr.appendChild(cell(t.colTotals, row.money.revenue));
			tr.appendChild(h('td', { 'class': 'kp-actions' }, [
				h('button', { type: 'button', 'class': 'button button-small', text: t.edit, 'aria-label': fill(t.editNamed, shown), on: { click: function () { edit(r, row.names); } } }),
				h('button', { type: 'button', 'class': 'button button-small', text: r.status === 'paused' ? t.resume : t.pause, on: { click: function () {
					var next = JSON.parse(JSON.stringify(r));
					next.status = r.status === 'paused' ? 'active' : 'paused';
					this.disabled = true;
					save(next).catch(function () { renderList(); });
				} } }),
				h('button', { type: 'button', 'class': 'button button-small button-link-delete', text: t.del, 'aria-label': fill(t.delNamed, shown), on: { click: function () { remove(r); } } })
			]));
			body.appendChild(tr);
		});
		table.appendChild(body);
		app.appendChild(table);
		app.appendChild(h('p', { 'class': 'description', text: t.figures }));
	}

	function save(rule) {
		return api('POST', '?days=' + (cfg.days || 30), rule).then(function (res) {
			rows = res.rows || rows;
			renderList();
			say(t.saved);
			window.scrollTo(0, 0);
			return res;
		}).catch(function (err) {
			say((err && err.message) || t.error, 'error');
			throw err;
		});
	}

	function remove(rule) {
		if (!window.confirm(t.confirm)) { return; }
		api('DELETE', '/' + rule.id + '?days=' + (cfg.days || 30)).then(function (res) {
			rows = res.rows || [];
			renderList();
			say(t.deleted);
		}).catch(function (err) { say((err && err.message) || t.error, 'error'); });
	}

	/* ---------- examples ---------- */

	/**
	 * Cards for the ready-made promotions. Picking one opens the editor filled in; nothing is saved until "Save".
	 * @param {function():boolean} mayReplace Asked before the editor is replaced (false cancels).
	 */
	function gallery(mayReplace) {
		var keys = Object.keys(cfg.templates || {});
		var box = h('section', { 'class': 'kp-gallery', 'aria-label': t.gallery }, [
			h('h3', { text: t.gallery }),
			h('p', { 'class': 'description', text: fill(t.galleryHelp, cfg.currency) })
		]);
		var list = h('ul', { 'class': 'kp-gallery__list' });
		keys.forEach(function (key) {
			var tpl = cfg.templates[key];
			list.appendChild(h('li', { 'class': 'kp-gallery__item' }, [
				h('strong', { text: tpl.label }),
				h('span', { 'class': 'description', text: tpl.hint }),
				h('button', { type: 'button', 'class': 'button', text: t.use, 'aria-label': fill(t.useNamed, tpl.label), on: { click: function () {
					if (mayReplace()) { edit(tpl.rule); }
				} } })
			]));
		});
		box.appendChild(list);
		box.hidden = !keys.length;
		return box;
	}

	/* ---------- editor ---------- */

	function blank() {
		return {
			id: 0, name: '', label: '', status: 'active', type: 'cart', priority: 10, stack: 'stackable', with_individual_use: false, max_discount: 0, limits: { total: 0, customer: 0 },
			targets: { products: [], categories: [], exclude_products: [], exclude_categories: [], exclude_sale: false, exclude_subscriptions: true },
			conditions: [], schedule: { start: '', end: '', days: [], from: '', to: '' },
			discount: { type: 'percent', value: 10 },
			tiers: { mode: 'bulk', count: 'line', tiers: [{ min: 3, type: 'percent', value: 10 }] },
			bogo: { buy_qty: 1, get_qty: 1, get: 'same', get_products: [], get_categories: [], discount_type: 'free', value: 100, max_apps: 0 },
			shipping: { type: 'free', value: 100, methods: [] },
			gift: { product_id: 0, qty: 1 },
			display: { badge: '', countdown: false, table: false }
		};
	}

	function section(title, children, cls) {
		return h('fieldset', { 'class': 'kp-section ' + (cls || '') }, [h('legend', { text: title })].concat(children));
	}
	function fold(title, children, open) {
		return h('details', { 'class': 'kp-fold', open: open ? true : null }, [h('summary', { text: title })].concat(children));
	}

	function conditionRow(c, names, onRemove) {
		var def = CONDITIONS[c.type] || CONDITIONS.subtotal;
		var row = h('div', { 'class': 'kp-cond' });
		var type = select(Object.keys(CONDITIONS).map(function (k) { return [k, t.conditions[k]]; }), c.type, { 'aria-label': t.condition });
		var valueBox = h('span', { 'class': 'kp-cond__value' });
		var getValue;
		function opSelect(typeName, value) {
			var d = CONDITIONS[typeName];
			return select(d.ops.map(function (o) { return [o, t.ops[(d.opText || {})[o] || o]]; }), value, { 'aria-label': t.compare });
		}
		var op = opSelect(c.type, c.op);
		function drawValue(typeName, v) {
			var d = CONDITIONS[typeName];
			var el;
			valueBox.innerHTML = '';
			if (d.input === 'bool') {
				el = select([['1', t.yes], ['0', t.no]], v === false || v === 0 || v === '0' ? '0' : '1', { 'aria-label': t.condValue });
				valueBox.appendChild(el);
				getValue = function () { return el.value === '1'; };
			} else if (d.input === 'roles') {
				el = checks(t.condValue, cfg.roles, v);
				valueBox.appendChild(el);
				getValue = function () { return checkedValues(el); };
			} else if (d.input === 'products' || d.input === 'categories') {
				el = searchBox(d.input, v, (names || {})[d.input], true, t.condValue);
				valueBox.appendChild(el);
				getValue = function () { return chosen(el).map(Number); };
				dress();
			} else if (d.input === 'countries') {
				el = countryBox(v, t.condValue);
				valueBox.appendChild(el);
				getValue = function () { return chosen(el); };
				dress();
			} else if (d.input === 'amount') {
				el = decimal(v, { 'aria-label': t.condValue });
				valueBox.appendChild(el);
				getValue = function () { return amount(el); };
			} else if (d.input === 'number') {
				el = input('number', v === undefined ? '' : v, { 'aria-label': t.condValue, step: '1', min: '0', 'class': 'small-text' });
				valueBox.appendChild(el);
				getValue = function () { return Number(el.value || 0); };
			} else {
				var hint = typeName === 'coupon' ? t.codesAny : t.codes;
				el = input('text', Array.isArray(v) ? v.join(', ') : (v === undefined ? '' : v), { 'aria-label': hint, placeholder: hint });
				valueBox.appendChild(el);
				getValue = function () { return parseList(el.value); };
			}
		}
		drawValue(c.type, c.value);
		type.addEventListener('change', function () {
			var next = opSelect(type.value);
			row.replaceChild(next, op);
			op = next;
			drawValue(type.value, undefined);
		});
		row.appendChild(type);
		row.appendChild(op);
		row.appendChild(valueBox);
		row.appendChild(h('button', { type: 'button', 'class': 'button-link button-link-delete', text: t.remove, on: { click: function () { dirty = true; onRemove(); } } }));
		row.getValue = function () { return { type: type.value, op: op.value, value: getValue() }; };
		// Products, categories, roles, countries and link codes mean nothing when empty: the server would drop them.
		row.isEmpty = function () {
			var d = CONDITIONS[type.value];
			var v = getValue();
			return ['products', 'categories', 'roles', 'countries'].indexOf(d.input) !== -1 ? !v.length : type.value === 'promo_link' && !v.length;
		};
		return row;
	}

	function conditionsBuilder(groups, names) {
		var box = h('div', { 'class': 'kp-conds' });
		var list = [];
		var empty = h('p', { 'class': 'kp-conds__everyone', text: t.everyone });
		var addBtn = h('button', { type: 'button', 'class': 'button', on: { click: function () { dirty = true; addGroup([]); } } });
		function relabel() {
			list.forEach(function (gr, i) { gr.el.querySelector('.kp-group__or').hidden = i === 0; });
			empty.hidden = list.length > 0;
			addBtn.textContent = list.length ? t.addOr : t.addCondition;
		}
		function addGroup(conds) {
			var g = h('div', { 'class': 'kp-group' });
			var inner = h('div', { 'class': 'kp-group__rows' });
			var group = { el: g, rows: [] };
			function addRow(c) {
				var r = conditionRow(c, names, function () {
					inner.removeChild(r);
					group.rows.splice(group.rows.indexOf(r), 1);
					if (!group.rows.length) { box.removeChild(g); list.splice(list.indexOf(group), 1); relabel(); }
				});
				group.rows.push(r);
				inner.appendChild(r);
				dress();
			}
			g.appendChild(h('p', { 'class': 'kp-group__or', text: t.or }));
			g.appendChild(inner);
			g.appendChild(h('button', { type: 'button', 'class': 'button button-small', text: t.addAnd, on: { click: function () { dirty = true; addRow({ type: 'subtotal', op: 'gte', value: 0 }); } } }));
			list.push(group);
			box.insertBefore(g, addBtn);
			(conds.length ? conds : [{ type: 'subtotal', op: 'gte', value: 50 }]).forEach(addRow);
			relabel();
		}
		box.appendChild(empty);
		box.appendChild(addBtn);
		(groups || []).forEach(addGroup);
		relabel();
		box.getValue = function () { return list.map(function (gr) { return gr.rows.map(function (r) { return r.getValue(); }); }); };
		box.hasEmpty = function () { return list.some(function (gr) { return gr.rows.some(function (r) { return r.isEmpty(); }); }); };
		return box;
	}

	function tiersEditor(tiers) {
		var box = h('div', { 'class': 'kp-tiers' });
		var mode = select([['bulk', t.modeBulk], ['tiered', t.modeTiered]], tiers.mode);
		var count = select([['line', t.countLine], ['product', t.countProduct], ['set', t.countSet]], tiers.count);
		var tbody = h('tbody');
		function addTier(x) {
			var tr = h('tr');
			var min = input('number', x.min, { min: '1', step: '1', 'class': 'small-text', 'aria-label': t.fromQty });
			var type = select([['percent', t.percentOff], ['fixed', t.amountEach], ['price', t.unitPrice]], x.type, { 'aria-label': t.adjust });
			var val = decimal(x.value, { 'aria-label': t.amount });
			tr.appendChild(h('td', {}, min));
			tr.appendChild(h('td', {}, type));
			tr.appendChild(h('td', {}, val));
			tr.appendChild(h('td', {}, h('button', { type: 'button', 'class': 'button-link button-link-delete', text: t.remove, on: { click: function () { dirty = true; tbody.removeChild(tr); } } })));
			tr.getValue = function () { return { min: Number(min.value || 1), type: type.value, value: amount(val) }; };
			tbody.appendChild(tr);
		}
		(tiers.tiers || []).forEach(addTier);
		box.appendChild(h('table', { 'class': 'widefat kp-tier-table' }, [h('thead', {}, h('tr', {}, [h('th', { scope: 'col', text: t.fromQty }), h('th', { scope: 'col', text: t.adjust }), h('th', { scope: 'col', text: t.amount }), h('td', {})])), tbody]));
		box.appendChild(h('button', { type: 'button', 'class': 'button button-small', text: t.addTier, on: { click: function () { dirty = true; addTier({ min: 1, type: 'percent', value: 5 }); } } }));
		box.appendChild(field(t.mode, mode));
		box.appendChild(field(t.count, count));
		box.getValue = function () {
			return { mode: mode.value, count: count.value, tiers: Array.prototype.map.call(tbody.children, function (tr) { return tr.getValue(); }) };
		};
		return box;
	}

	function back() {
		if (dirty && !window.confirm(t.discard)) { return; }
		say('');
		renderList();
		if (addButton) { addButton.focus(); }
	}

	/**
	 * @param {Object|null} rule  The promotion, or null for a new one.
	 * @param {Object}      names Names of the products and categories it uses.
	 */
	function edit(rule, names) {
		var r = JSON.parse(JSON.stringify(rule || blank()));
		var b = blank();
		Object.keys(b).forEach(function (k) { if (r[k] === undefined) { r[k] = b[k]; } });
		names = names || {};
		dirty = false;
		overviewShown(false);
		app.innerHTML = '';
		say('');
		var shownName = r.label || r.name;
		var form = h('form', { 'class': 'kp-form', novalidate: true });
		app.appendChild(h('p', { 'class': 'kp-back' }, h('button', { type: 'button', 'class': 'button-link kp-back__link', text: t.back, on: { click: back } })));
		var title = h('h2', { tabindex: '-1', text: r.id ? fill(t.editTitle, shownName) : t.newTitle });
		app.appendChild(title);

		var label = input('text', shownName, { 'class': 'regular-text', required: true, maxlength: '120' });
		var internal = input('text', r.name !== shownName ? r.name : '', { 'class': 'regular-text', maxlength: '120' });
		var status = select([['active', t.on], ['paused', t.off]], r.status);
		var type = select(TYPES.map(function (k) { return [k, t.kinds[k]]; }), r.type);
		var priority = input('number', r.priority, { step: '1', 'class': 'small-text' });
		var stack = select([['stackable', t.stackable], ['exclusive_phase', t.exclusivePhase], ['exclusive_all', t.exclusiveAll]], r.stack);
		var maxd = decimal(r.max_discount || '', { style: 'width: 9em', placeholder: t.noLimit });
		var indiv = input('checkbox', r.with_individual_use);

		if (!r.id) {
			app.appendChild(gallery(function () { return !dirty || window.confirm(t.replace); }));
		}

		form.appendChild(section(t.secWhat, [field(t.label, label, t.labelHelp), field(t.kind, type), field(t.status, status)]));

		// What kind of discount.
		var discType = select([['percent', t.percentOff], ['fixed', t.amountOff], ['price', t.fixedPrice]], r.discount.type);
		var discVal = decimal(r.discount.value);
		var discBox = section(t.secDiscount, [field(t.discountType, discType), field(t.value, discVal, t.discountHelp)], 'kp-type kp-type--product kp-type--cart');
		var tiers = tiersEditor(r.tiers);
		var tierBox = section(t.secTiers, [tiers], 'kp-type kp-type--tiers');
		var bBuy = input('number', r.bogo.buy_qty, { min: '1', step: '1', 'class': 'small-text' });
		var bGet = input('number', r.bogo.get_qty, { min: '1', step: '1', 'class': 'small-text' });
		var bWhat = select([['same', t.same], ['products', t.other]], r.bogo.get);
		var bProducts = picker('products', t.getProducts, r.bogo.get_products, names.products);
		var bCats = picker('categories', t.getCats, r.bogo.get_categories, names.categories);
		var bOther = h('p', { 'class': 'description', text: t.otherHelp });
		var bType = select([['free', t.free], ['percent', t.percentOff], ['fixed', t.amountEach]], r.bogo.discount_type);
		var bVal = decimal(r.bogo.value);
		var bValField = field(t.value, bVal);
		var bMax = input('number', r.bogo.max_apps, { min: '0', step: '1', 'class': 'small-text' });
		var bogoBox = section(t.secBogo, [
			field(t.buyQty, bBuy), field(t.getQty, bGet), field(t.getFrom, bWhat), bOther, bProducts, bCats,
			field(t.reward, bType), bValField, field(t.maxApps, bMax, t.maxAppsHelp)
		], 'kp-type kp-type--bogo');
		var sType = select([['free', t.shipFree], ['percent', t.shipPercent]], r.shipping.type);
		var sVal = decimal(r.shipping.value);
		var sValField = field(t.percentage, sVal);
		var sMethods = checks(t.methods, cfg.methods || [], r.shipping.methods);
		var shipBox = section(t.secShipping, [field(t.shipKind, sType), sValField, h('div', { 'class': 'kp-field' }, [h('span', { 'class': 'kp-label', text: t.methods }), sMethods])], 'kp-type kp-type--shipping');
		var gProduct = searchBox('products', [r.gift.product_id], names.products, false, t.gift);
		gProduct.setAttribute('data-exclude_type', 'variable');
		var gQty = input('number', r.gift.qty, { min: '1', max: '99', step: '1', 'class': 'small-text' });
		var giftBox = section(t.secGift, [field(t.gift, gProduct, t.giftHelp), field(t.giftQty, gQty)], 'kp-type kp-type--gift');
		[discBox, tierBox, bogoBox, shipBox, giftBox].forEach(function (s) { form.appendChild(s); });

		// On which products.
		var tProducts = picker('products', t.onlyProducts, r.targets.products, names.products, t.onlyHelp);
		var tCats = picker('categories', t.onlyCats, r.targets.categories, names.categories, t.catsHelp);
		var tExP = picker('products', t.exProducts, r.targets.exclude_products, names.products);
		var tExC = picker('categories', t.exCats, r.targets.exclude_categories, names.categories);
		var tSale = input('checkbox', r.targets.exclude_sale);
		var leftOut = r.targets.exclude_products.length || r.targets.exclude_categories.length || r.targets.exclude_sale;
		var targetBox = section(t.secProducts, [tProducts, tCats, fold(t.leaveOut, [tExP, tExC, checkField(t.exSale, tSale)], leftOut)], 'kp-targets');
		form.appendChild(targetBox);

		// When.
		var sStart = input('datetime-local', (r.schedule.start || '').replace(' ', 'T'));
		var sEnd = input('datetime-local', (r.schedule.end || '').replace(' ', 'T'));
		var sDays = checks(t.days, (cfg.weekdays || []).map(function (d, i) { return { id: i + 1, name: d }; }), r.schedule.days);
		var sFrom = input('time', r.schedule.from);
		var sTo = input('time', r.schedule.to);
		form.appendChild(section(t.secWhen, [
			h('p', { 'class': 'description', text: fill(t.whenHelp, cfg.timezone) }),
			h('div', { 'class': 'kp-row' }, [field(t.starts, sStart), field(t.ends, sEnd)]),
			h('div', { 'class': 'kp-field' }, [h('span', { 'class': 'kp-label', text: t.days }), sDays]),
			h('div', { 'class': 'kp-row' }, [field(t.from, sFrom), field(t.until, sTo)]),
			h('p', { 'class': 'description', text: t.overnight })
		]));

		// For whom.
		var conds = conditionsBuilder(r.conditions, names);
		form.appendChild(section(t.secWho, [h('p', { 'class': 'description', text: t.whoHelp }), conds]));

		// How often.
		var lTotal = input('number', r.limits.total || '', { min: '0', step: '1', 'class': 'small-text', placeholder: '∞' });
		var lCustomer = input('number', r.limits.customer || '', { min: '0', step: '1', 'class': 'small-text', placeholder: '∞' });
		form.appendChild(section(t.secLimits, [
			h('p', { 'class': 'description', text: t.limitHelp }),
			h('div', { 'class': 'kp-row' }, [field(t.limitTotal, lTotal), field(t.limitCustomer, lCustomer)])
		]));

		// How it looks.
		var dBadge = input('text', r.display.badge, { 'class': 'regular-text', maxlength: '40', placeholder: t.badgePlaceholder });
		var dCount = input('checkbox', r.display.countdown);
		var dTable = input('checkbox', r.display.table);
		var badgeField = field(t.badge, dBadge, t.badgeHelp);
		var tableField = checkField(t.table, dTable);
		var looks = section(t.secLooks, [badgeField, checkField(t.countdown, dCount), tableField], 'kp-display');
		form.appendChild(looks);

		// The rest.
		var tSubs = input('checkbox', r.targets.exclude_subscriptions);
		var subsField = checkField(t.exSubs, tSubs);
		form.appendChild(fold(t.more, [
			field(t.internal, internal, t.internalHelp),
			field(t.priority, priority, t.priorityHelp),
			field(t.stack, stack, t.stackHelp),
			field(fill(t.maxDiscount, cfg.currency), maxd),
			checkField(t.individual, indiv, t.individualHelp),
			subsField,
			r.id ? h('p', { 'class': 'description', text: fill(t.number, r.id) }) : null
		]));

		var codeHint = h('p', { 'class': 'description kp-link-hint' });
		form.appendChild(codeHint);

		function sync() {
			var kind = type.value;
			Array.prototype.forEach.call(form.querySelectorAll('.kp-type'), function (s) { s.hidden = !s.classList.contains('kp-type--' + kind); });
			targetBox.hidden = subsField.hidden = kind === 'shipping' || kind === 'gift';
			var price = discType.querySelector('option[value=price]');
			price.hidden = price.disabled = kind === 'cart';
			if (kind === 'cart' && discType.value === 'price') { discType.value = 'fixed'; }
			bOther.hidden = bProducts.hidden = bCats.hidden = bWhat.value !== 'products';
			bValField.hidden = bType.value === 'free';
			sValField.hidden = sType.value === 'free';
			// Only kinds that change what is shown on a product have a label there; the table belongs to quantities.
			looks.hidden = ['product', 'tiers', 'bogo'].indexOf(kind) === -1;
			tableField.hidden = kind !== 'tiers';
			var codes = [];
			conds.getValue().forEach(function (g) { g.forEach(function (c) { if (c.type === 'promo_link' && c.op === 'present') { codes = codes.concat(c.value); } }); });
			codeHint.textContent = codes.length ? fill(t.link, cfg.linkBase + '?pagapress_promo=' + String(codes[0]).toUpperCase() + (cfg.pretty ? '  ·  ' + cfg.pretty + String(codes[0]).toUpperCase() + '/' : '')) : '';
		}
		function changed() { dirty = true; sync(); }
		form.addEventListener('input', changed);
		form.addEventListener('change', changed);
		// The search boxes announce their changes through jQuery only.
		if ($) { $(form).on('change', 'select.enhanced', changed); }
		sync();

		var errBox = h('div', { 'class': 'kp-errors', role: 'alert' });
		form.appendChild(errBox);
		var submit = h('button', { type: 'submit', 'class': 'button button-primary', text: r.id ? t.update : t.create });
		form.appendChild(h('p', { 'class': 'submit' }, [submit, ' ', h('button', { type: 'button', 'class': 'button', text: t.cancel, on: { click: back } })]));

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			errBox.textContent = '';
			say('');
			var seen = label.value.trim();
			var own = internal.value.trim();
			var out = {
				// A promotion saved without a shopper's name keeps it that way while the name is left as it was.
				id: r.id, name: own || seen, label: r.id && !r.label && seen === r.name ? '' : seen, status: status.value, type: type.value,
				priority: Number(priority.value || 0), stack: stack.value, max_discount: amount(maxd), limits: { total: Number(lTotal.value || 0), customer: Number(lCustomer.value || 0) }, with_individual_use: indiv.checked,
				targets: { products: tProducts.getValue(), categories: tCats.getValue(), exclude_products: tExP.getValue(), exclude_categories: tExC.getValue(), exclude_sale: tSale.checked, exclude_subscriptions: tSubs.checked },
				conditions: conds.getValue(),
				schedule: { start: sStart.value.replace('T', ' '), end: sEnd.value.replace('T', ' '), days: checkedValues(sDays).map(Number), from: sFrom.value, to: sTo.value },
				discount: { type: discType.value, value: amount(discVal) },
				tiers: tiers.getValue(),
				bogo: { buy_qty: Number(bBuy.value || 1), get_qty: Number(bGet.value || 1), get: bWhat.value, get_products: bProducts.getValue(), get_categories: bCats.getValue(), discount_type: bType.value, value: amount(bVal), max_apps: Number(bMax.value || 0) },
				shipping: { type: sType.value, value: amount(sVal), methods: checkedValues(sMethods) },
				gift: { product_id: Number(chosen(gProduct)[0] || 0), qty: Number(gQty.value || 1) },
				display: { badge: dBadge.value.trim(), countdown: dCount.checked, table: dTable.checked }
			};
			if (!seen) { errBox.textContent = t.needName; label.focus(); return; }
			if (conds.hasEmpty()) { errBox.textContent = t.needValue; return; }
			var wrong = D.wrong(form);
			if (wrong) { errBox.textContent = wrong.title; wrong.focus(); return; }
			submit.disabled = true;
			save(out).catch(function (err) {
				say('');
				errBox.textContent = (err && err.message) || t.error;
				submit.disabled = false;
			});
		});

		app.appendChild(form);
		dress();
		window.scrollTo(0, 0);
		title.focus({ preventScroll: true });
	}

	if (addButton) { addButton.addEventListener('click', function () { edit(null); }); }
	renderList();
	// "Add a promotion" from the status line elsewhere.
	if (window.location.hash === '#new') {
		if (window.history.replaceState) { window.history.replaceState(null, '', window.location.pathname + window.location.search); }
		// After WooCommerce's search boxes are ready.
		if ($) { $(function () { edit(null); }); } else { edit(null); }
	}
})(window, document);
