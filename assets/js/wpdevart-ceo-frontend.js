/**
 * WpDevArt: Cancel & Edit Orders for WooCommerce
 * Storefront: keeps "time left" up to date, opens the cancel section from a
 * #wpdevart-ceo-cancel link and stops double submits. Everything works
 * without it.
 */
(function () {
	'use strict';

	var i18n = window.wpdevartCeo || {};

	function format(template, a, b) {
		return String(template || '').replace('%1$s', a).replace('%2$s', b).replace('%s', a);
	}

	// "N days" in the plural form of the store's language (sent for 1-31;
	// above that, 20-29 share the forms of every longer count).
	function dayForm(days) {
		var forms = i18n.day_forms || {};

		return forms[days > 31 ? 20 + (days % 10) : days] || forms[31] || '';
	}

	function human(seconds) {
		var days = Math.floor(seconds / 86400);
		var hours = Math.floor((seconds % 86400) / 3600);
		var minutes = Math.floor((seconds % 3600) / 60);

		if (days > 0) {
			return format(dayForm(days), days, hours);
		}

		// A whole hour reads "1 h" (never "1 h 1 min" for 60:00).
		if (hours > 0 && 0 === minutes && i18n.whole_hours) {
			return format(i18n.whole_hours, hours);
		}

		// Under a minute still reads "1 min", never "0 min".
		minutes = Math.max(seconds > 0 ? 1 : 0, minutes);

		if (hours > 0) {
			return format(i18n.hours, hours, minutes);
		}

		return format(i18n.minutes, minutes);
	}

	var started = Date.now();
	var timers = Array.prototype.slice.call(document.querySelectorAll('[data-wpdevart-ceo-left]'));

	function tick() {
		var elapsed = Math.floor((Date.now() - started) / 1000);

		timers.forEach(function (el) {
			var left = parseInt(el.getAttribute('data-wpdevart-ceo-left'), 10) - elapsed;
			var span = el.querySelector('.wpdevart-ceo-left');

			if (left <= 0) {
				var box = el.closest('.wpdevart-ceo-box, .wpdevart-ceo-page');

				// An unpaid order can still be cancelled while it waits for its
				// payment: only the time line and the address and note forms go,
				// as after a reload.
				if (el.getAttribute('data-wpdevart-ceo-end') === 'cancel') {
					el.hidden = true;

					Array.prototype.forEach.call(box ? box.querySelectorAll('[data-wpdevart-ceo-change]') : [], function (node) {
						node.hidden = true;
					});

					return;
				}

				var message = el.querySelector('.wpdevart-ceo-box__message');
				// The order's own text (placeholders filled in); older template
				// overrides do not have it.
				var closed = el.getAttribute('data-wpdevart-ceo-closed') || i18n.closed;

				if (message && closed) {
					message.textContent = closed;
				}

				var buttons = box ? box.querySelectorAll('.wpdevart-ceo-box__buttons, form') : [];

				Array.prototype.forEach.call(buttons, function (node) {
					node.hidden = true;
				});

				return;
			}

			if (span) {
				span.textContent = human(left);
			}
		});
	}

	if (timers.length) {
		window.setInterval(tick, 30000);
	}

	// A link to #wpdevart-ceo-cancel opens the cancellation section.
	function openCancel() {
		if (window.location.hash !== '#wpdevart-ceo-cancel') {
			return;
		}

		var section = document.getElementById('wpdevart-ceo-cancel');

		if (section && 'DETAILS' === section.tagName) {
			section.open = true;
			section.scrollIntoView({ block: 'start' });
		}
	}

	openCancel();
	window.addEventListener('hashchange', openCancel);

	// One submit per form.
	Array.prototype.forEach.call(document.querySelectorAll('.wpdevart-ceo-page form'), function (form) {
		form.addEventListener('submit', function () {
			if (form.getAttribute('data-sent')) {
				return;
			}

			form.setAttribute('data-sent', '1');

			window.setTimeout(function () {
				Array.prototype.forEach.call(form.querySelectorAll('button[type="submit"]'), function (button) {
					button.disabled = true;
				});
			}, 0);
		});
	});
})();
