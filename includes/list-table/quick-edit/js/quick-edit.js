/**
 * Digispot SEO panel inside the Posts/Pages Quick Edit row.
 *
 * One open handler (wrapped around inlineEditPost.edit, which runs after WordPress
 * has filled the row) makes one digispot_get_post_seo_meta request and one score
 * request. Everything else is delegated once on document. Data comes from
 * window.digispotQuickEditData (localized in list-table/quick-edit/class-digispot-quick-seo-edit.php).
 */
(function ($) {
    'use strict';

    var cfg = window.digispotQuickEditData || {};
    var ajaxUrl = cfg.ajaxUrl || window.ajaxurl || '/wp-admin/admin-ajax.php';
    var i18n = cfg.i18n || {};

    function t(key, fallback) {
        return i18n[key] || fallback;
    }

    var ROBOTS_BY_VALUE = {
        'index,follow': 'default',
        'noindex,follow': 'noindex',
        'index,nofollow': 'nofollow',
        'noindex,nofollow': 'noindex_nofollow',
        'index,follow,noarchive': 'noarchive',
        'index,follow,nosnippet': 'nosnippet',
        'index,follow,noimageindex': 'noimageindex'
    };

    /** Text of a stored value that may hold HTML entities. */
    function decode(value) {
        return $('<textarea/>').html(String(value || '')).val();
    }

    function panelOf($el) {
        return $el.closest('.inline-edit-seo-compact');
    }

    /**
     * The saved SEO values couldn't be loaded (refused, expired session, network):
     * say so once, disable the SEO inputs and keep digispot_seo_loaded at 0, so
     * Update changes the post only. Kept on window for older callers.
     */
    function loadNote($row, xhr, response) {
        var data = (response && response.data) || (xhr && xhr.responseJSON && xhr.responseJSON.data) || {};
        var msg = (data && data.message) || t('loadFailed', 'Couldn’t load the SEO settings. Saving updates the post only; reopen Quick Edit to try again.');
        var $panel = $row.find('.inline-edit-seo-compact').first();
        $row.find('input[name="digispot_seo_loaded"]').val('0');
        if (!$panel.length || $panel.find('.digispot-quick-load-error').length) {
            return;
        }
        $panel.prepend($('<p class="digispot-quick-load-error" role="alert">').text(msg));
        $panel.find('input, textarea, select, button').not('[type="hidden"]').prop('disabled', true);
    }
    window.digispotQuickSeoNote = loadNote;

    function setSocialImage($panel, image, sourceType) {
        var hasImage = image && image.url;
        $panel.find('input[name="social_image_url"]').val(hasImage ? image.url : '');
        $panel.find('input[name="social_image_alt"]').val(hasImage ? (image.alt || '') : '');
        $panel.find('input[name="social_image_width"]').val(hasImage ? (image.width || '') : '');
        $panel.find('input[name="social_image_height"]').val(hasImage ? (image.height || '') : '');
        $panel.find('input[name="social_image_source_type"]').val(hasImage ? (sourceType || 'custom') : '');
        var $preview = $panel.find('.social-image-preview');
        $preview.find('img').attr('src', hasImage ? image.url : '');
        $preview.toggle(!!hasImage);
    }

    function updateCounter($field, type) {
        var max = 'meta_title' === type ? 60 : 160;
        var low = 'meta_title' === type ? 50 : 150;
        var len = ($field.val() || '').length;
        var $counter = $field.parent().find('.char-count-inline[data-field="' + type + '"]');
        if (!$counter.length) {
            return;
        }
        $counter.text(len + '/' + max).removeClass('optimal warning error');
        if (len > max) {
            $counter.addClass('error');
        } else if (len >= low) {
            $counter.addClass('optimal');
        } else if (len > 0) {
            $counter.addClass('warning');
        }
    }

    function showTab($panel, name) {
        $panel.find('.digispot-quick-tab').removeClass('active');
        $panel.find('.digispot-quick-tab[data-tab="' + name + '"]').addClass('active');
        $panel.find('.digispot-quick-tab-content').hide();
        $panel.find('[data-tab-content="' + name + '"]').show();
    }

    function fillFromMeta($row, $panel, data) {
        var $title = $panel.find('input[name="seo_meta_title"]');
        var $desc = $panel.find('textarea[name="seo_meta_desc"]');
        var $canonical = $panel.find('input[name="seo_canonical"]');

        // Empty means "use the post title" / "this page's URL"; never copy those in,
        // or saving would pin them.
        $title.val(String(data.meta_title || '').trim() ? decode(data.meta_title) : '');
        $desc.val(decode(data.meta_desc));
        $panel.find('input[name="seo_focus_keyword"]').val(decode(data.focus_keyword));
        $canonical.val(data.canonical || '');
        if (data.permalink) {
            $canonical.attr('placeholder', data.permalink);
        }

        var preset = data.robots_preset || ROBOTS_BY_VALUE[String(data.robots || '')] || 'default';
        $panel.find('select[name="seo_robots_preset"]').val(preset);
        if (data.schema_mode) {
            $panel.find('select[name="seo_schema_mode"]').val(data.schema_mode);
        }

        // Social image fields come from this same response: fill them before raising
        // the flag, or a quick save would read "no image" and delete it.
        setSocialImage($panel, data.social_cards_image, data.social_cards_source);

        updateCounter($title, 'meta_title');
        updateCounter($desc, 'meta_desc');

        // The fields now hold the saved values: let the save write real changes.
        $row.find('input[name="digispot_seo_loaded"]').val('1');
    }

    function showScore($panel, postId, data) {
        var score = parseInt(data.score, 10) || 0;
        var $circle = $panel.find('.seo-score-circle').removeClass('good fair poor');
        var $label = $panel.find('[data-score-label]');
        $panel.find('[data-score-value]').text(score > 0 ? score : '—');

        if (score >= 90) {
            $circle.addClass('good');
            $label.text(t('gradeExcellent', 'SEO grade: Excellent'));
        } else if (score >= 60) {
            $circle.addClass('fair');
            $label.text(t('gradeFair', 'SEO grade: Fair'));
        } else if (score > 0) {
            $circle.addClass('poor');
            $label.text(t('gradePoor', 'SEO grade: Poor'));
        }

        $panel.find('[data-top-issue]')
            .toggleClass('is-issue', !!data.top_issue)
            .text(data.top_issue ? data.top_issue : t('noCritical', 'No critical issues'));
        if (cfg.reportUrl) {
            $panel.find('.digispot-view-full-report').attr('href', cfg.reportUrl + postId);
        }
    }

    function openPanel(postId) {
        var $row = $('#edit-' + postId);
        var $panel = $row.find('.inline-edit-seo-compact').first();
        if (!$panel.length) {
            return;
        }

        $panel.find('.digispot_post_id').val(postId);
        $row.find('input[name="digispot_quick_edit_nonce"]').val(cfg.nonce || '');
        showTab($panel, 'basic');

        // Show the list-table values at once; the request below replaces them.
        var rowSeo = $('#post-' + postId).find('.digispot-seo-edit').first().data('seo') || {};
        if (rowSeo.title) {
            $panel.find('input[name="seo_meta_title"]').val(String(rowSeo.title).trim());
        }
        if (rowSeo.desc) {
            $panel.find('textarea[name="seo_meta_desc"]').val(String(rowSeo.desc).trim());
        }
        if (rowSeo.keyword) {
            $panel.find('input[name="seo_focus_keyword"]').val(String(rowSeo.keyword).trim());
        }

        $.post(ajaxUrl, { action: 'digispot_get_post_seo_meta', post_id: postId, nonce: cfg.nonce })
            .done(function (response) {
                if (response && response.success) {
                    fillFromMeta($row, $panel, response.data || {});
                } else {
                    loadNote($row, null, response);
                }
            })
            .fail(function (xhr) {
                loadNote($row, xhr, null);
            });

        if ($panel.find('.digispot-quick-score-header').length) {
            $.post(ajaxUrl, { action: 'digispot_get_quick_seo_score', post_id: postId, nonce: cfg.scoreNonce })
                .done(function (response) {
                    if (response && response.success && response.data) {
                        showScore($panel, postId, response.data);
                    }
                });
        }
    }

    $(function () {
        if (typeof window.inlineEditPost === 'undefined') {
            return;
        }

        var wpEdit = window.inlineEditPost.edit;
        window.inlineEditPost.edit = function (id) {
            var result = wpEdit.apply(this, arguments);
            var postId = typeof id === 'object' ? parseInt(this.getId(id), 10) : parseInt(id, 10);
            if (postId > 0) {
                openPanel(postId);
            }
            return result;
        };

        $(document)
            .on('click', '.inline-edit-seo-compact .digispot-quick-tab', function (e) {
                e.preventDefault();
                showTab(panelOf($(this)), $(this).data('tab'));
            })
            .on('input', '.inline-edit-seo-compact input[name="seo_meta_title"]', function () {
                updateCounter($(this), 'meta_title');
            })
            .on('input', '.inline-edit-seo-compact textarea[name="seo_meta_desc"]', function () {
                updateCounter($(this), 'meta_desc');
            })
            .on('click', '.inline-edit-seo-compact .use-featured-image', function (e) {
                e.preventDefault();
                var $panel = panelOf($(this));
                var $status = $panel.find('.digispot-social-status').text('');
                $.post(ajaxUrl, {
                    action: 'digispot_get_featured_image',
                    post_id: $panel.find('.digispot_post_id').val(),
                    nonce: cfg.nonce
                }).done(function (response) {
                    if (response && response.success && response.data && response.data.featured_image) {
                        setSocialImage($panel, response.data.featured_image, 'featured');
                    } else {
                        $status.text(t('noFeatured', 'This post has no featured image.'));
                    }
                }).fail(function () {
                    $status.text(t('featuredFailed', 'Couldn’t load the featured image. Try again.'));
                });
            })
            .on('click', '.inline-edit-seo-compact .select-custom-image', function (e) {
                e.preventDefault();
                var $panel = panelOf($(this));
                if (!window.wp || !window.wp.media) {
                    $panel.find('.digispot-social-status').text(t('mediaMissing', 'The media library isn’t available. Reload the page and try again.'));
                    return;
                }
                var frame = window.wp.media({
                    title: t('mediaTitle', 'Select social cards image'),
                    button: { text: t('mediaButton', 'Use this image') },
                    library: { type: 'image' },
                    multiple: false
                });
                frame.on('select', function () {
                    var a = frame.state().get('selection').first().toJSON();
                    setSocialImage($panel, { url: a.url, alt: a.alt || '', width: a.width, height: a.height }, 'custom');
                });
                frame.open();
            })
            .on('click', '.inline-edit-seo-compact .clear-social-image', function (e) {
                e.preventDefault();
                setSocialImage(panelOf($(this)), null, '');
            });
    });
})(jQuery);
