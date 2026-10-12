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
                    <div style="font-size: 12px; font-weight: 600; color: #111827;" data-score-label><?php esc_html_e( 'SEO not analyzed', 'digispot-ai' ); ?></div>
                    <div style="font-size: 11px; color: #6b7280;" data-top-issue>—</div>
                </div>
            </div>
            <a href="#" class="button button-small digispot-view-full-report" style="height: 26px; padding: 0 10px; font-size: 11px; line-height: 26px; text-decoration: none;" title="<?php esc_attr_e( 'View full report', 'digispot-ai' ); ?>">
                <span class="dashicons dashicons-chart-line" style="font-size: 14px; vertical-align: middle;"></span>
                <?php esc_html_e( 'View Report', 'digispot-ai' ); ?>
            </a>
        </div>

        <!-- Tabbed Navigation -->
        <div class="digispot-quick-tabs" style="border-bottom: 1px solid #e5e7eb; margin-bottom: 12px;">
            <button type="button" class="digispot-quick-tab active" data-tab="basic">
                <?php esc_html_e( 'Basic SEO', 'digispot-ai' ); ?>
            </button>
            <button type="button" class="digispot-quick-tab" data-tab="schema">
                <?php esc_html_e( 'Schema', 'digispot-ai' ); ?>
            </button>
            <button type="button" class="digispot-quick-tab" data-tab="social">
                <?php esc_html_e( 'Social Cards', 'digispot-ai' ); ?>
            </button>
        </div>

        <!-- Tab Panels -->
        <fieldset class="inline-edit-col-left" style="width: 100%; float: none; margin: 0;">

            <!-- Basic SEO Tab -->
            <div class="digispot-quick-tab-content" data-tab-content="basic">

                <!-- Meta Title -->
                <div class="inline-edit-group" style="margin-bottom: 10px;">
                    <label class="alignleft" style="width: 120px; padding-top: 6px;">
                        <span class="title" style="font-weight: 600; font-size: 12px;"><?php esc_html_e( 'Meta Title', 'digispot-ai' ); ?></span>
                    </label>
                    <div style="margin-left: 130px;">
                        <input type="text"
                               name="seo_meta_title"
                               class="ptitle digispot-quick-field"
                               value=""
                               placeholder="<?php esc_attr_e( 'Leave empty to use the post title', 'digispot-ai' ); ?>"
                               style="width: 100%; padding: 4px 8px; font-size: 13px; border: 1px solid #d1d5db; border-radius: 3px;" />
                        <span class="char-count-inline" data-field="meta_title" style="font-size: 11px; color: #6b7280; font-weight: 600;">0/60</span>
                    </div>
                </div>

                <!-- Meta Description -->
                <div class="inline-edit-group" style="margin-bottom: 10px;">
                    <label class="alignleft" style="width: 120px; padding-top: 6px;">
                        <span class="title" style="font-weight: 600; font-size: 12px;"><?php esc_html_e( 'Meta Description', 'digispot-ai' ); ?></span>
                    </label>
                    <div style="margin-left: 130px;">
                        <textarea name="seo_meta_desc"
                                  class="ptitle digispot-quick-field"
                                  rows="2"
                                  placeholder="<?php esc_attr_e( 'Write a compelling meta description…', 'digispot-ai' ); ?>"
                                  style="width: 100%; padding: 4px 8px; font-size: 13px; border: 1px solid #d1d5db; border-radius: 3px; resize: vertical;"></textarea>
                        <span class="char-count-inline" data-field="meta_desc" style="font-size: 11px; color: #6b7280; font-weight: 600;">0/160</span>
                    </div>
                </div>

                <!-- Focus Keyword -->
                <div class="inline-edit-group" style="margin-bottom: 10px;">
                    <label class="alignleft" style="width: 120px; padding-top: 6px;">
                        <span class="title" style="font-weight: 600; font-size: 12px;"><?php esc_html_e( 'Focus Keyword', 'digispot-ai' ); ?></span>
                    </label>
                    <div style="margin-left: 130px;">
                        <input type="text"
                               name="seo_focus_keyword"
                               class="ptitle"
                               value=""
                               placeholder="<?php esc_attr_e( 'e.g. wordpress seo plugin', 'digispot-ai' ); ?>"
                               style="width: 100%; padding: 4px 8px; font-size: 13px; border: 1px solid #d1d5db; border-radius: 3px;" />
                    </div>
                </div>

                <!-- Canonical URL -->
                <div class="inline-edit-group" style="margin-bottom: 10px;">
                    <label class="alignleft" style="width: 120px; padding-top: 6px;">
                        <span class="title" style="font-weight: 600; font-size: 12px;"><?php esc_html_e( 'Canonical URL', 'digispot-ai' ); ?></span>
                    </label>
                    <div style="margin-left: 130px;">
                        <input type="url"
                               name="seo_canonical"
                               class="ptitle"
                               value=""
                               placeholder="<?php esc_attr_e( 'Leave empty to use this page\'s URL', 'digispot-ai' ); ?>"
                               style="width: 100%; padding: 4px 8px; font-size: 13px; border: 1px solid #d1d5db; border-radius: 3px;" />
                    </div>
                </div>

                <!-- Meta Robots -->
                <div class="inline-edit-group" style="margin-bottom: 10px;">
                    <label class="alignleft" style="width: 120px; padding-top: 6px;">
                        <span class="title" style="font-weight: 600; font-size: 12px;"><?php esc_html_e( 'Meta Robots', 'digispot-ai' ); ?></span>
                    </label>
                    <div style="margin-left: 130px;">
                        <select name="seo_robots_preset"
                                class="robots-dropdown"
                                style="width: 100%; max-width: 300px; padding: 4px; font-size: 13px; border: 1px solid #d1d5db; border-radius: 3px;">
                            <option value="default"><?php esc_html_e( 'Index, Follow (Default)', 'digispot-ai' ); ?></option>
                            <option value="noindex"><?php esc_html_e( 'No Index, Follow', 'digispot-ai' ); ?></option>
                            <option value="nofollow"><?php esc_html_e( 'Index, No Follow', 'digispot-ai' ); ?></option>
                            <option value="noindex_nofollow"><?php esc_html_e( 'No Index, No Follow', 'digispot-ai' ); ?></option>
                            <option value="noarchive"><?php esc_html_e( 'No Archive', 'digispot-ai' ); ?></option>
                            <option value="nosnippet"><?php esc_html_e( 'No Snippet', 'digispot-ai' ); ?></option>
                            <option value="noimageindex"><?php esc_html_e( 'No Image Index', 'digispot-ai' ); ?></option>
                        </select>
                    </div>
                </div>

            </div>

            <!-- Schema Tab -->
            <div class="digispot-quick-tab-content" data-tab-content="schema" style="display: none;">

                <!-- Schema Mode -->
                <div class="inline-edit-group" style="margin-bottom: 10px;">
                    <label class="alignleft" style="width: 120px; padding-top: 6px;">
                        <span class="title" style="font-weight: 600; font-size: 12px;"><?php esc_html_e( 'Schema Mode', 'digispot-ai' ); ?></span>
                    </label>
                    <div style="margin-left: 130px;">
                        <select name="seo_schema_mode" class="schema-mode-dropdown" style="width: 100%; max-width: 400px; padding: 4px; font-size: 13px; border: 1px solid #d1d5db; border-radius: 3px;">
                            <option value=""><?php esc_html_e( '— No Change —', 'digispot-ai' ); ?></option>
                            <option value="site_only"><?php esc_html_e( 'Site Schema Only', 'digispot-ai' ); ?></option>
                            <option value="site_and_page"><?php esc_html_e( 'Site + Page Schema (Recommended)', 'digispot-ai' ); ?></option>
                            <option value="page_only"><?php esc_html_e( 'Page Schema Only', 'digispot-ai' ); ?></option>
                        </select>
                        <p style="margin: 4px 0 0 0; font-size: 11px; color: #6b7280;">
                            <?php esc_html_e( 'Controls how organization schema combines with page-specific schema', 'digispot-ai' ); ?>
                        </p>
                    </div>
                </div>

                <div style="background: #e7f3ff; border-left: 3px solid #2196f3; padding: 10px; margin-top: 12px; font-size: 12px;">
                    <strong><?php esc_html_e( 'Quick Edit tip:', 'digispot-ai' ); ?></strong> <?php esc_html_e( 'For detailed schema editing (custom JSON-LD, auto-generate options), use the full post editor.', 'digispot-ai' ); ?>
                </div>

            </div>

            <!-- Social Cards Tab -->
            <div class="digispot-quick-tab-content" data-tab-content="social" style="display: none;">

                <!-- Social Image Selector -->
                <div class="inline-edit-group" style="margin-bottom: 10px;">
                    <label style="display: block; font-weight: 600; font-size: 12px; margin-bottom: 6px; color: #374151;">
                        <?php esc_html_e( 'Social Cards Image', 'digispot-ai' ); ?>
                    </label>

                    <div class="social-image-selector" style="display: flex; gap: 10px; margin-bottom: 8px;">
                        <button type="button" class="button use-featured-image" style="font-size: 12px;">
                            <?php esc_html_e( 'Use Featured Image', 'digispot-ai' ); ?>
                        </button>
                        <button type="button" class="button select-custom-image" style="font-size: 12px;">
                            <?php esc_html_e( 'Select Custom Image', 'digispot-ai' ); ?>
                        </button>
                    </div>

                    <p class="digispot-social-status" role="status" aria-live="polite"></p>
                    <!-- Image Preview -->
                    <div class="social-image-preview" style="display: none; margin-top: 10px; padding: 10px; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 4px;">
                        <img src="" alt="<?php esc_attr_e( 'Social card preview', 'digispot-ai' ); ?>" style="max-width: 200px; height: auto; display: block; border-radius: 4px;">
                        <button type="button" class="button-link clear-social-image" style="font-size: 11px; color: #ef4444; margin-top: 6px;">
                            <?php esc_html_e( 'Remove Image', 'digispot-ai' ); ?>
                        </button>
                    </div>

                    <!-- Hidden fields for social image data -->
                    <input type="hidden" name="social_image_url" value="" />
                    <input type="hidden" name="social_image_alt" value="" />
                    <input type="hidden" name="social_image_width" value="" />
                    <input type="hidden" name="social_image_height" value="" />
                    <input type="hidden" name="social_image_source_type" value="" />

                    <p style="margin: 8px 0 0 0; font-size: 11px; color: #6b7280;">
                        <?php esc_html_e( 'Recommended: 1200×630px (OG) or 1200×675px (Twitter). Used for Facebook, Twitter, LinkedIn shares.', 'digispot-ai' ); ?>
                    </p>
                </div>

                <div style="background: #fff4e5; border-left: 3px solid #f59e0b; padding: 10px; margin-top: 12px; font-size: 12px;">
                    <strong><?php esc_html_e( 'Note:', 'digispot-ai' ); ?></strong> <?php esc_html_e( 'Custom OG/Twitter titles and descriptions can be set in the full post editor for fine-tuned control.', 'digispot-ai' ); ?>
                </div>

            </div>

        </fieldset>

        <!-- Hidden fields -->
        <input type="hidden" name="digispot_quick_edit_nonce" value="<?php echo esc_attr( wp_create_nonce('digispot_quick_edit_nonce') ); ?>" />
        <?php // Set to 1 by the script once the saved values are in the fields; until then a save leaves SEO alone. ?>
        <input type="hidden" name="digispot_seo_loaded" value="0" />
        <input type="hidden" class="digispot_post_id" value="" />

    </div>



    <?php
}
} // End function_exists check
?>
