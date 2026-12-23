/**
 * PagaPress → Delivery editor: repeaters for time slots, pickup locations (with hours + own slots) and holidays.
 * Vanilla JS; saves JSON to REST pagapress/v1/delivery/config (X-WP-Nonce, manage_woocommerce).
 */
/* Settings: the lead time and its unit on one line ("How soon [2] days"). Without JavaScript they stay two rows. */
(function (document) {
	'use strict';
	var value = document.getElementById('pagapress-delivery-lead_value');
	var unit = document.getElementById('pagapress-delivery-lead_unit');
	if (!value || !unit) { return; }
	var row = unit.closest('tr');
	unit.setAttribute('aria-label', row.querySelector('label').textContent);
	value.parentNode.insertBefore(unit, value.nextSibling);
	value.parentNode.insertBefore(document.createTextNode(' '), unit);
	row.hidden = true;
})(document);

(function (window, document) {
	'use strict';

	var cfg = window.pagapressDeliveryAdmin;
	var root = document.getElementById('pagapress-delivery-editor');
	if (!cfg || !root) { return; }
	var t = cfg.i18n || {};
	var state = normalize(cfg.config || {});
	var uid = 0;
	var live;
	var D = window.pagapressDecimal;

	function normalize(c) {
		return {
			slots: (c.slots || []).slice(),
			locations: (c.locations || []).map(function (l) {
				var copy = Object.assign({}, l);
				copy.slots = (l.slots || []).slice();
				copy.hours = Object.assign({}, l.hours || {});
				copy.set_hours = Object.keys(copy.hours).length > 0;
				return copy;
			}),
			holidays: (c.holidays || []).slice()
		};
	}

	function sprintf(s, n) { return String(s || '').replace('%d', n); }

	function h(tag, attrs, children) {
		var n = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			var v = attrs[k];
			if (v === undefined || v === null || v === false) { return; }
			if (k === 'text') { n.textContent = v; }
			else if (k === 'on') { Object.keys(v).forEach(function (ev) { n.addEventListener(ev, v[ev]); }); }
			else if (k === 'checked' || k === 'value') { n[k] = v; }
			else { n.setAttribute(k, v === true ? '' : v); }
		});
		(children || []).forEach(function (c) { if (c) { n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); } });
		return n;
	}

	function announce(msg) {
		if (!live) { return; }
		live.textContent = '';
		window.setTimeout(function () { live.textContent = msg; }, 50);
	}

	function field(label, input, cls) {
		var id = 'kd-' + (++uid);
		input.id = id;
		return h('p', { 'class': 'pagapress-dl-field ' + (cls || '') }, [h('label', { 'for': id, text: label }), input]);
	}

	function bind(obj, key, type) {
		return function (e) {
			var el = e.target;
			if (type === 'checkbox') { obj[key] = el.checked; }
			else if (type === 'number') { obj[key] = el.value === '' ? 0 : Number(el.value); }
			else if (type === 'amount') { obj[key] = D.parse(el.value) || 0; }
			else { obj[key] = el.value; }
		};
	}

	function input(obj, key, type, extra) {
		var attrs = Object.assign({ type: type || 'text', on: { input: bind(obj, key, type), change: bind(obj, key, type) } }, extra || {});
		if (type === 'checkbox') { attrs.checked = !!obj[key]; } else { attrs.value = obj[key] === undefined || obj[key] === null ? '' : String(obj[key]); }
		if (type === 'amount') { attrs = Object.assign(attrs, D.attrs({ 'class': 'pagapress-decimal', value: D.show(obj[key]) })); }
		return h('input', attrs);
	}

	function weekdaysPicker(obj, legend) {
		obj.weekdays = obj.weekdays || [];
		var fs = h('fieldset', { 'class': 'pagapress-dl-weekdays' }, [h('legend', { text: legend })]);
		Object.keys(cfg.weekdays).forEach(function (d) {
			var day = parseInt(d, 10);
			var cb = h('input', {
				type: 'checkbox', checked: obj.weekdays.indexOf(day) !== -1, on: {
					change: function (e) {
						var i = obj.weekdays.indexOf(day);
						if (e.target.checked && i === -1) { obj.weekdays.push(day); }
						if (!e.target.checked && i !== -1) { obj.weekdays.splice(i, 1); }
					}
				}
			});
			fs.appendChild(h('label', { 'class': 'pagapress-dl-day' }, [cb, ' ' + cfg.weekdays[d]]));
		});
		return fs;
	}

	function removeButton(list, index, onDone, name) {
		return h('button', {
			type: 'button', 'class': 'button-link button-link-delete pagapress-dl-remove', text: t.remove,
			'aria-label': t.remove + ': ' + name,
			on: { click: function () { list.splice(index, 1); onDone(); announce(t.removed); } }
		});
	}

	/* --- slots ----------------------------------------------------- */

	function slotRows(list, container, addLabel) {
		function render(focusLast) {
			container.textContent = '';
			if (!list.length) { container.appendChild(h('p', { 'class': 'description', text: t.none })); }
			list.forEach(function (slot, i) {
				var name = sprintf(t.slotN, i + 1);
				var fs = h('fieldset', { 'class': 'pagapress-dl-row' }, [
					h('legend', { text: name }),
					h('div', { 'class': 'pagapress-dl-grid' }, [
						field(t.start, input(slot, 'start', 'time', { required: true })),
						field(t.end, input(slot, 'end', 'time', { required: true })),
						field(t.capacity, input(slot, 'capacity', 'number', { min: 0, step: 1 })),
						field(t.fee + ' (' + cfg.currency + ')', input(slot, 'fee', 'amount')),
						field(t.label, input(slot, 'label', 'text', { maxlength: 80 }), 'pagapress-dl-wide')
					]),
					weekdaysPicker(slot, t.weekdays),
					removeButton(list, i, function () { render(false); }, name)
				]);
				container.appendChild(fs);
			});
			if (focusLast) {
				var rows = container.querySelectorAll('.pagapress-dl-row');
				var last = rows[rows.length - 1];
				if (last) { last.querySelector('input').focus(); }
			}
		}
		var add = h('button', {
			type: 'button', 'class': 'button', text: addLabel || t.addSlot,
			on: { click: function () { list.push({ id: '', start: '09:00', end: '12:00', capacity: 0, fee: 0, label: '', weekdays: [] }); render(true); announce(t.added); } }
		});
		render(false);
		return add;
	}

	/* --- locations ------------------------------------------------- */

	function hoursTable(loc) {
		var table = h('table', { 'class': 'widefat pagapress-dl-hours' }, [
			h('caption', { text: t.hours }),
			h('thead', {}, [h('tr', {}, [h('th', { scope: 'col', text: '' }), h('th', { scope: 'col', text: t.open }), h('th', { scope: 'col', text: t.close }), h('th', { scope: 'col', text: t.closed })])])
		]);
		var body = h('tbody');
		var fresh = !Object.keys(loc.hours).length; // Nothing set yet: start with every day open.
		Object.keys(cfg.weekdays).forEach(function (d) {
			// Saved hours are [open, close]; after the first draw they are the row being edited.
			var cur = loc.hours[d];
			var row = Array.isArray(cur) ? { open: cur[0], close: cur[1], closed: false } : (cur || { open: '09:00', close: '17:00', closed: !fresh });
			loc.hours[d] = row;
			var open = h('input', { type: 'time', value: row.open, 'aria-label': cfg.weekdays[d] + ' ' + t.open, on: { input: function (e) { row.open = e.target.value; } } });
			var close = h('input', { type: 'time', value: row.close, 'aria-label': cfg.weekdays[d] + ' ' + t.close, on: { input: function (e) { row.close = e.target.value; } } });
			var closed = h('input', {
				type: 'checkbox', checked: row.closed, 'aria-label': cfg.weekdays[d] + ' ' + t.closed,
				on: { change: function (e) { row.closed = e.target.checked; open.disabled = close.disabled = row.closed; } }
			});
			open.disabled = close.disabled = row.closed;
			body.appendChild(h('tr', {}, [h('th', { scope: 'row', text: cfg.weekdays[d] }), h('td', {}, [open]), h('td', {}, [close]), h('td', {}, [closed])]));
		});
		table.appendChild(body);
		return table;
	}

	/** Opening hours are optional: without them the location follows the delivery weekdays, which is what gets saved. */
	function hoursBox(loc) {
		var box = h('div', { 'class': 'pagapress-dl-hours-box' });
		var slot = h('div');
		function draw() {
			slot.textContent = '';
			if (loc.set_hours) { slot.appendChild(hoursTable(loc)); }
		}
		var toggle = input(loc, 'set_hours', 'checkbox');
		toggle.addEventListener('change', draw);
		box.appendChild(field(t.setHours, toggle));
		box.appendChild(h('p', { 'class': 'description', text: t.setHoursHelp }));
		box.appendChild(slot);
		draw();
		return box;
	}

	function locationRows(container) {
		var list = state.locations;
		function render(focusLast) {
			container.textContent = '';
			if (!list.length) { container.appendChild(h('p', { 'class': 'description', text: t.none })); }
			list.forEach(function (loc, i) {
				if (loc.enabled === undefined) { loc.enabled = true; }
				loc.slots = loc.slots || [];
				loc.hours = loc.hours || {};
				var name = loc.name || sprintf(t.locationN, i + 1);
				var slotsBox = h('div', { 'class': 'pagapress-dl-rows' });
				var addSlot = slotRows(loc.slots, slotsBox);
				var fs = h('fieldset', { 'class': 'pagapress-dl-row pagapress-dl-location' }, [
					h('legend', { text: sprintf(t.locationN, i + 1) }),
					h('div', { 'class': 'pagapress-dl-grid' }, [
						field(t.name, input(loc, 'name', 'text', { required: true, maxlength: 120 }), 'pagapress-dl-wide'),
						field(t.enabled, input(loc, 'enabled', 'checkbox')),
						field(t.leadHours, input(loc, 'lead_hours', 'number', { min: 0, step: 1 })),
						field(t.cutoff, input(loc, 'cutoff', 'time')),
						field(t.dayCapacity, input(loc, 'day_capacity', 'number', { min: 0, step: 1 }))
					]),
					field(t.address, (function () {
						var ta = h('textarea', { rows: 2, 'class': 'large-text', on: { input: function (e) { loc.address = e.target.value; } } });
						ta.value = loc.address || '';
						return ta;
					})(), 'pagapress-dl-wide'),
					hoursBox(loc),
					h('h4', { text: t.pickupSlots }),
					slotsBox,
					addSlot,
					h('p', {}, [removeButton(list, i, function () { render(false); }, name)])
				]);
				container.appendChild(fs);
			});
			if (focusLast) {
				var rows = container.querySelectorAll('.pagapress-dl-location');
				var last = rows[rows.length - 1];
				if (last) { last.querySelector('input').focus(); }
			}
		}
		var add = h('button', {
			type: 'button', 'class': 'button', text: t.addLocation,
			on: { click: function () { list.push({ id: '', name: '', address: '', enabled: true, lead_hours: 2, cutoff: '', day_capacity: 0, hours: {}, set_hours: false, slots: [] }); render(true); announce(t.added); } }
		});
		render(false);
		return add;
	}

	/* --- holidays -------------------------------------------------- */

	function holidayRows(container) {
		var list = state.holidays;
		function render(focusLast) {
			container.textContent = '';
			if (!list.length) { container.appendChild(h('p', { 'class': 'description', text: t.none })); }
			list.forEach(function (hol, i) {
				var name = sprintf(t.holidayN, i + 1);
				container.appendChild(h('fieldset', { 'class': 'pagapress-dl-row' }, [
					h('legend', { text: name }),
					h('div', { 'class': 'pagapress-dl-grid' }, [
						field(t.from, input(hol, 'from', 'date', { required: true })),
						field(t.to, input(hol, 'to', 'date')),
						field(t.recurring, input(hol, 'recurring', 'checkbox')),
						field(t.label, input(hol, 'label', 'text', { maxlength: 80 }), 'pagapress-dl-wide')
					]),
					removeButton(list, i, function () { render(false); }, name)
				]));
			});
			if (focusLast) {
				var rows = container.querySelectorAll('.pagapress-dl-row');
				var last = rows[rows.length - 1];
				if (last) { last.querySelector('input').focus(); }
			}
		}
		var add = h('button', {
			type: 'button', 'class': 'button', text: t.addHoliday,
			on: { click: function () { list.push({ from: '', to: '', recurring: false, label: '' }); render(true); announce(t.added); } }
		});
		render(false);
		return add;
	}

	/* --- save ------------------------------------------------------ */

	function payload() {
		return {
			slots: state.slots,
			holidays: state.holidays,
			locations: state.locations.map(function (l) {
				var hours = {};
				Object.keys(l.set_hours ? l.hours : {}).forEach(function (d) {
					var r = l.hours[d];
					if (r && !r.closed) { hours[d] = { open: r.open, close: r.close }; }
				});
				var out = Object.assign({}, l, { hours: hours });
				delete out.set_hours;
				return out;
			})
		};
	}

	/** Hours that cannot be saved as shown: '' when all is well. */
	function hoursProblem() {
		var msg = '';
		state.locations.forEach(function (l, i) {
			if (msg || !l.set_hours || l.enabled === false) { return; }
			var name = l.name || sprintf(t.locationN, i + 1);
			var openDays = Object.keys(l.hours).filter(function (d) { return !l.hours[d].closed; });
			if (!openDays.length) { msg = String(t.allClosed).replace('%s', name); return; }
			openDays.forEach(function (d) {
				var r = l.hours[d];
				if (!msg && !(r.open && r.close && r.close > r.open)) { msg = String(t.badHours).replace('%1$s', name).replace('%2$s', cfg.weekdays[d]); }
			});
		});
		return msg;
	}

	function build() {
		root.textContent = '';
		live = h('div', { 'class': 'screen-reader-text', 'aria-live': 'polite', 'aria-atomic': 'true' });
		var status = h('p', { 'class': 'pagapress-dl-status', role: 'status' });

		var slotsBox = h('div', { 'class': 'pagapress-dl-rows' });
		var addSlot = slotRows(state.slots, slotsBox);
		var locBox = h('div', { 'class': 'pagapress-dl-rows' });
		var addLoc = locationRows(locBox);
		var holBox = h('div', { 'class': 'pagapress-dl-rows' });
		var addHol = holidayRows(holBox);

		var save = h('button', { type: 'submit', 'class': 'button button-primary', text: t.save });
		var form = h('form', { 'class': 'pagapress-dl-form', novalidate: true }, [
			h('section', { 'aria-labelledby': 'kd-h-slots' }, [h('h2', { id: 'kd-h-slots', text: t.slots }), h('p', { 'class': 'description', text: t.slotsHelp }), slotsBox, addSlot]),
			h('section', { 'aria-labelledby': 'kd-h-locs' }, [h('h2', { id: 'kd-h-locs', text: t.locations }), h('p', { 'class': 'description', text: t.locationsHelp }), locBox, addLoc]),
			h('section', { 'aria-labelledby': 'kd-h-hols' }, [h('h2', { id: 'kd-h-hols', text: t.holidays }), h('p', { 'class': 'description', text: t.holidaysHelp }), holBox, addHol]),
			h('p', { 'class': 'submit' }, [save, ' ', status])
		]);

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var problem = hoursProblem();
			if (problem) { status.textContent = problem; return; }
			var wrong = D.wrong(form);
			if (wrong) { status.textContent = wrong.title; wrong.focus(); return; }
			save.disabled = true;
			status.textContent = t.saving;
			fetch(cfg.rest, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
				body: JSON.stringify(payload())
			}).then(function (r) {
				return r.json().then(function (j) { if (!r.ok) { throw j; } return j; });
			}).then(function (res) {
				state = normalize(res.config || {});
				build();
				var st = root.querySelector('.pagapress-dl-status');
				if (st) { st.textContent = t.saved; }
				var btn = root.querySelector('.pagapress-dl-form button[type="submit"]');
				if (btn) { btn.focus(); }
			}).catch(function (err) {
				save.disabled = false;
				status.textContent = (err && err.message) || t.error;
			});
		});

		root.appendChild(live);
		root.appendChild(form);
	}

	build();
})(window, document);
