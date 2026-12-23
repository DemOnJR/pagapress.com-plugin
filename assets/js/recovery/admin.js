/**
 * PagaPress cart recovery admin: merge-tag insertion at the cursor, email editor (WordPress's own) with live preview
 * and templates, the "Copy recovery link" button, confirm destructive actions.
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

	// ---- The email text: WordPress's editor, in Visual or Text mode.
	function editorOf(area) {
		var ed = window.tinymce ? window.tinymce.get(area.id) : null;
		return ed && !ed.isHidden() ? ed : null; // Hidden means Text mode: the textarea holds the text.
	}

	/** The text as it is now; the stored one when nothing was edited, so saving never rewrites an email. */
	function bodyValue(area) {
		var ed = editorOf(area);
		var v = ed ? ed.getContent() : area.value;
		return v === area.defaultValue || v === area.pagapressBaseline ? area.defaultValue : v;
	}

	function bodyOf(stepNode) {
		return stepNode ? stepNode.querySelector('textarea.pagapress-rc-editor-body') : null;
	}

	function inBody(node) {
		return node && node.classList && node.classList.contains('pagapress-rc-editor-body');
	}

	/** The owner changed the text in the box: from then on it is no longer the stored email. */
	function touched(e) {
		if (inBody(e.target)) { e.target.pagapressTouched = true; }
	}
	// Capturing: the change event of the Code mode buttons does not bubble.
	document.addEventListener('input', touched, true);
	document.addEventListener('change', touched, true);

	if (window.jQuery) {
		// The link window only tells jQuery.
		window.jQuery(document).on('change', 'textarea.pagapress-rc-editor-body', touched);
		window.jQuery(document).on('tinymce-editor-init', function (event, ed) {
			var area = ed.getElement();
			if (!inBody(area)) { return; }
			// What the visual editor makes of an untouched email, to tell an edit from its own reformatting. The box may
			// already be reformatted when the email opened in Code mode, so ask whether anything was typed.
			if (!area.pagapressTouched) { area.pagapressBaseline = ed.getContent(); }
			ed.on('focus', function () { lastFocused = area; });
			ed.on('input change keyup undo redo', function () {
				var pane = paneOf(area);
				if (pane) { schedulePreview(pane, 600); }
			});
		});
	}

	document.addEventListener('focusin', function (e) {
		if (e.target && e.target.classList && e.target.classList.contains('pagapress-rc-tag-target')) {
			lastFocused = e.target;
		}
	});

	function insertInto(field, text) {
		var start = field.selectionStart || 0;
		var end = field.selectionEnd || 0;
		var v = field.value;
		field.value = v.slice(0, start) + text + v.slice(end);
		field.pagapressTouched = true;
		var caret = start + (text.indexOf('{/') > 0 ? text.indexOf('{/') : text.length);
		field.focus();
		field.setSelectionRange(caret, caret);
	}

	function insertTag(btn) {
		var target = document.getElementById(btn.getAttribute('data-target'));
		var step = target ? target.closest('.pagapress-rc-step') : null;
		if (!step) { return; }
		// The subject, preview text or heading of the same email when that was used last, else the email text.
		if (lastFocused && lastFocused !== target && step.contains(lastFocused)) {
			target = lastFocused;
		}
		var text = btn.getAttribute('data-insert') || '';
		var ed = inBody(target) ? editorOf(target) : null;
		if (ed) {
			ed.focus();
			ed.execCommand('mceInsertContent', false, text.replace('{/', '{$caret}{/'));
		} else {
			insertInto(target, text);
		}
		announce(cfg.inserted || 'Inserted');
		var pane = paneOf(target);
		if (pane) { loadPreview(pane); }
	}

	// ---- "Copy recovery link".
	function copyText(input, said) {
		function done(ok) { said.textContent = ok ? cfg.copied : cfg.copyManually; }
		function fallback() {
			input.focus();
			input.select();
			var ok = false;
			try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
			done(ok);
		}
		if (window.navigator.clipboard && window.isSecureContext) {
			window.navigator.clipboard.writeText(input.value).then(function () { input.select(); done(true); }, fallback);
		} else {
			fallback();
		}
	}

	function makeLink(button) {
		var wrap = button.closest('.pagapress-rc-copy');
		var box = wrap.querySelector('.pagapress-rc-copy__box');
		var said = wrap.querySelector('.pagapress-rc-copy__said');
		var input = box.querySelector('input');
		var data = new window.FormData();
		data.append('action', 'pagapress_rc_copy_link');
		data.append('cart', wrap.getAttribute('data-cart'));
		data.append('nonce', wrap.getAttribute('data-nonce'));
		button.disabled = true;
		said.textContent = '';
		window.fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: data })
			.then(function (r) { return r.json(); })
			.then(function (res) {
				if (!res || !res.success) { throw new Error((res && res.data && res.data.message) || cfg.linkFailed); }
				input.value = res.data.url;
				box.querySelector('.pagapress-rc-copy__note').textContent = res.data.note;
				box.hidden = false;
				copyText(input, said);
			})
			.catch(function (err) { said.textContent = (err && err.message) || cfg.linkFailed; })
			.then(function () { button.disabled = false; });
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest ? e.target.closest('.pagapress-rc-tag') : null;
		if (btn) {
			e.preventDefault();
			insertTag(btn);
			return;
		}
		var copy = e.target.closest ? e.target.closest('.pagapress-rc-copy__button') : null;
		if (copy) {
			e.preventDefault();
			makeLink(copy);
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
			out[k] = f ? (k === 'body' ? bodyValue(f) : f.value) : '';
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
			if (tpl && (!bodyValue(body).trim() || window.confirm(cfg.replace || 'Replace this email?'))) {
				['subject', 'preheader', 'heading', 'body'].forEach(function (k) {
					form.querySelector('[name="' + prefix + '[' + k + ']"]').value = tpl[k] || '';
				});
				body.pagapressTouched = true;
				var ed = editorOf(body);
				if (ed) { ed.setContent(tpl.body || ''); }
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

	// Runs after the editor has written its text back into the textarea.
	document.addEventListener('submit', function (e) {
		var form = e.target;
		if (form.classList && form.classList.contains('pagapress-rc-sequence')) {
			Array.prototype.forEach.call(form.querySelectorAll('textarea.pagapress-rc-editor-body'), function (area) {
				area.value = bodyValue(area);
			});
			return;
		}
		if (!form.querySelector || !form.querySelector('input[name="pagapress_rc_bulk"]')) { return; }
		var sel = form.querySelector('select[name="action"]');
		var sel2 = form.querySelector('select[name="action2"]');
		var action = (sel && sel.value !== '-1') ? sel.value : (sel2 ? sel2.value : '');
		if (action === 'delete' && !window.confirm(cfg.confirmDelete || 'Are you sure?')) {
			e.preventDefault();
		}
	});
})(window, document);
