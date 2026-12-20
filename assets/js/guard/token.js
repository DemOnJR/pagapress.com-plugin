/**
 * PagaPress checkout protection (strict check): adds the page token to this shop's own order requests,
 * so the server can tell a browser that loaded a shop page from a script posting straight to the endpoints.
 * Covers the classic checkout (jQuery / XMLHttpRequest), the Checkout block and express buttons (fetch).
 */
(function (window) {
	'use strict';

	var cfg = window.pagapressGuard || {};
	if (!cfg.token) { return; }
	var HEADER = 'X-PagaPress-Guard';

	/** Only this shop's WooCommerce endpoints: never send the token to another site. */
	function wanted(url) {
		try {
			var u = new window.URL(String(url), window.location.href);
			if (u.origin !== window.location.origin) { return false; }
			var s = u.pathname + u.search;
			return s.indexOf('wc-ajax=') !== -1 || s.indexOf('/wc/store/') !== -1 || s.indexOf('wc%2Fstore') !== -1;
		} catch (e) {
			return false;
		}
	}

	var XHR = window.XMLHttpRequest && window.XMLHttpRequest.prototype;
	if (XHR && XHR.open && XHR.send) {
		var open = XHR.open;
		var send = XHR.send;
		XHR.open = function (method, url) {
			this.pagapressGuard = wanted(url);
			return open.apply(this, arguments);
		};
		XHR.send = function () {
			if (this.pagapressGuard) {
				try { this.setRequestHeader(HEADER, cfg.token); } catch (e) { /* Request already sent or aborted. */ }
			}
			return send.apply(this, arguments);
		};
	}

	if (window.fetch && window.Headers) {
		var fetch = window.fetch;
		window.fetch = function (input, init) {
			var url = input && typeof input === 'object' && 'url' in input ? input.url : input;
			if (!wanted(url)) { return fetch.apply(this, arguments); }
			init = init ? Object.assign({}, init) : {};
			var headers = new window.Headers(init.headers || (input && typeof input === 'object' && input.headers) || {});
			headers.set(HEADER, cfg.token);
			init.headers = headers;
			return fetch.call(this, input, init);
		};
	}
})(window);
