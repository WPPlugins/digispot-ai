<?php
/**
 * Compact Quick Edit SEO Fields with Tabs
 *
 * Tabbed UI for organized Quick Edit: Basic SEO | Schema | Social Cards
 *
 * @package Digispot_AI
 */

if (!defined('ABSPATH')) exit;

if (!function_exists('digispot_render_compact_quick_seo_fields')) {
function digispot_render_compact_quick_seo_fields($post_type = 'post') {
    ?>
    <div class="inline-edit-seo-compact" style="clear: both; padding: 10px 0;">

        <!-- SEO Score Badge -->
        <div class="digispot-quick-score-header" style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 12px; padding: 8px 12px; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 6px;">
            <div style="display: flex; align-items: center; gap: 10px;">
                <div class="seo-score-circle" style="width: 36px; height: 36px; border-radius: 50%; background: #94a3b8; display: flex; align-items: center; justify-content: center;">
                    <span style="font-size: 14px; font-weight: bold; color: white;" data-score-value>—</span>
                </div>
                <div>
                    <div style="font-size: 12px; font-weight: 600; color: #111827;" data-score-label>SEO Not Analyzed</div>
                    <div style="font-size: 11px; color: #6b7280;" data-top-issue>—</div>
                </div>
            </div>
            <a href="#" class="button button-small digispot-view-full-report" style="height: 26px; padding: 0 10px; font-size: 11px; line-height: 26px; text-decoration: none;" title="View Full Report">
                <span class="dashicons dashicons-chart-line" style="font-size: 14px; vertical-align: middle;"></span>
                View Report
            </a>
        </div>

        <!-- Tabbed Navigation -->
        <div class="digispot-quick-tabs" style="border-bottom: 1px solid #e5e7eb; margin-bottom: 12px;">
            <button type="button" class="digispot-quick-tab active" data-tab="basic" style="padding: 8px 16px; border: none; background: none; font-size: 12px; font-weight: 600; color: #2563eb; border-bottom: 2px solid #2563eb; cursor: pointer;">
                Basic SEO
            </button>
            <button type="button" class="digispot-quick-tab" data-tab="schema" style="padding: 8px 16px; border: none; background: none; font-size: 12px; font-weight: 600; color: #6b7280; border-bottom: 2px solid transparent; cursor: pointer;">
                Schema
            </button>
            <button type="button" class="digispot-quick-tab" data-tab="social" style="padding: 8px 16px; border: none; background: none; font-size: 12px; font-weight: 600; color: #6b7280; border-bottom: 2px solid transparent; cursor: pointer;">
                Social Cards
            </button>
        </div>

        <!-- Tab Panels -->
        <fieldset class="inline-edit-col-left" style="width: 100%; float: none; margin: 0;">

            <!-- Basic SEO Tab -->
            <div class="digispot-quick-tab-content" data-tab-content="basic">

                <!-- Meta Title -->
                <div class="inline-edit-group" style="margin-bottom: 10px;">
                    <label class="alignleft" style="width: 120px; padding-top: 6px;">
                        <span class="title" style="font-weight: 600; font-size: 12px;">Meta Title</span>
                    </label>
                    <div style="margin-left: 130px;">
                        <input type="text"
                               name="seo_meta_title"
                               class="ptitle digispot-quick-field"
                               value=""
                               placeholder="Auto-filled from post title"
                               style="width: 100%; padding: 4px 8px; font-size: 13px; border: 1px solid #d1d5db; border-radius: 3px;" />
                        <span class="char-count-inline" data-field="meta_title" style="font-size: 11px; color: #6b7280; font-weight: 600;">0/60</span>
                    </div>
                </div>

                <!-- Meta Description -->
                <div class="inline-edit-group" style="margin-bottom: 10px;">
                    <label class="alignleft" style="width: 120px; padding-top: 6px;">
                        <span class="title" style="font-weight: 600; font-size: 12px;">Meta Description</span>
                    </label>
                    <div style="margin-left: 130px;">
                        <textarea name="seo_meta_desc"
                                  class="ptitle digispot-quick-field"
                                  rows="2"
                                  placeholder="Write a compelling meta description..."
                                  style="width: 100%; padding: 4px 8px; font-size: 13px; border: 1px solid #d1d5db; border-radius: 3px; resize: vertical;"></textarea>
                        <span class="char-count-inline" data-field="meta_desc" style="font-size: 11px; color: #6b7280; font-weight: 600;">0/160</span>
                    </div>
                </div>

                <!-- Focus Keyword -->
                <div class="inline-edit-group" style="margin-bottom: 10px;">
                    <label class="alignleft" style="width: 120px; padding-top: 6px;">
                        <span class="title" style="font-weight: 600; font-size: 12px;">Focus Keyword</span>
                    </label>
                    <div style="margin-left: 130px;">
                        <input type="text"
                               name="seo_focus_keyword"
                               class="ptitle"
                               value=""
                               placeholder="e.g. wordpress seo plugin"
                               style="width: 100%; padding: 4px 8px; font-size: 13px; border: 1px solid #d1d5db; border-radius: 3px;" />
                    </div>
                </div>

                <!-- Canonical URL -->
                <div class="inline-edit-group" style="margin-bottom: 10px;">
                    <label class="alignleft" style="width: 120px; padding-top: 6px;">
                        <span class="title" style="font-weight: 600; font-size: 12px;">Canonical URL</span>
                    </label>
                    <div style="margin-left: 130px;">
                        <input type="url"
                               name="seo_canonical"
                               class="ptitle"
                               value=""
                               placeholder="Auto-filled from permalink"
                               style="width: 100%; padding: 4px 8px; font-size: 13px; border: 1px solid #d1d5db; border-radius: 3px;" />
                    </div>
                </div>

                <!-- Meta Robots -->
                <div class="inline-edit-group" style="margin-bottom: 10px;">
                    <label class="alignleft" style="width: 120px; padding-top: 6px;">
                        <span class="title" style="font-weight: 600; font-size: 12px;">Meta Robots</span>
                    </label>
                    <div style="margin-left: 130px;">
                        <select name="seo_robots_preset"
                                class="robots-dropdown"
                                style="width: 100%; max-width: 300px; padding: 4px; font-size: 13px; border: 1px solid #d1d5db; border-radius: 3px;">
                            <option value="default">Index, Follow (Default)</option>
                            <option value="noindex">No Index, Follow</option>
                            <option value="nofollow">Index, No Follow</option>
                            <option value="noindex_nofollow">No Index, No Follow</option>
                            <option value="noarchive">No Archive</option>
                            <option value="nosnippet">No Snippet</option>
                            <option value="noimageindex">No Image Index</option>
                        </select>
                    </div>
                </div>

            </div>

            <!-- Schema Tab -->
            <div class="digispot-quick-tab-content" data-tab-content="schema" style="display: none;">

                <!-- Schema Mode -->
                <div class="inline-edit-group" style="margin-bottom: 10px;">
                    <label class="alignleft" style="width: 120px; padding-top: 6px;">
                        <span class="title" style="font-weight: 600; font-size: 12px;">Schema Mode</span>
                    </label>
                    <div style="margin-left: 130px;">
                        <select name="seo_schema_mode" class="schema-mode-dropdown" style="width: 100%; max-width: 400px; padding: 4px; font-size: 13px; border: 1px solid #d1d5db; border-radius: 3px;">
                            <option value="">— No Change —</option>
                            <option value="site_only">Site Schema Only</option>
                            <option value="site_and_page">Site + Page Schema (Recommended)</option>
                            <option value="page_only">Page Schema Only</option>
                        </select>
                        <p style="margin: 4px 0 0 0; font-size: 11px; color: #6b7280;">
                            Controls how organization schema combines with page-specific schema
                        </p>
                    </div>
                </div>

                <div style="background: #e7f3ff; border-left: 3px solid #2196f3; padding: 10px; margin-top: 12px; font-size: 12px;">
                    <strong>💡 Quick Edit Tip:</strong> For detailed schema editing (custom JSON-LD, auto-generate options), use the full post editor.
                </div>

            </div>

            <!-- Social Cards Tab -->
            <div class="digispot-quick-tab-content" data-tab-content="social" style="display: none;">

                <!-- Social Image Selector -->
                <div class="inline-edit-group" style="margin-bottom: 10px;">
                    <label style="display: block; font-weight: 600; font-size: 12px; margin-bottom: 6px; color: #374151;">
                        Social Cards Image
                    </label>

                    <div class="social-image-selector" style="display: flex; gap: 10px; margin-bottom: 8px;">
                        <button type="button" class="button use-featured-image" style="font-size: 12px;">
                            Use Featured Image
                        </button>
                        <button type="button" class="button select-custom-image" style="font-size: 12px;">
                            Select Custom Image
                        </button>
                    </div>

                    <!-- Image Preview -->
                    <div class="social-image-preview" style="display: none; margin-top: 10px; padding: 10px; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 4px;">
                        <img src="" alt="Social Card Preview" style="max-width: 200px; height: auto; display: block; border-radius: 4px;">
                        <button type="button" class="button-link clear-social-image" style="font-size: 11px; color: #ef4444; margin-top: 6px;">
                            Remove Image
                        </button>
                    </div>

                    <!-- Hidden fields for social image data -->
                    <input type="hidden" name="social_image_url" value="" />
                    <input type="hidden" name="social_image_alt" value="" />
                    <input type="hidden" name="social_image_width" value="" />
                    <input type="hidden" name="social_image_height" value="" />
                    <input type="hidden" name="social_image_source_type" value="" />

                    <p style="margin: 8px 0 0 0; font-size: 11px; color: #6b7280;">
                        Recommended: 1200×630px (OG) or 1200×675px (Twitter). Used for Facebook, Twitter, LinkedIn shares.
                    </p>
                </div>

                <div style="background: #fff4e5; border-left: 3px solid #f59e0b; padding: 10px; margin-top: 12px; font-size: 12px;">
                    <strong>ℹ️ Note:</strong> Custom OG/Twitter titles and descriptions can be set in the full post editor for fine-tuned control.
                </div>

            </div>

        </fieldset>

        <!-- Hidden fields -->
        <input type="hidden" name="digispot_quick_edit_nonce" value="<?php echo esc_attr( wp_create_nonce('digispot_quick_edit_nonce') ); ?>" />
        <input type="hidden" class="digispot_post_id" value="" />

    </div>

    <?php ob_start(); ?>
    /* Quick Edit Tabs */
    .digispot-quick-tab:hover {
        color: #2563eb;
    }
    .digispot-quick-tab.active {
        color: #2563eb;
        border-bottom-color: #2563eb !important;
    }
    .inline-edit-seo-compact .char-count-inline {
        transition: color 0.2s;
    }
    .inline-edit-seo-compact .char-count-inline.optimal {
        color: #10b981;
    }
    .inline-edit-seo-compact .char-count-inline.warning {
        color: #f59e0b;
    }
    .inline-edit-seo-compact .char-count-inline.error {
        color: #ef4444;
    }
    .digispot-quick-field:focus {
        border-color: #3b82f6;
        outline: none;
        box-shadow: 0 0 0 2px rgba(59, 130, 246, 0.1);
    }
    .seo-score-circle.good {
        background: #10b981 !important;
    }
    .seo-score-circle.fair {
        background: #f59e0b !important;
    }
    .seo-score-circle.poor {
        background: #ef4444 !important;
    }
    <?php digispot_ai_add_inline_style( 'quick-edit-fields', ob_get_clean() ); ?>

    <?php ob_start(); ?>
    jQuery(document).ready(function($) {

        // Tab switching
        $(document).on('click', '.digispot-quick-tab', function(e) {
            e.preventDefault();
            var $tab = $(this);
            var tabName = $tab.data('tab');
            var $container = $tab.closest('.inline-edit-seo-compact');

            // Update active states
            $container.find('.digispot-quick-tab').removeClass('active').css({'color': '#6b7280', 'border-bottom-color': 'transparent'});
            $tab.addClass('active').css({'color': '#2563eb', 'border-bottom-color': '#2563eb'});

            // Show/hide tab content
            $container.find('.digispot-quick-tab-content').hide();
            $container.find('[data-tab-content="' + tabName + '"]').show();
        });

        // Character counter
        function updateQuickCharCounter($field, fieldType) {
            var maxLength = fieldType === 'meta_title' ? 60 : 160;
            var currentLength = $field.val().length;
            var $counter = $field.parent().find('.char-count-inline[data-field="' + fieldType + '"]');

            if ($counter.length) {
                $counter.text(currentLength + '/' + maxLength);

                $counter.removeClass('optimal warning error');
                if (fieldType === 'meta_title') {
                    if (currentLength >= 50 && currentLength <= 60) {
                        $counter.addClass('optimal');
                    } else if (currentLength > 60) {
                        $counter.addClass('error');
                    } else if (currentLength > 0) {
                        $counter.addClass('warning');
                    }
                } else {
                    if (currentLength >= 150 && currentLength <= 160) {
                        $counter.addClass('optimal');
                    } else if (currentLength > 160) {
                        $counter.addClass('error');
                    } else if (currentLength > 0) {
                        $counter.addClass('warning');
                    }
                }
            }
        }

        $(document).on('input', 'input[name="seo_meta_title"]', function() {
            updateQuickCharCounter($(this), 'meta_title');
        });

        $(document).on('input', 'textarea[name="seo_meta_desc"]', function() {
            updateQuickCharCounter($(this), 'meta_desc');
        });

        // Use Featured Image button
        $(document).on('click', '.use-featured-image', function(e) {
            e.preventDefault();
            var $container = $(this).closest('.inline-edit-seo-compact');
            var postId = $container.find('.digispot_post_id').val();

            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'digispot_get_featured_image',
                    post_id: postId,
                    nonce: '<?php echo esc_js( wp_create_nonce('digispot_quick_edit_nonce') ); ?>'
                },
                success: function(response) {
                    if (response.success && response.data.featured_image) {
                        var img = response.data.featured_image;
                        $container.find('input[name="social_image_url"]').val(img.url);
                        $container.find('input[name="social_image_alt"]').val(img.alt);
                        $container.find('input[name="social_image_width"]').val(img.width);
                        $container.find('input[name="social_image_height"]').val(img.height);
                        $container.find('input[name="social_image_source_type"]').val('featured');
                        $container.find('.social-image-preview img').attr('src', img.url);
                        $container.find('.social-image-preview').show();
                    } else {
                        alert('No featured image found for this post.');
                    }
                }
            });
        });

        // Select Custom Image button (WordPress Media Library)
        $(document).on('click', '.select-custom-image', function(e) {
            e.preventDefault();
            var $container = $(this).closest('.inline-edit-seo-compact');

            if (wp && wp.media) {
                var mediaFrame = wp.media({
                    title: 'Select Social Cards Image',
                    button: {
                        text: 'Use this image'
                    },
                    multiple: false
                });

                mediaFrame.on('select', function() {
                    var attachment = mediaFrame.state().get('selection').first().toJSON();
                    $container.find('input[name="social_image_url"]').val(attachment.url);
                    $container.find('input[name="social_image_alt"]').val(attachment.alt || '');
                    $container.find('input[name="social_image_width"]').val(attachment.width);
                    $container.find('input[name="social_image_height"]').val(attachment.height);
                    $container.find('input[name="social_image_source_type"]').val('custom');
                    $container.find('.social-image-preview img').attr('src', attachment.url);
                    $container.find('.social-image-preview').show();
                });

                mediaFrame.open();
            }
        });

        // Clear social image
        $(document).on('click', '.clear-social-image', function(e) {
            e.preventDefault();
            var $container = $(this).closest('.inline-edit-seo-compact');
            $container.find('input[name="social_image_url"]').val('');
            $container.find('input[name="social_image_alt"]').val('');
            $container.find('input[name="social_image_width"]').val('');
            $container.find('input[name="social_image_height"]').val('');
            $container.find('input[name="social_image_source_type"]').val('');
            $container.find('.social-image-preview').hide();
        });

        // Load SEO score when quick edit opens
        $(document).on('click', '.editinline', function() {
            var $row = $(this).closest('tr');
            var postId = $row.attr('id').replace('post-', '');

            setTimeout(function() {
                var $quickEdit = $('#edit-' + postId);
                if ($quickEdit.find('.inline-edit-seo-compact').length) {
                    $quickEdit.find('.digispot_post_id').val(postId);
                    loadQuickSEOScore(postId, $quickEdit);
                }
            }, 200);
        });

        function loadQuickSEOScore(postId, $container) {
            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'digispot_get_quick_seo_score',
                    post_id: postId,
                    nonce: '<?php echo esc_js( wp_create_nonce('digispot_quick_seo') ); ?>'
                },
                success: function(response) {
                    if (response.success && response.data) {
                        var data = response.data;
                        var $circle = $container.find('.seo-score-circle');
                        var $scoreValue = $container.find('[data-score-value]');
                        var $scoreLabel = $container.find('[data-score-label]');
                        var $topIssue = $container.find('[data-top-issue]');
                        var $reportLink = $container.find('.digispot-view-full-report');

                        $scoreValue.text(data.score || '—');

                        if (data.score >= 90) {
                            $circle.addClass('good').css('background', '#10b981');
                            $scoreLabel.text('SEO Grade: Excellent').css('color', '#10b981');
                        } else if (data.score >= 60) {
                            $circle.addClass('fair').css('background', '#f59e0b');
                            $scoreLabel.text('SEO Grade: Fair').css('color', '#f59e0b');
                        } else if (data.score > 0) {
                            $circle.addClass('poor').css('background', '#ef4444');
                            $scoreLabel.text('SEO Grade: Poor').css('color', '#ef4444');
                        }

                        if (data.top_issue) {
                            $topIssue.text('⚠️ ' + data.top_issue).css('color', '#ef4444');
                        } else {
                            $topIssue.text('✓ No critical issues').css('color', '#10b981');
                        }

                        $reportLink.attr('href', <?php echo wp_json_encode( admin_url('admin.php?page=digispot-ai#/seo-audit/') ); ?> + postId);
                    }
                }
            });
        }

    });
    <?php digispot_ai_add_inline_script( 'quick-edit-fields', ob_get_clean() ); ?>

    <?php
}
} // End function_exists check
?>
