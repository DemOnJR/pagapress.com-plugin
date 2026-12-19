/* PagaPress admin helpers. */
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
