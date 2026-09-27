<?php
if (!defined('ABSPATH')) exit;

if (!function_exists('digispot_render_quick_seo_fields')) {
function digispot_render_quick_seo_fields($post_type = 'post') {
    // Debug: Log that this function is being called
    Digispot_Logger::debug( 'Digispot Quick Edit: digispot_render_quick_seo_fields called for post type: ' . $post_type );
    
    // Values will be populated via JavaScript when Quick Edit opens
    ?>
    <div class="inline-edit-seo-full-width inline-edit-seo">
        <div class="inline-edit-seo-container">
            <!-- Tabbed UI for Custom SEO Sections -->
            <div class="digispot-tabbed-ui">
                <!-- Tab Navigation -->
                <div class="digispot-tab-nav">
                    <button type="button" class="digispot-tab-btn active" data-tab="seo-metadata">📈 SEO Metadata</button>
                    <button type="button" class="digispot-tab-btn" data-tab="schema-markup">🏗️ Schema Markup</button>
                    <button type="button" class="digispot-tab-btn" data-tab="social-cards">📱 Social Cards</button>
                </div>
                
                <!-- Tab Content -->
                <div class="digispot-tab-content">
                    <!-- SEO Meta Data Tab -->
                    <div class="digispot-tab-panel active" id="seo-metadata">
                        <div class="digispot-seo-section">
                            <h4>📈 SEO Meta Data</h4>
                <div class="digispot-seo-metadata">
                    <label class="inline-edit-seo-meta-title">
                        <span class="title">Meta Title</span>
                        <textarea name="seo_meta_title" rows="2" placeholder="Auto-filled from page title"></textarea>
                        <span class="description">Will auto-sync with page title unless manually changed</span>
                    </label>
                    
                    <label class="inline-edit-seo-meta-desc">
                        <span class="title">Meta Description</span>
                        <textarea name="seo_meta_desc" rows="2" placeholder="Write a compelling meta description (max 160 characters)"></textarea>
                        <span class="description">Shown in search engine results</span>
                    </label>
                    
                    <label class="inline-edit-seo-canonical">
                        <span class="title">Canonical URL</span>
                        <input type="url" name="seo_canonical" placeholder="https://example.com/canonical-url" />
                        <span class="description">Specify the preferred URL for this content</span>
                    </label>
                    
                            <label class="inline-edit-seo-robots">
                                <span class="title">Meta Robots</span>
                                <select name="seo_robots_preset" class="robots-dropdown">
                                    <option value="default">Default (Index, Follow)</option>
                                    <option value="noindex">No Index, Follow</option>
                                    <option value="nofollow">Index, No Follow</option>
                                    <option value="noindex_nofollow">No Index, No Follow</option>
                                    <option value="noarchive">Index, Follow, No Archive</option>
                                    <option value="nosnippet">Index, Follow, No Snippet</option>
                                    <option value="noimageindex">Index, Follow, No Image Index</option>
                                </select>
                                <span class="description">Control how search engines crawl this page</span>
                            </label>
                </div>
                        </div>
                    </div>
                    
                    <!-- Schema Markup Tab -->
                    <div class="digispot-tab-panel" id="schema-markup">
                        <div class="digispot-schema-section">
                            <h4>🏗️ Schema Markup</h4>
                <div class="digispot-schema-metadata">
                    <label class="inline-edit-seo-schema-mode">
                        <span class="title">Schema Mode</span>
                        <select name="seo_schema_mode" class="schema-mode-dropdown">
                            <option value="">— No Change —</option>
                            <option value="site_only">Site Schema Only</option>
                            <option value="site_and_page">Site + Page Schema (Recommended)</option>
                            <option value="page_only">Page Schema Only</option>
                        </select>
                        <span class="description">Controls how schema is combined for this page</span>
                    </label>

                    <div style="background: #e7f3ff; border-left: 3px solid #2196f3; padding: 10px; margin-top: 10px; font-size: 12px;">
                        <strong>💡 Quick Edit Tip:</strong> For detailed schema editing (JSON-LD, auto-generate options), use the full editor.
                    </div>
                </div>
                        </div>
                    </div>
                    
                    <!-- Social Cards Tab -->
                    <div class="digispot-tab-panel" id="social-cards">
                        <div class="digispot-social-section">
                            <h4>📱 Social Cards</h4>
                
                <!-- Toggle Buttons -->
                <div class="social-toggle-buttons">
                    <button type="button" class="social-toggle-btn active" data-view="preview">👁️ Preview</button>
                    <button type="button" class="social-toggle-btn" data-view="details">⚙️ Details</button>
                </div>
                
                <!-- Preview View -->
                <div class="social-preview-view" style="display: block;">
                    <div class="social-cards-preview">
                        <div class="social-card-preview facebook-preview">
                            <div class="social-preview-header">
                                <span class="social-icon">📘</span>
                                <span class="social-platform">Facebook Preview</span>
                            </div>
                            <div class="social-card-content">
                                <div class="social-card-image">
                                    <img src="" alt="" class="preview-image" style="display: none;">
                                    <div class="image-placeholder">🖼️ No image selected</div>
                                </div>
                                <div class="social-card-text">
                                    <div class="social-card-title"></div>
                                    <div class="social-card-description"></div>
                                    <div class="social-card-url"></div>
                                </div>
                            </div>
                        </div>
                        
                        <div class="social-card-preview twitter-preview">
                            <div class="social-preview-header">
                                <span class="social-icon">🐦</span>
                                <span class="social-platform">Twitter Preview</span>
                            </div>
                            <div class="social-card-content">
                                <div class="social-card-image">
                                    <img src="" alt="" class="preview-image" style="display: none;">
                                    <div class="image-placeholder">🖼️ No image selected</div>
                                </div>
                                <div class="social-card-text">
                                    <div class="social-card-title"></div>
                                    <div class="social-card-description"></div>
                                    <div class="social-card-url"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- Details View -->
                <div class="social-details-view" style="display: none;">
                    <div class="social-details-content">
                        <div class="social-info-section">
                            <h5>📝 Content Information</h5>
                            <div class="social-info-item">
                                <label>Title (from Meta Title):</label>
                                <div class="social-display-field meta-title-display"></div>
                            </div>
                            <div class="social-info-item">
                                <label>Description (from Meta Description):</label>
                                <div class="social-display-field meta-desc-display"></div>
                            </div>
                            <div class="social-info-item">
                                <label>Site URL:</label>
                                <div class="social-display-field site-url-display"></div>
                            </div>
                        </div>
                        
                        <div class="social-image-section">
                            <h5>🖼️ Social Cards Image</h5>
                            
                            <?php if ($post_type === 'post'): ?>
                            <!-- Image Source Selection - Only for Posts -->
                            <div class="image-source-selection">
                                <label class="image-source-option">
                                    <input type="radio" name="social_image_source" value="featured">
                                    <span class="radio-label">
                                        <strong>📸 Use Featured Image</strong>
                                        <small>Use the post's featured image as social card image</small>
                                    </span>
                                </label>
                                
                                <label class="image-source-option">
                                    <input type="radio" name="social_image_source" value="custom">
                                    <span class="radio-label">
                                        <strong>🖼️ Custom Image</strong>
                                        <small>Select a custom image for social cards</small>
                                    </span>
                                </label>
                            </div>
                            
                            <!-- Featured Image Preview - Only for Posts -->
                            <div class="featured-image-preview" style="display: none;">
                                <div class="featured-image-info">
                                    <span class="featured-image-label">📸 Featured Image</span>
                                    <span class="featured-image-status">Loading...</span>
                                </div>
                                <div class="featured-image-display">
                                    <img src="" alt="Featured Image" class="featured-image-preview-img">
                                </div>
                            </div>
                            
                            <!-- Custom Image Selector -->
                            <div class="custom-image-selector" style="display: none;">
                                <div class="image-selector-container">
                                    <div class="selected-image-preview" style="display: none;">
                                        <img src="" alt="" class="selected-image">
                                        <div class="image-details">
                                            <span class="image-filename"></span>
                                            <span class="image-dimensions"></span>
                                        </div>
                                        <button type="button" class="remove-image-btn">Remove Image</button>
                                    </div>
                                    
                                    <div class="image-selector-empty">
                                        <button type="button" class="select-image-btn">📷 Select Custom Image</button>
                                        <p class="image-requirements">Recommended: 1200x630px for optimal display</p>
                                    </div>
                                </div>
                            </div>
                            <?php else: ?>
                            <!-- For Pages - Only Custom Image Option -->
                            <div class="custom-image-selector">
                                <div class="image-selector-container">
                                    <div class="selected-image-preview" style="display: none;">
                                        <img src="" alt="" class="selected-image">
                                        <div class="image-details">
                                            <span class="image-filename"></span>
                                            <span class="image-dimensions"></span>
                                        </div>
                                        <button type="button" class="remove-image-btn">Remove Image</button>
                                    </div>
                                    
                                    <div class="image-selector-empty">
                                        <button type="button" class="select-image-btn">📷 Select Custom Image</button>
                                        <p class="image-requirements">Recommended: 1200x630px for optimal display</p>
                                    </div>
                                </div>
                            </div>
                            <?php endif; ?>
                            
                            <!-- Hidden inputs for image data -->
                            <input type="hidden" name="social_image_url" value="">
                            <input type="hidden" name="social_image_alt" value="">
                            <input type="hidden" name="social_image_width" value="">
                            <input type="hidden" name="social_image_height" value="">
                            <input type="hidden" name="social_image_source_type" value="<?php echo esc_attr( $post_type === 'post' ? 'featured' : 'custom' ); ?>">
                        </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- Security nonce -->
            <input type="hidden" name="digispot_quick_edit_nonce" value="<?php echo esc_attr( wp_create_nonce('digispot_quick_edit_nonce') ); ?>" />
        </div>
    </div>
    <?php
}
} // End function_exists check

// Bulk edit SEO fields removed as requested - keeping only default WordPress bulk edit options