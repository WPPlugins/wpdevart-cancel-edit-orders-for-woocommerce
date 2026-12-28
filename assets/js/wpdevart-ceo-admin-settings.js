/**
 * WpDevArt: Cancel & Edit Orders for WooCommerce
 * Admin settings screen behavior.
 */
(function ($) {
	'use strict';

	var params = window.wpdevartCeoAdmin || {};
	params.i18n = params.i18n || {};

	var $form = $('#wpdevart-ceo-a-form');
	var dirty = false;

	function changed() {
		markDirty();

		// Add-ons (premium style options) refresh their previews here.
		$(document).trigger('wpdevart-ceo:settings-changed');
	}

	/* Color pickers (Iris via wp-color-picker), for fields add-ons register. */

	if ($.fn.wpColorPicker) {
		$('.wpdevart-ceo-a-color').wpColorPicker({
			change: function (event, ui) {
				if (ui && ui.color) {
					$(event.target).val(ui.color.toString());
				}

				changed();
			},
			clear: changed
		});
	}

	/* Enhanced selects: category pickers (selectWoo). */

	function enhance($scope) {
		if (!$.fn.selectWoo) {
			return;
		}

		$scope.find('select.wpdevart-ceo-a-cats').filter(':not(.enhanced)').each(function () {
			if ($(this).closest('template').length) {
				return;
			}

			$(this).selectWoo({
				width: '100%',
				minimumResultsForSearch: 10,
				placeholder: $(this).data('placeholder') || ''
			}).addClass('enhanced');
		});
	}

	enhance($form);

	$form.on('change', 'select.wpdevart-ceo-a-cats', markDirty);

	/* Dependent rows. A plain `field` token (a checkbox) dims the row and
	   says why to screen readers, so options stay discoverable; a
	   `field=value` token (a select) hides the row until that value is
	   chosen. */

	function setDescribedBy($control, id, add) {
		var ids = String($control.attr('aria-describedby') || '').split(/\s+/).filter(function (token) {
			return token && token !== id;
		});

		if (add) {
			ids.push(id);
		}

		if (ids.length) {
			$control.attr('aria-describedby', ids.join(' '));
		} else {
			$control.removeAttr('aria-describedby');
		}
	}

	function syncConditionalRows() {
		$('.wpdevart-ceo-a-field[data-requires]').each(function (index) {
			var $row = $(this);
			var missing = [];
			var shown = true;
			var noteId = 'wpdevart-ceo-a-requires-' + index;
			var $note = $row.find('.wpdevart-ceo-a-field__requires');

			String($row.data('requires')).split(',').forEach(function (token) {
				var parts = $.trim(token).split('=');
				var negate = '!' === parts[0].charAt(0);
				var id = negate ? parts[0].slice(1) : parts[0];
				var $field = $('#wpdevart-ceo-field-' + id);

				if (!$field.length) {
					return;
				}

				if (parts.length > 1) {
					if (String($field.val()) !== parts.slice(1).join('=')) {
						shown = false;
					}
				} else if ($field.is(':checkbox')) {
					// "!field": the row is only needed while that toggle is off.
					if (negate ? $field.is(':checked') : !$field.is(':checked')) {
						if (negate) {
							shown = false;
						} else {
							missing.push($.trim($('#wpdevart-ceo-field-' + id + '-title').text()) || id);
						}
					}
				}
			});

			if (!$note.length) {
				$note = $('<span class="screen-reader-text wpdevart-ceo-a-field__requires"></span>').attr('id', noteId);
				$row.find('.wpdevart-ceo-a-field__desc').first().append($note);
			}

			noteId = $note.attr('id');
			$note.text(missing.length ? String(params.i18n.requires || 'Turn on %s to use this setting.').replace('%s', missing.join(', ')) : '');

			$row.toggleClass('is-disabled', missing.length > 0);
			$row.toggleClass('is-hidden', !shown);
			$row.find(':input').not('[type="hidden"]').each(function () {
				var $control = $(this);

				if (missing.length) {
					$control.attr('aria-disabled', 'true');
				} else {
					$control.removeAttr('aria-disabled');
				}

				setDescribedBy($control, noteId, missing.length > 0);
			});
		});
	}

	$form.on('change', 'input[type="checkbox"], select', syncConditionalRows);
	syncConditionalRows();

	/* Dirty state: warn before losing unsaved changes. */

	function markDirty() {
		dirty = true;
	}

	$form.on('change input', ':input', changed);

	window.addEventListener('beforeunload', function (e) {
		if (dirty) {
			e.preventDefault();
			e.returnValue = '';
		}
	});

	$('.wpdevart-ceo-a-tabs a').on('click', function (e) {
		if (!dirty) {
			return;
		}

		if (window.confirm(params.i18n.unsaved || 'You have unsaved changes.')) {
			dirty = false;
		} else {
			e.preventDefault();
		}
	});

	/* AJAX save with explicit success AND error feedback. */

	function setSaveState(state, message) {
		var $buttons = $('.wpdevart-ceo-a-save');
		var $status = $('.wpdevart-ceo-a-savebar__status');

		$buttons.removeClass('is-saved is-error');
		$status.removeClass('is-success is-error');

		if ('saving' === state) {
			$buttons.prop('disabled', true).text(params.i18n.saving || 'Saving…');
			$status.text('');
		} else if ('saved' === state) {
			$buttons.addClass('is-saved').text(params.i18n.saved || 'Saved');
			$status.addClass('is-success').text(message || '');
		} else if ('error' === state) {
			$buttons.addClass('is-error').prop('disabled', false).text(params.i18n.save || 'Save Changes');
			$status.addClass('is-error').text(message || params.i18n.error || 'Could not save.');
		} else {
			$buttons.prop('disabled', false).text(params.i18n.save || 'Save Changes');
			$status.text('');
		}
	}

	/* Notices queued during an AJAX save (res.data.notices): shown where the
	   server-rendered admin notices appear, as text only. */

	var NOTICE_TYPES = ['success', 'warning', 'error', 'info'];

	function showSaveNotices(notices) {
		var doc = window.document;
		var old = doc.querySelectorAll('.wpdevart-ceo-a-save-notice');
		var anchor = doc.querySelector('.wp-header-end') || doc.querySelector('.wrap h1, .wrap h2');
		var added = 0;
		var next;
		var i;

		for (i = 0; i < old.length; i++) {
			if (old[i].parentNode) {
				old[i].parentNode.removeChild(old[i]);
			}
		}

		if (!anchor || !anchor.parentNode || !Array.isArray(notices)) {
			return 0;
		}

		next = anchor.nextSibling;

		notices.forEach(function (notice) {
			var message, url, label, type, box, p, link;

			if (!notice || 'object' !== typeof notice) {
				return;
			}

			message = String(null == notice.message ? '' : notice.message);
			url = String(null == notice.link_url ? '' : notice.link_url);
			label = String(null == notice.link_text ? '' : notice.link_text);
			type = NOTICE_TYPES.indexOf(notice.type) > -1 ? notice.type : 'info';

			if (!message) {
				return;
			}

			box = doc.createElement('div');
			p = doc.createElement('p');
			box.className = 'notice notice-' + type + ' is-dismissible wpdevart-ceo-a-save-notice';
			p.appendChild(doc.createTextNode(message));

			if (url && label && /^https?:\/\//i.test(url)) {
				link = doc.createElement('a');
				link.setAttribute('href', url);
				link.appendChild(doc.createTextNode(label));
				p.appendChild(doc.createTextNode(' '));
				p.appendChild(link);
			}

			box.appendChild(p);
			anchor.parentNode.insertBefore(box, next);
			added++;
		});

		if (added) {
			$(doc).trigger('wp-notice-added');
		}

		return added;
	}

	var idleTimer = null;

	$form.on('submit', function (e) {
		e.preventDefault();

		window.clearTimeout(idleTimer);
		setSaveState('saving');

		$.post(window.ajaxurl, $form.serialize() + '&action=wpdevart_ceo_save_settings')
			.done(function (res) {
				if (res && res.success) {
					dirty = false;
					var shown = showSaveNotices((res.data && res.data.notices) || []);
					setSaveState('saved', (res.data && res.data.message) || '');

					window.clearTimeout(idleTimer);
					idleTimer = window.setTimeout(function () {
						setSaveState('idle');
					}, shown ? 8000 : 2500);

					// Add-ons react to a save.
					$(document).trigger('wpdevart-ceo:settings-saved', [res.data || {}, shown]);
				} else {
					setSaveState('error', res && res.data && res.data.message);
				}
			})
			.fail(function () {
				setSaveState('error');
			});
	});

	/* Reset Defaults: confirm, reset the current tab, reload. */

	$form.on('click', '.wpdevart-ceo-a-reset', function (e) {
		e.preventDefault();

		if (!window.confirm(params.i18n.resetConfirm || 'Reset this tab to its default settings?')) {
			return;
		}

		var $buttons = $('.wpdevart-ceo-a-save, .wpdevart-ceo-a-reset');
		var $status = $('.wpdevart-ceo-a-savebar__status');

		$buttons.prop('disabled', true);
		$status.removeClass('is-success is-error').text(params.i18n.resetting || 'Restoring defaults…');

		$.post(window.ajaxurl, $form.serialize() + '&action=wpdevart_ceo_reset_settings')
			.done(function (res) {
				if (res && res.success) {
					dirty = false;
					$status.addClass('is-success').text((res.data && res.data.message) || '');

					window.setTimeout(function () {
						window.location.reload();
					}, 600);
				} else {
					$buttons.prop('disabled', false);
					$status.addClass('is-error').text((res && res.data && res.data.message) || params.i18n.error || 'Could not reset.');
				}
			})
			.fail(function () {
				$buttons.prop('disabled', false);
				$status.addClass('is-error').text(params.i18n.error || 'Could not reset.');
			});
	});

	/* Copy chips */

	$('.wpdevart-ceo-a-copy').on('click', function () {
		var $button = $(this);
		var text = $button.data('copy');

		function done() {
			var original = $button.text();

			$button.addClass('is-copied').text(params.i18n.copied || 'Copied');

			window.setTimeout(function () {
				$button.removeClass('is-copied').text(original);
			}, 1600);
		}

		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(text).then(done);
		} else {
			var textarea = document.createElement('textarea');
			textarea.value = text;
			document.body.appendChild(textarea);
			textarea.select();

			try {
				document.execCommand('copy');
				done();
			} catch (err) {
				// Clipboard unavailable: nothing to signal.
			}

			document.body.removeChild(textarea);
		}
	});
})(jQuery);
