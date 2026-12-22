/* PagaPress admin helpers. */

/* Settings that only matter while another one is on (Fields.php: `when`), and folded sections. */
(function (document) {
	'use strict';

	/** The value of a setting in this form: '' for an unticked box or a setting that is hidden itself. */
	function valueOf(form, name) {
		var box = form.querySelector('input[type="checkbox"][name="' + name + '"]');
		var control = box || form.querySelector('select[name="' + name + '"], input[name="' + name + '"]:not([type="hidden"])');
		if (!control) { return ''; }
		var row = control.closest('.pagapress-when');
		if (row && row.classList.contains('hide-if-js')) { return ''; }
		return box ? (box.checked ? '1' : '') : control.value;
	}

	function apply(form) {
		// In page order: a setting comes after the one it depends on.
		Array.prototype.forEach.call(form.querySelectorAll('[data-pagapress-when]'), function (row) {
			var value = valueOf(form, row.getAttribute('data-pagapress-when'));
			var wanted = row.getAttribute('data-pagapress-value');
			var on = wanted ? JSON.parse(wanted).indexOf(value) !== -1 : value !== '' && value !== '0';
			row.classList.toggle('hide-if-js', !on);
		});
	}

	document.addEventListener('change', function (e) {
		var form = e.target.closest ? e.target.closest('.pagapress-settings-form') : null;
		if (form) { apply(form); }
	});
	document.addEventListener('DOMContentLoaded', function () {
		Array.prototype.forEach.call(document.querySelectorAll('.pagapress-settings-form'), apply);
	});

	// A wrong value inside a closed section would stop the form without a word: open what hides it.
	document.addEventListener('invalid', function (e) {
		var fold = e.target.closest('details:not([open])');
		var row = e.target.closest('.pagapress-when.hide-if-js');
		if (fold) { fold.open = true; }
		if (row) { row.classList.remove('hide-if-js'); }
	}, true);
})(document);

(function ($) {
	'use strict';
	if (!$) { return; }
	$(function () {
		if ($.fn.wpColorPicker) {
			$('.pagapress-color').wpColorPicker();
		}
		// Validate JSON fields before submit so a typo cannot wipe settings. Only fields marked as JSON:
		// CSS and other code fields may legitimately start with "[" or "{" (e.g. [class*=x] {}).
		$('.pagapress-settings-form').on('submit', function (e) {
			var ok = true;
			$(this).find('textarea[data-pagapress-json]').each(function () {
				var v = $.trim(this.value);
				this.setCustomValidity('');
				if (v) {
					try { JSON.parse(v); this.setCustomValidity(''); }
					catch (err) { ok = false; this.setCustomValidity('Invalid JSON: ' + err.message); this.reportValidity(); }
				}
			});
			if (!ok) { e.preventDefault(); }
		});
	});
})(window.jQuery);
