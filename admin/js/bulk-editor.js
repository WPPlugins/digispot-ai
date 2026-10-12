/**
 * Edit SEO dialog for the Posts and Pages lists: title, description and focus
 * keyword for one row, with a live Google preview. Saves in one request and
 * swaps in the re-rendered cells.
 */
(function ($) {
	'use strict';

	var cfg = window.digispotBulkEditor || {};
	// English fallbacks, used only if the localized strings (digispotBulkEditor.i18n,
	// translated in PHP) are missing, so the screen never shows blank or "undefined".
	var t = Object.assign({
		saving: 'Saving…',
		save: 'Save',
		failed: 'Save failed. Please try again.',
		kwInTitle: 'In title',
		kwNoTitle: 'Not in title',
		kwInDesc: 'in description',
		kwNoDesc: 'not in description',
		auto: 'auto',
		automatic: 'Automatic',
		customNote: 'Written by hand in the page editor. Edit it there.',
		noSchemaNote: 'With the business hidden, pick a page type or the page has no schema.',
		contentNote: 'Needs matching content on the page (questions, steps…). Checked when you save.',
		bulkCount: '%d pages selected',
		bulkNone: 'Select pages in the list first, then choose Bulk SEO editor again.',
		bulkNothing: 'Nothing would change on the selected pages.',
		bulkSkipped: '%d selected pages are left out because you can’t edit them.',
		bulkPage: 'Page',
		bulkBefore: 'Now',
		bulkAfter: 'After',
		bulkWillChange: '%d changes. Title/description changes can be undone for 24 hours.',
		bulkProgress: 'Applying… %1$d of %2$d pages',
		resetConfirm: 'Reset the SEO title, description, keyword, canonical, robots, schema and location of the selected pages to the site defaults? You can undo this for 24 hours.'
	}, cfg.i18n || {});

	// "Reset SEO fields…" asks first (it can still be undone for 24 hours);
	// "Bulk SEO editor…" opens its dialog instead of submitting.
	$(document).on('click', '#doaction, #doaction2', function (e) {
		var which = this.id === 'doaction' ? '#bulk-action-selector-top' : '#bulk-action-selector-bottom';
		var action = $(which).val();
		if (action === 'digispot_reset' && !window.confirm(t.resetConfirm)) {
			e.preventDefault();
		}
		if (action === 'digispot_bulk_editor') {
			e.preventDefault();
			openBulk();
		}
	});

	// ---- Bulk SEO editor ------------------------------------------------
	var bulkDialog = document.getElementById('digispot-bulk-dialog');
	var $bulk = $(bulkDialog);
	var bulkIds = [];
	var BATCH = 5; // AI calls are slow; small batches keep each request short

	function bulkOp() {
		return $bulk.find('[name="op"]:checked').val();
	}

	function bulkArgs() {
		var $area = $bulk.find('.digispot-bulk-args[data-op="' + bulkOp() + '"]');
		var args = {};
		$area.find('input, select').each(function () {
			if (this.type === 'checkbox') {
				args[this.name] = this.checked ? '1' : '0';
			} else {
				args[this.name] = $(this).val();
			}
		});
		return args;
	}

	function bulkError(msg) {
		$bulk.find('.digispot-seo-error').text(msg || '').prop('hidden', !msg);
	}

	function bulkPost(step, extra) {
		return $.post(cfg.ajaxUrl, $.extend({
			action: 'digispot_bulk_seo',
			nonce: cfg.nonce,
			step: step,
			op: bulkOp(),
			args: bulkArgs(),
			ids: bulkIds
		}, extra || {}));
	}

	function failMsg(xhr) {
		return (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || t.failed;
	}

	function resetPreview() {
		$bulk.find('.digispot-bulk-preview').prop('hidden', true).empty();
		$bulk.find('[data-bulk-apply]').prop('disabled', true);
		$bulk.find('[data-bulk-status]').text('');
		bulkError('');
	}

	function openBulk() {
		if (!bulkDialog || typeof bulkDialog.showModal !== 'function') {
			return;
		}
		bulkIds = $('#the-list input[name="post[]"]:checked').map(function () {
			return this.value;
		}).get();
		$bulk.find('[data-bulk-count]').text(bulkIds.length ? t.bulkCount.replace('%d', bulkIds.length) : t.bulkNone);
		$bulk.find('[data-bulk-preview]').prop('disabled', !bulkIds.length);
		resetPreview();
		bulkDialog.showModal();
	}

	if (bulkDialog) {
		$bulk.on('change', '[name="op"]', function () {
			$bulk.find('.digispot-bulk-args').prop('hidden', true);
			$bulk.find('.digispot-bulk-args[data-op="' + bulkOp() + '"]').prop('hidden', false);
			resetPreview();
		});
		$bulk.on('input change', '.digispot-bulk-args input, .digispot-bulk-args select', resetPreview);
		$bulk.on('click', '[data-close]', function () {
			bulkDialog.close();
		});

		$bulk.on('click', '[data-bulk-preview]', function () {
			resetPreview();
			var $btn = $(this).prop('disabled', true);
			bulkPost('preview')
				.done(function (r) {
					if (!r || !r.success) {
						bulkError(failMsg());
						return;
					}
					var $box = $bulk.find('.digispot-bulk-preview').empty().prop('hidden', false);
					if (r.data.skipped) {
						$box.append($('<p class="digispot-seo-hint">').text(t.bulkSkipped.replace('%d', r.data.skipped)));
					}
					if (!r.data.total) {
						$box.append($('<p class="digispot-seo-hint">').text(t.bulkNothing));
						return;
					}
					var $table = $('<table>').append($('<thead><tr><th></th><th></th><th></th></tr></thead>'));
					$table.find('th').eq(0).text(t.bulkPage).end().eq(1).text(t.bulkBefore).end().eq(2).text(t.bulkAfter);
					var $body = $('<tbody>').appendTo($table);
					r.data.rows.forEach(function (row) {
						$('<tr>')
							.append($('<td>').text(row.page))
							.append($('<td class="is-before">').text(row.before || '—'))
							.append($('<td class="is-after">').text(row.after))
							.appendTo($body);
					});
					$box.append($table);
					$bulk.find('[data-bulk-status]').text(t.bulkWillChange.replace('%d', r.data.total));
					$bulk.find('[data-bulk-apply]').prop('disabled', false);
				})
				.fail(function (xhr) {
					bulkError(failMsg(xhr));
				})
				.always(function () {
					$btn.prop('disabled', false);
				});
		});

		$bulk.on('click', '[data-bulk-apply]', function () {
			var $apply = $(this).prop('disabled', true);
			var $status = $bulk.find('[data-bulk-status]');
			var ids = bulkIds.slice();
			var changed = 0;
			var failed = 0;
			var stopped = false;
			var errors = [];
			bulkPost('snapshot')
				.done(function (snap) {
					var token = snap && snap.success ? snap.data.token : '';
					var i = 0;
					(function next() {
						if (i >= ids.length || stopped) {
							// The notice says how many failed and why, not just "0 written".
							bulkPost('finish', { token: token, changed: changed, failed: failed, error: errors[0] || '', ids: [] }).always(function () {
								window.location.reload(); // the notice (with Undo) shows on reload
							});
							return;
						}
						var chunk = ids.slice(i, i + BATCH);
						i += BATCH;
						$status.text(t.bulkProgress.replace('%1$d', Math.min(i, ids.length)).replace('%2$d', ids.length));
						bulkPost('apply', { ids: chunk, token: token })
							.done(function (r) {
								if (r && r.success) {
									changed += r.data.changed;
									failed += r.data.failed || 0;
									stopped = stopped || !!r.data.stopped;
									errors = errors.concat(r.data.errors || []);
								}
							})
							.fail(function (xhr) {
								failed += chunk.length;
								errors.push(failMsg(xhr));
							})
							.always(function () {
								if (errors.length) {
									bulkError(errors.slice(0, 3).join(' '));
								}
								next();
							});
					})();
				})
				.fail(function (xhr) {
					bulkError(failMsg(xhr));
					$apply.prop('disabled', false);
				});
		});
	}
	var dialog = document.getElementById('digispot-seo-dialog');
	if (!dialog || typeof dialog.showModal !== 'function') {
		return;
	}

	var $dialog = $(dialog);
	var $form = $dialog.find('form');
	var $title = $form.find('[name="title"]');
	var $desc = $form.find('[name="description"]');
	var $keyword = $form.find('[name="keyword"]');
	var $error = $form.find('.digispot-seo-error');
	var $save = $form.find('.digispot-seo-save');
	var current = null; // { data, $row }
	var types = {};
	$form.find('[name="s_schemaType"] option').each(function () {
		types[this.value] = $(this).text();
	});

	function radio(name, value) {
		$form.find('[name="' + name + '"][value="' + value + '"]').prop('checked', true);
	}

	function radioVal(name) {
		return $form.find('[name="' + name + '"]:checked').val();
	}

	function setSettings(st) {
		radio('s_index', st.index ? '1' : '0');
		radio('s_follow', st.follow ? '1' : '0');
		radio('s_sitemap', st.sitemap ? '1' : '0');
		radio('s_canonical_mode', st.canonical ? 'custom' : 'self');
		$form.find('[name="s_canonical"]').val(st.canonical);
		radio('s_business', st.business ? '1' : '0');
		$form.find('[name="s_schemaType"]').val(st.schemaType);
		$form.find('[name="s_schemaType"] option[data-auto]').text((types[''] || t.automatic) + ' (' + (types[st.autoType] || st.autoType) + ')');
		$form.find('[name="s_location"]').val(String(st.location || 0));
	}

	// Native .value: jQuery's .val() skips a selected *disabled* option, which
	// would turn "Custom JSON-LD" into "" (Automatic) and overwrite it.
	function schemaTypeVal() {
		var el = $form.find('[name="s_schemaType"]')[0];
		return el ? el.value : '';
	}

	// Only what the user actually changed, so saving a title never rewrites
	// robots, schema or location that were left alone.
	function settingsPayload() {
		var st = current.data.settings || {};
		var now = {
			index: radioVal('s_index') === '1',
			follow: radioVal('s_follow') === '1',
			sitemap: radioVal('s_sitemap') === '1',
			business: radioVal('s_business') === '1',
			canonical: radioVal('s_canonical_mode') === 'custom' ? $.trim($form.find('[name="s_canonical"]').val()) : '',
			schemaType: schemaTypeVal(),
			location: $form.find('[name="s_location"]').length ? Number($form.find('[name="s_location"]').val()) : Number(st.location || 0)
		};
		var payload = {};
		['index', 'follow', 'sitemap', 'business'].forEach(function (k) {
			if (now[k] !== !!st[k]) {
				payload[k] = now[k] ? '1' : '0';
			}
		});
		if (now.canonical !== (st.canonical || '')) {
			payload.canonical = now.canonical;
		}
		if (now.schemaType !== (st.schemaType || '')) {
			payload.schemaType = now.schemaType;
		}
		if (now.location !== Number(st.location || 0)) {
			payload.location = String(now.location);
		}
		return payload;
	}

	// Show only what matters for the current choices.
	function refreshSettings() {
		var noindex = radioVal('s_index') === '0';
		$form.find('[name="s_sitemap"]').prop('disabled', noindex);
		$form.find('[data-note="sitemap"]').toggle(noindex);
		$form.find('[name="s_canonical"]').prop('hidden', radioVal('s_canonical_mode') !== 'custom');

		var type = schemaTypeVal();
		var note = '';
		if (type === 'custom') {
			note = t.customNote;
		} else if (type === 'none' && radioVal('s_business') === '0') {
			note = t.noSchemaNote;
		} else if (/^(FAQPage|HowTo|Recipe|Event|Course)$/.test(type)) {
			note = t.contentNote;
		}
		$form.find('[data-note="type"]').text(note).toggleClass('is-warn', type === 'none' && radioVal('s_business') === '0');
	}

	function lengthClass(len, min, max) {
		if (!len) {
			return '';
		}
		return len >= min && len <= max ? 'is-good' : 'is-warn';
	}

	function updateCount(name, value) {
		var $count = $form.find('[data-count="' + name + '"]');
		var len = value.length;
		$count
			.text(len + ' / ' + $count.data('max'))
			.removeClass('is-good is-warn')
			.addClass(lengthClass(len, Number($count.data('min')), Number($count.data('max'))));
	}

	function prettyUrl(url) {
		return String(url || '').replace(/^https?:\/\//, '').replace(/\/$/, '').replace(/\//g, ' › ');
	}

	function refresh() {
		var d = current.data;
		var title = $title.val();
		var desc = $desc.val();
		var kw = $.trim($keyword.val()).toLowerCase();
		var shownTitle = title || d.autoTitle;
		var shownDesc = desc || d.autoDesc;

		updateCount('title', shownTitle);
		updateCount('description', shownDesc);
		$form.find('[data-count="title"]').append(title ? '' : ' · ' + t.auto);
		$form.find('[data-count="description"]').append(desc || !shownDesc ? '' : ' · ' + t.auto);

		$dialog.find('.digispot-seo-preview-url').text(prettyUrl(d.url));
		$dialog.find('.digispot-seo-preview-title').text(shownTitle);
		$dialog.find('.digispot-seo-preview-desc').text(shownDesc);

		var $check = $form.find('.digispot-seo-kw-check').empty();
		if (kw) {
			var inTitle = shownTitle.toLowerCase().indexOf(kw) !== -1;
			var inDesc = shownDesc.toLowerCase().indexOf(kw) !== -1;
			$check.append(
				$('<span>').addClass(inTitle ? 'is-good' : 'is-warn').text(inTitle ? t.kwInTitle : t.kwNoTitle),
				document.createTextNode(', '),
				$('<span>').addClass(inDesc ? 'is-good' : 'is-warn').text(inDesc ? t.kwInDesc : t.kwNoDesc)
			);
		}
	}

	function open(data, $row, focus) {
		current = { data: data, $row: $row };
		$title.val(data.title).attr('placeholder', data.autoTitle);
		$desc.val(data.desc).attr('placeholder', data.autoDesc);
		$keyword.val(data.keyword);
		setSettings(data.settings || {});
		refreshSettings();
		$error.prop('hidden', true).text('');
		$dialog.find('.digispot-seo-page').text(data.autoTitle);
		// Only users who can open the Digispot app get the link.
		$dialog.find('.digispot-seo-audit-link').attr('href', cfg.auditUrl ? cfg.auditUrl + data.id : '#').toggle(!!cfg.auditUrl);
		refresh();
		dialog.showModal();
		var $focus = focus === 'keyword' ? $keyword : focus === 'description' ? $desc : $title;
		$focus.trigger('focus');
	}

	function close() {
		dialog.close();
		current = null;
	}

	$(document).on('click', '.digispot-seo-edit', function (e) {
		e.preventDefault();
		open($(this).data('seo'), $(this).closest('tr'), $(this).data('focus'));
	});

	$form.on('input', 'input[type="text"], textarea', refresh);
	$form.on('change', '.digispot-seo-settings input, .digispot-seo-settings select', refreshSettings);
	$dialog.on('click', '[data-close]', close);
	// Click on the backdrop closes, like the WordPress media modal.
	$dialog.on('click', function (e) {
		if (e.target === dialog) {
			close();
		}
	});

	$form.on('submit', function (e) {
		e.preventDefault();
		if (!current) {
			return;
		}
		var row = current;
		$save.prop('disabled', true).text(t.saving);
		$error.prop('hidden', true);

		$.post(cfg.ajaxUrl, {
			action: 'digispot_list_save_seo',
			nonce: cfg.nonce,
			post_id: row.data.id,
			title: $title.val(),
			description: $desc.val(),
			keyword: $keyword.val(),
			settings: settingsPayload()
		})
			.done(function (response) {
				if (!response || !response.success) {
					$error.text((response && response.data && response.data.message) || t.failed).prop('hidden', false);
					return;
				}
				$.each(response.data.cells || {}, function (column, html) {
					row.$row.find('td.column-' + column).html(html);
				});
				close();
				row.$row.addClass('digispot-row-saved');
				setTimeout(function () {
					row.$row.removeClass('digispot-row-saved');
				}, 1500);
			})
			.fail(function (xhr) {
				var msg = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
				$error.text(msg || t.failed).prop('hidden', false);
			})
			.always(function () {
				$save.prop('disabled', false).text(t.save);
			});
	});
}(jQuery));
