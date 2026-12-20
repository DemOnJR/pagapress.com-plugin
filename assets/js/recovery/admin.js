/**
 * PagaPress cart recovery admin: merge-tag insertion at the cursor, email editor live preview and templates,
 * confirm destructive actions.
 */
(function (window, document) {
	'use strict';

	var cfg = window.pagapressRecoveryAdmin || {};
	var lastFocused = null;

	function announce(msg) {
		if (window.wp && window.wp.a11y && typeof window.wp.a11y.speak === 'function') {
			window.wp.a11y.speak(msg);
		}
	}

	document.addEventListener('focusin', function (e) {
		if (e.target && e.target.classList && e.target.classList.contains('pagapress-rc-tag-target')) {
			lastFocused = e.target;
		}
	});

	document.addEventListener('click', function (e) {
		var btn = e.target.closest ? e.target.closest('.pagapress-rc-tag') : null;
		if (btn) {
			e.preventDefault();
			var target = document.getElementById(btn.getAttribute('data-target'));
			// Insert into the last focused field of the same step if it was a subject/heading, else the body.
			if (lastFocused && lastFocused.id && lastFocused.id.split('-').slice(0, 4).join('-') === target.id.split('-').slice(0, 4).join('-')) {
				target = lastFocused;
			}
			var text = btn.getAttribute('data-insert') || '';
			var start = target.selectionStart || 0;
			var end = target.selectionEnd || 0;
			var v = target.value;
			target.value = v.slice(0, start) + text + v.slice(end);
			var caret = start + (text.indexOf('{/') > 0 ? text.indexOf('{/') : text.length);
			target.focus();
			target.setSelectionRange(caret, caret);
			announce(cfg.inserted || 'Inserted');
			var tagPane = target.closest('.pagapress-rc-step') ? target.closest('.pagapress-rc-step').querySelector('.pagapress-rc-preview') : null;
			if (tagPane) { loadPreview(tagPane); }
			return;
		}
		var danger = e.target.closest ? e.target.closest('.pagapress-confirm') : null;
		if (danger && !window.confirm(cfg.confirmDelete || 'Are you sure?')) {
			e.preventDefault();
		}
	});

	// ---- Email editor: live preview (sample data, rendered by the server exactly like a real send) and templates.
	var timers = {};

	function fieldsOf(pane) {
		var prefix = pane.getAttribute('data-prefix');
		var form = pane.closest('form');
		var out = {};
		['subject', 'preheader', 'heading', 'body'].forEach(function (k) {
			var f = form.querySelector('[name="' + prefix + '[' + k + ']"]');
			out[k] = f ? f.value : '';
		});
		var coupon = form.querySelector('input[type="checkbox"][name="' + prefix + '[coupon]"]');
		out.coupon = coupon && coupon.checked ? '1' : '';
		return out;
	}

	function loadPreview(pane) {
		if (!cfg.ajax || !window.fetch) { return; }
		var status = pane.querySelector('.pagapress-rc-preview__status');
		var data = new window.FormData();
		data.append('action', 'pagapress_rc_preview');
		data.append('nonce', cfg.previewNonce || '');
		var f = fieldsOf(pane);
		Object.keys(f).forEach(function (k) { data.append('step[' + k + ']', f[k]); });
		var ticket = (pane._ticket || 0) + 1;
		pane._ticket = ticket;
		status.textContent = cfg.previewLoading || '';
		window.fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: data })
			.then(function (r) { return r.json(); })
			.then(function (res) {
				if (pane._ticket !== ticket) { return; } // a newer request is on its way
				if (!res || !res.success) { throw new Error('preview'); }
				// Links are shown but not followed: the sample links lead nowhere useful.
				pane.querySelector('iframe').srcdoc = '<style>a{pointer-events:none}</style>' + res.data.html;
				pane.querySelector('.pagapress-rc-preview__subject').textContent = res.data.subject || cfg.noSubject || '';
				pane.querySelector('.pagapress-rc-preview__preheader').textContent = res.data.preheader || '';
				status.textContent = '';
				pane._loaded = true;
			})
			.catch(function () {
				if (pane._ticket === ticket) { status.textContent = cfg.previewFailed || 'The preview could not be loaded.'; }
			});
	}

	function schedulePreview(pane, delay) {
		var key = pane.getAttribute('data-step');
		window.clearTimeout(timers[key]);
		timers[key] = window.setTimeout(function () { loadPreview(pane); }, delay);
	}

	function paneOf(node) {
		var step = node.closest ? node.closest('.pagapress-rc-step') : null;
		return step ? step.querySelector('.pagapress-rc-preview') : null;
	}

	Array.prototype.forEach.call(document.querySelectorAll('.pagapress-rc-preview'), function (pane) {
		pane.hidden = false;
		var step = pane.closest('.pagapress-rc-step');
		if (step.open) { loadPreview(pane); }
		step.addEventListener('toggle', function () {
			if (step.open && !pane._loaded) { loadPreview(pane); }
		});
	});

	document.addEventListener('input', function (e) {
		var pane = e.target.classList && e.target.classList.contains('pagapress-rc-tag-target') ? paneOf(e.target) : null;
		if (pane) { schedulePreview(pane, 600); }
	});

	document.addEventListener('change', function (e) {
		var target = e.target;
		var pane = paneOf(target);
		if (!pane) { return; }
		if (target.classList.contains('pagapress-rc-template')) {
			var tpl = (cfg.templates || {})[target.value];
			var prefix = pane.getAttribute('data-prefix');
			var form = pane.closest('form');
			var body = form.querySelector('[name="' + prefix + '[body]"]');
			if (tpl && (!body.value.trim() || window.confirm(cfg.replace || 'Replace this email?'))) {
				['subject', 'preheader', 'heading', 'body'].forEach(function (k) {
					form.querySelector('[name="' + prefix + '[' + k + ']"]').value = tpl[k] || '';
				});
				if (tpl.coupon) { form.querySelector('input[type="checkbox"][name="' + prefix + '[coupon]"]').checked = true; }
				loadPreview(pane);
			}
			target.value = '';
			return;
		}
		if (/\[coupon\]$/.test(target.name || '')) { loadPreview(pane); }
	});

	document.addEventListener('click', function (e) {
		var size = e.target.closest ? e.target.closest('.pagapress-rc-preview__sizes button') : null;
		if (!size) { return; }
		var pane = size.closest('.pagapress-rc-preview');
		Array.prototype.forEach.call(pane.querySelectorAll('.pagapress-rc-preview__sizes button'), function (b) {
			b.setAttribute('aria-pressed', b === size ? 'true' : 'false');
		});
		pane.classList.toggle('is-phone', size.getAttribute('data-size') === 'phone');
	});

	document.addEventListener('submit', function (e) {
		var form = e.target;
		if (!form.querySelector || !form.querySelector('input[name="pagapress_rc_bulk"]')) { return; }
		var sel = form.querySelector('select[name="action"]');
		var sel2 = form.querySelector('select[name="action2"]');
		var action = (sel && sel.value !== '-1') ? sel.value : (sel2 ? sel2.value : '');
		if (action === 'delete' && !window.confirm(cfg.confirmDelete || 'Are you sure?')) {
			e.preventDefault();
		}
	});
})(window, document);
