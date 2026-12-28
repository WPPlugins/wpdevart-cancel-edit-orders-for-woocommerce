/**
 * WpDevArt: Cancel & Edit Orders for WooCommerce
 * Order screens: copy links and confirm dangerous actions.
 */
(function () {
	'use strict';

	var params = window.wpdevartCeoOrders || {};

	document.addEventListener('click', function (e) {
		var target = e.target;

		if (!target || !target.closest) {
			return;
		}

		var copy = target.closest('.wpdevart-ceo-copy');

		if (copy) {
			e.preventDefault();

			var text = copy.getAttribute('data-copy') || '';
			var label = copy.textContent;
			var done = function () {
				copy.textContent = params.copied || 'Copied';
				window.setTimeout(function () {
					copy.textContent = label;
				}, 1600);
			};

			if (navigator.clipboard && window.isSecureContext) {
				navigator.clipboard.writeText(text).then(done);
			} else {
				var area = document.createElement('textarea');
				area.value = text;
				document.body.appendChild(area);
				area.select();

				try {
					document.execCommand('copy');
					done();
				} catch (err) {
					window.prompt('', text); // eslint-disable-line no-alert
				}

				document.body.removeChild(area);
			}

			return;
		}

		var confirmLink = target.closest('[data-confirm]');

		if (confirmLink && !window.confirm(confirmLink.getAttribute('data-confirm'))) { // eslint-disable-line no-alert
			e.preventDefault();
		}
	});
})();
