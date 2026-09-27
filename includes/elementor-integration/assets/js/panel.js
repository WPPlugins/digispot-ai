/**
 * DigiSpot AI Panel - Elementor Integration
 *
 * Adds AI panel to Elementor editor (like Rank Math SEO panel)
 */

(function($) {
    'use strict';

    /**
     * Call the unified /ai/execute REST endpoint.
     */
    function digispotExecuteAI(config, systemPrompt, userPrompt, options) {
        options = options || {};
        return $.ajax({
            url: config.restUrl + 'ai/execute',
            method: 'POST',
            headers: {
                'X-WP-Nonce': config.nonce,
                'Content-Type': 'application/json'
            },
            data: JSON.stringify({
                template_id: options.templateId || 'custom',
                system_prompt: systemPrompt,
                user_prompt: userPrompt,
                response_format: options.responseFormat || 'text',
                options: options.requestOptions || {}
            }),
            contentType: 'application/json'
        });
    }

    var DigispotAIPanel = {

        currentElement: null,

        init: function() {
            this.addPanelTab();
            this.bindEvents();
            this.listenForPageGenerator();
        },

        /**
         * Add DigiSpot AI tab to Elementor panel
         */
        addPanelTab: function() {
            var self = this;

            elementor.on('preview:loaded', function() {
                // Add panel tab using Elementor's API
                elementor.modules.layouts.panel.pages.menu.Menu.addItem({
                    name: 'digispot-ai',
                    icon: 'eicon-magic-wand',
                    title: 'DigiSpot AI',
                    type: 'page',
                    callback: function() {
                        self.showPanel();
                    }
                }, 'more'); // Add after 'more' section
            });
        },

        /**
         * Show DigiSpot AI panel
         */
        showPanel: function() {
            var template = $('#tmpl-digispot-ai-panel').html();
            var compiled = _.template(template);

            $('#elementor-panel').html(compiled());
            this.updateContext();
        },

        /**
         * Bind event listeners
         */
        bindEvents: function() {
            var self = this;

            // AI action triggers
            $(document).on('click', '.digispot-ai-trigger', function(e) {
                e.preventDefault();
                var action = $(this).data('action');
                self.executeAction(action);
            });

            // Update context when selection changes
            elementor.channels.editor.on('change', function() {
                self.updateContext();
            });

            // Update context when selection changes
            elementor.channels.data.on('element:after:add', function() {
                self.updateContext();
            });
        },

        /**
         * Listen for page generator events
         */
        listenForPageGenerator: function() {
            var self = this;

            window.addEventListener('digispot-ai-open-page-generator', function() {
                self.openPageGeneratorModal();
            });
        },

        /**
         * Update current context display
         */
        updateContext: function() {
            var selectedElement = elementor.getCurrentElement();
            this.currentElement = selectedElement;

            if (!selectedElement) {
                $('#digispot-ai-context-info').html('<p class="no-selection">Select an element to see available AI actions</p>');
                return;
            }

            var widgetType = selectedElement.get('widgetType') || selectedElement.get('elType');
            var widgetLabel = this.getWidgetLabel(widgetType);

            var contextHtml = `
                <p><strong>Selected:</strong> ${widgetLabel}</p>
                <p><strong>Available Actions:</strong></p>
                <ul id="digispot-ai-available-actions"></ul>
            `;

            $('#digispot-ai-context-info').html(contextHtml);

            // Show relevant actions
            this.showRelevantActions(widgetType);
        },

        /**
         * Get human-readable widget label
         */
        getWidgetLabel: function(widgetType) {
            var labels = {
                'heading': 'Heading',
                'text-editor': 'Text Editor',
                'image': 'Image',
                'button': 'Button',
                'section': 'Section',
                'column': 'Column',
            };

            return labels[widgetType] || widgetType;
        },

        /**
         * Show actions relevant to current widget
         */
        showRelevantActions: function(widgetType) {
            var actions = digispotAIPanel.actions;
            var $list = $('#digispot-ai-available-actions');
            $list.empty();

            var hasActions = false;

            _.each(actions, function(action) {
                // Show if global or matches widget type
                if (action.context === 'global' ||
                    (action.widgetTypes && action.widgetTypes.indexOf(widgetType) !== -1) ||
                    (action.context === widgetType)) {
                    $list.append(`<li><i class="${action.icon}"></i> ${action.label}</li>`);
                    hasActions = true;
                }
            });

            if (!hasActions) {
                $list.append('<li style="color: var(--ds-color-text-muted);">No AI actions available for this element</li>');
            }
        },

        /**
         * Execute AI action
         */
        executeAction: function(actionId) {
            console.log('Executing action:', actionId);

            switch(actionId) {
                case 'generate_page':
                    this.openPageGeneratorModal();
                    break;

                case 'rephrase_text':
                    this.rephraseText();
                    break;

                case 'rewrite_heading':
                    this.rewriteHeading();
                    break;

                case 'optimize_section':
                    this.optimizeSection();
                    break;

                case 'expand_content':
                    this.expandContent();
                    break;

                case 'generate_alt_text':
                    this.generateAltText();
                    break;

                default:
                    alert('Action not yet implemented: ' + actionId);
            }
        },

        /**
         * Open page generator modal
         */
        openPageGeneratorModal: function() {
            alert('Page Generator Modal will open here.\n\nThis will be a full-screen React modal where you describe the page and AI generates it.');
            // TODO: Implement React modal
            // window.dispatchEvent(new CustomEvent('digispot-ai-open-page-generator'));
        },

        /**
         * Rephrase text in widget
         */
        rephraseText: function() {
            var element = this.currentElement;

            if (!element) {
                alert('Please select a text widget first');
                return;
            }

            var currentText = element.getSetting('editor') || element.getSetting('title');

            if (!currentText) {
                alert('No text found in selected widget');
                return;
            }

            // Show loading state
            this.showLoadingOverlay('Rephrasing text with AI...');

            // Call AI action
            digispotExecuteAI(
                digispotAIPanel,
                'You are a professional copywriter. Rephrase the text while preserving meaning. Return only the rephrased text with no quotes or preamble.',
                'Rephrase this text in a professional style:\n\n' + currentText
            ).done(function(response) {
                    if (response.success) {
                        var rephrased = typeof response.data === 'string' ? response.data : (response.data && response.data.rephrased ? response.data.rephrased : '');

                        // Show preview before applying
                        DigispotAIPanel.showPreviewDialog(currentText, rephrased, function() {
                            // Apply if user accepts
                            if (element.getSetting('editor')) {
                                element.setSetting('editor', rephrased);
                            } else if (element.getSetting('title')) {
                                element.setSetting('title', rephrased);
                            }

                            elementor.saver.setFlagEditorChange(true);
                        });
                    } else {
                        alert('Error: ' + (response.error || 'Unknown error'));
                    }
                }).fail(function(xhr) {
                    var error = xhr.responseJSON && xhr.responseJSON.error ? xhr.responseJSON.error : 'Unknown error';
                    alert('Failed to rephrase text: ' + error);
                }).always(function() {
                    DigispotAIPanel.hideLoadingOverlay();
                });
        },

        /**
         * Rewrite heading
         */
        rewriteHeading: function() {
            var element = this.currentElement;

            if (!element || element.get('widgetType') !== 'heading') {
                alert('Please select a heading widget first');
                return;
            }

            var currentHeading = element.getSetting('title');

            this.showLoadingOverlay('Generating heading variations...');

            digispotExecuteAI(
                digispotAIPanel,
                'You are an SEO copywriter. Return only valid JSON with a suggestions array of strings.',
                'Generate 5 unique heading variations for: "' + currentHeading + '". Return JSON: {"suggestions":["heading1","heading2"]}',
                { responseFormat: 'json' }
            ).done(function(response) {
                    if (response.success) {
                        var suggestions = response.data && response.data.suggestions ? response.data.suggestions : [];
                        if (!Array.isArray(suggestions)) {
                            suggestions = typeof response.data === 'string' ? [response.data] : [];
                        }

                        // Show suggestions dialog
                        DigispotAIPanel.showSuggestionsDialog('Choose Your Heading', suggestions, function(selected) {
                            element.setSetting('title', selected);
                            elementor.saver.setFlagEditorChange(true);
                        });
                    } else {
                        alert('Error: ' + (response.error || 'Unknown error'));
                    }
                }).fail(function(xhr) {
                    var error = xhr.responseJSON && xhr.responseJSON.error ? xhr.responseJSON.error : 'Unknown error';
                    alert('Failed to generate headings: ' + error);
                }).always(function() {
                    DigispotAIPanel.hideLoadingOverlay();
                });
        },

        /**
         * Optimize section
         */
        optimizeSection: function() {
            alert('Section optimization will analyze and improve all content in the selected section.');
            // TODO: Implement
        },

        /**
         * Expand content
         */
        expandContent: function() {
            alert('Content expansion will add more details to the selected text.');
            // TODO: Implement
        },

        /**
         * Generate alt text for image
         */
        generateAltText: function() {
            alert('Alt text generation will create SEO-optimized alt text for the selected image.');
            // TODO: Implement
        },

        /**
         * Show loading overlay
         */
        showLoadingOverlay: function(message) {
            var overlay = `
                <div id="digispot-ai-loading-overlay">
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
            $('#digispot-ai-loading-overlay').remove();
        },

        /**
         * Show preview dialog
         */
        showPreviewDialog: function(original, generated, onAccept) {
            var dialog = `
                <div id="digispot-ai-preview-dialog" class="dialog-widget dialog-lightbox-widget">
                    <div class="dialog-widget-content dialog-lightbox-content">
                        <div class="dialog-header dialog-lightbox-header">
                            <div class="dialog-header-title">Preview AI Generated Content</div>
                            <button class="dialog-close-button dialog-lightbox-close-button">
                                <i class="eicon-close"></i>
                            </button>
                        </div>
                        <div class="dialog-message dialog-lightbox-message">
                            <div class="digispot-ai-preview-original">
                                <h4>Original:</h4>
                                <p>${original}</p>
                            </div>
                            <div class="digispot-ai-preview-generated">
                                <h4>✨ AI Generated:</h4>
                                <p>${generated}</p>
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
            $('#digispot-ai-preview-dialog .dialog-ok, #digispot-ai-preview-dialog .dialog-close-button, #digispot-ai-preview-dialog .dialog-cancel').on('click', function() {
                if ($(this).hasClass('dialog-ok')) {
                    onAccept();
                }
                $('#digispot-ai-preview-dialog').remove();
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
                <div id="digispot-ai-suggestions-dialog" class="dialog-widget dialog-lightbox-widget">
                    <div class="dialog-widget-content dialog-lightbox-content">
                        <div class="dialog-header dialog-lightbox-header">
                            <div class="dialog-header-title">${title}</div>
                            <button class="dialog-close-button dialog-lightbox-close-button">
                                <i class="eicon-close"></i>
                            </button>
                        </div>
                        <div class="dialog-message dialog-lightbox-message">
                            <p style="margin-bottom: 16px; color: var(--ds-color-text-muted);">Click on any suggestion to apply it:</p>
                            <ul class="digispot-ai-suggestions-list">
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
            $('.digispot-ai-suggestions-list li').on('click', function() {
                var selected = $(this).text();
                onSelect(selected);
                $('#digispot-ai-suggestions-dialog').remove();
            });

            // Bind close/cancel
            $('#digispot-ai-suggestions-dialog .dialog-close-button, #digispot-ai-suggestions-dialog .dialog-cancel').on('click', function() {
                $('#digispot-ai-suggestions-dialog').remove();
            });
        }
    };

    // Initialize when Elementor editor is ready
    $(window).on('elementor:init', function() {
        DigispotAIPanel.init();
    });

})(jQuery);
