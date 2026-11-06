/**
 * PagaPress cart recovery admin: merge-tag insertion at the cursor, confirm destructive actions.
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
			return;
		}
		var danger = e.target.closest ? e.target.closest('.pagapress-confirm') : null;
		if (danger && !window.confirm(cfg.confirmDelete || 'Are you sure?')) {
			e.preventDefault();
		}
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
