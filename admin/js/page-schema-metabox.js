/**
 * Classic editor page schema metabox interactions.
 */
(function ($) {
	'use strict';

	function toggleSchemaConfig() {
		var mode = $('input[name="digispot_schema_mode"]:checked').val();
		if (mode === 'site_only') {
			$('.digispot-page-schema-config').hide();
		} else {
			$('.digispot-page-schema-config').show();
		}
	}

	function toggleManualSchema() {
		if ($('input[name="digispot_auto_generate"]').is(':checked')) {
			$('.digispot-manual-schema').hide();
		} else {
			$('.digispot-manual-schema').show();
		}
	}

	$(function () {
		$('input[name="digispot_schema_mode"]').on('change', toggleSchemaConfig);
		$('input[name="digispot_auto_generate"]').on('change', toggleManualSchema);
		toggleSchemaConfig();
		toggleManualSchema();

		$('#digispot-generate-preview').on('click', function () {
			var $button = $(this);
			var postId = digispotPageSchema.postId;

			if (!postId) {
				return;
			}

			$button.prop('disabled', true);

			$.ajax({
				url: digispotPageSchema.apiUrl + 'page-schema/' + postId + '/generate',
				method: 'GET',
				headers: {
					'X-WP-Nonce': digispotPageSchema.nonce
				}
			})
				.done(function (response) {
					var schema = response && response.schema ? response.schema : response;
					var formatted = typeof schema === 'string'
						? schema
						: JSON.stringify(schema, null, 2);

					$('#digispot-schema-preview-content').text(formatted);
					$('#digispot-schema-preview').show();
					$('textarea[name="digispot_schema_json"]').val(formatted);
				})
				.fail(function (xhr) {
					var i18n = (window.digispotPageSchema && window.digispotPageSchema.i18n) || {};
					var message = (xhr.responseJSON && xhr.responseJSON.message) || i18n.previewFailed;
					window.alert(message);
				})
				.always(function () {
					$button.prop('disabled', false);
				});
		});
	});
}(jQuery));
