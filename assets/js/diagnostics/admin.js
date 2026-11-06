/* PagaPress diagnostics: copy system report to clipboard. */
(function (document, window) {
	'use strict';
	var i18n = window.pagapressDiagnostics || { copied: 'Copied.', failed: 'Copy failed.' };

	function status(btn, msg) {
		var el = btn.parentNode.querySelector('.pagapress-diag-copied');
		if (el) {
			el.textContent = '';
			window.setTimeout(function () { el.textContent = msg; }, 50);
		}
	}

	function fallback(field) {
		field.focus();
		field.select();
		try { return document.execCommand('copy'); } catch (e) { return false; }
	}

	document.addEventListener('click', function (e) {
		var btn = e.target && e.target.closest ? e.target.closest('[data-pagapress-copy]') : null;
		if (!btn) { return; }
		var field = document.getElementById(btn.getAttribute('data-pagapress-copy'));
		if (!field) { return; }
		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(field.value).then(function () {
				status(btn, i18n.copied);
			}, function () {
				status(btn, fallback(field) ? i18n.copied : i18n.failed);
			});
		} else {
			status(btn, fallback(field) ? i18n.copied : i18n.failed);
		}
	});
})(document, window);
