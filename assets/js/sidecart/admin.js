/**
 * Side cart settings: the five reward goals as one small table, and the Copy button of the cart icon shortcode.
 * Without JavaScript the goals stay ordinary settings rows.
 */
(function (window, document) {
	'use strict';

	var data = window.pagapressSidecartAdmin || {};
	var i18n = data.i18n || {};
	var MAX = 5;

	function el(tag, cls, text) {
		var node = document.createElement(tag);
		if (cls) { node.className = cls; }
		if (text) { node.textContent = text; }
		return node;
	}

	function field(i, name) {
		return document.getElementById('pagapress-sidecart-tier' + i + '_' + name);
	}

	/** Copy the shortcode; where the browser does not allow it, select it so it can be copied by hand. */
	document.addEventListener('click', function (e) {
		var button = e.target.closest ? e.target.closest('.pagapress-copy') : null;
		if (!button) { return; }
		var label = button.textContent;
		var done = function () {
			button.textContent = button.getAttribute('data-done');
			if (window.wp && window.wp.a11y) { window.wp.a11y.speak(button.textContent); }
			window.setTimeout(function () { button.textContent = label; }, 2000);
		};
		var select = function () {
			var code = button.parentNode.querySelector('code');
			if (!code) { return; }
			var range = document.createRange();
			range.selectNodeContents(code);
			window.getSelection().removeAllRanges();
			window.getSelection().addRange(range);
			try { if (document.execCommand('copy')) { done(); } } catch (err) { /* selected: copy by hand */ }
		};
		if (window.navigator.clipboard) {
			window.navigator.clipboard.writeText(button.getAttribute('data-copy')).then(done, select);
		} else {
			select();
		}
	});

	var enabled = document.getElementById('pagapress-sidecart-rewards_enabled');
	if (!enabled || !field(1, 'type')) { return; }
	var table = enabled.closest('table');
	var form = enabled.closest('form');
	var goals = el('div', 'paga-goals');
	var head = el('div', 'paga-goals__head');
	[i18n.reaches, i18n.reward, i18n.value, i18n.text, ''].forEach(function (text) { head.appendChild(el('span', '', text)); });
	head.setAttribute('aria-hidden', 'true');
	goals.appendChild(head);
	var rows = [];

	function cell(label, controls) {
		var box = el('div', 'paga-goals__cell');
		box.appendChild(el('span', 'paga-goals__label', label));
		controls.forEach(function (c) { box.appendChild(c); });
		return box;
	}

	/** The select2 box of a search field stays next to it. */
	function withWidgets(input) {
		var list = [input];
		var next = input.nextElementSibling;
		if (next && next.classList.contains('select2-container')) { list.push(next); }
		return list;
	}

	function build(i) {
		var amount = field(i, 'amount');
		var type = field(i, 'type');
		var value = field(i, 'value');
		var gift = field(i, 'gift');
		var text = field(i, 'label');
		if (!amount || !type || !value || !gift || !text) { return; }
		var old = [amount, type, value, gift, text].map(function (input) {
			var row = input.closest('tr');
			var label = row.querySelector('th label');
			input.setAttribute('aria-label', label ? label.textContent : '');
			return row;
		});

		var row = el('div', 'paga-goals__row');
		row.setAttribute('role', 'group');
		var title = (i18n.goal || '%d').replace('%d', i);
		row.setAttribute('aria-label', title);
		row.appendChild(el('span', 'paga-goals__title', title));

		var unit = el('span', 'paga-goals__unit', data.currency);
		var zone = el('span', 'paga-goals__note', i18n.zoneNote);
		var amountCell = cell(i18n.reaches, [amount, unit, zone]);
		var typeCell = cell(i18n.reward, [type]);
		var valueUnit = el('span', 'paga-goals__unit');
		var nothing = el('span', 'paga-goals__note', i18n.none);
		var giftBox = el('div', 'paga-goals__gift');
		giftBox.style.width = '100%';
		withWidgets(gift).forEach(function (node) { giftBox.appendChild(node); });
		var valueCell = cell(i18n.value, [value, valueUnit, giftBox, nothing]);
		var textCell = cell(i18n.text, [text]);
		var remove = el('button', 'button-link paga-goals__remove', i18n.remove);
		remove.type = 'button';
		remove.setAttribute('aria-label', i18n.remove + ': ' + title);
		row.appendChild(amountCell);
		row.appendChild(typeCell);
		row.appendChild(valueCell);
		row.appendChild(textCell);
		row.appendChild(remove);
		goals.appendChild(row);
		old.forEach(function (tr) { tr.parentNode.removeChild(tr); });

		var last = type.value;
		function sync() {
			var t = type.value;
			// A percent is not an amount, and neither is a product: start again when the reward changes its kind.
			if (t !== last) {
				value.value = '0';
				last = t;
			}
			var isZone = t === data.zoneType;
			amount.hidden = unit.hidden = isZone;
			zone.hidden = !isZone;
			var number = t === 'percent_discount' || t === 'fixed_discount';
			value.hidden = valueUnit.hidden = !number;
			value.max = t === 'percent_discount' ? '100' : '';
			valueUnit.textContent = t === 'percent_discount' ? '%' : data.currency;
			giftBox.hidden = t !== 'free_gift';
			nothing.hidden = t !== 'free_shipping' && !isZone;
		}
		type.addEventListener('change', sync);
		sync();

		var used = type.value !== '' || Number(amount.value) > 0 || text.value !== '';
		row.hidden = i > 1 && !used;
		remove.addEventListener('click', function () {
			amount.value = '0';
			type.value = '';
			value.value = '0';
			text.value = '';
			if (window.jQuery) { window.jQuery(gift).val(null).trigger('change'); }
			gift.value = '';
			sync();
			row.hidden = rows.filter(function (r) { return !r.hidden; }).length > 1;
			update();
			(row.hidden ? add : type).focus();
		});
		rows.push(row);
	}

	var add = el('button', 'button paga-goals__add', i18n.add);
	add.type = 'button';

	function update() {
		add.hidden = rows.every(function (r) { return !r.hidden; });
	}

	add.addEventListener('click', function () {
		var next = rows.filter(function (r) { return r.hidden; })[0];
		if (!next) { return; }
		// A new goal goes under the ones already there.
		goals.insertBefore(next, add);
		next.hidden = false;
		update();
		next.querySelector('select').focus();
	});

	for (var i = 1; i <= MAX; i++) { build(i); }
	goals.appendChild(add);
	table.parentNode.insertBefore(goals, table.nextSibling);
	update();

	var offer = null;
	if (data.offer) {
		offer = el('p', 'paga-goals__offer notice notice-info inline', data.offer);
		var use = el('button', 'button button-secondary', i18n.show);
		use.type = 'button';
		offer.appendChild(use);
		goals.parentNode.insertBefore(offer, goals);
		use.addEventListener('click', function () {
			var type = field(1, 'type');
			type.value = data.zoneType;
			type.dispatchEvent(new Event('change', { bubbles: true }));
			offer.hidden = true;
			rows[0].hidden = false;
			type.focus();
		});
	}

	/* Everything about rewards shows only while the bar is on, the folded extras too. */
	var more = document.getElementById('pagapress-sidecart-rewards_basis');
	var fold = more ? more.closest('details') : null;
	function toggle() {
		goals.hidden = !enabled.checked;
		if (offer && !goals.hidden && field(1, 'type').value === '') { offer.hidden = false; } else if (offer) { offer.hidden = true; }
		if (fold) { fold.hidden = !enabled.checked; }
	}
	form.addEventListener('change', toggle);
	toggle();
})(window, document);
