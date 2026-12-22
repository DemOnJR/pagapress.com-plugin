/**
 * PagaPress order bumps admin: rules builder (writes JSON into #pagapress-bump-rules-json), media picker, delete confirm,
 * starter templates and the live preview of the bump card.
 */
(function (window, document) {
	'use strict';

	var cfg = window.pagapressBumpsAdmin || {};
	var t = cfg.i18n || {};
	var uid = 0;

	function el(tag, attrs, children) {
		var node = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'text') { node.textContent = attrs[k]; }
			else if (k === 'className') { node.className = attrs[k]; }
			else { node.setAttribute(k, attrs[k]); }
		});
		(children || []).forEach(function (c) { if (c) { node.appendChild(c); } });
		return node;
	}

	function options(select, map, selected, multiple) {
		var sel = (Array.isArray(selected) ? selected : [selected]).map(String);
		// Before the options go in: a select that is still single picks its first option by itself.
		if (multiple) { select.multiple = true; }
		Object.keys(map || {}).forEach(function (key) {
			var o = el('option', { value: key, text: map[key] });
			if (sel.indexOf(String(key)) !== -1) { o.selected = true; }
			select.appendChild(o);
		});
		if (multiple) {
			// WooCommerce's search box over the list, so a name can be typed instead of scrolled to.
			select.className = 'wc-enhanced-select';
			select.style.width = '100%';
		}
		return select;
	}

	function valueControl(kind, value, id) {
		var input;
		switch (kind) {
			case 'number':
				input = el('input', { type: 'number', step: '0.01', min: '0', id: id, className: 'small-text' });
				input.value = value !== undefined && value !== null ? value : '';
				return input;
			case 'bool':
				return options(el('select', { id: id }), { '1': t.yes, '0': t.no }, value === false || value === '0' ? '0' : '1');
			case 'categories':
				return options(el('select', { id: id }), cfg.categories, (value || []), true);
			case 'roles':
				return options(el('select', { id: id }), cfg.roles, value || [], true);
			case 'countries':
				return options(el('select', { id: id }), cfg.countries, value || [], true);
			case 'coupons':
				input = el('input', { type: 'text', id: id, className: 'regular-text', placeholder: t.codes });
				input.value = (value || []).join(', ');
				return input;
			default: // products
				return productPicker(value || [], id);
		}
	}

	function enhance() {
		if (window.jQuery) { window.jQuery(document.body).trigger('wc-enhanced-select-init'); }
	}

	/** Chosen products as removable chips plus a search box (WooCommerce's own product search). */
	function productPicker(ids, id) {
		var names = cfg.products || (cfg.products = {});
		var chosen = ids.map(Number).filter(function (n) { return n > 0; });
		var chips = el('ul', { className: 'pagapress-rule-chips' });
		var search = el('input', { type: 'search', id: id, className: 'regular-text', placeholder: t.search, autocomplete: 'off' });
		var results = el('div', { className: 'pagapress-rule-results', 'aria-live': 'polite' });
		var wrap = el('div', { className: 'pagapress-rule-products' }, [chips, search, results]);
		var timer = null;

		function changed() { wrap.dispatchEvent(new window.Event('change', { bubbles: true })); }
		function draw() {
			chips.innerHTML = '';
			if (!chosen.length) { chips.appendChild(el('li', { className: 'description', text: t.noneChosen })); }
			chosen.forEach(function (pid) {
				var name = names[pid] || ('#' + pid);
				var x = el('button', { type: 'button', className: 'button-link pagapress-rule-chip__x', 'aria-label': (t.removeProduct || 'Remove %s').replace('%s', name), text: '×' });
				x.addEventListener('click', function () {
					chosen = chosen.filter(function (n) { return n !== pid; });
					draw(); changed(); search.focus();
				});
				chips.appendChild(el('li', { className: 'pagapress-rule-chip' }, [el('span', { text: name }), x]));
			});
		}
		search.addEventListener('input', function (e) {
			e.stopPropagation(); // typing a search is not a rule change
			window.clearTimeout(timer);
			var q = search.value.trim();
			if (q.length < 2) { results.innerHTML = ''; return; }
			timer = window.setTimeout(function () {
				var url = cfg.ajax + '?action=woocommerce_json_search_products_and_variations&security=' + encodeURIComponent(cfg.searchNonce || '') + '&term=' + encodeURIComponent(q);
				window.fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (list) {
					results.innerHTML = '';
					var found = Object.keys(list || {}).filter(function (k) { return chosen.indexOf(Number(k)) === -1; }).slice(0, 12);
					found.forEach(function (k) {
						var div = document.createElement('div');
						div.innerHTML = list[k]; // WooCommerce returns the name with HTML entities
						var name = div.textContent;
						var b = el('button', { type: 'button', className: 'button button-small', text: '+ ' + name, 'aria-label': (t.addProduct || 'Add %s').replace('%s', name) });
						b.addEventListener('click', function () {
							names[Number(k)] = name;
							chosen.push(Number(k));
							b.parentNode.removeChild(b);
							draw(); changed();
						});
						results.appendChild(b);
					});
					if (!found.length) { results.appendChild(el('span', { className: 'description', text: t.noProducts })); }
				}).catch(function () { results.innerHTML = ''; });
			}, 300);
		});
		search.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
		wrap.getValue = function () { return chosen.slice(); };
		draw();
		return wrap;
	}

	function readValue(kind, control) {
		if (typeof control.getValue === 'function') { return control.getValue(); }
		if (control.multiple) {
			return Array.prototype.filter.call(control.options, function (o) { return o.selected; }).map(function (o) { return o.value; });
		}
		if (kind === 'number') { return control.value === '' ? null : Number(control.value); }
		if (kind === 'bool') { return control.value === '1'; }
		var list = control.value.split(',').map(function (s) { return s.trim(); }).filter(Boolean);
		return kind === 'products' ? list.map(Number).filter(function (n) { return n > 0; }) : list;
	}

	function init() {
		var root = document.getElementById('pagapress-bump-rules');
		var json = document.getElementById('pagapress-bump-rules-json');
		if (!root || !json) { return; }
		var groups;
		try { groups = JSON.parse(json.value || '[]'); } catch (e) { groups = []; }
		if (!Array.isArray(groups)) { groups = []; }

		// The builder replaces the raw JSON field (kept as a no-JS fallback).
		json.hidden = true;
		var jsonLabel = document.querySelector('.pagapress-rules-json-label');
		if (jsonLabel) { jsonLabel.hidden = true; }

		function sync() {
			var out = [];
			Array.prototype.forEach.call(root.querySelectorAll('.pagapress-rule-group'), function (g) {
				var conds = [];
				Array.prototype.forEach.call(g.querySelectorAll('.pagapress-rule-cond'), function (c) {
					var type = c.querySelector('.pagapress-rule-type').value;
					var kind = (cfg.kinds || {})[type];
					var control = c.querySelector('.pagapress-rule-value');
					var value = control ? readValue(kind, control) : null;
					if (value !== null) { conds.push({ type: type, value: value }); }
				});
				if (conds.length) { out.push({ conditions: conds }); }
			});
			json.value = JSON.stringify(out);
		}

		function condRow(cond) {
			var n = ++uid;
			var typeSel = options(el('select', { className: 'pagapress-rule-type', id: 'pagapress-rule-type-' + n }), cfg.types, cond.type);
			var wrap = el('div', { className: 'pagapress-rule-cond' }, [
				el('label', { 'for': 'pagapress-rule-type-' + n, className: 'screen-reader-text', text: t.condition }),
				typeSel
			]);
			var valueWrap = el('span', { className: 'pagapress-rule-value-wrap' });
			function renderValue(value) {
				valueWrap.innerHTML = '';
				var kind = (cfg.kinds || {})[typeSel.value];
				var control = valueControl(kind, value, 'pagapress-rule-value-' + n);
				control.classList.add('pagapress-rule-value');
				valueWrap.appendChild(el('label', { 'for': 'pagapress-rule-value-' + n, className: 'screen-reader-text', text: t.value }));
				valueWrap.appendChild(control);
			}
			renderValue(cond.value);
			typeSel.addEventListener('change', function () { renderValue(undefined); enhance(); sync(); });
			var remove = el('button', { type: 'button', className: 'button-link pagapress-rule-remove', text: t.remove });
			remove.addEventListener('click', function () {
				var group = wrap.closest('.pagapress-rule-group');
				wrap.parentNode.removeChild(wrap);
				if (group && !group.querySelector('.pagapress-rule-cond')) { group.parentNode.removeChild(group); }
				refreshLabels();
				sync();
			});
			wrap.appendChild(valueWrap);
			wrap.appendChild(remove);
			return wrap;
		}

		function groupBox(group) {
			var list = el('div', { className: 'pagapress-rule-conds' });
			(group.conditions && group.conditions.length ? group.conditions : [{ type: 'subtotal_gte', value: '' }]).forEach(function (c) {
				list.appendChild(condRow(c));
			});
			var add = el('button', { type: 'button', className: 'button', text: t.addCondition });
			add.addEventListener('click', function () { list.appendChild(condRow({ type: 'subtotal_gte' })); refreshLabels(); enhance(); sync(); });
			var box = el('fieldset', { className: 'pagapress-rule-group' }, [el('legend', { text: t.group }), list, add]);
			return box;
		}

		function refreshLabels() {
			var gs = root.querySelectorAll('.pagapress-rule-group');
			Array.prototype.forEach.call(gs, function (g, i) {
				g.querySelector('legend').textContent = (i > 0 ? t.or + ' · ' : '') + t.group + ' ' + (i + 1);
				Array.prototype.forEach.call(g.querySelectorAll('.pagapress-rule-cond'), function (c, j) { c.setAttribute('data-and', j > 0 ? t.and : ''); });
			});
			empty.hidden = gs.length > 0;
		}

		var groupsWrap = el('div', { className: 'pagapress-rule-groups' });
		var empty = el('p', { className: 'description', text: t.empty });
		var addGroup = el('button', { type: 'button', className: 'button button-secondary', text: t.addGroup });
		addGroup.addEventListener('click', function () { groupsWrap.appendChild(groupBox({})); refreshLabels(); enhance(); sync(); });

		groups.forEach(function (g) { groupsWrap.appendChild(groupBox(g)); });
		root.appendChild(empty);
		root.appendChild(groupsWrap);
		root.appendChild(addGroup);
		root.addEventListener('change', sync);
		root.addEventListener('input', sync);
		// The search boxes report changes through jQuery only.
		if (window.jQuery) { window.jQuery(root).on('change', sync); }
		refreshLabels();
		enhance();

		var form = root.closest('form');
		if (form) { form.addEventListener('submit', sync); }
	}

	function initMedia() {
		document.addEventListener('click', function (e) {
			var btn = e.target.closest && e.target.closest('.pagapress-bump-media');
			if (!btn || !window.wp || !window.wp.media) { return; }
			e.preventDefault();
			var frame = window.wp.media({ title: t.chooseImage, multiple: false, library: { type: 'image' } });
			frame.on('select', function () {
				var att = frame.state().get('selection').first().toJSON();
				var input = document.getElementById(btn.getAttribute('data-target'));
				if (input) { input.value = att.id; input.dispatchEvent(new window.Event('input', { bubbles: true })); }
				var clear = document.querySelector('.pagapress-bump-media-clear');
				if (clear) { clear.hidden = false; }
				var preview = document.querySelector('.pagapress-bump-image-preview');
				if (preview && att.sizes) {
					var size = att.sizes.thumbnail || att.sizes.full;
					preview.innerHTML = '';
					preview.appendChild(el('img', { src: size.url, width: '48', height: '48', alt: '' }));
				}
			});
			frame.open();
		});
		document.addEventListener('click', function (e) {
			var clear = e.target.closest && e.target.closest('.pagapress-bump-media-clear');
			if (!clear) { return; }
			var input = document.getElementById('pagapress-bump-image');
			var preview = document.querySelector('.pagapress-bump-image-preview');
			input.value = '0';
			if (preview) { preview.innerHTML = ''; }
			clear.hidden = true;
			document.getElementById('pagapress-bump-image-choose').focus();
			input.dispatchEvent(new window.Event('input', { bubbles: true }));
		});
		document.addEventListener('click', function (e) {
			var link = e.target.closest && e.target.closest('.pagapress-confirm');
			if (link && !window.confirm(link.getAttribute('data-confirm') || t.confirm)) { e.preventDefault(); }
		});
	}

	/** Live preview: the server renders the real card for the values now in the form. Nothing is saved. */
	function initPreview() {
		var form = document.querySelector('.pagapress-bump-form');
		var pane = form && form.querySelector('.pagapress-bump-preview');
		if (!pane || !window.fetch || !window.FormData) { return; }
		var stage = pane.querySelector('.pagapress-bump-preview__stage');
		var note = pane.querySelector('.pagapress-bump-preview__note');
		var where = pane.querySelector('.pagapress-bump-preview__where');
		var ticket = 0;
		var timer = 0;

		function show(text, warn) {
			note.textContent = text || '';
			note.classList.toggle('is-warning', !!warn);
		}

		function load() {
			var mine = ++ticket;
			var data = new window.FormData(form);
			data.set('action', 'pagapress_bump_preview');
			data.set('preview_nonce', cfg.previewNonce || '');
			data.delete('_wpnonce');
			pane.setAttribute('aria-busy', 'true');
			if (!note.textContent) { show(t.previewLoading, false); }
			window.fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: data })
				.then(function (r) { return r.json(); })
				.then(function (res) {
					if (mine !== ticket) { return; } // A newer request is on its way.
					pane.removeAttribute('aria-busy');
					if (!res || !res.success) { show(t.previewFailed, true); return; }
					stage.innerHTML = res.data.html || '';
					where.textContent = res.data.where || '';
					show(res.data.note, res.data.warn);
				})
				.catch(function () {
					if (mine !== ticket) { return; }
					pane.removeAttribute('aria-busy');
					show(t.previewFailed, true);
				});
		}

		function soon() {
			window.clearTimeout(timer);
			timer = window.setTimeout(load, 400);
		}

		form.addEventListener('input', function (e) { if (!e.target.closest('.pagapress-bump-rules, #pagapress-bump-template')) { soon(); } });
		form.addEventListener('change', function (e) { if (!e.target.closest('.pagapress-bump-rules, #pagapress-bump-template')) { soon(); } });
		// The product search is a select2 control: it reports changes through jQuery only.
		if (window.jQuery) { window.jQuery('#pagapress-bump-offer').on('change', soon); }
		// The card in the preview can be ticked like the real one; it adds nothing to any cart.
		stage.addEventListener('change', function (e) {
			var card = e.target.closest('.pagapress-bump');
			if (card) { card.classList.toggle('is-checked', e.target.checked); }
			e.stopPropagation();
		});
		stage.addEventListener('input', function (e) { e.stopPropagation(); });

		var pick = document.getElementById('pagapress-bump-template');
		if (pick) {
			pick.addEventListener('change', function () {
				var tpl = (cfg.templates || {})[pick.value];
				if (!tpl) { return; }
				var fields = {
					'pagapress-bump-headline': tpl.headline,
					'pagapress-bump-desc': tpl.description,
					'pagapress-bump-cblabel': tpl.checkbox_label,
					'pagapress-bump-dtype': tpl.discount_type,
					'pagapress-bump-dvalue': tpl.discount_value,
					'pagapress-bump-slot': tpl.slot,
					'pagapress-bump-incart': tpl.require_in_cart ? 'only' : (tpl.exclude_in_cart === false ? 'show' : 'hide')
				};
				var written = ['pagapress-bump-headline', 'pagapress-bump-desc', 'pagapress-bump-cblabel'].some(function (id) {
					var f = document.getElementById(id);
					return f && f.value.trim() !== '';
				});
				if (written && !window.confirm(t.replace)) { pick.value = ''; return; }
				Object.keys(fields).forEach(function (id) {
					var f = document.getElementById(id);
					if (f) { f.value = fields[id]; }
				});
				// A template can set something that sits under "More options": show it.
				var more = form.querySelector('.pagapress-bump-more');
				if (more && fields['pagapress-bump-incart'] !== 'hide') { more.open = true; }
				load();
			});
		}
	}

	function boot() { init(); initMedia(); initPreview(); }
	if (document.readyState !== 'loading') { boot(); }
	else { document.addEventListener('DOMContentLoaded', boot); }
})(window, document);
