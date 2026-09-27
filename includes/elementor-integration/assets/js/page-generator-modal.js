/**
 * DigiSpot AI Page Generator Modal
 *
 * Full-screen modal for AI-powered page generation in Elementor
 * Similar to Elementor's template library but for AI generation
 */

(function($) {
    'use strict';

    var DigispotPageGeneratorModal = {

        isOpen: false,
        currentStep: 1,
        totalSteps: 3,
        generationData: {},

        /**
         * Initialize modal
         */
        init: function() {
            this.bindEvents();
        },

        /**
         * Bind events
         */
        bindEvents: function() {
            var self = this;

            // Listen for modal open event
            window.addEventListener('digispot-ai-open-page-generator', function() {
                self.open();
            });

            // Modal interactions (delegated)
            $(document).on('click', '#digispot-ai-page-modal-close', function() {
                self.close();
            });

            $(document).on('click', '#digispot-ai-page-modal-next', function() {
                self.nextStep();
            });

            $(document).on('click', '#digispot-ai-page-modal-back', function() {
                self.previousStep();
            });

            $(document).on('click', '#digispot-ai-page-modal-generate', function() {
                self.generatePage();
            });

            // ESC key to close
            $(document).on('keyup', function(e) {
                if (e.key === 'Escape' && self.isOpen) {
                    self.close();
                }
            });
        },

        /**
         * Open modal
         */
        open: function() {
            if (this.isOpen) return;

            this.isOpen = true;
            this.currentStep = 1;
            this.generationData = {};

            var modalHtml = this.getModalHTML();
            $('body').append(modalHtml);

            // Animate in
            setTimeout(function() {
                $('#digispot-ai-page-generator-modal').addClass('active');
            }, 10);

            this.renderStep();
        },

        /**
         * Close modal
         */
        close: function() {
            if (!this.isOpen) return;

            var self = this;
            $('#digispot-ai-page-generator-modal').removeClass('active');

            setTimeout(function() {
                $('#digispot-ai-page-generator-modal').remove();
                self.isOpen = false;
            }, 300);
        },

        /**
         * Get modal HTML structure
         */
        getModalHTML: function() {
            return `
                <div id="digispot-ai-page-generator-modal" class="digispot-ai-modal">
                    <div class="digispot-ai-modal-overlay"></div>
                    <div class="digispot-ai-modal-content">
                        <div class="digispot-ai-modal-header">
                            <div class="digispot-ai-modal-title">
                                <i class="eicon-magic-wand"></i>
                                <span>AI Page Generator</span>
                            </div>
                            <button id="digispot-ai-page-modal-close" class="digispot-ai-modal-close">
                                <i class="eicon-close"></i>
                            </button>
                        </div>

                        <div class="digispot-ai-modal-progress">
                            <div class="digispot-ai-progress-bar">
                                <div class="digispot-ai-progress-fill" style="width: 33%;"></div>
                            </div>
                            <div class="digispot-ai-progress-steps">
                                <div class="digispot-ai-progress-step active" data-step="1">
                                    <span class="step-number">1</span>
                                    <span class="step-label">Page Type</span>
                                </div>
                                <div class="digispot-ai-progress-step" data-step="2">
                                    <span class="step-number">2</span>
                                    <span class="step-label">Description</span>
                                </div>
                                <div class="digispot-ai-progress-step" data-step="3">
                                    <span class="step-number">3</span>
                                    <span class="step-label">Options</span>
                                </div>
                            </div>
                        </div>

                        <div class="digispot-ai-modal-body">
                            <div id="digispot-ai-modal-step-content"></div>
                        </div>

                        <div class="digispot-ai-modal-footer">
                            <button id="digispot-ai-page-modal-back" class="elementor-button" style="display: none;">
                                <i class="eicon-arrow-left"></i> Back
                            </button>
                            <button id="digispot-ai-page-modal-next" class="elementor-button elementor-button-success">
                                Next <i class="eicon-arrow-right"></i>
                            </button>
                            <button id="digispot-ai-page-modal-generate" class="elementor-button elementor-button-success" style="display: none;">
                                <i class="eicon-magic-wand"></i> Generate Page
                            </button>
                        </div>
                    </div>
                </div>
            `;
        },

        /**
         * Render current step
         */
        renderStep: function() {
            var content = '';

            switch(this.currentStep) {
                case 1:
                    content = this.getStep1HTML();
                    break;
                case 2:
                    content = this.getStep2HTML();
                    break;
                case 3:
                    content = this.getStep3HTML();
                    break;
            }

            $('#digispot-ai-modal-step-content').html(content);
            this.updateProgress();
            this.updateButtons();
        },

        /**
         * Step 1: Page Type Selection
         */
        getStep1HTML: function() {
            var selectedType = this.generationData.page_type || 'homepage';

            return `
                <div class="digispot-ai-step-content">
                    <h2>What type of page do you want to create?</h2>
                    <p class="step-description">Choose a page type that best fits your needs. The AI will tailor the content and structure accordingly.</p>

                    <div class="digispot-ai-page-types">
                        <div class="digispot-ai-page-type ${selectedType === 'homepage' ? 'selected' : ''}" data-type="homepage">
                            <div class="page-type-icon"><i class="eicon-home-heart"></i></div>
                            <h3>Homepage</h3>
                            <p>Hero section, features, testimonials, CTA</p>
                        </div>

                        <div class="digispot-ai-page-type ${selectedType === 'service_page' ? 'selected' : ''}" data-type="service_page">
                            <div class="page-type-icon"><i class="eicon-tools"></i></div>
                            <h3>Service Page</h3>
                            <p>Service details, benefits, pricing, booking</p>
                        </div>

                        <div class="digispot-ai-page-type ${selectedType === 'about_page' ? 'selected' : ''}" data-type="about_page">
                            <div class="page-type-icon"><i class="eicon-info-circle"></i></div>
                            <h3>About Page</h3>
                            <p>Company story, team, mission, values</p>
                        </div>

                        <div class="digispot-ai-page-type ${selectedType === 'contact_page' ? 'selected' : ''}" data-type="contact_page">
                            <div class="page-type-icon"><i class="eicon-mail"></i></div>
                            <h3>Contact Page</h3>
                            <p>Contact form, location, business hours</p>
                        </div>

                        <div class="digispot-ai-page-type ${selectedType === 'landing_page' ? 'selected' : ''}" data-type="landing_page">
                            <div class="page-type-icon"><i class="eicon-document-file"></i></div>
                            <h3>Landing Page</h3>
                            <p>Focused conversion page with single CTA</p>
                        </div>

                        <div class="digispot-ai-page-type ${selectedType === 'blog_post' ? 'selected' : ''}" data-type="blog_post">
                            <div class="page-type-icon"><i class="eicon-post-content"></i></div>
                            <h3>Blog Post</h3>
                            <p>Article layout with sidebar and comments</p>
                        </div>
                    </div>
                </div>
            `;
        },

        /**
         * Step 2: Description
         */
        getStep2HTML: function() {
            var description = this.generationData.description || '';
            var businessName = this.generationData.business_name || '';
            var industry = this.generationData.industry || '';

            return `
                <div class="digispot-ai-step-content">
                    <h2>Describe your page</h2>
                    <p class="step-description">Tell the AI what your page should be about. Be specific for better results.</p>

                    <div class="digispot-ai-form-group">
                        <label for="digispot-ai-business-name">Business Name</label>
                        <input
                            type="text"
                            id="digispot-ai-business-name"
                            class="digispot-ai-input"
                            placeholder="e.g., Acme Digital Marketing"
                            value="${businessName}"
                        >
                    </div>

                    <div class="digispot-ai-form-group">
                        <label for="digispot-ai-industry">Industry</label>
                        <select id="digispot-ai-industry" class="digispot-ai-input">
                            <option value="">Select industry...</option>
                            <option value="technology" ${industry === 'technology' ? 'selected' : ''}>Technology</option>
                            <option value="healthcare" ${industry === 'healthcare' ? 'selected' : ''}>Healthcare</option>
                            <option value="finance" ${industry === 'finance' ? 'selected' : ''}>Finance</option>
                            <option value="education" ${industry === 'education' ? 'selected' : ''}>Education</option>
                            <option value="ecommerce" ${industry === 'ecommerce' ? 'selected' : ''}>E-commerce</option>
                            <option value="real-estate" ${industry === 'real-estate' ? 'selected' : ''}>Real Estate</option>
                            <option value="hospitality" ${industry === 'hospitality' ? 'selected' : ''}>Hospitality</option>
                            <option value="professional-services" ${industry === 'professional-services' ? 'selected' : ''}>Professional Services</option>
                            <option value="other" ${industry === 'other' ? 'selected' : ''}>Other</option>
                        </select>
                    </div>

                    <div class="digispot-ai-form-group">
                        <label for="digispot-ai-description">Page Description</label>
                        <textarea
                            id="digispot-ai-description"
                            class="digispot-ai-textarea"
                            rows="6"
                            placeholder="Describe what you want on this page. Include key features, target audience, and any specific content you want included.\n\nExample: Create a homepage for a digital marketing agency targeting small businesses. Include a hero section highlighting our expertise in SEO and social media marketing, a services section with 4 key offerings, client testimonials, and a contact form."
                        >${description}</textarea>
                        <span class="digispot-ai-char-count">
                            <span id="digispot-ai-char-count">${description.length}</span> / 500 characters
                        </span>
                    </div>

                    <div class="digispot-ai-tips">
                        <div class="digispot-ai-tip">
                            <i class="eicon-lightbulb"></i>
                            <span><strong>Tip:</strong> The more specific you are, the better the AI can tailor the content to your needs.</span>
                        </div>
                    </div>
                </div>
            `;
        },

        /**
         * Step 3: Options
         */
        getStep3HTML: function() {
            var options = this.generationData.options || {};

            return `
                <div class="digispot-ai-step-content">
                    <h2>Customize generation options</h2>
                    <p class="step-description">Fine-tune how the AI generates your page.</p>

                    <div class="digispot-ai-options-grid">
                        <div class="digispot-ai-option-card">
                            <div class="option-header">
                                <i class="eicon-text-field"></i>
                                <h3>Content Length</h3>
                            </div>
                            <select id="digispot-ai-content-length" class="digispot-ai-input">
                                <option value="concise" ${options.content_length === 'concise' ? 'selected' : ''}>Concise</option>
                                <option value="balanced" ${!options.content_length || options.content_length === 'balanced' ? 'selected' : ''}>Balanced</option>
                                <option value="detailed" ${options.content_length === 'detailed' ? 'selected' : ''}>Detailed</option>
                            </select>
                            <p class="option-description">Controls how much text is generated per section.</p>
                        </div>

                        <div class="digispot-ai-option-card">
                            <div class="option-header">
                                <i class="eicon-typography"></i>
                                <h3>Writing Tone</h3>
                            </div>
                            <select id="digispot-ai-tone" class="digispot-ai-input">
                                <option value="professional" ${!options.tone || options.tone === 'professional' ? 'selected' : ''}>Professional</option>
                                <option value="friendly" ${options.tone === 'friendly' ? 'selected' : ''}>Friendly</option>
                                <option value="casual" ${options.tone === 'casual' ? 'selected' : ''}>Casual</option>
                                <option value="formal" ${options.tone === 'formal' ? 'selected' : ''}>Formal</option>
                                <option value="playful" ${options.tone === 'playful' ? 'selected' : ''}>Playful</option>
                            </select>
                            <p class="option-description">The writing style and voice for the content.</p>
                        </div>

                        <div class="digispot-ai-option-card">
                            <div class="option-header">
                                <i class="eicon-image"></i>
                                <h3>Images</h3>
                            </div>
                            <label class="digispot-ai-checkbox">
                                <input type="checkbox" id="digispot-ai-include-images" ${options.include_images !== false ? 'checked' : ''}>
                                <span>Include placeholder images</span>
                            </label>
                            <p class="option-description">Add image placeholders that you can replace later.</p>
                        </div>

                        <div class="digispot-ai-option-card">
                            <div class="option-header">
                                <i class="eicon-search"></i>
                                <h3>SEO</h3>
                            </div>
                            <label class="digispot-ai-checkbox">
                                <input type="checkbox" id="digispot-ai-seo-optimize" ${options.seo_optimize !== false ? 'checked' : ''}>
                                <span>Optimize for SEO</span>
                            </label>
                            <p class="option-description">Generate SEO-friendly titles, headings, and meta tags.</p>
                        </div>

                        <div class="digispot-ai-option-card">
                            <div class="option-header">
                                <i class="eicon-device-responsive"></i>
                                <h3>Responsive</h3>
                            </div>
                            <label class="digispot-ai-checkbox">
                                <input type="checkbox" id="digispot-ai-mobile-optimize" ${options.mobile_optimize !== false ? 'checked' : ''}>
                                <span>Optimize for mobile</span>
                            </label>
                            <p class="option-description">Ensure layouts work well on all screen sizes.</p>
                        </div>

                        <div class="digispot-ai-option-card">
                            <div class="option-header">
                                <i class="eicon-frame-expand"></i>
                                <h3>Animations</h3>
                            </div>
                            <label class="digispot-ai-checkbox">
                                <input type="checkbox" id="digispot-ai-include-animations" ${options.include_animations ? 'checked' : ''}>
                                <span>Add entrance animations</span>
                            </label>
                            <p class="option-description">Subtle animations when elements appear.</p>
                        </div>
                    </div>

                    <div class="digispot-ai-summary">
                        <h3><i class="eicon-info-circle"></i> Summary</h3>
                        <div id="digispot-ai-generation-summary"></div>
                    </div>
                </div>
            `;
        },

        /**
         * Update progress bar and steps
         */
        updateProgress: function() {
            var progress = (this.currentStep / this.totalSteps) * 100;
            $('.digispot-ai-progress-fill').css('width', progress + '%');

            $('.digispot-ai-progress-step').removeClass('active completed');
            $('.digispot-ai-progress-step').each(function() {
                var stepNum = parseInt($(this).data('step'));
                if (stepNum < DigispotPageGeneratorModal.currentStep) {
                    $(this).addClass('completed');
                } else if (stepNum === DigispotPageGeneratorModal.currentStep) {
                    $(this).addClass('active');
                }
            });
        },

        /**
         * Update button visibility
         */
        updateButtons: function() {
            if (this.currentStep === 1) {
                $('#digispot-ai-page-modal-back').hide();
                $('#digispot-ai-page-modal-next').show();
                $('#digispot-ai-page-modal-generate').hide();
            } else if (this.currentStep === this.totalSteps) {
                $('#digispot-ai-page-modal-back').show();
                $('#digispot-ai-page-modal-next').hide();
                $('#digispot-ai-page-modal-generate').show();
                this.updateSummary();
            } else {
                $('#digispot-ai-page-modal-back').show();
                $('#digispot-ai-page-modal-next').show();
                $('#digispot-ai-page-modal-generate').hide();
            }

            // Bind page type selection
            var self = this;
            $('.digispot-ai-page-type').off('click').on('click', function() {
                $('.digispot-ai-page-type').removeClass('selected');
                $(this).addClass('selected');
                self.generationData.page_type = $(this).data('type');
            });

            // Bind character count
            $('#digispot-ai-description').off('input').on('input', function() {
                var length = $(this).val().length;
                $('#digispot-ai-char-count').text(length);
            });
        },

        /**
         * Next step
         */
        nextStep: function() {
            if (!this.validateStep()) {
                return;
            }

            this.captureStepData();

            if (this.currentStep < this.totalSteps) {
                this.currentStep++;
                this.renderStep();
            }
        },

        /**
         * Previous step
         */
        previousStep: function() {
            if (this.currentStep > 1) {
                this.currentStep--;
                this.renderStep();
            }
        },

        /**
         * Validate current step
         */
        validateStep: function() {
            if (this.currentStep === 1) {
                if (!$('.digispot-ai-page-type.selected').length) {
                    elementor.notifications.showToast({
                        message: 'Please select a page type',
                        type: 'warning'
                    });
                    return false;
                }
            }

            if (this.currentStep === 2) {
                var description = $('#digispot-ai-description').val().trim();
                if (!description || description.length < 20) {
                    elementor.notifications.showToast({
                        message: 'Please provide a more detailed description (at least 20 characters)',
                        type: 'warning'
                    });
                    return false;
                }
            }

            return true;
        },

        /**
         * Capture step data
         */
        captureStepData: function() {
            if (this.currentStep === 1) {
                this.generationData.page_type = $('.digispot-ai-page-type.selected').data('type');
            }

            if (this.currentStep === 2) {
                this.generationData.business_name = $('#digispot-ai-business-name').val().trim();
                this.generationData.industry = $('#digispot-ai-industry').val();
                this.generationData.description = $('#digispot-ai-description').val().trim();
            }

            if (this.currentStep === 3) {
                this.generationData.options = {
                    content_length: $('#digispot-ai-content-length').val(),
                    tone: $('#digispot-ai-tone').val(),
                    include_images: $('#digispot-ai-include-images').is(':checked'),
                    seo_optimize: $('#digispot-ai-seo-optimize').is(':checked'),
                    mobile_optimize: $('#digispot-ai-mobile-optimize').is(':checked'),
                    include_animations: $('#digispot-ai-include-animations').is(':checked')
                };
            }
        },

        /**
         * Update summary
         */
        updateSummary: function() {
            var pageTypeLabel = $('.digispot-ai-page-type.selected h3').text();
            var summary = `
                <div class="summary-item">
                    <strong>Page Type:</strong> ${pageTypeLabel}
                </div>
                <div class="summary-item">
                    <strong>Business:</strong> ${this.generationData.business_name || 'Not specified'}
                </div>
                <div class="summary-item">
                    <strong>Industry:</strong> ${this.generationData.industry || 'Not specified'}
                </div>
                <div class="summary-item">
                    <strong>Description:</strong> ${this.generationData.description.substring(0, 100)}...
                </div>
            `;
            $('#digispot-ai-generation-summary').html(summary);
        },

        /**
         * Generate page
         */
        generatePage: function() {
            this.captureStepData();

            var self = this;
            var payload = {
                description: this.generationData.description,
                page_type: this.generationData.page_type,
                business_info: {
                    name: this.generationData.business_name,
                    industry: this.generationData.industry
                },
                options: this.generationData.options
            };

            // Show loading state
            $('#digispot-ai-page-modal-generate').prop('disabled', true).html('<i class="eicon-loading eicon-animation-spin"></i> Generating...');

            $.ajax({
                url: elementorCommon.config.urls.rest + 'digispot-ai/v1/elementor/generate',
                method: 'POST',
                headers: {
                    'X-WP-Nonce': elementorCommon.config.nonce
                },
                data: JSON.stringify(payload),
                contentType: 'application/json',
                success: function(response) {
                    if (response.success) {
                        elementor.notifications.showToast({
                            message: 'Page generated successfully! Redirecting to editor...',
                            type: 'success'
                        });

                        // Redirect to edit page
                        setTimeout(function() {
                            window.location.href = response.edit_url;
                        }, 1500);
                    } else {
                        self.showError('Generation failed: ' + response.message);
                    }
                },
                error: function(xhr) {
                    var error = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Unknown error';
                    self.showError('Failed to generate page: ' + error);
                },
                complete: function() {
                    $('#digispot-ai-page-modal-generate').prop('disabled', false).html('<i class="eicon-magic-wand"></i> Generate Page');
                }
            });
        },

        /**
         * Show error
         */
        showError: function(message) {
            elementor.notifications.showToast({
                message: message,
                type: 'error'
            });
        }
    };

    // Initialize when Elementor editor is ready
    $(window).on('elementor:init', function() {
        DigispotPageGeneratorModal.init();
    });

})(jQuery);
