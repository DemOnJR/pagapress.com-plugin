/**
 * PagaPress → Promotions admin: rule list + editor (vanilla JS, REST pagapress/v1/promotions).
 * Data: window.pagapressPromotions (rows, categories, roles, methods, currency, timezone, i18n).
 */
(function (window, document) {
	'use strict';

	var cfg = window.pagapressPromotions || {};
	var app = document.getElementById('pagapress-promo-app');
	var notice = document.getElementById('pagapress-promo-notice');
	if (!app) { return; }

	var rows = cfg.rows || [];
	var uid = 0;

	var TYPES = {
		product: ['Item price (sale, role pricing)', 'item'],
		tiers: ['Quantity tiers / bulk pricing', 'tiers'],
		bogo: ['Buy X get Y', 'bogo'],
		cart: ['Cart discount', 'cart'],
		shipping: ['Free / discounted shipping', 'shipping'],
		gift: ['Free gift', 'gift']
	};
	var PHASE_LABEL = { item: '1 · Item price', tiers: '2 · Quantity tiers', bogo: '3 · Buy X get Y', cart: '4 · Cart', shipping: '5 · Shipping', gift: '6 · Gifts' };
	var STACK = { stackable: 'Stackable', exclusive_phase: 'Exclusive in its phase', exclusive_all: 'Exclusive (skip all other discounts)' };
	var STATE = { active: 'Active', paused: 'Paused', scheduled: 'Scheduled', expired: 'Expired', waiting: 'Outside its days/hours' };
	var CONDITIONS = {
		subtotal: { label: 'Cart subtotal', ops: { gte: '≥', gt: '>', lte: '≤', lt: '<', eq: '=' }, input: 'number' },
		item_count: { label: 'Number of items', ops: { gte: '≥', gt: '>', lte: '≤', lt: '<', eq: '=' }, input: 'number' },
		products: { label: 'Cart contains products', ops: { any: 'any of', all: 'all of', none: 'none of' }, input: 'products' },
		categories: { label: 'Cart contains categories', ops: { any: 'any of', none: 'none of' }, input: 'categories' },
		role: { label: 'Customer role', ops: { any: 'is one of', none: 'is none of' }, input: 'roles' },
		logged_in: { label: 'Logged in', ops: { is: 'is' }, input: 'bool' },
		first_order: { label: 'First order', ops: { is: 'is' }, input: 'bool' },
		order_count: { label: 'Previous orders', ops: { gte: '≥', gt: '>', lte: '≤', lt: '<', eq: '=' }, input: 'number' },
		total_spent: { label: 'Total spent', ops: { gte: '≥', gt: '>', lte: '≤', lt: '<', eq: '=' }, input: 'number' },
		country: { label: 'Billing country', ops: { any: 'is one of', none: 'is none of' }, input: 'text', hint: 'ISO codes, e.g. DE, AT' },
		coupon: { label: 'Coupon', ops: { present: 'is applied', absent: 'is not applied' }, input: 'text', hint: 'Codes (empty = any coupon)' },
		promo_link: { label: 'Arrived via promo link', ops: { present: 'with code', absent: 'without code' }, input: 'text', hint: 'Code(s), e.g. SUMMER' }
	};
	var DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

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
	function id(p) { uid += 1; return 'kp-' + (p || 'f') + '-' + uid; }
	function money(n) { return cfg.currency + Number(n || 0).toFixed(2); }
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
	function csv(v) { return (Array.isArray(v) ? v : []).join(', '); }
	function parseIds(s) { return String(s || '').split(/[\s,;]+/).map(function (x) { return parseInt(x, 10); }).filter(function (x) { return x > 0; }); }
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
	function select(options, value, attrs) {
		var s = h('select', attrs || {});
		Object.keys(options).forEach(function (k) {
			s.appendChild(h('option', { value: k, text: Array.isArray(options[k]) ? options[k][0] : options[k], selected: String(value) === String(k) }));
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
	function checks(name, options, values) {
		var fs = h('fieldset', { 'class': 'kp-checks' }, h('legend', { 'class': 'screen-reader-text', text: name }));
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

	/** Product IDs input with a search helper. */
	function productPicker(label, ids, help) {
		var text = input('text', csv(ids), { 'class': 'regular-text', placeholder: 'Product IDs, comma separated' });
		var search = input('search', '', { 'class': 'regular-text', placeholder: 'Search products…', 'aria-label': 'Search products for ' + label });
		var results = h('div', { 'class': 'kp-results', 'aria-live': 'polite' });
		var t = null;
		search.addEventListener('input', function () {
			window.clearTimeout(t);
			var q = search.value.trim();
			if (q.length < 2) { results.innerHTML = ''; return; }
			t = window.setTimeout(function () {
				api('GET', '/search?q=' + encodeURIComponent(q)).then(function (list) {
					results.innerHTML = '';
					(list || []).forEach(function (p) {
						results.appendChild(h('button', {
							type: 'button', 'class': 'button button-small', text: '+ ' + p.name + ' (#' + p.id + ')',
							on: { click: function () { var cur = parseIds(text.value); if (cur.indexOf(p.id) === -1) { cur.push(p.id); } text.value = cur.join(', '); } }
						}));
					});
					if (!list || !list.length) { results.appendChild(h('span', { 'class': 'description', text: 'No products found.' })); }
				}).catch(function () {});
			}, 300);
		});
		var wrap = field(label, text, help);
		wrap.appendChild(search);
		wrap.appendChild(results);
		wrap.getValue = function () { return parseIds(text.value); };
		return wrap;
	}

	function catPicker(label, values) {
		var fs = checks(label, cfg.categories || [], values);
		var wrap = h('div', { 'class': 'kp-field' }, [h('span', { 'class': 'kp-label', text: label }), fs]);
		wrap.getValue = function () { return checkedValues(fs).map(Number); };
		return wrap;
	}

	/* ---------- list ---------- */

	function scheduleText(s) {
		var parts = [];
		if (s.start) { parts.push('from ' + s.start); }
		if (s.end) { parts.push('until ' + s.end); }
		if (s.days && s.days.length) { parts.push(s.days.map(function (d) { return DAYS[d - 1]; }).join(' ')); }
		if (s.from || s.to) { parts.push((s.from || '00:00') + '–' + (s.to || '24:00')); }
		return parts.length ? parts.join(', ') : 'Always';
	}

	function renderList() {
		app.innerHTML = '';
		if (cfg.error) {
			app.appendChild(h('div', { 'class': 'notice notice-warning inline' }, h('p', { text: 'Safety valve: ' + cfg.error.message })));
		}
		if (!rows.length) {
			app.appendChild(h('div', { 'class': 'kp-empty' }, [
				h('p', { text: 'No promotions yet. Create your first automatic discount: no code needed for your customers.' }),
				h('button', { type: 'button', 'class': 'button button-primary', text: 'Add an empty promotion', on: { click: function () { edit(null); } } })
			]));
			app.appendChild(gallery(function () { return true; }));
			return;
		}
		var table = h('table', { 'class': 'widefat striped kp-table' });
		var head = h('tr');
		// "Order totals" is the full value of orders that used the promotion, not money the promotion added:
		// it is labelled so it is never read as (or compared with) the added revenue of bumps and offers.
		var TIPS = { 'Order totals': 'Total value of the orders that used this promotion in the range. This is not extra revenue caused by the discount.' };
		['Promotion', 'Type / phase', 'Status', 'Schedule', 'Priority', 'Stacking', 'Orders', 'Discount given', 'Order totals', ''].forEach(function (c) {
			head.appendChild(h('th', TIPS[c] ? { scope: 'col', text: c, title: TIPS[c] } : { scope: 'col', text: c }));
		});
		table.appendChild(h('thead', {}, head));
		var body = h('tbody');
		rows.forEach(function (row) {
			var r = row.rule;
			var tr = h('tr');
			tr.appendChild(h('td', {}, [
				h('strong', {}, h('a', { href: '#', text: r.name, on: { click: function (e) { e.preventDefault(); edit(r); } } })),
				row.invalid ? h('span', { 'class': 'kp-pill kp-pill--warn', text: 'Incomplete' }) : null,
				r.label && r.label !== r.name ? h('div', { 'class': 'description', text: 'Customers see: ' + r.label }) : null
			]));
			tr.appendChild(h('td', { text: (TYPES[r.type] || [r.type])[0] + ' · ' + (PHASE_LABEL[row.phase] || row.phase) }));
			tr.appendChild(h('td', {}, h('span', { 'class': 'kp-pill kp-pill--' + row.state, text: STATE[row.state] || row.state })));
			tr.appendChild(h('td', { text: scheduleText(r.schedule) }));
			tr.appendChild(h('td', { text: String(r.priority) }));
			tr.appendChild(h('td', { text: STACK[r.stack] || r.stack }));
			tr.appendChild(h('td', { text: String(row.stats.orders) }));
			tr.appendChild(h('td', { text: money(row.stats.discount) }));
			tr.appendChild(h('td', { text: money(row.stats.revenue) }));
			tr.appendChild(h('td', { 'class': 'kp-actions' }, [
				h('button', { type: 'button', 'class': 'button button-small', text: 'Edit', 'aria-label': 'Edit ' + r.name, on: { click: function () { edit(r); } } }),
				h('button', { type: 'button', 'class': 'button button-small', text: r.status === 'paused' ? 'Resume' : 'Pause', on: { click: function () { r.status = r.status === 'paused' ? 'active' : 'paused'; save(r, true); } } }),
				h('button', { type: 'button', 'class': 'button button-small button-link-delete', text: 'Delete', 'aria-label': 'Delete ' + r.name, on: { click: function () { remove(r); } } })
			]));
			body.appendChild(tr);
		});
		table.appendChild(body);
		app.appendChild(table);
	}

	function save(rule, quiet) {
		return api('POST', '?days=' + (cfg.days || 30), rule).then(function (res) {
			rows = res.rows || rows;
			say(cfg.i18n.saved);
			renderList();
			return res;
		}).catch(function (err) {
			say((err && err.message) || cfg.i18n.error, 'error');
			if (quiet) { renderList(); }
			throw err;
		});
	}

	function remove(rule) {
		if (!window.confirm(cfg.i18n.confirm)) { return; }
		api('DELETE', '/' + rule.id + '?days=' + (cfg.days || 30)).then(function (res) {
			rows = res.rows || [];
			say(cfg.i18n.deleted);
			renderList();
		}).catch(function (err) { say((err && err.message) || cfg.i18n.error, 'error'); });
	}

	/* ---------- templates ---------- */

	/**
	 * Cards for the ready-made promotions. Picking one opens the editor filled in; nothing is saved until "Save".
	 * @param {function():boolean} mayReplace Asked before the editor is replaced (false cancels).
	 */
	function gallery(mayReplace) {
		var keys = Object.keys(cfg.templates || {});
		var box = h('section', { 'class': 'kp-gallery', 'aria-label': 'Start from a template' }, [
			h('h3', { text: 'Start from a template' }),
			h('p', { 'class': 'description', text: 'Each template opens the editor filled in. Amounts are examples in ' + cfg.currency + ': change them, choose products if you want to limit it, then save.' })
		]);
		var list = h('ul', { 'class': 'kp-gallery__list' });
		keys.forEach(function (key) {
			var tpl = cfg.templates[key];
			list.appendChild(h('li', { 'class': 'kp-gallery__item' }, [
				h('strong', { text: tpl.label }),
				h('span', { 'class': 'description', text: tpl.hint }),
				h('span', { 'class': 'kp-gallery__meta', text: (TYPES[tpl.rule.type] || [tpl.rule.type])[0] }),
				h('button', { type: 'button', 'class': 'button', text: 'Use this template', 'aria-label': 'Use the template: ' + tpl.label, on: { click: function () {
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
			id: 0, name: '', label: '', status: 'active', type: 'cart', priority: 10, stack: 'stackable', with_individual_use: false, max_discount: 0,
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

	function conditionRow(c, onRemove) {
		var def = CONDITIONS[c.type] || CONDITIONS.subtotal;
		var row = h('div', { 'class': 'kp-cond' });
		var type = select(Object.keys(CONDITIONS).reduce(function (o, k) { o[k] = CONDITIONS[k].label; return o; }, {}), c.type, { 'aria-label': 'Condition' });
		var op = select(def.ops, c.op, { 'aria-label': 'Operator' });
		var valueBox = h('span', { 'class': 'kp-cond__value' });
		var getValue;
		function drawValue(d, v) {
			valueBox.innerHTML = '';
			if (d.input === 'bool') {
				var s = select({ '1': 'Yes', '0': 'No' }, v === false || v === 0 || v === '0' ? '0' : '1', { 'aria-label': 'Value' });
				valueBox.appendChild(s);
				getValue = function () { return s.value === '1'; };
			} else if (d.input === 'categories' || d.input === 'roles') {
				var fs = checks('Value', d.input === 'roles' ? cfg.roles : cfg.categories, v);
				valueBox.appendChild(fs);
				getValue = function () { return checkedValues(fs).map(function (x) { return d.input === 'categories' ? Number(x) : x; }); };
			} else {
				var i = input(d.input === 'number' ? 'number' : 'text', Array.isArray(v) ? v.join(', ') : (v === undefined ? '' : v), { 'aria-label': 'Value', placeholder: d.input === 'products' ? 'Product IDs' : (d.hint || ''), step: d.input === 'number' ? 'any' : null, min: d.input === 'number' ? '0' : null });
				valueBox.appendChild(i);
				getValue = function () { return d.input === 'products' ? parseIds(i.value) : (d.input === 'number' ? Number(i.value || 0) : parseList(i.value)); };
			}
		}
		drawValue(def, c.value);
		type.addEventListener('change', function () {
			var d = CONDITIONS[type.value];
			var nop = select(d.ops, Object.keys(d.ops)[0], { 'aria-label': 'Operator' });
			row.replaceChild(nop, op);
			op = nop;
			drawValue(d, undefined);
		});
		row.appendChild(type);
		row.appendChild(op);
		row.appendChild(valueBox);
		row.appendChild(h('button', { type: 'button', 'class': 'button-link button-link-delete', text: 'Remove', on: { click: onRemove } }));
		row.getValue = function () { return { type: type.value, op: op.value, value: getValue() }; };
		return row;
	}

	function conditionsBuilder(groups) {
		var box = h('div', { 'class': 'kp-conds' });
		var list = [];
		function addGroup(conds) {
			var g = h('div', { 'class': 'kp-group' });
			var inner = h('div', { 'class': 'kp-group__rows' });
			var group = { el: g, rows: [] };
			function addRow(c) {
				var r = conditionRow(c, function () {
					inner.removeChild(r);
					group.rows.splice(group.rows.indexOf(r), 1);
					if (!group.rows.length) { box.removeChild(g); list.splice(list.indexOf(group), 1); relabel(); }
				});
				group.rows.push(r);
				inner.appendChild(r);
			}
			(conds.length ? conds : [{ type: 'subtotal', op: 'gte', value: 50 }]).forEach(addRow);
			g.appendChild(h('p', { 'class': 'kp-group__or', text: 'OR' }));
			g.appendChild(h('p', { 'class': 'description', text: 'All of these (AND):' }));
			g.appendChild(inner);
			g.appendChild(h('button', { type: 'button', 'class': 'button button-small', text: '+ AND condition', on: { click: function () { addRow({ type: 'subtotal', op: 'gte', value: 0 }); } } }));
			list.push(group);
			box.insertBefore(g, addBtn);
			relabel();
		}
		function relabel() {
			list.forEach(function (gr, i) { gr.el.querySelector('.kp-group__or').hidden = i === 0; });
			empty.hidden = list.length > 0;
		}
		var empty = h('p', { 'class': 'description', text: 'No conditions: the rule applies to every cart (subject to its products and schedule).' });
		var addBtn = h('button', { type: 'button', 'class': 'button', text: '+ Condition group (OR)', on: { click: function () { addGroup([]); } } });
		box.appendChild(empty);
		box.appendChild(addBtn);
		(groups || []).forEach(addGroup);
		relabel();
		box.getValue = function () { return list.map(function (gr) { return gr.rows.map(function (r) { return r.getValue(); }); }); };
		return box;
	}

	function tiersEditor(t) {
		var box = h('div', { 'class': 'kp-tiers' });
		var mode = select({ bulk: 'Bulk: every unit gets the highest tier reached', tiered: 'Tiered: each band of units gets its own price' }, t.mode);
		var count = select({ line: 'Per cart line (variation)', product: 'Per product (all variations together)', set: 'Across all matching items (mix & match)' }, t.count);
		var tbody = h('tbody');
		function addTier(x) {
			var tr = h('tr');
			var min = input('number', x.min, { min: '1', step: '1', 'aria-label': 'Minimum quantity' });
			var type = select({ percent: '% off', fixed: 'Amount off each', price: 'Fixed unit price' }, x.type, { 'aria-label': 'Adjustment' });
			var val = input('number', x.value, { min: '0', step: 'any', 'aria-label': 'Value' });
			tr.appendChild(h('td', {}, min));
			tr.appendChild(h('td', {}, type));
			tr.appendChild(h('td', {}, val));
			tr.appendChild(h('td', {}, h('button', { type: 'button', 'class': 'button-link button-link-delete', text: 'Remove', on: { click: function () { tbody.removeChild(tr); } } })));
			tr.getValue = function () { return { min: Number(min.value || 1), type: type.value, value: Number(val.value || 0) }; };
			tbody.appendChild(tr);
		}
		(t.tiers || []).forEach(addTier);
		box.appendChild(field('Mode', mode));
		box.appendChild(field('Count quantity', count));
		var table = h('table', { 'class': 'widefat kp-tier-table' }, [h('thead', {}, h('tr', {}, [h('th', { text: 'From quantity' }), h('th', { text: 'Adjustment' }), h('th', { text: 'Value' }), h('th', { text: '' })])), tbody]);
		box.appendChild(table);
		box.appendChild(h('button', { type: 'button', 'class': 'button button-small', text: '+ Tier', on: { click: function () { addTier({ min: 1, type: 'percent', value: 5 }); } } }));
		box.getValue = function () {
			return { mode: mode.value, count: count.value, tiers: Array.prototype.map.call(tbody.children, function (tr) { return tr.getValue(); }) };
		};
		return box;
	}

	function edit(rule) {
		var r = JSON.parse(JSON.stringify(rule || blank()));
		var b = blank();
		Object.keys(b).forEach(function (k) { if (r[k] === undefined) { r[k] = b[k]; } });
		app.innerHTML = '';
		say('');
		var form = h('form', { 'class': 'kp-form', novalidate: true });
		var title = h('h2', { tabindex: '-1', text: r.id ? 'Edit promotion: ' + r.name : 'New promotion' });
		form.appendChild(title);

		var name = input('text', r.name, { 'class': 'regular-text', required: true });
		var label = input('text', r.label, { 'class': 'regular-text' });
		var status = select({ active: 'Active', paused: 'Paused' }, r.status);
		var type = select(TYPES, r.type);
		var phase = h('output', { 'class': 'kp-phase' });
		var priority = input('number', r.priority, { step: '1', 'class': 'small-text' });
		var stack = select(STACK, r.stack);
		var maxd = input('number', r.max_discount || '', { min: '0', step: 'any', 'class': 'small-text', placeholder: 'No cap' });
		var indiv = input('checkbox', r.with_individual_use);

		if (!r.id) {
			form.appendChild(gallery(function () {
				return !name.value.trim() || window.confirm('Replace what you have entered with this template?');
			}));
		}

		form.appendChild(section('Basics', [
			field('Name (admin)', name),
			field('Label customers see', label, 'Shown on the discount line and in the trace. Defaults to the name.'),
			field('Status', status),
			field('Type', type),
			field('Phase', phase, 'Fixed by the type. Phases run in order; each sees the result of the previous one.'),
			field('Priority', priority, 'Lower runs first inside the phase.'),
			field('Stacking', stack, 'Exclusive in its phase: lower-priority rules of the same phase are skipped when this one applies. Exclusive: every other discount except shipping and gifts is skipped.'),
			field('Maximum discount (' + cfg.currency + ')', maxd, 'Cap for this rule per order. Applied after all rules.'),
			field('Also apply with individual-use coupons', indiv, 'Buy X get Y and cart rules are skipped while an individual-use coupon is applied, unless you tick this.')
		]));

		// Type-specific.
		var discType = select({ percent: '% off', fixed: 'Amount off', price: 'Fixed price' }, r.discount.type);
		var discVal = input('number', r.discount.value, { min: '0', step: 'any', 'class': 'small-text' });
		var discBox = section('Discount', [field('Adjustment', discType, 'Item price: per unit. Cart discount: on the subtotal after earlier phases.'), field('Value', discVal)], 'kp-type kp-type--product kp-type--cart');
		var tiers = tiersEditor(r.tiers);
		var tierBox = section('Quantity tiers', [tiers], 'kp-type kp-type--tiers');
		var bBuy = input('number', r.bogo.buy_qty, { min: '1', step: '1', 'class': 'small-text' });
		var bGet = input('number', r.bogo.get_qty, { min: '1', step: '1', 'class': 'small-text' });
		var bWhat = select({ same: 'From the same products (cheapest free)', products: 'Other products' }, r.bogo.get);
		var bProducts = productPicker('Products the customer gets', r.bogo.get_products);
		var bCats = catPicker('Categories the customer gets', r.bogo.get_categories);
		var bType = select({ free: 'Free', percent: '% off', fixed: 'Amount off each' }, r.bogo.discount_type);
		var bVal = input('number', r.bogo.value, { min: '0', step: 'any', 'class': 'small-text' });
		var bMax = input('number', r.bogo.max_apps, { min: '0', step: '1', 'class': 'small-text' });
		var bogoBox = section('Buy X get Y', [
			field('Buy quantity (X)', bBuy), field('Get quantity (Y)', bGet), field('The customer gets', bWhat), bProducts, bCats,
			field('Reward', bType), field('Reward value', bVal), field('Maximum applications', bMax, '0 = unlimited. The cheapest eligible units are rewarded.')
		], 'kp-type kp-type--bogo');
		var sType = select({ free: 'Free shipping', percent: '% off shipping' }, r.shipping.type);
		var sVal = input('number', r.shipping.value, { min: '0', max: '100', step: 'any', 'class': 'small-text' });
		var sMethods = checks('Shipping methods', cfg.methods || [], r.shipping.methods);
		var shipBox = section('Shipping', [field('Shipping', sType), field('Percentage', sVal), h('div', { 'class': 'kp-field' }, [h('span', { 'class': 'kp-label', text: 'Only these methods (none ticked = all except local pickup)' }), sMethods])], 'kp-type kp-type--shipping');
		var gProduct = input('number', r.gift.product_id || '', { min: '1', step: '1', 'class': 'small-text' });
		var gQty = input('number', r.gift.qty, { min: '1', max: '99', step: '1', 'class': 'small-text' });
		var giftBox = section('Free gift', [field('Gift product ID (simple product or a specific variation)', gProduct), field('Quantity', gQty)], 'kp-type kp-type--gift');
		[discBox, tierBox, bogoBox, shipBox, giftBox].forEach(function (s) { form.appendChild(s); });

		// Targets.
		var tProducts = productPicker('Only these products', r.targets.products, 'Empty = all products.');
		var tCats = catPicker('Only these categories', r.targets.categories);
		var tExP = productPicker('Exclude products', r.targets.exclude_products);
		var tExC = catPicker('Exclude categories', r.targets.exclude_categories);
		var tSale = input('checkbox', r.targets.exclude_sale);
		var tSubs = input('checkbox', r.targets.exclude_subscriptions);
		var targetBox = section('Products this rule applies to', [tProducts, tCats, tExP, tExC, field('Exclude items already on sale', tSale), field('Exclude subscription products', tSubs)], 'kp-targets');
		form.appendChild(targetBox);

		var conds = conditionsBuilder(r.conditions);
		form.appendChild(section('Conditions', [h('p', { 'class': 'description', text: 'Groups are OR-ed; conditions inside a group must all match. Customer history (first order, orders, spent) is cached per customer.' }), conds]));

		var sStart = input('datetime-local', (r.schedule.start || '').replace(' ', 'T'));
		var sEnd = input('datetime-local', (r.schedule.end || '').replace(' ', 'T'));
		var sDays = checks('Days', DAYS.map(function (d, i) { return { id: i + 1, name: d }; }), r.schedule.days);
		var sFrom = input('time', r.schedule.from);
		var sTo = input('time', r.schedule.to);
		form.appendChild(section('Schedule (store time: ' + cfg.timezone + ')', [
			field('Starts', sStart), field('Ends', sEnd),
			h('div', { 'class': 'kp-field' }, [h('span', { 'class': 'kp-label', text: 'Only on (none ticked = every day)' }), sDays]),
			field('Daily from', sFrom), field('Daily until', sTo, 'Overnight windows like 22:00–02:00 belong to the day they start.')
		]));

		var dBadge = input('text', r.display.badge, { 'class': 'regular-text', maxlength: '40', placeholder: 'e.g. 2 for 1' });
		var dCount = input('checkbox', r.display.countdown);
		var dTable = input('checkbox', r.display.table);
		form.appendChild(section('Product page display', [
			field('Badge text', dBadge, 'Shown on product pages and in the shop for matching products while the rule is live (item, tier and Buy X get Y rules).'),
			field('Countdown to the end date', dCount),
			field('Volume table (quantity tiers)', dTable)
		], 'kp-display'));

		var codeHint = h('p', { 'class': 'description kp-link-hint' });
		form.appendChild(codeHint);

		function sync() {
			var t = type.value;
			phase.value = PHASE_LABEL[TYPES[t][1]];
			phase.textContent = PHASE_LABEL[TYPES[t][1]];
			Array.prototype.forEach.call(form.querySelectorAll('.kp-type'), function (s) { s.hidden = !s.classList.contains('kp-type--' + t); });
			targetBox.hidden = t === 'shipping' || t === 'gift';
			discType.querySelector('option[value=price]').hidden = t === 'cart';
			bProducts.hidden = bCats.hidden = bWhat.value !== 'products';
			bVal.disabled = bType.value === 'free';
			sVal.disabled = sType.value === 'free';
			var codes = [];
			conds.getValue().forEach(function (g) { g.forEach(function (c) { if (c.type === 'promo_link' && c.op === 'present') { codes = codes.concat(c.value); } }); });
			codeHint.textContent = codes.length ? 'Promo link: ' + cfg.linkBase + '?pagapress_promo=' + String(codes[0]).toUpperCase() + (cfg.pretty ? '  or  ' + cfg.pretty + String(codes[0]).toUpperCase() + '/' : '') : '';
		}
		form.addEventListener('change', sync);
		sync();

		var errBox = h('div', { 'class': 'kp-errors', role: 'alert' });
		form.appendChild(errBox);
		var submit = h('button', { type: 'submit', 'class': 'button button-primary', text: r.id ? 'Update promotion' : 'Create promotion' });
		form.appendChild(h('p', { 'class': 'submit' }, [submit, ' ', h('button', { type: 'button', 'class': 'button', text: 'Cancel', on: { click: function () { say(''); renderList(); } } })]));

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			errBox.textContent = '';
			var out = {
				id: r.id, name: name.value.trim(), label: label.value.trim(), status: status.value, type: type.value,
				priority: Number(priority.value || 0), stack: stack.value, max_discount: Number(maxd.value || 0), with_individual_use: indiv.checked,
				targets: { products: tProducts.getValue(), categories: tCats.getValue(), exclude_products: tExP.getValue(), exclude_categories: tExC.getValue(), exclude_sale: tSale.checked, exclude_subscriptions: tSubs.checked },
				conditions: conds.getValue(),
				schedule: { start: sStart.value.replace('T', ' '), end: sEnd.value.replace('T', ' '), days: checkedValues(sDays).map(Number), from: sFrom.value, to: sTo.value },
				discount: { type: discType.value, value: Number(discVal.value || 0) },
				tiers: tiers.getValue(),
				bogo: { buy_qty: Number(bBuy.value || 1), get_qty: Number(bGet.value || 1), get: bWhat.value, get_products: bProducts.getValue(), get_categories: bCats.getValue(), discount_type: bType.value, value: Number(bVal.value || 0), max_apps: Number(bMax.value || 0) },
				shipping: { type: sType.value, value: Number(sVal.value || 0), methods: checkedValues(sMethods) },
				gift: { product_id: Number(gProduct.value || 0), qty: Number(gQty.value || 1) },
				display: { badge: dBadge.value.trim(), countdown: dCount.checked, table: dTable.checked }
			};
			if (!out.name) { errBox.textContent = 'Name is required.'; name.focus(); return; }
			submit.disabled = true;
			save(out).catch(function (err) {
				errBox.textContent = (err && err.message) || cfg.i18n.error;
			}).then(function () { submit.disabled = false; });
		});

		app.appendChild(form);
		title.focus();
	}

	document.getElementById('pagapress-promo-new').addEventListener('click', function () { edit(null); });
	renderList();
})(window, document);
