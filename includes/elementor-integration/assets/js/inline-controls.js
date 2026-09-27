/**
 * DigiSpot AI Inline Controls
 *
 * Handles inline AI button clicks within widget control panels
 */

(function($) {
    'use strict';

    /**
     * Call the unified /ai/execute REST endpoint.
     *
     * Preferred: options.templateId + options.variables (+ generationMode).
     * Legacy: systemPrompt + userPrompt freeform (admin / custom).
     */
    function digispotExecuteAI(config, systemPrompt, userPrompt, options) {
        options = options || {};
        var postId = null;
        try {
            if (typeof elementor !== 'undefined' && elementor.config && elementor.config.document) {
                postId = elementor.config.document.id || null;
            }
        } catch (e) { /* ignore */ }

        var payload = {
            response_format: options.responseFormat || 'text',
            post_id: postId || undefined,
            options: options.requestOptions || {}
        };

        if (options.templateId && options.variables) {
            payload.template_id = options.templateId;
            payload.variables = options.variables;
            payload.generation_mode = options.generationMode || 'rewrite';
            payload.use_registry = true;
        } else {
            payload.template_id = options.templateId || 'custom';
            payload.system_prompt = systemPrompt;
            payload.user_prompt = userPrompt;
        }

        return $.ajax({
            url: config.restUrl + 'ai/execute',
            method: 'POST',
            headers: {
                'X-WP-Nonce': config.nonce,
                'Content-Type': 'application/json'
            },
            data: JSON.stringify(payload),
            contentType: 'application/json'
        });
    }

    function digispotIsNoOp(current, suggestion) {
        var a = String(current || '').replace(/\s+/g, ' ').trim().toLowerCase();
        var b = String(suggestion || '').replace(/\s+/g, ' ').trim().toLowerCase();
        if (!a || a === '(none)' || !b) {
            return false;
        }
        return a === b;
    }

    var DigispotAIInlineControls = {

        init: function() {
            this.bindEvents();
        },

        /**
         * Bind control events
         */
        bindEvents: function() {
            var self = this;

            // Listen for custom button events from Elementor controls
            elementor.channels.editor.on('digispot:ai:rewrite-heading', function(controlView) {
                self.handleRewriteHeading(controlView);
            });

            elementor.channels.editor.on('digispot:ai:rephrase', function(controlView) {
                self.handleRephrase(controlView);
            });

            elementor.channels.editor.on('digispot:ai:expand', function(controlView) {
                self.handleExpandContent(controlView);
            });

            elementor.channels.editor.on('digispot:ai:summarize', function(controlView) {
                self.handleSummarizeContent(controlView);
            });

            elementor.channels.editor.on('digispot:ai:generate-alt', function(controlView) {
                self.handleGenerateAltText(controlView);
            });

            elementor.channels.editor.on('digispot:ai:optimize-cta', function(controlView) {
                self.handleOptimizeCTA(controlView);
            });
        },

        /**
         * Handle rewrite heading
         */
        handleRewriteHeading: function(controlView) {
            var element = controlView.container;
            var settings = element.settings;

            var currentHeading = settings.get('title');
            var style = settings.get('digispot_ai_heading_style') || 'professional';
            var variations = settings.get('digispot_ai_heading_variations') || 5;

            if (!currentHeading) {
                this.showNotice('Please enter a heading first', 'warning');
                return;
            }

            this.showLoadingOverlay('Generating heading variations...');

            digispotExecuteAI(
                digispotAIInline,
                'You are an SEO copywriter. Return only valid JSON with a suggestions array of strings.',
                'Generate ' + variations + ' unique heading variations in a ' + style + ' style for: "' + currentHeading + '". Return JSON: {"suggestions":["heading1","heading2"]}',
                { responseFormat: 'json' }
            ).done(function(response) {
                    if (response.success) {
                        var suggestions = response.data && response.data.suggestions ? response.data.suggestions : [];
                        if (!Array.isArray(suggestions)) {
                            suggestions = typeof response.data === 'string' ? [response.data] : [];
                        }
                        DigispotAIInlineControls.showSuggestionsDialog(
                            'Choose Your Heading',
                            suggestions,
                            function(selected) {
                                settings.set('title', selected);
                            }
                        );
                    } else {
                        DigispotAIInlineControls.showNotice('Error: ' + (response.error || 'Unknown error'), 'error');
                    }
                }).fail(function(xhr) {
                    var error = xhr.responseJSON && xhr.responseJSON.error ? xhr.responseJSON.error : 'Unknown error';
                    DigispotAIInlineControls.showNotice('Failed to generate headings: ' + error, 'error');
                }).always(function() {
                    DigispotAIInlineControls.hideLoadingOverlay();
                });
        },

        /**
         * Handle rephrase text
         */
        handleRephrase: function(controlView) {
            var element = controlView.container;
            var settings = element.settings;

            var currentText = settings.get('editor');
            var style = settings.get('digispot_ai_text_style') || 'professional';
            var tone = settings.get('digispot_ai_text_tone') || 'neutral';

            if (!currentText) {
                this.showNotice('Please enter some text first', 'warning');
                return;
            }

            this.showLoadingOverlay('Rephrasing text with AI...');

            digispotExecuteAI(
                digispotAIInline,
                '',
                '',
                {
                    templateId: 'content-rephrase',
                    generationMode: 'rewrite',
                    variables: {
                        currentValue: currentText,
                        tone: tone || 'professional',
                        focusKeyword: '(not set)',
                        userInstruction: 'Rephrase in a ' + style + ' style with a ' + tone + ' tone. Preserve meaning and facts.'
                    }
                }
            ).done(function(response) {
                    if (response.success) {
                        var rephrased = typeof response.data === 'string' ? response.data : (response.data && response.data.rephrased ? response.data.rephrased : '');
                        if (digispotIsNoOp(currentText, rephrased)) {
                            DigispotAIInlineControls.showNotice('AI returned the same text — try a different style or edit manually.', 'warning');
                            return;
                        }
                        DigispotAIInlineControls.showPreviewDialog(
                            'Original Text',
                            'Rephrased Text',
                            currentText,
                            rephrased,
                            function() {
                                settings.set('editor', rephrased);
                            }
                        );
                    } else {
                        DigispotAIInlineControls.showNotice('Error: ' + (response.error || 'Unknown error'), 'error');
                    }
                }).fail(function(xhr) {
                    var error = xhr.responseJSON && xhr.responseJSON.error ? xhr.responseJSON.error : 'Unknown error';
                    DigispotAIInlineControls.showNotice('Failed to rephrase text: ' + error, 'error');
                }).always(function() {
                    DigispotAIInlineControls.hideLoadingOverlay();
                });
        },

        /**
         * Handle expand content
         */
        handleExpandContent: function(controlView) {
            var element = controlView.container;
            var settings = element.settings;

            var currentText = settings.get('editor');
            var style = settings.get('digispot_ai_text_style') || 'professional';

            if (!currentText) {
                this.showNotice('Please enter some text first', 'warning');
                return;
            }

            this.showLoadingOverlay('Expanding content...');

            digispotExecuteAI(
                digispotAIInline,
                '',
                '',
                {
                    templateId: 'content-expand',
                    generationMode: 'rewrite',
                    variables: {
                        currentValue: currentText,
                        tone: style || 'professional',
                        focusKeyword: '(not set)',
                        targetLength: '300',
                        userInstruction: 'Expand this text in a ' + style + ' style with useful detail. Preserve facts.'
                    }
                }
            ).done(function(response) {
                    if (response.success) {
                        var expanded = typeof response.data === 'string' ? response.data : (response.data && response.data.expanded ? response.data.expanded : '');
                        if (digispotIsNoOp(currentText, expanded)) {
                            DigispotAIInlineControls.showNotice('AI returned the same text — try again or expand manually.', 'warning');
                            return;
                        }
                        DigispotAIInlineControls.showPreviewDialog(
                            'Original Text',
                            'Expanded Text',
                            currentText,
                            expanded,
                            function() {
                                settings.set('editor', expanded);
                            }
                        );
                    } else {
                        DigispotAIInlineControls.showNotice('Error: ' + (response.error || 'Unknown error'), 'error');
                    }
                }).fail(function(xhr) {
                    var error = xhr.responseJSON && xhr.responseJSON.error ? xhr.responseJSON.error : 'Unknown error';
                    DigispotAIInlineControls.showNotice('Failed to expand content: ' + error, 'error');
                }).always(function() {
                    DigispotAIInlineControls.hideLoadingOverlay();
                });
        },

        /**
         * Handle summarize content
         */
        handleSummarizeContent: function(controlView) {
            var element = controlView.container;
            var settings = element.settings;

            var currentText = settings.get('editor');

            if (!currentText) {
                this.showNotice('Please enter some text first', 'warning');
                return;
            }

            this.showLoadingOverlay('Summarizing content...');

            digispotExecuteAI(
                digispotAIInline,
                'You are a professional editor. Summarize the text concisely. Return only the summary.',
                'Summarize this text:\n\n' + currentText
            ).done(function(response) {
                    if (response.success) {
                        var summary = typeof response.data === 'string' ? response.data : (response.data && response.data.summary ? response.data.summary : '');
                        DigispotAIInlineControls.showPreviewDialog(
                            'Original Text',
                            'Summary',
                            currentText,
                            summary,
                            function() {
                                settings.set('editor', summary);
                            }
                        );
                    } else {
                        DigispotAIInlineControls.showNotice('Error: ' + (response.error || 'Unknown error'), 'error');
                    }
                }).fail(function(xhr) {
                    var error = xhr.responseJSON && xhr.responseJSON.error ? xhr.responseJSON.error : 'Unknown error';
                    DigispotAIInlineControls.showNotice('Failed to summarize content: ' + error, 'error');
                }).always(function() {
                    DigispotAIInlineControls.hideLoadingOverlay();
                });
        },

        /**
         * Handle generate alt text
         */
        handleGenerateAltText: function(controlView) {
            var element = controlView.container;
            var settings = element.settings;

            var image = settings.get('image');
            var context = settings.get('digispot_ai_alt_context') || '';

            if (!image || !image.url) {
                this.showNotice('Please select an image first', 'warning');
                return;
            }

            this.showLoadingOverlay('Suggesting alt from filename & page context...');

            var filename = '';
            try {
                filename = (image.url || '').split('/').pop() || '';
                filename = decodeURIComponent(filename.split('?')[0]);
            } catch (e2) {
                filename = image.url || '';
            }
            var pageTitle = '';
            try {
                pageTitle = (elementor.config && elementor.config.document && elementor.config.document.settings && elementor.config.document.settings.settings && elementor.config.document.settings.settings.post_title) || document.title || '';
            } catch (e3) {
                pageTitle = document.title || '';
            }
            var currentAlt = (image.alt || '').trim();

            digispotExecuteAI(
                digispotAIInline,
                '',
                '',
                {
                    templateId: 'alt-text',
                    generationMode: currentAlt ? 'rewrite' : 'create',
                    variables: {
                        filename: filename,
                        pageTitle: pageTitle,
                        title: pageTitle,
                        focusKeyword: '(not set)',
                        imageContext: context || '',
                        nearbyHeading: context || '',
                        currentValue: currentAlt || '(none)',
                        userInstruction: context ? ('Use this page context: ' + context) : ''
                    }
                }
            ).done(function(response) {
                    if (response.success) {
                        var altText = typeof response.data === 'string' ? response.data : (response.data && response.data.alt_text ? response.data.alt_text : '');
                        if (digispotIsNoOp(currentAlt, altText)) {
                            DigispotAIInlineControls.showNotice('AI returned the same alt text — edit manually or add more context.', 'warning');
                            return;
                        }

                        DigispotAIInlineControls.showPreviewDialog(
                            'Current Alt Text',
                            'Suggested Alt Text',
                            currentAlt || '(none)',
                            altText,
                            function() {
                                var imageData = settings.get('image');
                                imageData.alt = altText;
                                settings.set('image', imageData);
                            }
                        );
                    } else {
                        DigispotAIInlineControls.showNotice('Error: ' + (response.error || 'Unknown error'), 'error');
                    }
                }).fail(function(xhr) {
                    var error = xhr.responseJSON && xhr.responseJSON.error ? xhr.responseJSON.error : 'Unknown error';
                    DigispotAIInlineControls.showNotice('Failed to generate alt text: ' + error, 'error');
                }).always(function() {
                    DigispotAIInlineControls.hideLoadingOverlay();
                });
        },

        /**
         * Handle optimize CTA
         */
        handleOptimizeCTA: function(controlView) {
            var element = controlView.container;
            var settings = element.settings;

            var currentText = settings.get('text');
            var goal = settings.get('digispot_ai_cta_goal') || 'generic';

            if (!currentText) {
                this.showNotice('Please enter button text first', 'warning');
                return;
            }

            this.showLoadingOverlay('Optimizing CTA...');

            digispotExecuteAI(
                digispotAIInline,
                'You are a conversion copywriter. Return only valid JSON with a suggestions array of button text strings.',
                'Generate 5 optimized call-to-action button texts for goal "' + goal + '" based on: "' + currentText + '". Return JSON: {"suggestions":["CTA1","CTA2"]}',
                { responseFormat: 'json' }
            ).done(function(response) {
                    if (response.success) {
                        var suggestions = response.data && response.data.suggestions ? response.data.suggestions : [];
                        if (!Array.isArray(suggestions)) {
                            suggestions = typeof response.data === 'string' ? [response.data] : [];
                        }
                        DigispotAIInlineControls.showSuggestionsDialog(
                            'Choose Optimized CTA',
                            suggestions,
                            function(selected) {
                                settings.set('text', selected);
                            }
                        );
                    } else {
                        DigispotAIInlineControls.showNotice('Error: ' + (response.error || 'Unknown error'), 'error');
                    }
                }).fail(function(xhr) {
                    var error = xhr.responseJSON && xhr.responseJSON.error ? xhr.responseJSON.error : 'Unknown error';
                    DigispotAIInlineControls.showNotice('Failed to optimize CTA: ' + error, 'error');
                }).always(function() {
                    DigispotAIInlineControls.hideLoadingOverlay();
                });
        },

        /**
         * Show loading overlay
         */
        showLoadingOverlay: function(message) {
            var overlay = `
                <div id="digispot-ai-inline-loading">
                    <div class="digispot-ai-spinner"></div>
                    <p>${message}</p>
                </div>
            `;
            $('body').append(overlay);
        },

        /**
         * Hide loading overlay
         */
        hideLoadingOverlay: function() {
            $('#digispot-ai-inline-loading').remove();
        },

        /**
         * Show notice
         */
        showNotice: function(message, type) {
            elementor.notifications.showToast({
                message: message,
                type: type || 'info'
            });
        },

        /**
         * Show preview dialog
         */
        showPreviewDialog: function(label1, label2, original, generated, onAccept) {
            var dialog = `
                <div id="digispot-ai-inline-preview" class="dialog-widget dialog-lightbox-widget">
                    <div class="dialog-widget-content dialog-lightbox-content">
                        <div class="dialog-header dialog-lightbox-header">
                            <div class="dialog-header-title">Preview AI Generated Content</div>
                            <button class="dialog-close-button dialog-lightbox-close-button">
                                <i class="eicon-close"></i>
                            </button>
                        </div>
                        <div class="dialog-message dialog-lightbox-message">
                            <div class="digispot-ai-inline-preview-section">
                                <h4>${label1}:</h4>
                                <div class="digispot-ai-inline-preview-content">${original}</div>
                            </div>
                            <div class="digispot-ai-inline-preview-section digispot-ai-inline-preview-generated">
                                <h4>✨ ${label2}:</h4>
                                <div class="digispot-ai-inline-preview-content">${generated}</div>
                            </div>
                        </div>
                        <div class="dialog-buttons-wrapper dialog-lightbox-buttons-wrapper">
                            <button class="dialog-button dialog-cancel elementor-button">Cancel</button>
                            <button class="dialog-button dialog-ok elementor-button elementor-button-success">Apply</button>
                        </div>
                    </div>
                </div>
            `;

            $('body').append(dialog);

            // Bind buttons
            $('#digispot-ai-inline-preview .dialog-ok').on('click', function() {
                onAccept();
                $('#digispot-ai-inline-preview').remove();
            });

            $('#digispot-ai-inline-preview .dialog-cancel, #digispot-ai-inline-preview .dialog-close-button').on('click', function() {
                $('#digispot-ai-inline-preview').remove();
            });
        },

        /**
         * Show suggestions dialog
         */
        showSuggestionsDialog: function(title, suggestions, onSelect) {
            var suggestionsHtml = suggestions.map(function(suggestion, index) {
                return `<li data-index="${index}">${suggestion}</li>`;
            }).join('');

            var dialog = `
                <div id="digispot-ai-inline-suggestions" class="dialog-widget dialog-lightbox-widget">
                    <div class="dialog-widget-content dialog-lightbox-content">
                        <div class="dialog-header dialog-lightbox-header">
                            <div class="dialog-header-title">${title}</div>
                            <button class="dialog-close-button dialog-lightbox-close-button">
                                <i class="eicon-close"></i>
                            </button>
                        </div>
                        <div class="dialog-message dialog-lightbox-message">
                            <p style="margin-bottom: 16px; color: var(--ds-color-text-muted);">Click on any suggestion to apply it:</p>
                            <ul class="digispot-ai-inline-suggestions-list">
                                ${suggestionsHtml}
                            </ul>
                        </div>
                        <div class="dialog-buttons-wrapper dialog-lightbox-buttons-wrapper">
                            <button class="dialog-button dialog-cancel elementor-button">Cancel</button>
                        </div>
                    </div>
                </div>
            `;

            $('body').append(dialog);

            // Bind suggestion click
            $('.digispot-ai-inline-suggestions-list li').on('click', function() {
                var selected = $(this).text();
                onSelect(selected);
                $('#digispot-ai-inline-suggestions').remove();
            });

            // Bind close/cancel
            $('#digispot-ai-inline-suggestions .dialog-close-button, #digispot-ai-inline-suggestions .dialog-cancel').on('click', function() {
                $('#digispot-ai-inline-suggestions').remove();
            });
        }
    };

    // Initialize when Elementor editor is ready
    $(window).on('elementor:init', function() {
        DigispotAIInlineControls.init();
    });

})(jQuery);
