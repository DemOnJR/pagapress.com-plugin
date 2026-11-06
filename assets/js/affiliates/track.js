/* PagaPress affiliates: report ?ref= visits to an uncached endpoint (works on page-cached HTML). */
(function (w, d) {
	'use strict';
	var c = w.pagapressAff || {}, S = 'pagapress_aff_pending', q, ref;
	if (!c.u || !w.fetch || !w.FormData) { return; }
	try { q = new URLSearchParams(w.location.search); } catch (e) { return; }
	ref = q.get(c.p || 'ref');
	function store(v) { try { if (v) { w.sessionStorage.setItem(S, JSON.stringify(v)); } else { w.sessionStorage.removeItem(S); } } catch (e) {} }
	function load() { try { return JSON.parse(w.sessionStorage.getItem(S) || 'null'); } catch (e) { return null; } }
	function ok() {
		if (!c.c) { return true; }
		return typeof w.wp_has_consent === 'function' && !!w.wp_has_consent(c.k || 'marketing');
	}
	function send(v) {
		var f = new FormData();
		Object.keys(v).forEach(function (k) { f.append(k, v[k] || ''); });
		store(null);
		w.fetch(c.u, { method: 'POST', body: f, credentials: 'same-origin', keepalive: true, cache: 'no-store' }).catch(function () {});
	}
	var visit = ref ? {
		ref: ref,
		landing: w.location.href,
		referrer: d.referrer || '',
		campaign: q.get('utm_campaign') || q.get('campaign') || '',
		sub: q.get('sub') || q.get('sub_id') || ''
	} : load();
	if (!visit || !visit.ref) { return; }
	if (ok()) { send(visit); return; }
	store(visit);
	d.addEventListener('wp_listen_for_consent_change', function h(e) {
		var x = (e && e.detail) || {};
		if (x[c.k || 'marketing'] === 'allow') { d.removeEventListener('wp_listen_for_consent_change', h); send(visit); }
	});
}(window, document));
