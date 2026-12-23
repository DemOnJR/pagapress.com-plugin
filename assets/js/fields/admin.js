/**
 * PagaPress checkout field editor (admin). Vanilla JS, no build step.
 * Sortable lists (drag handle + keyboard up/down buttons), per-field settings, custom fields,
 * conditional rules. On submit the editor is serialized into #pagapress-fields-json.
 * Only values that differ from the WooCommerce/plugin defaults are stored for existing fields.
 */
(function (window, document) {
	'use strict';

	var D = window.pagapressFieldsAdmin;
	var root = document.getElementById('pagapress-fields-editor');
	var form = document.getElementById('pagapress-fields-form');
	if (!D || !root || !form) { return; }

	var t = D.i18n || {};
	var SECTIONS = ['billing', 'shipping', 'order'];
	var RULE_TYPES = { field: t.tField, country: t.tCountry, cart_product: t.tProduct, cart_category: t.tCategory, subtotal: t.tSubtotal };
	var OPS = {
		field: ['equals', 'not_equals', 'empty', 'not_empty'],
		country: ['in', 'not_in'],
		cart_product: ['contains', 'not_contains'],
		cart_category: ['contains', 'not_contains'],
		subtotal: ['gte', 'lt']
	};
	var uid = 0;
	var decimal = window.pagapressDecimal;
	var live = document.getElementById('pagapress-fe-live');
	var dragging = null;

	function fmt(str) {
		var args = Array.prototype.slice.call(arguments, 1);
		return String(str || '').replace(/%(\d+)\$s/g, function (m, n) { return args[n - 1] !== undefined ? args[n - 1] : ''; }).replace(/%s/g, function () { return args.shift(); });
	}

	function announce(msg) {
		if (!live) { return; }
		live.textContent = '';
		window.setTimeout(function () { live.textContent = msg; }, 30);
	}

	/** Tiny DOM builder. */
	function h(tag, attrs, children) {
		var el = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			var v = attrs[k];
			if (v === null || v === undefined || v === false) { return; }
			if (k === 'text') { el.textContent = v; }
			else if (k === 'class') { el.className = v; }
			else if (k.indexOf('on') === 0 && typeof v === 'function') { el.addEventListener(k.slice(2), v); }
			else if (k === 'value') { el.value = v; }
			else if (k === 'checked') { el.checked = !!v; }
			else if (v === true) { el.setAttribute(k, ''); }
			else { el.setAttribute(k, v); }
		});
		(children || []).forEach(function (c) {
			if (c === null || c === undefined || c === false) { return; }
			el.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
		});
		return el;
	}

	/** Turns the new search boxes into WooCommerce's ones. */
	function initPickers() {
		if (window.jQuery) { window.jQuery(document.body).trigger('wc-enhanced-select-init'); }
	}

	/** Search box for products or categories by name; the saved value is the list of ids, as before. */
	function picker(type, value) {
		var product = type === 'cart_product';
		var el = h('select', {
			multiple: true,
			class: 'pagapress-fe__rule-value ' + (product ? 'wc-product-search' : 'wc-category-search'),
			'aria-label': product ? t.tProduct : t.tCategory,
			'data-placeholder': product ? t.searchProduct : t.searchCategory,
			'data-action': product ? 'woocommerce_json_search_products_and_variations' : null,
			'data-return_id': product ? null : 'id'
		});
		(Array.isArray(value) ? value : String(value || '').split(',')).forEach(function (id) {
			id = String(id).trim();
			if (!id) { return; }
			var opt = h('option', { value: id, text: (D.names && D.names[type] && D.names[type][id]) || '#' + id });
			opt.selected = true;
			el.appendChild(opt);
		});
		return el;
	}

	/* ------------------------------------------------------------------
	 * What the Checkout block ignores (the shop's checkout page uses it)
	 * ---------------------------------------------------------------- */

	var ADDRESS = ['company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country'];

	/** Whether the block ignores one control (label, required, width, hide, order, placeholder, conditions, flags) of a field. */
	function ignored(it, part) {
		if (!D.classic) { return false; }
		if (it.custom) {
			if (!D.blockOwn) { return true; }
			if (part === 'placeholder') { return it.type !== 'select' && it.type !== 'radio'; }
			return part === 'width' || part === 'flags';
		}
		var address = ADDRESS.indexOf(it.key.replace(/^(billing|shipping)_/, '')) !== -1 && /^(billing|shipping)_/.test(it.key);
		return !(address && (part === 'label' || part === 'required'));
	}

	/** Nothing about this field reaches the block: one tag on the row is clearer than a mark on each control. */
	function ignoredWhole(it) {
		return ignored(it, 'label') && ignored(it, 'required') && ignored(it, 'hide');
	}

	function mark(it, part) {
		if (ignoredWhole(it) || !ignored(it, part)) { return null; }
		return h('span', { class: 'pagapress-fe__only', title: t.classicOnly }, [
			h('span', { 'aria-hidden': 'true', text: '\u2020' }),
			h('span', { class: 'screen-reader-text', text: ' (' + t.classicOnly + ')' })
		]);
	}

	function nextId(prefix) { uid += 1; return 'pagapress-fe-' + prefix + '-' + uid; }

	function select(attrs, options, current) {
		var el = h('select', attrs);
		options.forEach(function (o) {
			var opt = h('option', { value: o[0], text: o[1] });
			if (String(o[0]) === String(current)) { opt.selected = true; }
			el.appendChild(opt);
		});
		return el;
	}

	/* ------------------------------------------------------------------
	 * Model: merge base fields with saved config
	 * ---------------------------------------------------------------- */

	function buildItems(section) {
		var base = (D.base && D.base[section]) || [];
		var cfg = (D.config && D.config[section]) || [];
		var byKey = {};
		base.forEach(function (b) { byKey[b.key] = b; });
		var items = [];
		var used = {};

		cfg.forEach(function (e) {
			var b = byKey[e.key];
			if (!b && !e.custom) { return; } // field no longer exists
			used[e.key] = true;
			var it = {
				key: e.key,
				custom: !!e.custom,
				source: e.custom ? 'custom' : b.source,
				protected: b ? !!b.protected : false,
				base: b || null,
				label: e.label !== undefined && e.label !== '' ? e.label : (b ? b.label : e.key),
				placeholder: e.placeholder !== undefined ? e.placeholder : (b ? b.placeholder : ''),
				required: e.required !== undefined ? !!e.required : (b ? b.required : false),
				width: e.width || (b ? b.width : 'full'),
				hidden: !!e.hidden,
				type: e.custom ? (e.type || 'text') : (b ? b.type : 'text'),
				options: e.options || [],
				def: e['default'] || '',
				conditions: e.conditions || null,
				show_admin: e.show_admin !== false,
				show_email: e.show_email !== false,
				show_thankyou: e.show_thankyou !== false,
				block: e.block !== false,
				priority: e.priority || 0
			};
			items.push(it);
		});

		// Fields that appeared since the last save (e.g. a new plugin): insert by priority.
		base.forEach(function (b) {
			if (used[b.key]) { return; }
			var it = {
				key: b.key, custom: false, source: b.source, protected: !!b.protected, base: b,
				label: b.label, placeholder: b.placeholder, required: b.required, width: b.width,
				hidden: false, type: b.type, options: [], def: '', conditions: null,
				show_admin: true, show_email: true, show_thankyou: true, block: true, priority: b.priority
			};
			var idx = items.length;
			for (var i = 0; i < items.length; i++) {
				if ((items[i].priority || 0) > (b.priority || 0)) { idx = i; break; }
			}
			items.splice(idx, 0, it);
		});
		return items;
	}

	var model = {};
	SECTIONS.forEach(function (s) { model[s] = buildItems(s); });

	function allFieldOptions() {
		var out = [];
		SECTIONS.forEach(function (s) {
			var list = root.querySelector('.pagapress-fe__list[data-section="' + s + '"]');
			var items = list ? Array.prototype.map.call(list.children, function (li) { return li._item; }) : model[s];
			items.forEach(function (it) { out.push([it.key, (it.label || it.key) + ' (' + it.key + ')']); });
		});
		return out;
	}

	/* ------------------------------------------------------------------
	 * Conditions editor
	 * ---------------------------------------------------------------- */

	function ruleRow(rule) {
		rule = rule || { type: 'field', operator: 'equals', field: '', value: '' };
		var li = h('li', { class: 'pagapress-fe__rule' });
		var typeSel = select({ class: 'pagapress-fe__rule-type', 'aria-label': t.ruleType }, Object.keys(RULE_TYPES).map(function (k) { return [k, RULE_TYPES[k]]; }), rule.type);
		var slot = h('span', { class: 'pagapress-fe__rule-slot' });
		var remove = h('button', { type: 'button', class: 'button-link pagapress-fe__rule-remove', text: t.removeRule, onclick: function () { li.remove(); } });

		function build(r) {
			slot.textContent = '';
			var type = typeSel.value;
			if (type === 'field') {
				var fields = allFieldOptions();
				// A field that is not in the list now (its plugin is off, say) stays chosen, so saving does not rewrite the rule.
				if (r.field && !fields.some(function (o) { return o[0] === r.field; })) { fields.push([r.field, r.field]); }
				slot.appendChild(select({ class: 'pagapress-fe__rule-field', 'aria-label': t.ruleField }, fields, r.field));
			} else if (type === 'country') {
				slot.appendChild(select({ class: 'pagapress-fe__rule-field', 'aria-label': t.ruleField }, [['billing_country', t.billing], ['shipping_country', t.shipping]], r.field || 'billing_country'));
			}
			var opSel = select({ class: 'pagapress-fe__rule-op', 'aria-label': t.ruleOperator }, OPS[type].map(function (o) { return [o, t[o] || o]; }), r.operator);
			slot.appendChild(opSel);
			var val = Array.isArray(r.value) ? r.value.join(', ') : (r.value === undefined ? '' : String(r.value));
			var amount = type === 'subtotal';
			var input = (type === 'cart_product' || type === 'cart_category') ? picker(type, r.value) : h('input', Object.assign(amount ? decimal.attrs() : { type: 'text' }, {
				class: 'pagapress-fe__rule-value ' + (amount ? 'small-text pagapress-decimal' : 'regular-text'),
				'aria-label': t.ruleValue,
				placeholder: type === 'country' ? t.countryHint : '',
				value: amount ? decimal.show(r.value) : val
			}));
			slot.appendChild(input);
			function toggleValue() { input.hidden = type === 'field' && (opSel.value === 'empty' || opSel.value === 'not_empty'); }
			opSel.addEventListener('change', toggleValue);
			toggleValue();
		}
		typeSel.addEventListener('change', function () {
			build({ type: typeSel.value, operator: OPS[typeSel.value][0], value: '' });
			initPickers();
		});
		li.appendChild(typeSel);
		li.appendChild(slot);
		li.appendChild(remove);
		build(rule);
		return li;
	}

	function conditionsBox(it) {
		var c = it.conditions || { match: 'all', rules: [] };
		var rules = h('ul', { class: 'pagapress-fe__rules' });
		(c.rules || []).forEach(function (r) { rules.appendChild(ruleRow(r)); });
		var match = select({ class: 'pagapress-fe__match', 'aria-label': t.conditions }, [['all', t.matchAll], ['any', t.matchAny]], c.match);
		return h('fieldset', { class: 'pagapress-fe__conditions' }, [
			h('legend', { text: t.conditions }),
			h('p', { class: 'description', text: t.condHelp }),
			match,
			rules,
			h('button', { type: 'button', class: 'button', text: t.addRule, onclick: function () {
				var row = ruleRow();
				rules.appendChild(row);
				initPickers();
				row.querySelector('select').focus();
			} })
		]);
	}

	function readConditions(li) {
		var box = li.querySelector('.pagapress-fe__conditions');
		if (!box) { return null; }
		var rules = Array.prototype.map.call(box.querySelectorAll('.pagapress-fe__rule'), function (row) {
			var type = row.querySelector('.pagapress-fe__rule-type').value;
			var field = row.querySelector('.pagapress-fe__rule-field');
			var box2 = row.querySelector('.pagapress-fe__rule-value');
			var value = String(box2.value || '').trim();
			var r = { type: type, operator: row.querySelector('.pagapress-fe__rule-op').value };
			if (field) { r.field = field.value; }
			if (type === 'cart_product' || type === 'cart_category') {
				r.value = Array.prototype.filter.call(box2.options, function (o) { return o.selected; }).map(function (o) { return o.value; });
			} else if (type === 'country') {
				r.value = value.split(',').map(function (v) { return v.trim(); }).filter(Boolean);
			} else {
				r.value = type === 'subtotal' ? decimal.parse(value) || 0 : value;
			}
			return r;
		});
		return rules.length ? { match: box.querySelector('.pagapress-fe__match').value, rules: rules } : null;
	}

	/* ------------------------------------------------------------------
	 * Field rows
	 * ---------------------------------------------------------------- */

	function itemRow(it) {
		var li = h('li', { class: 'pagapress-fe__item' + (it.hidden ? ' is-hidden' : ''), 'data-key': it.key });
		li._item = it;
		var detailsId = nextId('details');
		var labelId = nextId('label');

		var labelInput = h('input', { type: 'text', class: 'pagapress-fe__label', id: labelId, value: it.label, 'aria-label': t.label + ' (' + it.key + ')' });
		var handle = h('button', { type: 'button', class: 'pagapress-fe__handle', 'aria-label': t.drag + ': ' + it.label, title: t.drag, tabindex: '-1', text: '☰' });
		var up = h('button', { type: 'button', class: 'button pagapress-fe__move', 'data-dir': 'up', 'aria-label': t.moveUp + ': ' + it.label, text: '↑' });
		var down = h('button', { type: 'button', class: 'button pagapress-fe__move', 'data-dir': 'down', 'aria-label': t.moveDown + ': ' + it.label, text: '↓' });
		var req = h('input', { type: 'checkbox', class: 'pagapress-fe__required', checked: it.required });
		var width = select({ class: 'pagapress-fe__width', 'aria-label': t.width + ' (' + it.label + ')' }, [['full', t.full], ['half', t.half]], it.width);
		var hide = h('input', { type: 'checkbox', class: 'pagapress-fe__hide', checked: it.hidden, disabled: it.protected, title: it.protected ? t['protected'] : null });
		var settings = h('button', { type: 'button', class: 'button pagapress-fe__toggle', 'aria-expanded': 'false', 'aria-controls': detailsId, text: t.settings });

		var badges = h('span', { class: 'pagapress-fe__badges' }, [
			h('code', { text: it.key }),
			h('span', { class: 'pagapress-fe__badge pagapress-fe__badge--' + it.source, text: t[it.source] || it.source }),
			it.conditions ? h('span', { class: 'pagapress-fe__badge', text: t.conditionalBadge }) : null,
			ignoredWhole(it) && D.classic ? h('span', { class: 'pagapress-fe__only', text: t.classicOnly }) : null
		]);

		var row = h('div', { class: 'pagapress-fe__row' }, [
			handle,
			h('div', { class: 'pagapress-fe__main' }, [labelInput, mark(it, 'label'), badges]),
			h('label', { class: 'pagapress-fe__check' }, [req, ' ' + t.required, mark(it, 'required')]),
			h('span', { class: 'pagapress-fe__check' }, [width, mark(it, 'width')]),
			h('label', { class: 'pagapress-fe__check' }, [hide, ' ' + t.hide, mark(it, 'hide')]),
			h('span', { class: 'pagapress-fe__moves' }, [up, down, mark(it, 'order')]),
			settings
		]);

		var details = h('div', { class: 'pagapress-fe__details', id: detailsId, hidden: true });
		var phId = nextId('ph');
		details.appendChild(h('p', {}, [h('label', { for: phId, text: t.placeholder }), mark(it, 'placeholder'), h('br'), h('input', { type: 'text', id: phId, class: 'regular-text pagapress-fe__placeholder', value: it.placeholder || '' })]));

		if (it.custom) {
			var typeId = nextId('type');
			var optId = nextId('opt');
			var defId = nextId('def');
			var typeSel = select({ id: typeId, class: 'pagapress-fe__type' }, D.types || [], it.type);
			var optWrap = h('p', { class: 'pagapress-fe__options-wrap' }, [
				h('label', { for: optId, text: t.options }), h('br'),
				h('textarea', { id: optId, class: 'large-text code pagapress-fe__options', rows: '4' })
			]);
			optWrap.querySelector('textarea').value = (it.options || []).map(function (o) { return o.value === o.label ? o.value : o.value + '|' + o.label; }).join('\n');
			function syncType() { optWrap.hidden = ['select', 'radio'].indexOf(typeSel.value) === -1; }
			typeSel.addEventListener('change', syncType);
			syncType();
			details.appendChild(h('p', {}, [h('label', { for: typeId, text: t.type }), ' ', typeSel]));
			details.appendChild(optWrap);
			details.appendChild(h('p', {}, [h('label', { for: defId, text: t['default'] }), h('br'), h('input', { type: 'text', id: defId, class: 'regular-text pagapress-fe__default', value: it.def || '' })]));
			var flags = h('p', { class: 'pagapress-fe__flags' }, [
				h('label', {}, [h('input', { type: 'checkbox', class: 'pagapress-fe__show_admin', checked: it.show_admin }), ' ' + t.showAdmin]),
				h('label', {}, [h('input', { type: 'checkbox', class: 'pagapress-fe__show_email', checked: it.show_email }), ' ' + t.showEmail]),
				h('label', {}, [h('input', { type: 'checkbox', class: 'pagapress-fe__show_thankyou', checked: it.show_thankyou }), ' ' + t.showThankyou]),
				mark(it, 'flags'),
				D.blockApi ? h('label', {}, [h('input', { type: 'checkbox', class: 'pagapress-fe__block', checked: it.block }), ' ' + t.blockField]) : null
			]);
			details.appendChild(flags);
		}
		// A field WooCommerce needs cannot have display rules.
		if (it.protected) {
			details.appendChild(h('p', { class: 'description', text: t.alwaysShown }));
		} else {
			var rulesBox = conditionsBox(it);
			var only = mark(it, 'conditions');
			if (only) { rulesBox.firstChild.appendChild(only); }
			details.appendChild(rulesBox);
		}
		if (it.custom) {
			details.appendChild(h('p', {}, [h('button', { type: 'button', class: 'button-link button-link-delete pagapress-fe__remove', text: t.remove })]));
		}

		li.appendChild(row);
		li.appendChild(details);

		labelInput.addEventListener('input', function () {
			var name = labelInput.value || it.key;
			handle.setAttribute('aria-label', t.drag + ': ' + name);
			up.setAttribute('aria-label', t.moveUp + ': ' + name);
			down.setAttribute('aria-label', t.moveDown + ': ' + name);
		});
		hide.addEventListener('change', function () { li.classList.toggle('is-hidden', hide.checked); });
		settings.addEventListener('click', function () {
			var open = settings.getAttribute('aria-expanded') !== 'true';
			settings.setAttribute('aria-expanded', open ? 'true' : 'false');
			details.hidden = !open;
		});

		// Drag only starts from the handle.
		handle.addEventListener('pointerdown', function () { li.draggable = true; });
		li.addEventListener('dragstart', function (e) {
			dragging = li;
			li.classList.add('is-dragging');
			if (e.dataTransfer) { e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', it.key); }
		});
		li.addEventListener('dragend', function () {
			li.draggable = false;
			li.classList.remove('is-dragging');
			dragging = null;
			var list = li.parentNode;
			announce(fmt(t.moved, labelInput.value || it.key, indexOf(li) + 1, list.children.length));
		});
		return li;
	}

	function indexOf(li) { return Array.prototype.indexOf.call(li.parentNode.children, li); }

	function bindList(list) {
		list.addEventListener('dragover', function (e) {
			if (!dragging || dragging.parentNode !== list) { return; }
			e.preventDefault();
			var target = e.target.closest('.pagapress-fe__item');
			if (!target || target === dragging) { return; }
			var rect = target.getBoundingClientRect();
			var after = e.clientY > rect.top + rect.height / 2;
			list.insertBefore(dragging, after ? target.nextSibling : target);
		});
		list.addEventListener('drop', function (e) { if (dragging) { e.preventDefault(); } });
		list.addEventListener('click', function (e) {
			var move = e.target.closest('.pagapress-fe__move');
			var rm = e.target.closest('.pagapress-fe__remove');
			if (move) {
				var li = move.closest('.pagapress-fe__item');
				var dir = move.getAttribute('data-dir');
				if (dir === 'up' && li.previousElementSibling) { list.insertBefore(li, li.previousElementSibling); }
				else if (dir === 'down' && li.nextElementSibling) { list.insertBefore(li.nextElementSibling, li); }
				else { return; }
				move.focus();
				announce(fmt(t.moved, li.querySelector('.pagapress-fe__label').value || li._item.key, indexOf(li) + 1, list.children.length));
			} else if (rm) {
				if (!window.confirm(t.confirmRemove)) { return; }
				var item = rm.closest('.pagapress-fe__item');
				var focusTo = item.nextElementSibling || item.previousElementSibling;
				item.remove();
				if (focusTo) { focusTo.querySelector('.pagapress-fe__label').focus(); }
			}
		});
	}

	/* ------------------------------------------------------------------
	 * Add custom field
	 * ---------------------------------------------------------------- */

	function slug(str) {
		return String(str || '').toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 40) || 'field';
	}

	function existingKeys() {
		return Array.prototype.map.call(root.querySelectorAll('.pagapress-fe__item'), function (li) { return li._item.key; });
	}

	function addForm(section, list) {
		var labelId = nextId('newlabel');
		var typeId = nextId('newtype');
		var label = h('input', { type: 'text', id: labelId, class: 'regular-text' });
		var type = select({ id: typeId }, D.types || [], 'text');
		var btn = h('button', { type: 'button', class: 'button button-secondary', text: t.add });
		btn.addEventListener('click', function () {
			var text = label.value.trim();
			if (!text) { label.focus(); return; }
			var base = (D.prefixes[section] || '') + slug(text);
			var key = base;
			var n = 2;
			var keys = existingKeys();
			while (keys.indexOf(key) !== -1) { key = base + '_' + n; n += 1; }
			var it = {
				key: key, custom: true, source: 'custom', protected: false, base: null,
				label: text, placeholder: '', required: false, width: 'full', hidden: false,
				type: type.value, options: [], def: '', conditions: null,
				show_admin: true, show_email: true, show_thankyou: true, block: true
			};
			var li = itemRow(it);
			list.appendChild(li);
			label.value = '';
			announce(fmt(t.added, text));
			var toggle = li.querySelector('.pagapress-fe__toggle');
			if (['select', 'radio'].indexOf(it.type) !== -1) { toggle.click(); }
			li.querySelector('.pagapress-fe__label').focus();
		});
		label.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); btn.click(); } });
		return h('fieldset', { class: 'pagapress-fe__add' }, [
			h('legend', { text: t.addField }),
			h('label', { for: labelId, text: t.newLabel }), ' ', label, ' ',
			h('label', { for: typeId, text: t.type }), ' ', type, ' ', btn
		]);
	}

	/* ------------------------------------------------------------------
	 * Tabs
	 * ---------------------------------------------------------------- */

	var tablist = h('div', { class: 'pagapress-fe__tabs nav-tab-wrapper', role: 'tablist', 'aria-label': t.fieldsList });
	var panels = h('div', { class: 'pagapress-fe__panels' });
	var tabs = [];
	SECTIONS.forEach(function (section, i) {
		var tabId = 'pagapress-fe-tab-' + section;
		var panelId = 'pagapress-fe-panel-' + section;
		var tab = h('button', { type: 'button', role: 'tab', id: tabId, class: 'nav-tab' + (i === 0 ? ' nav-tab-active' : ''), 'aria-selected': i === 0 ? 'true' : 'false', 'aria-controls': panelId, tabindex: i === 0 ? '0' : '-1', text: t[section] || section });
		var list = h('ul', { class: 'pagapress-fe__list', 'data-section': section, 'aria-label': t[section] || section });
		model[section].forEach(function (it) { list.appendChild(itemRow(it)); });
		bindList(list);
		var panel = h('div', { role: 'tabpanel', id: panelId, class: 'pagapress-fe__panel', 'aria-labelledby': tabId, hidden: i !== 0 }, [list, addForm(section, list)]);
		tabs.push(tab);
		tablist.appendChild(tab);
		panels.appendChild(panel);
	});

	function selectTab(idx, focus) {
		tabs.forEach(function (tab, i) {
			var on = i === idx;
			tab.setAttribute('aria-selected', on ? 'true' : 'false');
			tab.setAttribute('tabindex', on ? '0' : '-1');
			tab.classList.toggle('nav-tab-active', on);
			document.getElementById(tab.getAttribute('aria-controls')).hidden = !on;
		});
		if (focus) { tabs[idx].focus(); }
	}
	tablist.addEventListener('click', function (e) {
		var tab = e.target.closest('[role="tab"]');
		if (tab) { selectTab(tabs.indexOf(tab), false); }
	});
	tablist.addEventListener('keydown', function (e) {
		var idx = tabs.indexOf(document.activeElement);
		if (idx === -1) { return; }
		if (e.key === 'ArrowRight') { e.preventDefault(); selectTab((idx + 1) % tabs.length, true); }
		else if (e.key === 'ArrowLeft') { e.preventDefault(); selectTab((idx - 1 + tabs.length) % tabs.length, true); }
		else if (e.key === 'Home') { e.preventDefault(); selectTab(0, true); }
		else if (e.key === 'End') { e.preventDefault(); selectTab(tabs.length - 1, true); }
	});

	root.textContent = '';
	root.appendChild(tablist);
	root.appendChild(panels);
	initPickers();

	/* ------------------------------------------------------------------
	 * Serialize
	 * ---------------------------------------------------------------- */

	function serialize() {
		var out = {};
		SECTIONS.forEach(function (section) {
			var list = root.querySelector('.pagapress-fe__list[data-section="' + section + '"]');
			out[section] = Array.prototype.map.call(list.children, function (li, i) {
				var it = li._item;
				var b = it.base;
				var e = { key: it.key, priority: (i + 1) * 10 };
				var label = li.querySelector('.pagapress-fe__label').value.trim();
				var placeholder = li.querySelector('.pagapress-fe__placeholder').value;
				var required = li.querySelector('.pagapress-fe__required').checked;
				var width = li.querySelector('.pagapress-fe__width').value;
				var hidden = li.querySelector('.pagapress-fe__hide').checked;
				if (it.custom) {
					e.custom = true;
					e.label = label || it.key;
					e.placeholder = placeholder;
					e.required = required;
					e.width = width;
					e.type = li.querySelector('.pagapress-fe__type').value;
					e.options = li.querySelector('.pagapress-fe__options').value;
					e['default'] = li.querySelector('.pagapress-fe__default').value;
					['show_admin', 'show_email', 'show_thankyou', 'block'].forEach(function (f) {
						var cb = li.querySelector('.pagapress-fe__' + f);
						e[f] = cb ? cb.checked : true;
					});
				} else {
					// Store only what differs from the field's own defaults (keeps Woo's per-country labels).
					if (label && (!b || label !== b.label)) { e.label = label; }
					if (!b || placeholder !== (b.placeholder || '')) { e.placeholder = placeholder; }
					if (!b || required !== !!b.required) { e.required = required; }
					if (!b || width !== b.width) { e.width = width; }
				}
				if (hidden) { e.hidden = true; }
				var cond = readConditions(li);
				if (cond) { e.conditions = cond; }
				return e;
			});
		});
		return out;
	}

	form.addEventListener('submit', function (e) {
		if (e.submitter && e.submitter.name === 'pagapress_fields_reset') { return; }
		document.getElementById('pagapress-fields-json').value = JSON.stringify(serialize());
	});
})(window, document);
