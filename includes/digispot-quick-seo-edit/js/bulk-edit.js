(function($) {
    'use strict';

    // Bulk Edit functionality for SEO Meta Data
    $(document).ready(function() {
        
        // Character counter for bulk meta description
        $(document).on('input', 'textarea[name="seo_meta_desc_bulk"]', function() {
            var $textarea = $(this);
            var length = $textarea.val().length;
            var $counter = $textarea.siblings('.char-counter');
            
            if ($counter.length === 0) {
                $counter = $('<span class="char-counter"></span>');
                $textarea.after($counter);
            }
            
            var color = length > 160 ? 'red' : (length > 140 ? 'orange' : 'green');
            $counter.html('<span style="color: ' + color + '">' + length + '/160 characters</span>');
        });

        // Character counter for bulk meta title
        $(document).on('input', 'input[name="seo_meta_title_bulk"]', function() {
            var $input = $(this);
            var length = $input.val().length;
            var $counter = $input.siblings('.char-counter');
            
            if ($counter.length === 0) {
                $counter = $('<span class="char-counter"></span>');
                $input.after($counter);
            }
            
            var color = length > 60 ? 'red' : (length > 50 ? 'orange' : 'green');
            $counter.html('<span style="color: ' + color + '">' + length + '/60 characters</span>');
        });

        // Validate URL format for bulk canonical URL
        $(document).on('input', 'input[name="seo_canonical_bulk"]', function() {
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

        // Warn user about bulk changes
        $(document).on('click', '#bulk_edit', function() {
            var has_seo_changes = false;
            
            // Check if any SEO fields have values
            if ($('input[name="seo_meta_title_bulk"]').val() ||
                $('textarea[name="seo_meta_desc_bulk"]').val() ||
                $('input[name="seo_canonical_bulk"]').val() ||
                $('select[name="seo_robots_bulk"]').val()) {
                has_seo_changes = true;
            }
            
            if (has_seo_changes) {
                var selected_count = $('.check-column input:checked').length;
                if (selected_count > 1) {
                    var confirm_message = 'You are about to apply SEO changes to ' + selected_count + ' items. This action cannot be undone. Continue?';
                    if (!confirm(confirm_message)) {
                        return false;
                    }
                }
            }
        });
    });

})(jQuery);
