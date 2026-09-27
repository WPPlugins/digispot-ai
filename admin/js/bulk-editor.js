/**
 * Bulk editor inline save for SEO columns on the posts list screen.
 */
(function ($) {
	'use strict';

	function getMaxLength(field) {
		if (field === '_digispot_meta_title') {
			return 60;
		}
		if (field === '_digispot_meta_description') {
			return 160;
		}
		return 50;
	}

	function updateLengthDisplay($field, length) {
		var metaKey = $field.data('field');
		var maxLength = getMaxLength(metaKey);
		var $length = $field.find('.field-length');
		var color = '#9ca3af';

		if (metaKey === '_digispot_meta_title') {
			if (length >= 50 && length <= 60) {
				color = '#10b981';
			} else if (length > 0) {
				color = '#f59e0b';
			}
		} else if (metaKey === '_digispot_meta_description') {
			if (length >= 150 && length <= 160) {
				color = '#10b981';
			} else if (length > 0) {
				color = '#f59e0b';
			}
		}

		$length.text(length + ' / ' + maxLength).css('color', color);
	}

	function showInlineNotice($field, message, type) {
		$field.find('.digispot-inline-notice').remove();
		var bg = type === 'error' ? '#fef2f2' : '#f0fdf4';
		var border = type === 'error' ? '#fecaca' : '#bbf7d0';
		var color = type === 'error' ? '#b91c1c' : '#15803d';
		var $notice = $(
			'<div class="digispot-inline-notice" role="alert" style="margin-top:4px;padding:6px 8px;font-size:12px;border-radius:4px;border:1px solid ' +
				border +
				';background:' +
				bg +
				';color:' +
				color +
				';">' +
				message +
				'</div>'
		);
		$field.append($notice);
		setTimeout(function () {
			$notice.fadeOut(200, function () {
				$(this).remove();
			});
		}, 5000);
	}

	function closeEditor($field) {
		$field.find('.digispot-inline-editor').remove();
		$field.find('.field-content').show();
	}

	$(document).on('click', '.digispot-edit-btn', function (e) {
		e.preventDefault();

		var $field = $(this).closest('.digispot-editable-field');
		if ($field.find('.digispot-inline-editor').length) {
			return;
		}

		var currentValue = $field.data('value') || '';
		var metaKey = $field.data('field');
		var isTextarea = metaKey === '_digispot_meta_description';
		var $editor = $('<div class="digispot-inline-editor" style="margin-top:4px;"></div>');
		var $input;

		if (isTextarea) {
			$input = $('<textarea rows="3" style="width:100%;font-size:12px;"></textarea>');
		} else {
			$input = $('<input type="text" style="width:100%;font-size:12px;">');
		}

		$input.val(currentValue);
		$editor.append($input);

		var $actions = $('<div style="margin-top:4px;display:flex;gap:6px;"></div>');
		var $save = $('<button type="button" class="button button-small">Save</button>');
		var $cancel = $('<button type="button" class="button button-small">Cancel</button>');
		$actions.append($save, $cancel);
		$editor.append($actions);

		$field.find('.field-content').hide();
		$field.append($editor);
		$input.trigger('focus');

		$cancel.on('click', function () {
			closeEditor($field);
		});

		$save.on('click', function () {
			var value = $input.val();
			$save.prop('disabled', true);

			$.post(digispotBulkEditor.ajaxUrl, {
				action: 'digispot_inline_save',
				nonce: digispotBulkEditor.nonce,
				post_id: $field.data('post-id'),
				field: metaKey,
				value: value
			})
				.done(function (response) {
					if (!response || !response.success) {
						showInlineNotice(
							$field,
							(response && response.data && response.data.message) || 'Save failed.',
							'error'
						);
						return;
					}

					$field.data('value', value);
					$field.find('.field-content > span').first()
						.removeAttr('style')
						.css('font-size', '12px')
						.text(value.length > 40 ? value.substring(0, 40) + '…' : value);
					updateLengthDisplay($field, value.length);
					showInlineNotice($field, 'Saved.', 'success');
					closeEditor($field);
				})
				.fail(function () {
					showInlineNotice($field, 'Save failed. Please try again.', 'error');
				})
				.always(function () {
					$save.prop('disabled', false);
				});
		});
	});
}(jQuery));
