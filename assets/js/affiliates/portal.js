/**
 * PagaPress affiliate dashboard (My Account → Affiliate). Renders from the uncached REST endpoint
 * pagapress/v1/affiliate/me. Vanilla JS; all data is inserted with textContent (no HTML injection).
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

	function money(amount, cur) {
		var c = cur || {};
		var dec = typeof c.decimals === 'number' ? c.decimals : 2;
		var num = Number(amount || 0).toFixed(dec);
		try {
			return new Intl.NumberFormat(d.documentElement.lang || undefined, { style: 'currency', currency: c.code || 'USD', minimumFractionDigits: dec, maximumFractionDigits: dec }).format(Number(num));
		} catch (e) {
			return (c.format || '%1$s%2$s').replace('%1$s', c.symbol || '').replace('%2$s', num).replace(/&nbsp;/g, ' ');
		}
	}

	function copyField(label, value) {
		var id = 'pagapress-aff-f' + (++uid);
		var input = el('input', { type: 'text', id: id, value: value, readonly: 'readonly', className: 'input-text pagapress-aff-copy__input' });
		var btn = el('button', { type: 'button', className: 'button pagapress-aff-copy__btn', 'aria-describedby': id, text: t.copy || 'Copy' });
		btn.addEventListener('click', function () {
			var done = function () { announce(t.copied || 'Copied'); };
			if (w.navigator.clipboard && w.isSecureContext) {
				w.navigator.clipboard.writeText(input.value).then(done, function () { input.select(); d.execCommand('copy'); done(); });
			} else {
				input.select();
				try { d.execCommand('copy'); } catch (e) { /* ignore */ }
				done();
			}
		});
		return el('div', { className: 'pagapress-aff-copy' }, [el('label', { 'for': id, text: label }), el('div', { className: 'pagapress-aff-copy__row' }, [input, btn])]);
	}

	function section(title, children) {
		var id = 'pagapress-aff-s' + (++uid);
		return el('section', { className: 'pagapress-aff-section', 'aria-labelledby': id }, [el('h3', { id: id, text: title })].concat(children));
	}

	function table(caption, headers, rows) {
		var thead = el('thead', {}, [el('tr', {}, headers.map(function (h) { return el('th', { scope: 'col', text: h }); }))]);
		var tbody = el('tbody', {}, rows.map(function (r) { return el('tr', {}, r.map(function (c, i) { return el('td', { 'data-title': headers[i], text: String(c) }); })); }));
		return el('div', { className: 'pagapress-aff-table-wrap' }, [el('table', { className: 'shop_table shop_table_responsive pagapress-aff-table' }, [el('caption', { className: 'pagapress-aff-sr', text: caption }), thead, tbody])]);
	}

	function generator(data) {
		var urlId = 'pagapress-aff-g-url', campId = 'pagapress-aff-g-camp', subId = 'pagapress-aff-g-sub', errId = 'pagapress-aff-g-err';
		var url = el('input', { type: 'url', id: urlId, className: 'input-text', placeholder: data.home, 'aria-describedby': errId });
		var camp = el('input', { type: 'text', id: campId, className: 'input-text', maxlength: '100' });
		var sub = el('input', { type: 'text', id: subId, className: 'input-text', maxlength: '100' });
		var err = el('p', { id: errId, className: 'pagapress-aff-error', role: 'alert' });
		var out = el('div', { className: 'pagapress-aff-generated' });
		var form = el('form', { className: 'pagapress-aff-generator', novalidate: 'novalidate' }, [
			el('p', { className: 'form-row' }, [el('label', { 'for': urlId, text: t.pageUrl || 'URL' }), url]),
			el('p', { className: 'form-row form-row-first' }, [el('label', { 'for': campId, text: t.campaign || 'Campaign' }), camp]),
			el('p', { className: 'form-row form-row-last' }, [el('label', { 'for': subId, text: t.subId || 'Sub ID' }), sub]),
			el('p', { className: 'form-row' }, [el('button', { type: 'submit', className: 'button', text: t.generate || 'Create link' })]),
			err,
			out
		]);
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			err.textContent = '';
			var base, home = new URL(data.home);
			try { base = new URL(url.value.trim() || data.home, data.home); } catch (ex) { base = null; }
			if (!base || base.host !== home.host || !/^https?:$/.test(base.protocol)) {
				err.textContent = t.badUrl || 'Invalid URL';
				url.setAttribute('aria-invalid', 'true');
				url.focus();
				return;
			}
			url.removeAttribute('aria-invalid');
			base.searchParams.set(data.param, data.slug);
			if (camp.value.trim()) { base.searchParams.set('utm_campaign', camp.value.trim()); }
			if (sub.value.trim()) { base.searchParams.set('sub', sub.value.trim()); }
			out.textContent = '';
			out.appendChild(copyField(t.generated || 'Link', base.toString()));
			announce(t.generated || 'Link');
		});
		return form;
	}

	function payoutForm(data) {
		var id = 'pagapress-aff-payout-email';
		var input = el('input', { type: 'email', id: id, className: 'input-text', value: data.payout_email || '', autocomplete: 'email', required: 'required' });
		var msg = el('p', { className: 'pagapress-aff-error', role: 'alert' });
		var form = el('form', { className: 'pagapress-aff-payout', novalidate: 'novalidate' }, [
			el('p', { className: 'form-row' }, [el('label', { 'for': id, text: t.payoutEmail || 'Payout email' }), input]),
			el('p', {}, [el('button', { type: 'submit', className: 'button', text: t.save || 'Save' })]),
			msg
		]);
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			msg.textContent = '';
			request('POST', { payout_email: input.value.trim() }).then(function () {
				input.removeAttribute('aria-invalid');
				announce(t.saved || 'Saved');
			}).catch(function (er) {
				input.setAttribute('aria-invalid', 'true');
				msg.textContent = (er && er.message) || t.error;
			});
		});
		return form;
	}

	function render(data) {
		var cur = data.currency || {};
		var s = data.stats || {};
		body.textContent = '';

		body.appendChild(section(t.yourLink || 'Link', [copyField(t.yourLink || 'Link', data.link), copyField(t.shortLink || 'Short link', data.pretty), el('h4', { text: t.generator || 'Generator' }), generator(data)]));

		body.appendChild(section(t.coupons || 'Coupons', data.coupons && data.coupons.length ? [el('ul', { className: 'pagapress-aff-coupons' }, data.coupons.map(function (c) {
			return el('li', {}, [el('code', { text: c.code }), ' ', el('span', { text: '(' + c.discount + ')' })]);
		}))] : [el('p', { text: t.noCoupons || '' })]));

		var stats = [
			[t.clicks, String(s.clicks || 0)],
			[t.conversions, String(s.conversions || 0)],
			[t.pending, money(s.pending, cur)],
			[t.approved, money(s.approved, cur)],
			[t.paid, money(s.paid, cur)]
		];
		body.appendChild(section(t.stats || 'Stats', [el('dl', { className: 'pagapress-aff-stats' }, stats.reduce(function (acc, p) {
			acc.push(el('div', { className: 'pagapress-aff-stat' }, [el('dt', { text: p[0] }), el('dd', { text: p[1] })]));
			return acc;
		}, [])), el('p', { className: 'pagapress-aff-note', text: (t.minPayout || '') + ' ' + money(data.min_payout, cur) })]));

		body.appendChild(section(t.commissions || 'Commissions', data.commissions && data.commissions.length ? [table(t.commissions, [t.date, t.orderAmount, t.commission, t.status], data.commissions.map(function (c) {
			return [c.date, money(c.order_amount, cur), money(c.amount, cur), c.status_label];
		}))] : [el('p', { text: t.noCommission || '' })]));

		body.appendChild(section(t.payouts || 'Payouts', data.payouts && data.payouts.length ? [table(t.payouts, [t.date, t.amount, t.method, t.status, t.reference], data.payouts.map(function (p) {
			return [p.date, money(p.amount, cur), p.method, p.status, p.reference || '—'];
		}))] : [el('p', { text: t.noPayouts || '' })]));

		body.appendChild(section(t.payoutEmail || 'Payout', [payoutForm(data)]));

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
		loading.textContent = t.error || 'Error';
		root.setAttribute('aria-busy', 'false');
	});
}(window, document));
