/**
 * "Test key" next to the Google key: one address search from this browser, with the key that is in the box. Keys are
 * usually locked to a web address, so only the browser can tell. Nothing is sent before the click.
 */
(function (window, document) {
	'use strict';

	var t = window.pagapressAddressAdmin;
	var box = document.getElementById('pagapress-address-google_key');
	if (!t || !box) { return; }

	var button = document.createElement('button');
	button.type = 'button';
	button.className = 'button';
	button.textContent = t.test;
	var said = document.createElement('p');
	said.setAttribute('role', 'status');
	box.parentNode.insertBefore(said, box.nextSibling);
	box.parentNode.insertBefore(button, said);
	button.style.marginInlineStart = '8px';

	function show(text, ok) {
		said.textContent = text;
		said.style.color = ok === undefined ? '' : (ok ? '#007017' : '#b32d2e');
	}

	/** One line on what to do, from Google's status word and message. */
	function advice(error) {
		var status = String(error.status || '');
		if (status === 'RESOURCE_EXHAUSTED') { return t.quota; }
		if (status === 'INVALID_ARGUMENT' && /api.?key/i.test(String(error.message || ''))) { return t.badKey; }
		if (status === 'PERMISSION_DENIED') { return t.api; }
		return t.other;
	}

	button.addEventListener('click', function () {
		var key = box.value.trim();
		if (!key) { show(t.empty, false); box.focus(); return; }
		button.disabled = true;
		show(t.testing);
		window.fetch('https://places.googleapis.com/v1/places:autocomplete', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-Goog-Api-Key': key },
			body: JSON.stringify({ input: 'Main Street' })
		}).then(function (r) {
			return r.json().then(function (json) {
				var error = json && json.error;
				if (r.ok && !error) { show(t.works, true); return; }
				error = error || { message: 'HTTP ' + r.status };
				show(t.said.replace('%s', error.message || error.status || '') + ' ' + advice(error), false);
			});
		}).catch(function () {
			show(t.offline, false);
		}).then(function () {
			button.disabled = false;
		});
	});

	// An answer about an older key would mislead.
	box.addEventListener('input', function () { show(''); });
})(window, document);
