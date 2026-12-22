/**
 * PagaPress checkout: multi-step (pure show/hide on the same form), sticky + collapsible summary,
 * inline validation, "Have a coupon?" disclosure.
 *
 * Compatibility: the form still submits through WooCommerce's own checkout.js (wc-ajax=checkout).
 * No DOM of Woo, gateways or other plugins is moved. jQuery is used only to listen to/trigger
 * WooCommerce's own jQuery events (updated_checkout, checkout_error, update_checkout).
 */
(function (window, document) {
	'use strict';

	var K = window.PagaPress;
	if (!K) { return; }
	var cfg = K.data('checkout');
	var i18n = cfg.i18n || {};
	var $ = window.jQuery;

	function fmt(str) {
		var args = Array.prototype.slice.call(arguments, 1);
		var i = 0;
		return String(str || '').replace(/%(\d+\$)?[sd]/g, function (m, pos) {
			var idx = pos ? parseInt(pos, 10) - 1 : i++;
			return args[idx] !== undefined ? args[idx] : '';
		});
	}

	function isVisible(el) {
		return !!(el && (el.offsetWidth || el.offsetHeight || el.getClientRects().length));
	}

	function onWoo(event, handler) {
		if ($) { $(document.body).on(event, handler); }
	}

	/* ------------------------------------------------------------------
	 * Validation (Woo's validate-required classes + HTML5 validity)
	 * ---------------------------------------------------------------- */

	var EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
	var PHONE_STRIP = /[\s#0-9_\-+/().]/g;

	function rowInputs(row) {
		return Array.prototype.filter.call(row.querySelectorAll('input, select, textarea'), function (el) {
			return el.type !== 'hidden' && !el.disabled && (isVisible(el) || (el.tagName === 'SELECT' && el.classList.contains('select2-hidden-accessible')));
		});
	}

	function rowLabel(row) {
		var label = row.querySelector('label');
		return label ? label.textContent.replace(/\*|\(optional\)/gi, '').trim() : '';
	}

	function setError(row, input, message) {
		row.classList.remove('woocommerce-validated');
		row.classList.add('woocommerce-invalid');
		if (!input) { return; }
		input.setAttribute('aria-invalid', 'true');
		var existing = row.querySelector('.checkout-inline-error-message');
		if (!existing) {
			existing = document.createElement('p');
			existing.className = 'checkout-inline-error-message';
			existing.id = (input.id || input.name || 'pagapress-field') + '-description';
			var wrap = row.querySelector('.woocommerce-input-wrapper') || row;
			wrap.appendChild(existing);
		}
		existing.textContent = message;
		var described = (input.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
		if (described.indexOf(existing.id) === -1) {
			described.push(existing.id);
			input.setAttribute('aria-describedby', described.join(' '));
		}
	}

	function clearError(row, input) {
		row.classList.remove('woocommerce-invalid', 'woocommerce-invalid-required-field', 'woocommerce-invalid-email', 'woocommerce-invalid-phone');
		var msg = row.querySelector('.checkout-inline-error-message');
		if (input) {
			input.removeAttribute('aria-invalid');
			if (msg) {
				var rest = (input.getAttribute('aria-describedby') || '').split(/\s+/).filter(function (id) { return id && id !== msg.id; });
				if (rest.length) { input.setAttribute('aria-describedby', rest.join(' ')); } else { input.removeAttribute('aria-describedby'); }
			}
		}
		if (msg) { msg.remove(); }
	}

	/** Validate one .form-row. Returns true when valid. */
	function validateRow(row) {
		if (!isVisible(row) || row.closest('[hidden]')) { return true; }
		var inputs = rowInputs(row);
		if (!inputs.length) { return true; }
		var input = inputs[0];
		var required = row.classList.contains('validate-required');
		var message = '';

		if (required) {
			var empty;
			if (input.type === 'checkbox') {
				empty = !input.checked;
			} else if (input.type === 'radio') {
				empty = !inputs.some(function (r) { return r.checked; });
			} else {
				empty = String(input.value || '').trim() === '';
			}
			if (empty) { message = i18n.required; }
		}
		if (!message && input.value) {
			if (row.classList.contains('validate-email') && !EMAIL_RE.test(input.value.trim())) {
				message = i18n.email;
			} else if (row.classList.contains('validate-phone') && input.value.replace(PHONE_STRIP, '').length > 0) {
				message = i18n.phone;
			}
		}
		if (!message && typeof input.checkValidity === 'function' && !input.checkValidity()) {
			message = input.validationMessage || i18n.invalid;
		}
		if (message) {
			setError(row, input, message);
			return false;
		}
		clearError(row, input);
		if (input.value || input.checked) { row.classList.add('woocommerce-validated'); }
		return true;
	}

	/** Validate all visible rows in a container; focus the first invalid. */
	function validateContainer(container) {
		if ($) {
			// Let Woo's own validate_field run too (keeps its classes in sync).
			$(container).find('.input-text, select, input:checkbox').filter(':visible').trigger('validate');
		}
		var rows = Array.prototype.slice.call(container.querySelectorAll('.form-row'));
		var invalid = rows.filter(function (row) { return !validateRow(row); });
		if (invalid.length) {
			var first = rowInputs(invalid[0])[0];
			if (first) {
				if (first.classList.contains('select2-hidden-accessible') && $) {
					$(first).selectWoo ? $(first).selectWoo('open') : first.focus();
				} else {
					first.focus();
				}
			}
			K.announce(fmt(i18n.fixErrors, invalid.length) + ' ' + invalid.map(rowLabel).filter(Boolean).join(', '), true);
		}
		return invalid.length === 0;
	}

	/* ------------------------------------------------------------------
	 * Multi-step
	 * ---------------------------------------------------------------- */

	/** A step is done when its fields are right and nothing else on it (the delivery picker) still needs an answer. */
	function stepDone(panel) {
		if (!validateContainer(panel)) { return false; }
		try {
			return document.dispatchEvent(new CustomEvent('pagapress:leave_step', { cancelable: true, detail: { panel: panel } }));
		} catch (e) { return true; }
	}

	function MultiStep(form) {
		this.form = form;
		this.nav = form.querySelector('.pagapress-stepper');
		this.steps = ['information', 'shipping', 'payment'];
		this.labels = {};
		var self = this;
		Array.prototype.forEach.call(form.querySelectorAll('[data-pagapress-step-item]'), function (li) {
			self.labels[li.getAttribute('data-pagapress-step-item')] = li.querySelector('.pagapress-stepper__label').textContent;
		});
		// What changes when the Shipping step comes or goes.
		this.shippingItem = form.querySelector('[data-pagapress-step-item="shipping"]');
		this.shippingNext = Array.prototype.map.call(form.querySelectorAll('[data-pagapress-next="shipping"]'), function (b) { return { button: b, text: b.textContent }; });
		this.shippingBack = Array.prototype.slice.call(form.querySelectorAll('[data-pagapress-back="shipping"]'));
		this.init();
	}

	MultiStep.prototype.panel = function (step) {
		return this.form.querySelector('[data-pagapress-panel="' + step + '"]');
	};

	/** Whether the Shipping step has something to fill in (not for a virtual cart without notes) or to say about delivery. */
	MultiStep.prototype.shippingHasContent = function () {
		var panel = this.panel('shipping');
		if (!panel) { return false; }
		var saved = this.form.getAttribute('data-pagapress-step');
		this.form.setAttribute('data-pagapress-step', 'shipping');
		var has = Array.prototype.some.call(panel.querySelectorAll('input, select, textarea'), function (el) {
			return el.type !== 'hidden' && isVisible(el);
		});
		this.form.setAttribute('data-pagapress-step', saved || 'information');
		return has || !!panel.querySelector('.pagapress-delivery:not([hidden])');
	};

	/**
	 * Leave the Shipping step out while it is empty, and bring it back when it fills: another shipping method can need a
	 * delivery date. It never goes while the customer is on it.
	 */
	MultiStep.prototype.syncShipping = function () {
		var form = this.form;
		var labels = this.labels;
		var has = this.current === 'shipping' || this.shippingHasContent();
		if (has === (this.steps.indexOf('shipping') !== -1)) { return; }
		this.steps = has ? ['information', 'shipping', 'payment'] : ['information', 'payment'];
		// A step that turns up behind the customer is not done yet.
		this.shippingUnseen = has && this.current === 'payment';
		var next = form.querySelector('[data-pagapress-step-item="payment"]');
		if (this.shippingItem && next) {
			if (has) { next.parentNode.insertBefore(this.shippingItem, next); } else { this.shippingItem.remove(); }
		}
		this.shippingNext.forEach(function (n) {
			n.button.setAttribute('data-pagapress-next', has ? 'shipping' : 'payment');
			n.button.textContent = has ? n.text : n.text.replace(labels.shipping || '', labels.payment || '');
		});
		this.shippingBack.forEach(function (b) { b.setAttribute('data-pagapress-back', has ? 'shipping' : 'information'); });
		Array.prototype.forEach.call(form.querySelectorAll('.pagapress-stepper__num'), function (n, i) { n.textContent = String(i + 1); });
		if (this.current) { this.paintSteps(); }
	};

	MultiStep.prototype.init = function () {
		var self = this;
		var form = this.form;
		form.classList.add('pagapress-steps-on');
		form.setAttribute('data-pagapress-step', 'information');
		this.syncShipping();
		if (this.nav) { this.nav.hidden = false; }
		Array.prototype.forEach.call(form.querySelectorAll('.pagapress-step-nav'), function (n) { n.hidden = false; });
		var recap = this.panel('payment');
		if (recap) { recap.hidden = false; }

		form.addEventListener('click', function (e) {
			var next = e.target.closest('[data-pagapress-next]');
			var back = e.target.closest('[data-pagapress-back]');
			var go = e.target.closest('[data-pagapress-goto]');
			if (e.target.closest('[data-pagapress-methods]')) { e.preventDefault(); self.showMethods(); return; }
			if (next) { e.preventDefault(); self.go(next.getAttribute('data-pagapress-next')); }
			else if (back) { e.preventDefault(); self.go(back.getAttribute('data-pagapress-back')); }
			else if (go) { e.preventDefault(); self.go(go.getAttribute('data-pagapress-goto')); }
		});

		// Enter inside a field on an early step continues instead of placing the order.
		form.addEventListener('keydown', function (e) {
			if (e.key !== 'Enter' || self.current === 'payment') { return; }
			var t = e.target;
			if (!t || t.tagName !== 'INPUT' || /^(submit|button|checkbox|radio)$/i.test(t.type)) { return; }
			if (!t.closest('[data-pagapress-panel]')) { return; }
			e.preventDefault();
			var idx = self.steps.indexOf(self.current);
			self.go(self.steps[idx + 1] || 'payment');
		});

		// Server-side errors: jump to the step that holds the first invalid field.
		onWoo('checkout_error', function () {
			window.setTimeout(function () { self.revealError(); }, 50);
		});
		onWoo('updated_checkout', function () {
			self.syncShipping();
			if (self.current === 'payment') { self.renderRecap(); }
		});

		this.current = 'information';
		this.render(false);
	};

	MultiStep.prototype.go = function (target) {
		var from = this.steps.indexOf(this.current);
		var to = this.steps.indexOf(target);
		if (to === -1 || to === from) { return; }
		// Moving forward validates every step in between.
		if (to > from) {
			for (var i = from; i < to; i++) {
				var panel = this.panel(this.steps[i]);
				if (panel && !stepDone(panel)) {
					if (i !== from) { this.current = this.steps[i]; this.render(false); stepDone(panel); }
					return;
				}
			}
		}
		this.current = target;
		this.render(true);
	};

	/** Mark the current and the completed steps in the step bar. */
	MultiStep.prototype.paintSteps = function () {
		var self = this;
		var idx = this.steps.indexOf(this.current);
		Array.prototype.forEach.call(this.form.querySelectorAll('[data-pagapress-step-item]'), function (li) {
			var key = li.getAttribute('data-pagapress-step-item');
			var pos = self.steps.indexOf(key);
			var done = pos < idx && !(key === 'shipping' && self.shippingUnseen);
			var btn = li.querySelector('button');
			var state = li.querySelector('.pagapress-stepper__state');
			li.classList.toggle('is-done', done);
			if (pos === idx) { btn.setAttribute('aria-current', 'step'); } else { btn.removeAttribute('aria-current'); }
			if (state) { state.textContent = done ? ' (' + (i18n.completed || 'completed') + ')' : ''; }
		});
	};

	MultiStep.prototype.render = function (moveFocus) {
		var form = this.form;
		var idx = this.steps.indexOf(this.current);
		form.setAttribute('data-pagapress-step', this.current);
		if (this.current === 'shipping') { this.shippingUnseen = false; }
		this.paintSteps();

		if (this.current === 'payment') { this.renderRecap(); }

		if (moveFocus) {
			var heading = form.querySelector('#pagapress-step-title-' + this.current);
			if (heading) {
				heading.focus({ preventScroll: true });
				var top = heading.getBoundingClientRect().top + window.pageYOffset - 90;
				var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
				window.scrollTo({ top: Math.max(0, top), behavior: reduce ? 'auto' : 'smooth' });
			}
			K.announce(fmt(i18n.stepAnnounce, idx + 1, this.steps.length, this.labels[this.current] || this.current));
		}
		K.track('step_view', { step: this.current, index: idx + 1 });
		try {
			document.dispatchEvent(new CustomEvent('pagapress:checkout_step', { detail: { step: this.current, index: idx } }));
		} catch (e) { /* noop */ }
	};

	function fieldVal(name) {
		var el = document.querySelector('[name="' + name + '"]');
		// A row the shopper does not see (display rules, nothing to ship) is not part of the order.
		if (!el || el.closest('.pagapress-cond-hidden, .pagapress-digital-hidden')) { return ''; }
		if (el.tagName === 'SELECT') {
			var opt = el.options[el.selectedIndex];
			return opt && el.value ? opt.text : '';
		}
		return String(el.value || '').trim();
	}

	function address(prefix) {
		var parts = [
			[fieldVal(prefix + '_first_name'), fieldVal(prefix + '_last_name')].filter(Boolean).join(' '),
			fieldVal(prefix + '_company'),
			[fieldVal(prefix + '_address_1'), fieldVal(prefix + '_address_2')].filter(Boolean).join(', '),
			[fieldVal(prefix + '_postcode'), fieldVal(prefix + '_city')].filter(Boolean).join(' '),
			fieldVal(prefix + '_state'),
			fieldVal(prefix + '_country')
		];
		return parts.filter(Boolean).join(', ');
	}

	MultiStep.prototype.renderRecap = function () {
		var list = this.form.querySelector('.pagapress-recap__list');
		if (!list) { return; }
		var rows = [];
		var email = fieldVal('billing_email');
		if (email) { rows.push([i18n.contact, email, 'information']); }
		var shipDiff = document.getElementById('ship-to-different-address-checkbox');
		var hasShippingStep = this.steps.indexOf('shipping') !== -1;
		if (shipDiff && shipDiff.checked) {
			rows.push([i18n.shipTo, address('shipping'), 'shipping']);
			rows.push([i18n.billTo, address('billing'), 'information']);
		} else {
			var billing = address('billing');
			if (billing) { rows.push([hasShippingStep && shipDiff ? i18n.shipTo : i18n.billTo, billing, 'information']); }
		}
		var methods = Array.prototype.map.call(document.querySelectorAll('input[name^="shipping_method"]:checked, input[name^="shipping_method"][type="hidden"], select[name^="shipping_method"]'), function (el) {
			var label = el.id ? document.querySelector('label[for="' + el.id + '"]') : null;
			if (el.tagName === 'SELECT') { return el.options[el.selectedIndex] ? el.options[el.selectedIndex].text : ''; }
			return label ? label.textContent.trim() : '';
		}).filter(Boolean);
		// The method is chosen in the order summary: offer to go there only when there is a choice.
		var choice = document.querySelector('input[type="radio"][name^="shipping_method"], select[name^="shipping_method"]');
		if (methods.length) { rows.push([i18n.method, methods.join('; '), choice ? 'summary' : null]); }
		try { document.dispatchEvent(new CustomEvent('pagapress:recap', { detail: { rows: rows } })); } catch (e) { /* noop */ }

		list.textContent = '';
		rows.forEach(function (r) {
			var row = document.createElement('div');
			row.className = 'pagapress-recap__row';
			var dt = document.createElement('dt');
			dt.textContent = r[0];
			var dd = document.createElement('dd');
			dd.textContent = r[1];
			row.appendChild(dt);
			row.appendChild(dd);
			var cell = document.createElement('dd');
			if (r[2]) {
				var btn = document.createElement('button');
				btn.type = 'button';
				btn.className = 'pagapress-recap__change';
				btn.setAttribute(r[2] === 'summary' ? 'data-pagapress-methods' : 'data-pagapress-goto', r[2]);
				btn.textContent = i18n.change;
				var sr = document.createElement('span');
				sr.className = 'pagapress-sr-only';
				sr.textContent = ' ' + r[0];
				btn.appendChild(sr);
				cell.appendChild(btn);
			}
			row.appendChild(cell);
			list.appendChild(row);
		});
		list.hidden = rows.length === 0;
	};

	/** Open the order summary (folded on phones) and put the cursor on the chosen shipping method. */
	MultiStep.prototype.showMethods = function () {
		var toggle = this.form.querySelector('.pagapress-summary-toggle');
		if (toggle && !toggle.hidden && toggle.getAttribute('aria-expanded') !== 'true') { toggle.click(); }
		var method = document.querySelector('input[name^="shipping_method"]:checked, select[name^="shipping_method"]') ||
			document.querySelector('input[type="radio"][name^="shipping_method"]');
		if (!method) { return; }
		var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
		method.focus({ preventScroll: true });
		method.scrollIntoView({ block: 'center', behavior: reduce ? 'auto' : 'smooth' });
	};

	MultiStep.prototype.revealError = function () {
		var form = this.form;
		// Classic themes mark each line of the error list; block themes mark the banner itself when there is one error.
		var ids = Array.prototype.map.call(document.querySelectorAll('.woocommerce-NoticeGroup-checkout [data-id], .woocommerce-error [data-id]'), function (n) { return n.getAttribute('data-id'); });
		var target = null;
		ids.some(function (id) { target = document.getElementById(id) || form.querySelector('[name="' + id + '"]'); return !!target; });
		if (!target) { target = form.querySelector('.woocommerce-invalid input, .woocommerce-invalid select'); }
		if (!target) { return; }
		var panel = target.closest('[data-pagapress-panel]');
		if (panel) {
			var step = panel.getAttribute('data-pagapress-panel');
			if (step !== this.current && this.steps.indexOf(step) !== -1) {
				this.current = step;
				this.render(false);
			}
			var input = target.matches('input, select, textarea') ? target : target.querySelector('input:not([type="hidden"]):not(:disabled), select, textarea');
			window.setTimeout(function () { (input || target).focus(); }, 30);
		}
	};

	/* ------------------------------------------------------------------
	 * Summary: sticky (only when it fits) + mobile toggle
	 * ---------------------------------------------------------------- */

	function initSummary(form) {
		var summary = form.querySelector('.pagapress-form__summary');
		if (!summary) { return; }

		if (cfg.sticky) {
			var check = function () {
				var fits = summary.offsetHeight + 48 < window.innerHeight;
				summary.classList.toggle('is-sticky', fits);
			};
			check();
			window.addEventListener('resize', K.debounce(check, 150));
			onWoo('updated_checkout', check);
			if (window.ResizeObserver) { new ResizeObserver(K.debounce(check, 100)).observe(summary); }
		}

		var toggle = summary.querySelector('.pagapress-summary-toggle');
		if (!toggle || !cfg.mobileToggle) { return; }
		var mq = window.matchMedia('(max-width: 899.98px)');
		var label = toggle.querySelector('.pagapress-summary-toggle__label');
		var totalEl = toggle.querySelector('.pagapress-summary-toggle__total');

		function setTotal() {
			var amount = form.querySelector('.order-total .woocommerce-Price-amount');
			totalEl.textContent = amount ? amount.textContent.trim() : '';
		}
		function set(expanded) {
			toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
			summary.classList.toggle('pagapress-summary-collapsed', !expanded);
			label.textContent = expanded ? i18n.hideSummary : i18n.showSummary;
		}
		function apply() {
			toggle.hidden = !mq.matches;
			set(!mq.matches);
		}
		toggle.addEventListener('click', function () { set(toggle.getAttribute('aria-expanded') !== 'true'); });
		if (mq.addEventListener) { mq.addEventListener('change', apply); } else if (mq.addListener) { mq.addListener(apply); }
		apply();
		setTotal();
		onWoo('updated_checkout', setTotal);
	}

	/* ------------------------------------------------------------------
	 * Inline validation on blur (one-page and multi-step)
	 * ---------------------------------------------------------------- */

	function initInlineValidation(form) {
		if (!cfg.inlineValidation) { return; }
		form.addEventListener('focusout', function (e) {
			var row = e.target.closest && e.target.closest('.form-row');
			if (!row || !e.target.matches('input, select, textarea')) { return; }
			// Only validate a field the customer actually touched.
			if (!e.target.value && !row.classList.contains('woocommerce-invalid')) { return; }
			window.setTimeout(function () { validateRow(row); }, 0);
		});
		form.addEventListener('input', function (e) {
			var row = e.target.closest && e.target.closest('.form-row.woocommerce-invalid');
			if (row) { validateRow(row); }
		});
	}

	/* ------------------------------------------------------------------
	 * "Have a coupon?" disclosure (Woo's own apply_coupon endpoint)
	 * ---------------------------------------------------------------- */

	function initCoupon() {
		var box = document.querySelector('.pagapress-coupon');
		// A theme template without our box: give WooCommerce's own coupon form back.
		if (!box) { document.body.classList.remove('pagapress-coupon-inline'); return; }
		var toggle = box.querySelector('.pagapress-coupon__toggle');
		var panel = box.querySelector('.pagapress-coupon__panel');
		var input = box.querySelector('.pagapress-coupon__input');
		var apply = box.querySelector('.pagapress-coupon__apply');
		var msg = box.querySelector('.pagapress-coupon__msg');

		toggle.addEventListener('click', function () {
			var open = toggle.getAttribute('aria-expanded') !== 'true';
			toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
			panel.hidden = !open;
			if (open) { input.focus(); }
		});
		input.addEventListener('keydown', function (e) {
			if (e.key === 'Enter') { e.preventDefault(); submit(); }
		});
		apply.addEventListener('click', submit);

		function submit() {
			var params = window.wc_checkout_params;
			var code = input.value.trim();
			msg.className = 'pagapress-coupon__msg';
			if (!code) { msg.classList.add('is-error'); msg.textContent = i18n.couponEmpty; input.focus(); return; }
			if (!params) { return; }
			apply.setAttribute('aria-busy', 'true');
			apply.disabled = true;
			var body = new URLSearchParams();
			body.append('security', params.apply_coupon_nonce);
			body.append('coupon_code', code);
			var email = document.querySelector('input[name="billing_email"]');
			if (email) { body.append('billing_email', email.value); }
			fetch(String(params.wc_ajax_url).replace('%%endpoint%%', 'apply_coupon'), {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			}).then(function (r) { return r.text(); }).then(function (html) {
				var tmp = document.createElement('div');
				tmp.innerHTML = html;
				var text = tmp.textContent.replace(/\s+/g, ' ').trim();
				var isError = /woocommerce-error|is-error/.test(html);
				msg.classList.add(isError ? 'is-error' : 'is-success');
				msg.textContent = text || (isError ? '' : i18n.couponApplied);
				if (!isError) {
					input.value = '';
					if ($) {
						$(document.body).trigger('applied_coupon_in_checkout', [code]);
						$(document.body).trigger('update_checkout', { update_shipping_method: false });
					}
				} else {
					input.setAttribute('aria-invalid', 'true');
					input.focus();
					if ($) { $(document.body).trigger('errored_coupon_in_checkout', [code, html]); }
				}
			}).catch(function () {
				msg.classList.add('is-error');
				msg.textContent = (K.cfg.i18n && K.cfg.i18n.error) || '';
			}).then(function () {
				apply.removeAttribute('aria-busy');
				apply.disabled = false;
			});
		}
		input.addEventListener('input', function () { input.removeAttribute('aria-invalid'); });
	}

	/* ------------------------------------------------------------------ */

	K.ready(function () {
		if (cfg.page === 'checkout') { K.track('checkout_view', { layout: cfg.layout }); }
		var form = document.querySelector('form.checkout.pagapress-form');
		initCoupon(); // Also with the theme's own checkout layout.
		if (!form) { return; }
		initSummary(form);
		initInlineValidation(form);
		if (form.getAttribute('data-pagapress-layout') === 'multi-step') {
			K.checkoutSteps = new MultiStep(form);
		}
	});

	/** Public helpers for other modules / themes. */
	K.validateCheckoutContainer = validateContainer;
})(window, document);
