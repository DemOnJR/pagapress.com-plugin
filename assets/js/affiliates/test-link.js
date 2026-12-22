/* Paga affiliates, "Test my link": the link opens the shop in a new tab; back here, say whether the visit was counted. */
(function (w, d) {
	'use strict';
	var c = w.pagapressAffTest || {};
	if (!c.url || !w.fetch || !w.FormData) { return; }
	var link = null, links = d.querySelectorAll('.pagapress-status a'), i;
	for (i = 0; i < links.length; i++) {
		if (links[i].href === c.url) { link = links[i]; }
	}
	if (!link) { return; }
	var out = d.createElement('span');
	out.className = 'pagapress-aff-test';
	out.setAttribute('role', 'status');
	link.parentNode.appendChild(out);

	var clicked = 0, waiting = false, tries = 0;

	function ask() {
		var f = new FormData();
		f.append('action', 'pagapress_aff_test');
		f.append('_wpnonce', c.nonce);
		f.append('affiliate', c.affiliate);
		f.append('elapsed', String(Math.round((Date.now() - clicked) / 1000)));
		w.fetch(c.ajax, { method: 'POST', body: f, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (j) {
				if (!j || !j.success) { throw new Error(); }
				// The shop tab may still be loading.
				if (j.data.result === 'none' && ++tries < 4) { w.setTimeout(ask, 3000); return; }
				out.textContent = j.data.message;
			})
			.catch(function () { out.textContent = c.failed; });
	}

	function back() {
		if (!waiting || d.visibilityState === 'hidden') { return; }
		waiting = false;
		tries = 0;
		out.textContent = c.checking;
		w.setTimeout(ask, 1500);
	}

	link.addEventListener('click', function () {
		clicked = Date.now();
		out.textContent = '';
		// Not before the new tab has taken over, or the check would run at once.
		w.setTimeout(function () { waiting = true; }, 800);
	});
	w.addEventListener('focus', back);
	d.addEventListener('visibilitychange', back);
}(window, document));
