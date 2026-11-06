/* PagaPress admin helpers. */
(function ($) {
	'use strict';
	if (!$) { return; }
	$(function () {
		if ($.fn.wpColorPicker) {
			$('.pagapress-color').wpColorPicker();
		}
		// Validate JSON textareas before submit so a typo cannot wipe settings.
		$('.pagapress-settings-form').on('submit', function (e) {
			var ok = true;
			$(this).find('textarea.code').each(function () {
				var v = $.trim(this.value);
				if (v && (v.charAt(0) === '{' || v.charAt(0) === '[')) {
					try { JSON.parse(v); this.setCustomValidity(''); }
					catch (err) { ok = false; this.setCustomValidity('Invalid JSON: ' + err.message); this.reportValidity(); }
				}
			});
			if (!ok) { e.preventDefault(); }
		});
	});
})(window.jQuery);
