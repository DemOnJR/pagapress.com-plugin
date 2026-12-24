/* PagaPress admin helpers. */

/*
 * Amounts and percentages: text boxes that show the decimal sign of the shop, because the number box of a browser in
 * another language turns "2,5" into 25 without a word. The same rules as includes/Decimal.php; the editors use it too.
 */
window.pagapressDecimal = (function (document) {
	'use strict';

	var cfg = window.pagapressAdmin || {};
	var sign = cfg.decimal === ',' ? ',' : '.';

	/** The number in a text, or null when there is none. */
	function parse(text) {
		if (typeof text === 'number') { return text; }
		var s = String(text === null || text === undefined ? '' : text).replace(/[\s'\u2019]+/g, '').replace('\u2212', '-').replace(/%$/, '');
		if (!/^[+-]?[0-9.,]*[0-9][0-9.,]*$/.test(s)) { return null; }
		var dots = s.split('.').length - 1;
		var commas = s.split(',').length - 1;
		var point = '';
		if (dots && commas) {
			point = s.lastIndexOf('.') > s.lastIndexOf(',') ? '.' : ','; // The last one is the decimal sign.
			if ((point === '.' ? dots : commas) > 1) { return null; }
		} else if (dots + commas === 1) {
			point = dots ? '.' : ',';
			if (point !== sign && /^[+-]?[1-9][0-9]{0,2}[.,][0-9]{3}$/.test(s)) { point = ''; }
		}
		var parts = point ? s.split(point) : [s];
		if (!/^[+-]?(?:[0-9]*|[0-9]{1,3}(?:[.,][0-9]{2,3})*[.,][0-9]{3})$/.test(parts[0])) { return null; }
		return Number(parts[0].replace(/[.,]/g, '') + (parts.length > 1 ? '.' + parts[1] : ''));
	}

	/** A number for a box. */
	function show(value) { return value === null || value === undefined ? '' : String(value).replace('.', sign); }

	function isWrong(box) { return box.value.trim() !== '' && parse(box.value) === null; }

	/** The first amount that is no number, for forms the browser does not check. */
	function wrong(form) {
		var box = Array.prototype.filter.call(form.querySelectorAll('.pagapress-decimal'), function (el) { return !el.closest('[hidden]') && isWrong(el); })[0];
		var fold = box ? box.closest('details:not([open])') : null;
		if (fold) { fold.open = true; }
		return box || null;
	}

	/** What a box needs, for the editors that draw their own. */
	function attrs(more) {
		return Object.assign({ type: 'text', inputmode: 'decimal', autocomplete: 'off', title: cfg.decimalHelp || '' }, more || {});
	}

	function isBox(el) { return !!el.classList && el.classList.contains('pagapress-decimal'); }
	document.addEventListener('input', function (e) {
		if (isBox(e.target)) { e.target.setCustomValidity(isWrong(e.target) ? cfg.decimalHelp || '?' : ''); }
	});
	// Show how it was read: "1.250" becomes "1250" where the comma is the decimal sign.
	document.addEventListener('change', function (e) {
		var number = isBox(e.target) ? parse(e.target.value) : null;
		if (number !== null) { e.target.value = show(number); }
	}, true);

	return { parse: parse, show: show, wrong: wrong, attrs: attrs };
})(document);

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

/* WooCommerce puts a search box in place of long lists, without the name of the field: say it to screen readers. */
(function ($, document) {
	'use strict';
	if (!$) { return; }

	function nameOf(select) {
		return (select.getAttribute('aria-label') || (select.labels && select.labels[0] ? select.labels[0].textContent : '')).trim();
	}

	function nameBoxes() {
		Array.prototype.forEach.call(document.querySelectorAll('.pagapress-admin select.select2-hidden-accessible'), function (select) {
			var box = select.nextElementSibling;
			var label = select.labels && select.labels[0];
			if (!box || !box.classList.contains('select2-container')) { return; }
			var one = box.querySelector('.select2-selection--single');
			var value = box.querySelector('.select2-selection__rendered');
			var search = box.querySelector('.select2-search__field');
			if (one && value && value.id && label) {
				label.id = label.id || value.id + '-label';
				one.setAttribute('aria-labelledby', label.id + ' ' + value.id); // The name, then what is chosen.
				value.setAttribute('aria-labelledby', label.id);
			}
			if (search && nameOf(select)) { search.setAttribute('aria-label', nameOf(select)); }
		});
	}

	// WooCommerce draws the boxes on the same event: name them right after it.
	$(document.body).on('wc-enhanced-select-init', function () { window.setTimeout(nameBoxes, 0); });
	$(nameBoxes);
	$(document.body).on('select2:open', '.pagapress-admin select', function () {
		var search = document.querySelector('.select2-container--open .select2-search--dropdown .select2-search__field');
		if (search && nameOf(this)) { search.setAttribute('aria-label', nameOf(this)); }
	});
})(window.jQuery, document);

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
				var v = String(this.value || '').trim();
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
