(function ($) {
    'use strict';

    // Define ajaxurl and nonce for WordPress AJAX calls
    var ajaxurl = (window.digispotQuickEditData && window.digispotQuickEditData.ajaxUrl) || window.ajaxurl || '/wp-admin/admin-ajax.php';

    // Quick Edit functionality for SEO Meta Data
    $(document).ready(function () {

        // Hook into WordPress Quick Edit
        var $wp_inline_edit = inlineEditPost.edit;
        inlineEditPost.edit = function (id) {
            // Call original WordPress function
            $wp_inline_edit.apply(this, arguments);

            // Get the post ID
            var $post_id = 0;
            if (typeof (id) == 'object') {
                $post_id = parseInt(this.getId(id));
            }

            if ($post_id > 0) {
                // Find the row and get current values
                var $edit_row = $('#edit-' + $post_id);
                var $post_row = $('#post-' + $post_id);

                // Get current title from WordPress default field
                var current_title = $edit_row.find('input[name="post_title"]').val();

                // Set nonce
                var nonce = (window.digispotQuickEditData && window.digispotQuickEditData.nonce) || $('#_wpnonce').val() || '';
                $edit_row.find('input[name="digispot_quick_edit_nonce"]').val(nonce);

                // Prefill from list-table cells immediately (before AJAX returns).
                // Bulk editor stores real values on data-value / data-field.
                function digispotColumnValue(metaKey) {
                    var $cell = $post_row.find('.digispot-editable-field[data-field="' + metaKey + '"]');
                    return $cell.length ? String($cell.attr('data-value') || '').trim() : '';
                }
                function digispotSetSeoField($row, name, value) {
                    if (!value) {
                        return;
                    }
                    var $field = $row.find('input[name="' + name + '"], textarea[name="' + name + '"]');
                    if ($field.length) {
                        $field.val(value).trigger('input');
                    }
                }
                digispotSetSeoField($edit_row, 'seo_meta_title', digispotColumnValue('_digispot_meta_title'));
                digispotSetSeoField($edit_row, 'seo_meta_desc', digispotColumnValue('_digispot_meta_description'));
                digispotSetSeoField($edit_row, 'seo_focus_keyword', digispotColumnValue('_digispot_focus_keyword'));

                // Fetch existing meta values via AJAX
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'digispot_get_post_seo_meta',
                        post_id: $post_id,
                        nonce: nonce
                    },
                    success: function (response) {
                        if (response.success) {
                            var data = response.data;
                            
                            // Store data globally for social cards
                            globalSocialCardData = data;

                            // Compact UI: input[name=seo_meta_title]; legacy: textarea. Match both.
                            var $metaTitle = $edit_row.find('input[name="seo_meta_title"], textarea[name="seo_meta_title"]');
                            var $metaDesc = $edit_row.find('textarea[name="seo_meta_desc"], input[name="seo_meta_desc"]');
                            var $focusKw = $edit_row.find('input[name="seo_focus_keyword"]');

                            if (data.meta_title && String(data.meta_title).trim() !== '') {
                                var decodedTitle = $('<div>').html(data.meta_title).text();
                                $metaTitle.val(decodedTitle);
                            } else if (!$metaTitle.val()) {
                                $metaTitle.val(current_title);
                            }

                            var decodedDesc = data.meta_desc ? $('<div>').html(data.meta_desc).text() : '';
                            if (decodedDesc) {
                                $metaDesc.val(decodedDesc);
                            }
                            if (data.focus_keyword) {
                                $focusKw.val($('<div>').html(data.focus_keyword).text());
                            }
                            $edit_row.find('input[name="seo_canonical"]').val(data.canonical || $edit_row.find('input[name="seo_canonical"]').val() || '');
                            $metaTitle.trigger('input');
                            $metaDesc.trigger('input');
                            
                            // Force auto-fill for production mode after AJAX data is loaded
                            setTimeout(function() {
                                // Meta title logic is now handled above - no need to override here
                                
                                // Auto-fill canonical URL if empty
                                var $canonical_input = $edit_row.find('input[name="seo_canonical"]');
                                if ($canonical_input.length && !$canonical_input.val()) {
                                    var siteUrl = window.location.origin;
                                    var slug = $edit_row.find('input[name="post_name"]').val();
                                    
                                    if (slug) {
                                        var permalink = siteUrl + '/' + slug + '/';
                                        $canonical_input.val(permalink);
                                        $canonical_input.trigger('change');
                                        console.log('🔧 Auto-filled canonical URL for posts:', permalink);
                                    } else {
                                        // Fallback: try to get from the post title
                                        var $title_input = $edit_row.find('input[name="post_title"]');
                                        if ($title_input.length) {
                                            var title = $title_input.val();
                                            if (title) {
                                                // Convert title to slug format
                                                var titleSlug = title.toLowerCase()
                                                    .replace(/[^a-z0-9\s-]/g, '') // Remove special chars
                                                    .replace(/\s+/g, '-') // Replace spaces with hyphens
                                                    .replace(/-+/g, '-') // Replace multiple hyphens with single
                                                    .replace(/^-|-$/g, ''); // Remove leading/trailing hyphens
                                                
                                                if (titleSlug) {
                                                    var permalink = siteUrl + '/' + titleSlug + '/';
                                                    $canonical_input.val(permalink);
                                                    $canonical_input.trigger('change');
                                                    console.log('🔧 Auto-filled canonical URL from title:', permalink);
                                                }
                                            }
                                        }
                                    }
                                }
                            }, 200); // Delay to ensure DOM is ready

                            // Populate robots dropdown
                            if (data.robots) {
                                var robotsValue = data.robots;
                                var dropdown = $edit_row.find('select[name="seo_robots_preset"]');

                                // Map robots value to dropdown option
                                switch (robotsValue) {
                                    case 'index,follow':
                                        dropdown.val('default');
                                        break;
                                    case 'noindex,follow':
                                        dropdown.val('noindex');
                                        break;
                                    case 'index,nofollow':
                                        dropdown.val('nofollow');
                                        break;
                                    case 'noindex,nofollow':
                                        dropdown.val('noindex_nofollow');
                                        break;
                                    case 'index,follow,noarchive':
                                        dropdown.val('noarchive');
                                        break;
                                    case 'index,follow,nosnippet':
                                        dropdown.val('nosnippet');
                                        break;
                                    case 'index,follow,noimageindex':
                                        dropdown.val('noimageindex');
                                        break;
                                    default:
                                        dropdown.val('default');
                                        break;
                                }
                            }

                            // Populate schema markup
                            if (data.schema_markup) {
                                $edit_row.find('textarea[name="seo_schema_markup"]').val(data.schema_markup);
                            }

                            // Update character counters after fields are populated
                            setTimeout(function() {
                                var $metaDescField = $edit_row.find('textarea[name="seo_meta_desc"], input[name="seo_meta_desc"]');
                                var $metaTitleField = $edit_row.find('input[name="seo_meta_title"], textarea[name="seo_meta_title"]');
                                
                                if ($metaDescField.length) {
                                    updateMetaDescCounter($metaDescField);
                                }
                                if ($metaTitleField.length) {
                                    updateMetaTitleCounter($metaTitleField);
                                }
                            }, 100);

                    // Update social cards after fields are populated
                    setTimeout(function() {
                        if (typeof updateSocialCardPreviews === 'function') {
                            updateSocialCardPreviews($edit_row, data);
                        }
                    }, 150);

                            // Social cards image will be loaded separately after HTML is ready
                        } else {
                            // Fallback: use current title for meta title
                            $edit_row.find('input[name="seo_meta_title"], textarea[name="seo_meta_title"]').val(current_title);
                        }
                    },
                    error: function (xhr, status, error) {
                        console.error('AJAX error:', xhr, status, error);
                        console.error('Response text:', xhr.responseText);
                        // Fallback: use current title for meta title
                        $edit_row.find('input[name="seo_meta_title"], textarea[name="seo_meta_title"]').val(current_title);
                    }
                });

                // Auto-sync title changes to meta title (only if meta title is empty or matches current title)
                var $title_input = $edit_row.find('input[name="post_title"]');
                var $meta_title_input = $edit_row.find('input[name="seo_meta_title"], textarea[name="seo_meta_title"]');
                var $meta_title_changed = false;

                // Track if user manually changed meta title
                $meta_title_input.on('input', function () {
                    $meta_title_changed = true;
                });

                // Auto-sync when title changes (only if user hasn't manually changed meta title)
                $title_input.on('input', function () {
                    if (!$meta_title_changed) {
                        $meta_title_input.val($(this).val());
                        // Show the actual title value, not a placeholder!
                    }
                });

                // Initial sync - set meta title to current title if empty (works for both pages and posts)
                if (!$meta_title_input.val() && $title_input.val()) {
                    $meta_title_input.val($title_input.val());
                    // Show the actual title value, not a placeholder!
                } else if ($meta_title_input.val() && $title_input.val() && $meta_title_input.val() === $title_input.val()) {
                    // If meta title matches title, keep the actual value visible
                    // Don't change to placeholder - user wants to see the actual title!
                }

                // Auto-fill canonical URL with proper domain + slug construction
                var $canonical_input = $edit_row.find('input[name="seo_canonical"]');
                if (!$canonical_input.val()) {
                    var siteUrl = window.location.origin;
                    var permalink = '';
                    
                    // Try to get the post slug from the edit row
                    var slug = $edit_row.find('input[name="post_name"]').val();
                    
                    if (slug) {
                        // Construct canonical URL: domain + slug
                        permalink = siteUrl + '/' + slug + '/';
                    } else {
                        // Fallback: try to get from the post title
                        var $title_input = $edit_row.find('input[name="post_title"]');
                        if ($title_input.length) {
                            var title = $title_input.val();
                            if (title) {
                                // Convert title to slug format
                                var titleSlug = title.toLowerCase()
                                    .replace(/[^a-z0-9\s-]/g, '') // Remove special chars
                                    .replace(/\s+/g, '-') // Replace spaces with hyphens
                                    .replace(/-+/g, '-') // Replace multiple hyphens with single
                                    .replace(/^-|-$/g, ''); // Remove leading/trailing hyphens
                                
                                if (titleSlug) {
                                    permalink = siteUrl + '/' + titleSlug + '/';
                                }
                            }
                        }
                    }

                    if (permalink) {
                        $canonical_input.val(permalink);
                        // Trigger change event to ensure UI updates
                        $canonical_input.trigger('change');
                    }
                }
            }
        };

        // Legacy .char-counter only. Compact Quick Edit uses .char-count-inline (render-fields-compact.php).
        function updateMetaDescCounter($textarea) {
            if (typeof $textarea === 'undefined' || $textarea === null || !$textarea || !$textarea.length) {
                return;
            }
            if ($textarea.closest('.inline-edit-seo-compact').length) {
                return;
            }

            var value = $textarea.val() || '';
            var length = value.length;
            var $counter = $textarea.siblings('.char-counter');

            if ($counter.length === 0) {
                $counter = $('<span class="char-counter"></span>');
                $textarea.after($counter);
            }

            var color = length > 160 ? 'red' : (length > 140 ? 'orange' : 'green');
            $counter.html('<span style="color: ' + color + '">' + length + '/160</span>');
        }

        function updateMetaTitleCounter($textarea) {
            if (typeof $textarea === 'undefined' || $textarea === null || !$textarea || !$textarea.length) {
                return;
            }
            if ($textarea.closest('.inline-edit-seo-compact').length) {
                return;
            }

            var value = $textarea.val() || '';
            var length = value.length;
            var $counter = $textarea.siblings('.char-counter');

            if ($counter.length === 0) {
                $counter = $('<span class="char-counter"></span>');
                $textarea.after($counter);
            }

            var color = length > 60 ? 'red' : (length > 50 ? 'orange' : 'green');
            $counter.html('<span style="color: ' + color + '">' + length + '/60</span>');
        }

        // Update counters on input
        $(document).on('input', 'textarea[name="seo_meta_desc"], input[name="seo_meta_desc"]', function () {
            updateMetaDescCounter($(this));
        });

        $(document).on('input', 'input[name="seo_meta_title"], textarea[name="seo_meta_title"]', function () {
            updateMetaTitleCounter($(this));
        });

        // Initialize counters and populate fields when Quick Edit opens
        $(document).on('click', '.editinline', function () {
            var $this = $(this);
            setTimeout(function () {
                var postId = $this.closest('tr').attr('id').replace('post-', '');
                var $editRow = $('#edit-' + postId);

                // Only update counters if the fields exist
                var $metaDescField = $editRow.find('textarea[name="seo_meta_desc"], input[name="seo_meta_desc"]');
                var $metaTitleField = $editRow.find('input[name="seo_meta_title"], textarea[name="seo_meta_title"]');

                if ($metaDescField.length) {
                    updateMetaDescCounter($metaDescField);
                }
                if ($metaTitleField.length) {
                    updateMetaTitleCounter($metaTitleField);
                }

                // Ensure meta title shows actual title value
                var $title_input = $editRow.find('input[name="post_title"]');
                if ($title_input.val() && $metaTitleField.length && !$metaTitleField.val()) {
                    $metaTitleField.val($title_input.val());
                }

                // Ensure canonical URL shows proper domain + slug construction
                var $canonical_input = $editRow.find('input[name="seo_canonical"]');
                if ($canonical_input.length && !$canonical_input.val()) {
                    var siteUrl = window.location.origin;
                    var permalink = '';
                    
                    // Try to get the post slug from the edit row
                    var slug = $editRow.find('input[name="post_name"]').val();
                    
                    if (slug) {
                        // Construct canonical URL: domain + slug
                        permalink = siteUrl + '/' + slug + '/';
                    } else {
                        // Fallback: try to get from the post title
                        var $title_input = $editRow.find('input[name="post_title"]');
                        if ($title_input.length) {
                            var title = $title_input.val();
                            if (title) {
                                // Convert title to slug format
                                var titleSlug = title.toLowerCase()
                                    .replace(/[^a-z0-9\s-]/g, '') // Remove special chars
                                    .replace(/\s+/g, '-') // Replace spaces with hyphens
                                    .replace(/-+/g, '-') // Replace multiple hyphens with single
                                    .replace(/^-|-$/g, ''); // Remove leading/trailing hyphens
                                
                                if (titleSlug) {
                                    permalink = siteUrl + '/' + titleSlug + '/';
                                }
                            }
                        }
                    }
                    
                    if (permalink) {
                        $canonical_input.val(permalink);
                    }
                }
            }, 300);
        });

        // Robots dropdown functionality - works for both pages and posts
        $(document).on('change', '.robots-dropdown', function () {
            var $dropdown = $(this);
            var $customOptions = $dropdown.siblings('.robots-custom-options');
            var $checkboxes = $customOptions.find('input[type="checkbox"]');

            // Clear all checkboxes first
            $checkboxes.prop('checked', false);

            // Show/hide custom options
            if ($dropdown.val() === 'custom') {
                $customOptions.show();
            } else {
                $customOptions.hide();

                // Set checkboxes based on preset
                switch ($dropdown.val()) {
                    case 'default':
                        $checkboxes.filter('[name="seo_robots_index"]').prop('checked', true);
                        $checkboxes.filter('[name="seo_robots_follow"]').prop('checked', true);
                        break;
                    case 'noindex':
                        $checkboxes.filter('[name="seo_robots_noindex"]').prop('checked', true);
                        $checkboxes.filter('[name="seo_robots_follow"]').prop('checked', true);
                        break;
                    case 'nofollow':
                        $checkboxes.filter('[name="seo_robots_index"]').prop('checked', true);
                        $checkboxes.filter('[name="seo_robots_nofollow"]').prop('checked', true);
                        break;
                    case 'noindex_nofollow':
                        $checkboxes.filter('[name="seo_robots_noindex"]').prop('checked', true);
                        $checkboxes.filter('[name="seo_robots_nofollow"]').prop('checked', true);
                        break;
                    case 'noarchive':
                        $checkboxes.filter('[name="seo_robots_index"]').prop('checked', true);
                        $checkboxes.filter('[name="seo_robots_follow"]').prop('checked', true);
                        $checkboxes.filter('[name="seo_robots_noarchive"]').prop('checked', true);
                        break;
                    case 'nosnippet':
                        $checkboxes.filter('[name="seo_robots_index"]').prop('checked', true);
                        $checkboxes.filter('[name="seo_robots_follow"]').prop('checked', true);
                        $checkboxes.filter('[name="seo_robots_nosnippet"]').prop('checked', true);
                        break;
                    case 'noimageindex':
                        $checkboxes.filter('[name="seo_robots_index"]').prop('checked', true);
                        $checkboxes.filter('[name="seo_robots_follow"]').prop('checked', true);
                        $checkboxes.filter('[name="seo_robots_noimageindex"]').prop('checked', true);
                        break;
                }
            }
        });

                // Meta title auto-sync removed - now respects user manual overrides
                // Meta title logic is handled in AJAX success callbacks above

        // Auto-fill canonical URL for both pages and posts with proper domain + slug construction
        $(document).on('focus', 'input[name="seo_canonical"]', function () {
            var $canonical_input = $(this);
            if (!$canonical_input.val()) {
                var $edit_row = $canonical_input.closest('.inline-edit-row');
                var siteUrl = window.location.origin;
                var permalink = '';
                
                // Try to get the post slug from the edit row
                var slug = $edit_row.find('input[name="post_name"]').val();
                
                if (slug) {
                    // Construct canonical URL: domain + slug
                    permalink = siteUrl + '/' + slug + '/';
                } else {
                    // Fallback: try to get from the post title
                    var $title_input = $edit_row.find('input[name="post_title"]');
                    if ($title_input.length) {
                        var title = $title_input.val();
                        if (title) {
                            // Convert title to slug format
                            var titleSlug = title.toLowerCase()
                                .replace(/[^a-z0-9\s-]/g, '') // Remove special chars
                                .replace(/\s+/g, '-') // Replace spaces with hyphens
                                .replace(/-+/g, '-') // Replace multiple hyphens with single
                                .replace(/^-|-$/g, ''); // Remove leading/trailing hyphens
                            
                            if (titleSlug) {
                                permalink = siteUrl + '/' + titleSlug + '/';
                            }
                        }
                    }
                }
                
                if (permalink) {
                    $canonical_input.val(permalink);
                }
            }
        });

        // Validate URL format for canonical URL
        $(document).on('input', 'input[name="seo_canonical"]', function () {
            var $input = $(this);
            var value = $input.val();
            var $warning = $input.siblings('.url-warning');

            if (value && !value.match(/^https?:\/\/.+/)) {
                if ($warning.length === 0) {
                    $warning = $('<span class="url-warning" style="color: red; font-size: 11px;">⚠️ Please enter a valid URL starting with http:// or https://</span>');
                    $input.after($warning);
                }
                $warning.show();
            } else {
                $warning.hide();
            }
        });

        // Robots checkboxes mutual exclusivity logic
        $(document).on('change', 'input[name^="seo_robots_"]', function () {
            var $checkbox = $(this);
            var name = $checkbox.attr('name');
            var isChecked = $checkbox.is(':checked');

            // Define conflicting pairs
            var conflicts = {
                'seo_robots_index': 'seo_robots_noindex',
                'seo_robots_noindex': 'seo_robots_index',
                'seo_robots_follow': 'seo_robots_nofollow',
                'seo_robots_nofollow': 'seo_robots_follow',
                'seo_robots_archive': 'seo_robots_noarchive',
                'seo_robots_noarchive': 'seo_robots_archive',
                'seo_robots_snippet': 'seo_robots_nosnippet',
                'seo_robots_nosnippet': 'seo_robots_snippet',
                'seo_robots_imageindex': 'seo_robots_noimageindex',
                'seo_robots_noimageindex': 'seo_robots_imageindex'
            };

            if (isChecked && conflicts[name]) {
                // Uncheck the conflicting option
                $checkbox.closest('.inline-edit-seo').find('input[name="' + conflicts[name] + '"]').prop('checked', false);
            }
        });

        // Simple approach: Just ensure our SEO fields are visible
        $(document).on('click', '.editinline', function () {
            setTimeout(function () {
                var $editRow = $('.inline-edit-row:visible');
                if ($editRow.length && $editRow.find('.inline-edit-seo').length) {
                    // Ensure our SEO section is visible
                    $editRow.find('.inline-edit-seo').show();
                    console.log('Digispot Quick Edit: SEO fields visible');
                }
            }, 100);
        });

        // Schema Markup Tools Functionality
        $(document).on('click', '.schema-format-btn', function () {
            var $textarea = $(this).closest('.schema-input-container').find('textarea');
            var $status = $(this).closest('.inline-edit-seo-schema').find('.schema-status');

            try {
                var jsonData = JSON.parse($textarea.val());
                var formatted = JSON.stringify(jsonData, null, 2);
                $textarea.val(formatted);
                $status.removeClass('error warning').addClass('success').text('✅ JSON formatted successfully');
                setTimeout(function () { $status.text(''); }, 3000);
            } catch (e) {
                $status.removeClass('success warning').addClass('error').text('❌ Invalid JSON: ' + e.message);
            }
        });

        $(document).on('click', '.schema-validate-btn', function () {
            var $textarea = $(this).closest('.schema-input-container').find('textarea');
            var $status = $(this).closest('.inline-edit-seo-schema').find('.schema-status');

            if ($textarea.val().trim() === '') {
                $status.removeClass('success error').addClass('warning').text('⚠️ Schema markup is empty');
                return;
            }

            try {
                var jsonData = JSON.parse($textarea.val());

                // Basic validation for JSON-LD
                if (!jsonData['@context'] || !jsonData['@type']) {
                    $status.removeClass('success error').addClass('warning').text('⚠️ Missing @context or @type - may not be valid JSON-LD');
                } else {
                    $status.removeClass('error warning').addClass('success').text('✅ Valid JSON-LD schema markup');
                }
            } catch (e) {
                $status.removeClass('success warning').addClass('error').text('❌ Invalid JSON: ' + e.message);
            }
        });

        $(document).on('click', '.schema-example-btn', function () {
            var $textarea = $(this).closest('.schema-input-container').find('textarea');
            var $status = $(this).closest('.inline-edit-seo-schema').find('.schema-status');

            var exampleSchema = {
                "@context": "https://schema.org",
                "@type": "Article",
                "headline": "Sample Article Title",
                "description": "This is a sample article description for testing schema markup.",
                "author": {
                    "@type": "Person",
                    "name": "Author Name"
                },
                "publisher": {
                    "@type": "Organization",
                    "name": "Your Website Name",
                    "logo": {
                        "@type": "ImageObject",
                        "url": "https://example.com/logo.png"
                    }
                },
                "datePublished": "2025-01-01",
                "dateModified": "2025-01-01"
            };

            $textarea.val(JSON.stringify(exampleSchema, null, 2));
            $status.removeClass('error warning').addClass('success').text('✅ Example schema loaded - customize as needed');
            setTimeout(function () { $status.text(''); }, 5000);
        });

        // Real-time JSON validation on input
        $(document).on('input', 'textarea[name="seo_schema_markup"]', function () {
            var $textarea = $(this);
            var $status = $textarea.closest('.inline-edit-seo-schema').find('.schema-status');
            var value = $textarea.val().trim();

            if (value === '') {
                $status.text('');
                return;
            }

            try {
                JSON.parse(value);
                $status.removeClass('error warning').addClass('success').text('✅ Valid JSON');
            } catch (e) {
                $status.removeClass('success warning').addClass('error').text('❌ Invalid JSON');
            }
        });

        // Social Cards Functionality

        // Toggle between Preview and Details views
        $(document).on('click', '.social-toggle-btn', function () {
            var $btn = $(this);
            var $container = $btn.closest('.digispot-social-section');
            var view = $btn.data('view');

            // Update button states
            $container.find('.social-toggle-btn').removeClass('active');
            $btn.addClass('active');

            // Toggle views
            if (view === 'preview') {
                $container.find('.social-preview-view').show();
                $container.find('.social-details-view').hide();
            } else {
                $container.find('.social-preview-view').hide();
                $container.find('.social-details-view').show();
            }
        });

        // WordPress Media Library Integration
        var socialMediaFrame;

        $(document).on('click', '.select-image-btn', function (e) {
            e.preventDefault();

            console.log('Select image button clicked');

            var $btn = $(this);
            var $container = $btn.closest('.social-image-section');

            // Check if wp.media is available
            if (typeof wp === 'undefined' || typeof wp.media === 'undefined') {
                console.error('WordPress Media Library not loaded. wp.media is undefined.');
                alert('Error: WordPress Media Library not loaded. Please refresh the page and try again.');
                return;
            }

            // Create media frame if it doesn't exist
            if (socialMediaFrame) {
                console.log('Opening existing media frame');
                socialMediaFrame.open();
                return;
            }

            console.log('Creating new media frame');

            socialMediaFrame = wp.media({
                title: 'Select Social Cards Image',
                button: {
                    text: 'Use This Image'
                },
                multiple: false,
                library: {
                    type: 'image'
                }
            });

            socialMediaFrame.on('select', function () {
                console.log('Media frame selection made');
                var attachment = socialMediaFrame.state().get('selection').first().toJSON();
                console.log('Selected attachment:', attachment);

                // Update hidden fields
                $container.find('input[name="social_image_url"]').val(attachment.url);
                $container.find('input[name="social_image_alt"]').val(attachment.alt || attachment.title || '');
                $container.find('input[name="social_image_width"]').val(attachment.width || 0);
                $container.find('input[name="social_image_height"]').val(attachment.height || 0);
                $container.find('input[name="social_image_source_type"]').val('custom');

                // Update preview in Details view
                var $preview = $container.find('.selected-image-preview');
                var $empty = $container.find('.image-selector-empty');

                $preview.find('.selected-image').attr('src', attachment.url);
                $preview.find('.image-filename').text(attachment.filename || 'Unknown');
                $preview.find('.image-dimensions').text(attachment.width + 'x' + attachment.height + 'px');

                $empty.hide();
                $preview.show();

                // Update preview cards
                updateSocialCardPreviews($btn.closest('.inline-edit-seo'));

                console.log('Social cards updated with new image');
            });

            console.log('Opening media frame');
            socialMediaFrame.open();
        });

        // Remove selected image
        $(document).on('click', '.remove-image-btn', function (e) {
            e.preventDefault();

            var $btn = $(this);
            var $container = $btn.closest('.social-image-section');
            var $preview = $container.find('.selected-image-preview');
            var $empty = $container.find('.image-selector-empty');
            var $imageContainer = $container.find('.image-selector-container');

            // Clear hidden fields
            $container.find('input[name="social_image_url"]').val('');
            $container.find('input[name="social_image_alt"]').val('');
            $container.find('input[name="social_image_width"]').val('');
            $container.find('input[name="social_image_height"]').val('');
            $container.find('input[name="social_image_source_type"]').val('custom'); // Reset source type

            // Update UI
            $preview.hide();
            $empty.show();

            // Reset to custom selection and show image selector
            $container.find('input[name="social_image_source"][value="custom"]').prop('checked', true);
            $imageContainer.show();
            hideFeaturedImageInfo($container);

            // Update preview cards
            updateSocialCardPreviews($btn.closest('.inline-edit-seo'));
        });


        // Initialize tabbed UI and social cards when Quick Edit opens
        $(document).on('click', '.editinline', function () {
            setTimeout(function () {
                var $editRow = $('.inline-edit-row:visible');
                console.log('Quick Edit opened - Edit row found:', $editRow.length);
                console.log('Tabbed UI found:', $editRow.find('.digispot-tabbed-ui').length);
                console.log('Social section found:', $editRow.find('.digispot-social-section').length);

                if ($editRow.length) {
                    // Always initialize tabbed UI if it exists
                    if ($editRow.find('.digispot-tabbed-ui').length) {
                        console.log('Initializing tabbed UI for Quick Edit');
                        initializeTabbedUI($editRow);
                    } else {
                        console.log('No tabbed UI found in edit row');
                    }

                    // Initialize social cards if they exist
                    if ($editRow.find('.digispot-social-section').length) {
                        console.log('Initializing social cards for Quick Edit');
                        updateSocialCardPreviews($editRow);

                        // Load existing image data after HTML is ready
                        loadExistingImageData($editRow);

                        // Ensure wp.media is available after Quick Edit loads
                        if (typeof wp === 'undefined' || typeof wp.media === 'undefined') {
                            console.warn('WordPress Media Library not loaded on Quick Edit open');
                        } else {
                            console.log('WordPress Media Library is available');
                        }
                    } else {
                        console.log('No social section found in edit row');
                    }
                }
            }, 500);
        });




        // Function to initialize tabbed UI
        function initializeTabbedUI($editRow) {
            console.log('initializeTabbedUI called for edit row:', $editRow.length);
            var $tabbedUI = $editRow.find('.digispot-tabbed-ui');
            console.log('Tabbed UI found:', $tabbedUI.length);
            if (!$tabbedUI.length) {
                console.log('No tabbed UI found in edit row');
                return;
            }

            // Handle tab button clicks
            $tabbedUI.find('.digispot-tab-btn').on('click', function () {
                var $btn = $(this);
                var tabId = $btn.data('tab');

                // Remove active class from all buttons and panels
                $tabbedUI.find('.digispot-tab-btn').removeClass('active');
                $tabbedUI.find('.digispot-tab-panel').removeClass('active');

                // Add active class to clicked button and corresponding panel
                $btn.addClass('active');
                $tabbedUI.find('#' + tabId).addClass('active');

                console.log('Switched to tab:', tabId);
            });

            console.log('Tabbed UI initialized');
        }

        // Function to load existing image data after HTML is ready
        function loadExistingImageData($editRow) {
            // Get post ID using multiple methods
            var $post_id = $editRow.attr('id').replace('edit-', '');
            console.log('Edit row ID:', $editRow.attr('id'), 'Extracted post ID:', $post_id);

            // Fallback method if first doesn't work
            if (!$post_id) {
                $post_id = $editRow.find('input[name="post_ID"]').val();
                console.log('Fallback post ID from input:', $post_id);
            }

            if (!$post_id) {
                console.log('No post ID found for loading image data');
                return;
            }

            console.log('Loading existing image data for post ID:', $post_id);

            // Get nonce
            var nonce = $editRow.find('input[name="digispot_quick_edit_nonce"]').val();

            // Fetch existing image data via AJAX
            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'digispot_get_post_seo_meta',
                    post_id: $post_id,
                    nonce: nonce
                },
                success: function (response) {
                    console.log('Image data AJAX response:', response);
                    if (response.success && response.data.social_cards_image && response.data.social_cards_image.url) {
                        var socialData = response.data.social_cards_image;
                        var sourceType = response.data.social_cards_source || 'custom';

                        console.log('Loading existing image:', socialData);

                        // Update hidden fields
                        $editRow.find('input[name="social_image_url"]').val(socialData.url);
                        $editRow.find('input[name="social_image_alt"]').val(socialData.alt || '');
                        $editRow.find('input[name="social_image_width"]').val(socialData.width || 0);
                        $editRow.find('input[name="social_image_height"]').val(socialData.height || 0);
                        $editRow.find('input[name="social_image_source_type"]').val(sourceType);

                        // Show the image preview
                        var $container = $editRow.find('.social-image-section');
                        var $preview = $container.find('.selected-image-preview');
                        var $empty = $container.find('.image-selector-empty');

                        console.log('Container found:', $container.length, 'Preview found:', $preview.length, 'Empty found:', $empty.length);

                        if ($preview.length && $empty.length) {
                            $preview.find('.selected-image').attr('src', socialData.url);
                            $preview.find('.image-filename').text(socialData.alt || 'Custom Image');
                            $preview.find('.image-dimensions').text((socialData.width || 0) + 'x' + (socialData.height || 0) + 'px');

                            $empty.hide();
                            $preview.show();

                            console.log('Existing image loaded and displayed');
                        } else {
                            console.log('Preview elements not found');
                        }

                        // Update social card previews
                        updateSocialCardPreviews($editRow);
                    } else {
                        console.log('No existing image data found');
                    }
                },
                error: function (xhr, status, error) {
                    console.error('Error loading existing image data:', xhr, status, error);
                }
            });
        }

        // Store AJAX data globally for social cards
        var globalSocialCardData = null;

        // Function to update social card previews
        function updateSocialCardPreviews($editRow, metaData) {
            // Use provided data, global data, or fallback to form values
            var dataToUse = metaData || globalSocialCardData;
            
            // Get current meta values
            var metaTitle = (dataToUse && dataToUse.meta_title) || $editRow.find('input[name="seo_meta_title"], textarea[name="seo_meta_title"]').val() || $editRow.find('input[name="post_title"]').val() || 'Page Title';
            var metaDesc = (dataToUse && dataToUse.meta_desc) || $editRow.find('textarea[name="seo_meta_desc"], input[name="seo_meta_desc"]').val() || 'Meta description will appear here when you add one.';
            var imageUrl = (dataToUse && dataToUse.social_cards_image && dataToUse.social_cards_image.url) || $editRow.find('input[name="social_image_url"]').val();

            // Get proper site URL from current window location
            var siteUrl = window.location.protocol + '//' + window.location.host;

            // Ensure we don't have duplicate port numbers
            if (window.location.port) {
                // window.location.host already includes port, so we don't need to add it again
                siteUrl = window.location.protocol + '//' + window.location.host;
            }

            // Extract just the domain for display
            var displayDomain = siteUrl.replace(/^https?:\/\//, '');

            // Check if social card elements exist
            var $titleElements = $editRow.find('.social-card-title');
            var $descElements = $editRow.find('.social-card-description');
            var $urlElements = $editRow.find('.social-card-url');
            
            // If elements not found, retry after a short delay
            if ($titleElements.length === 0 && $descElements.length === 0) {
                setTimeout(function() {
                    updateSocialCardPreviews($editRow);
                }, 100);
                return;
            }

            // Update preview cards
            if ($titleElements.length) {
                $titleElements.text(metaTitle);
            }
            if ($descElements.length) {
                $descElements.text(metaDesc);
            }
            if ($urlElements.length) {
                $urlElements.text(displayDomain);
            }

            // Update images
            if (imageUrl) {
                $editRow.find('.preview-image').attr('src', imageUrl).show();
                $editRow.find('.image-placeholder').hide();
            } else {
                $editRow.find('.preview-image').hide();
                $editRow.find('.image-placeholder').show();
            }

            // Update details view display fields
            $editRow.find('.meta-title-display').text(metaTitle);
            $editRow.find('.meta-desc-display').text(metaDesc);
            $editRow.find('.site-url-display').text(siteUrl);
        }

        // Update social cards when meta fields change
        $(document).on('input', 'input[name="seo_meta_title"], textarea[name="seo_meta_title"], textarea[name="seo_meta_desc"], input[name="seo_meta_desc"], input[name="post_title"]', function () {
            var $editRow = $(this).closest('.inline-edit-seo, .inline-edit-seo-compact, .inline-edit-row');
            if ($editRow.find('.digispot-social-section').length) {
                setTimeout(function () {
                    updateSocialCardPreviews($editRow);
                }, 100);
            }
        });

        // Handle Featured Image functionality for social cards
        $(document).on('change', 'input[name="social_image_source"]', function() {
            var $editRow = $(this).closest('.inline-edit-seo');
            var source = $(this).val();
            var $featuredPreview = $editRow.find('.featured-image-preview');
            var $customSelector = $editRow.find('.custom-image-selector');
            
            if (source === 'featured') {
                $featuredPreview.show();
                $customSelector.hide();
                loadFeaturedImage($editRow);
            } else {
                $featuredPreview.hide();
                $customSelector.show();
            }
        });

        // Function to load Featured Image - Using AJAX with proper nonce
        function loadFeaturedImage($editRow) {
            var postId = $editRow.closest('.inline-edit-row').attr('id').replace('edit-', '');
            
            console.log('🔍 Loading Featured Image for Post ID:', postId);
            
            // Check if Featured Image elements exist
            if ($editRow.find('.featured-image-preview').length === 0) {
                console.log('❌ Featured Image elements not found');
                return; // Featured Image functionality not available
            }
            
            // Show loading state
            $editRow.find('.featured-image-status').text('Loading...');
            
            // Get nonce from the available field
            var nonce = $editRow.find('input[name="digispot_quick_edit_nonce"]').val();
            console.log('🔑 Using nonce:', nonce);
            console.log('🔍 Available nonce fields:', $editRow.find('input[name*="nonce"]').map(function() { return this.name + '=' + this.value; }).get());
            
            // If nonce is empty, try to get it from the form
            if (!nonce) {
                nonce = $('input[name="digispot_quick_edit_nonce"]').val();
                console.log('🔑 Fallback nonce:', nonce);
            }
            
            // Use AJAX with proper nonce
            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'digispot_get_featured_image',
                    post_id: postId,
                    nonce: nonce
                },
                success: function(response) {
                    console.log('📡 Featured Image AJAX Response:', response);
                    
                    if (response.success && response.data.featured_image) {
                        var featuredImage = response.data.featured_image;
                        console.log('✅ Featured Image found:', featuredImage);
                        
                        // Update preview
                        $editRow.find('.featured-image-preview-img').attr('src', featuredImage.url);
                        $editRow.find('.featured-image-status').text('Featured image found');
                        
                        // Update hidden fields
                        $editRow.find('input[name="social_image_url"]').val(featuredImage.url);
                        $editRow.find('input[name="social_image_alt"]').val(featuredImage.alt);
                        $editRow.find('input[name="social_image_width"]').val(featuredImage.width);
                        $editRow.find('input[name="social_image_height"]').val(featuredImage.height);
                        $editRow.find('input[name="social_image_source_type"]').val('featured');
                        
                        // Update social card previews
                        updateSocialCardPreviews($editRow);
                    } else {
                        console.log('❌ No featured image in response:', response);
                        $editRow.find('.featured-image-status').text('No featured image found');
                        $editRow.find('.featured-image-preview-img').attr('src', '');
                    }
                },
                error: function(xhr, status, error) {
                    console.error('❌ Featured Image AJAX Error:', status, error, xhr.responseText);
                    console.log('🔄 Trying REST API fallback for featured image');
                    tryRestApiFallback($editRow, postId);
                }
            });
        }

        // REST API fallback for featured image
        function tryRestApiFallback($editRow, postId) {
            console.log('🔄 Trying REST API fallback for featured image');
            
            $.ajax({
                url: '/wp-json/wp/v2/posts/' + postId + '?_embed',
                type: 'GET',
                success: function(response) {
                    console.log('📡 REST API Response:', response);
                    if (response._embedded && response._embedded['wp:featuredmedia'] && response._embedded['wp:featuredmedia'][0]) {
                        var featuredMedia = response._embedded['wp:featuredmedia'][0];
                        var featuredImage = {
                            url: featuredMedia.source_url,
                            alt: featuredMedia.alt_text || '',
                            width: featuredMedia.media_details ? featuredMedia.media_details.width : 0,
                            height: featuredMedia.media_details ? featuredMedia.media_details.height : 0
                        };
                        console.log('✅ Featured Image found via REST API:', featuredImage);
                        
                        // Update preview
                        $editRow.find('.featured-image-preview-img').attr('src', featuredImage.url);
                        $editRow.find('.featured-image-status').text('Featured image found (REST API)');
                        
                        // Update hidden fields
                        $editRow.find('input[name="social_image_url"]').val(featuredImage.url);
                        $editRow.find('input[name="social_image_alt"]').val(featuredImage.alt);
                        $editRow.find('input[name="social_image_width"]').val(featuredImage.width);
                        $editRow.find('input[name="social_image_height"]').val(featuredImage.height);
                        $editRow.find('input[name="social_image_source_type"]').val('featured');
                        
                        // Update social card previews
                        updateSocialCardPreviews($editRow);
                    } else {
                        console.log('❌ No featured image found via REST API');
                        $editRow.find('.featured-image-status').text('No featured image found');
                        $editRow.find('.featured-image-preview-img').attr('src', '');
                    }
                },
                error: function(xhr, status, error) {
                    console.error('❌ REST API fallback failed:', error);
                    $editRow.find('.featured-image-status').text('Error loading featured image');
                }
            });
        }

        // Also check wp.media availability on page load
        $(document).ready(function () {
            if (typeof wp === 'undefined' || typeof wp.media === 'undefined') {
                console.warn('WordPress Media Library not loaded on page ready');
            } else {
                console.log('WordPress Media Library loaded successfully');
            }
        });
    });

})(jQuery);