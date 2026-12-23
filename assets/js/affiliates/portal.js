/**
 * PagaPress affiliate dashboard (My Account → Affiliate). Renders from the uncached REST endpoint
 * pagapress/v1/affiliate/me. Vanilla JS; all data is inserted with textContent (no HTML injection).
 * Every text comes from PHP.
 */
(function (w, d) {
	'use strict';

	var cfg = w.pagapressAffPortal || {};
	var t = cfg.i18n || {};
	var root = d.getElementById('pagapress-aff-portal');
	if (!root || !cfg.rest || !w.fetch) { return; }
	var body = root.querySelector('.pagapress-aff-portal__body');
	var loading = root.querySelector('.pagapress-aff-portal__loading');
	var live = d.getElementById('pagapress-aff-live');
	var uid = 0;

	function el(tag, attrs, children) {
		var n = d.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'text') { n.textContent = attrs[k]; }
			else if (k === 'className') { n.className = attrs[k]; }
			else if (attrs[k] !== null && attrs[k] !== undefined && attrs[k] !== false) { n.setAttribute(k, attrs[k]); }
		});
		(children || []).forEach(function (c) { if (c) { n.appendChild(typeof c === 'string' ? d.createTextNode(c) : c); } });
		return n;
	}

	function announce(msg) {
		if (!live) { return; }
		live.textContent = '';
		w.setTimeout(function () { live.textContent = msg; }, 50);
	}

	/* Amounts, numbers and codes keep their own reading direction inside right-to-left text. */
	function bdi(text) {
		return el('bdi', { text: String(text) });
	}

	function copyField(label, value) {
		var id = 'pagapress-aff-f' + (++uid);
		var input = el('input', { type: 'text', id: id, value: value, readonly: 'readonly', dir: 'ltr', className: 'input-text pagapress-aff-copy__input' });
		var btn = el('button', { type: 'button', className: 'button pagapress-aff-copy__btn', 'aria-describedby': id, text: t.copy });
		btn.addEventListener('click', function () {
			var done = function () {
				announce(t.copied);
				btn.textContent = t.copied;
				w.setTimeout(function () { btn.textContent = t.copy; }, 2000);
			};
			var old = function () {
				input.select();
				try { d.execCommand('copy'); done(); } catch (e) { /* The text stays selected. */ }
			};
			if (w.navigator.clipboard && w.isSecureContext) {
				w.navigator.clipboard.writeText(input.value).then(done, old);
			} else {
				old();
			}
		});
		return el('div', { className: 'pagapress-aff-copy' }, [el('label', { 'for': id, text: label }), el('div', { className: 'pagapress-aff-copy__row' }, [input, btn])]);
	}

	function section(title, children) {
		var id = 'pagapress-aff-s' + (++uid);
		return el('section', { className: 'pagapress-aff-section', 'aria-labelledby': id }, [el('h3', { id: id, text: title })].concat(children));
	}

	/* A row is a list of cells; a cell is a text or a list of elements. On phones each row becomes a block. */
	function table(caption, headers, rows) {
		var thead = el('thead', {}, [el('tr', {}, headers.map(function (h) { return el('th', { scope: 'col', text: h }); }))]);
		var tbody = el('tbody', {}, rows.map(function (r) {
			return el('tr', {}, r.map(function (c, i) {
				return el('td', { 'data-title': headers[i] }, [el('span', { className: 'pagapress-aff-cell' }, Array.isArray(c) ? c : [bdi(c)])]);
			}));
		}));
		return el('table', { className: 'shop_table pagapress-aff-table' }, [el('caption', { className: 'pagapress-aff-sr', text: caption }), thead, tbody]);
	}

	function listOr(title, rows, headers, empty) {
		return section(title, rows.length ? [table(title, headers, rows)] : [el('p', { text: empty })]);
	}

	/*
	 * The page of this shop that was typed: "shop.com/shirts", "/shirts" or the full address, with or without "www.".
	 * Null for any other address.
	 */
	function pageOf(text, home) {
		var plain = function (host) { return host.toLowerCase().replace(/^www\./, ''); };
		var start = text.split(/[\/?#]/)[0];
		var url;
		// "shop.com/page" is a full address without its beginning; "page.html" and "index.php/page" are pages of this shop.
		var domain = plain(start) === plain(home.host) || (start.indexOf('.') > 0 && !/\.(php|html?)$/i.test(start));
		if (!/^[a-z][a-z0-9+.-]*:\/\//i.test(text) && domain) { text = home.protocol + '//' + text; }
		try { url = new URL(text || home.href, home.href); } catch (e) { return null; }
		if (plain(url.host) !== plain(home.host) || !/^https?:$/.test(url.protocol)) { return null; }
		url.protocol = home.protocol;
		url.host = home.host;
		return url;
	}

	function generator(data) {
		var urlId = 'pagapress-aff-g-url', campId = 'pagapress-aff-g-camp', subId = 'pagapress-aff-g-sub', errId = 'pagapress-aff-g-err';
		var url = el('input', { type: 'url', id: urlId, className: 'input-text', dir: 'ltr', placeholder: data.home, 'aria-describedby': errId });
		var camp = el('input', { type: 'text', id: campId, className: 'input-text', maxlength: '100' });
		var sub = el('input', { type: 'text', id: subId, className: 'input-text', maxlength: '100' });
		var err = el('p', { id: errId, className: 'pagapress-aff-error', role: 'alert' });
		var out = el('div', { className: 'pagapress-aff-generated' });
		var form = el('form', { className: 'pagapress-aff-generator', novalidate: 'novalidate' }, [
			el('p', {}, [el('label', { 'for': urlId, text: t.pageUrl }), url]),
			el('p', {}, [el('label', { 'for': campId, text: t.campaign }), camp]),
			el('p', {}, [el('label', { 'for': subId, text: t.subId }), sub]),
			el('p', {}, [el('button', { type: 'submit', className: 'button', text: t.generate })]),
			err,
			out
		]);
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			err.textContent = '';
			var base = pageOf(url.value.trim(), new URL(data.home));
			if (!base) {
				err.textContent = t.badUrl;
				url.setAttribute('aria-invalid', 'true');
				url.focus();
				return;
			}
			url.removeAttribute('aria-invalid');
			base.searchParams.set(data.param, data.slug);
			if (camp.value.trim()) { base.searchParams.set('utm_campaign', camp.value.trim()); }
			if (sub.value.trim()) { base.searchParams.set('sub', sub.value.trim()); }
			out.textContent = '';
			out.appendChild(copyField(t.generated, base.toString()));
			announce(t.generated);
		});
		return el('details', { className: 'pagapress-aff-more' }, [el('summary', { text: t.generator }), form]);
	}

	/* One small form that saves one field of the affiliate. */
	function saveForm(id, label, input, key, help) {
		var msg = el('p', { id: id + '-msg', className: 'pagapress-aff-error', role: 'alert' });
		var saved = el('span', { className: 'pagapress-aff-saved', role: 'status' });
		var btn = el('button', { type: 'submit', className: 'button', text: t.save });
		input.setAttribute('aria-describedby', (help ? id + '-help ' : '') + id + '-msg');
		var form = el('form', { className: 'pagapress-aff-save', novalidate: 'novalidate' }, [
			el('p', {}, [el('label', { 'for': id, text: label }), input, help ? el('span', { id: id + '-help', className: 'pagapress-aff-note', text: help }) : null]),
			el('p', {}, [btn, ' ', saved]),
			msg
		]);
		input.addEventListener('input', function () { saved.textContent = ''; });
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			if (btn.disabled) { return; }
			btn.disabled = true;
			msg.textContent = '';
			saved.textContent = '';
			var payload = {};
			payload[key] = input.value.trim();
			request('POST', payload).then(function (j) {
				input.removeAttribute('aria-invalid');
				if (typeof j[key] === 'string') { input.value = j[key]; }
				saved.textContent = t.saved;
			}).catch(function (er) {
				input.setAttribute('aria-invalid', 'true');
				msg.textContent = (er && er.message) || t.failed;
			}).then(function () { btn.disabled = false; });
		});
		return form;
	}

	function render(data) {
		var s = data.stats || {};
		var money = data.stats_text || {};
		body.textContent = '';

		body.appendChild(section(t.yourLinks, [copyField(t.yourLink, data.link), copyField(t.shortLink, data.pretty), generator(data)]));

		body.appendChild(section(t.coupons, data.coupons && data.coupons.length ? [el('ul', { className: 'pagapress-aff-coupons' }, data.coupons.map(function (c) {
			return el('li', {}, [el('code', { dir: 'ltr', text: c.code }), ' ', el('bdi', { text: '(' + c.discount + ')' })]);
		}))] : [el('p', { text: t.noCoupons })]));

		var stats = [
			[t.clicks, String(s.clicks || 0)],
			[t.conversions, String(s.conversions || 0)],
			[t.pending, money.pending],
			[t.approved, money.approved],
			s.being_paid > 0 ? [t.beingPaid, money.being_paid] : null,
			[t.paid, money.paid]
		].filter(Boolean);
		body.appendChild(section(t.stats, [el('dl', { className: 'pagapress-aff-stats' }, stats.map(function (p) {
			return el('div', { className: 'pagapress-aff-stat' }, [el('dt', { text: p[0] }), el('dd', {}, [bdi(p[1])])]);
		})), money.owed ? el('p', { className: 'pagapress-aff-note', text: money.owed }) : null, el('p', { className: 'pagapress-aff-note' }, [t.minPayout + ' ', bdi(data.min_payout_text)])]));

		body.appendChild(listOr(t.commissions, (data.commissions || []).map(function (c) {
			return [
				'#' + c.order,
				c.date,
				c.order_amount_text,
				c.amount_text,
				[el('span', { text: c.status_label }), c.note ? el('span', { className: 'pagapress-aff-takenback', text: c.note }) : null]
			];
		}), [t.order, t.date, t.orderAmount, t.commission, t.status], t.noCommission));

		if (data.changes && data.changes.length) {
			body.appendChild(listOr(t.changes, data.changes.map(function (c) {
				return [c.date, c.what, c.amount_text];
			}), [t.date, t.what, t.amount], ''));
		}

		body.appendChild(listOr(t.payouts, (data.payouts || []).map(function (p) {
			return [p.date, p.amount_text, p.method, p.state, p.reference || '—'];
		}), [t.date, t.amount, t.method, t.status, t.reference], t.noPayouts));

		var details = el('textarea', { id: 'pagapress-aff-details', className: 'input-text', rows: '4', maxlength: '500', dir: 'auto' });
		details.value = data.payment_details || '';
		var email = el('input', { type: 'email', id: 'pagapress-aff-payout-email', className: 'input-text', dir: 'ltr', value: data.payout_email || '', autocomplete: 'email', required: 'required' });
		body.appendChild(section(t.gettingPaid, [
			saveForm('pagapress-aff-details', t.howToPay, details, 'payment_details', t.howToPayHelp),
			saveForm('pagapress-aff-payout-email', t.payoutEmail, email, 'payout_email', '')
		]));

		loading.hidden = true;
		body.hidden = false;
		root.setAttribute('aria-busy', 'false');
	}

	function request(method, payload) {
		return w.fetch(cfg.rest, {
			method: method,
			credentials: 'same-origin',
			cache: 'no-store',
			headers: { 'X-WP-Nonce': cfg.nonce, 'Content-Type': 'application/json' },
			body: payload ? JSON.stringify(payload) : undefined
		}).then(function (r) {
			return r.json().then(function (j) {
				if (!r.ok) { throw { message: j && j.message }; }
				return j;
			});
		});
	}

	request('GET').then(render).catch(function () {
		loading.textContent = t.error;
		root.setAttribute('aria-busy', 'false');
	});
}(window, document));
