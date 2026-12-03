/**
 * DpemailWP Signup Forms Analytics Admin JavaScript
 */

(function($) {
    'use strict';

    class DpemailFormAnalytics {
        constructor() {
            this.init();
        }

        init() {
            this.bindEvents();
            this.initShortcodeGenerator();
            this.loadAnalyticsData();
        }

        bindEvents() {
            // Copy shortcode to clipboard
            $(document).on('click', '.copy-shortcode-btn, .copy-template-shortcode', this.copyShortcode.bind(this));
            
            // Shortcode generator form changes
            $('#shortcode-generator-form').on('change input', 'input, select', this.updateShortcodeGenerator.bind(this));
            
            // Date range selector for analytics
            $('#analytics-date-range').on('change', this.updateAnalyticsData.bind(this));
            
            // Template use buttons
            $(document).on('click', '.use-template', this.useTemplate.bind(this));
            
            // Export functionality
            $(document).on('click', '#export-form-data', this.exportFormData.bind(this));
        }

        copyShortcode(e) {
            e.preventDefault();
            
            const button = $(e.currentTarget);
            let shortcode;
            
            if (button.hasClass('copy-template-shortcode')) {
                shortcode = button.data('shortcode');
            } else {
                shortcode = $('#generated-shortcode-text').text().trim();
            }
            
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(shortcode).then(() => {
                    this.showCopyFeedback('Shortcode copied to clipboard!');
                }).catch(() => {
                    this.fallbackCopyTextToClipboard(shortcode);
                });
            } else {
                this.fallbackCopyTextToClipboard(shortcode);
            }
        }

        fallbackCopyTextToClipboard(text) {
            const textArea = document.createElement('textarea');
            textArea.value = text;
            textArea.style.position = 'fixed';
            textArea.style.left = '-999999px';
            textArea.style.top = '-999999px';
            document.body.appendChild(textArea);
            textArea.focus();
            textArea.select();
            
            try {
                document.execCommand('copy');
                this.showCopyFeedback('Shortcode copied to clipboard!');
            } catch (err) {
                this.showCopyFeedback('Failed to copy shortcode', 'error');
            }
            
            document.body.removeChild(textArea);
        }

        showCopyFeedback(message, type = 'success') {
            const feedback = $('<div class="copy-feedback">' + message + '</div>');
            $('body').append(feedback);
            
            setTimeout(() => {
                feedback.addClass('show');
            }, 100);
            
            setTimeout(() => {
                feedback.removeClass('show');
                setTimeout(() => {
                    feedback.remove();
                }, 300);
            }, 2000);
        }

        initShortcodeGenerator() {
            // Set up initial shortcode
            this.updateShortcodeGenerator();
            
            // Initialize copy button data
            this.updateCopyButtonData();
        }

        updateShortcodeGenerator() {
            const settings = this.getShortcodeSettings();
            const shortcode = this.generateShortcode(settings);
            
            $('#generated-shortcode-text').text(shortcode);
            this.updateCopyButtonData();
        }

        getShortcodeSettings() {
            const settings = {
                title: $('#shortcode-title').val() || '',
                button_text: $('#shortcode-button').val() || 'Subscribe',
                layout: $('#shortcode-layout').val() || 'stacked',
                compliance: $('#shortcode-compliance').val() || 'gdpr',
                double_opt_in: $('#option-double-optin').is(':checked'),
                fields: []
            };
            
            // Get selected fields
            if ($('#field-first-name').is(':checked')) settings.fields.push('first_name');
            if ($('#field-last-name').is(':checked')) settings.fields.push('last_name');
            if ($('#field-email').is(':checked')) settings.fields.push('email');
            if ($('#field-phone').is(':checked')) settings.fields.push('phone');
            
            // Always include privacy consent
            settings.fields.push('privacy');
            
            return settings;
        }

        generateShortcode(settings) {
            let shortcode = '[dpemail_signup_form';
            
            if (settings.title) {
                shortcode += ` title="${settings.title}"`;
            }
            
            if (settings.button_text && settings.button_text !== 'Subscribe') {
                shortcode += ` button_text="${settings.button_text}"`;
            }
            
            if (settings.layout && settings.layout !== 'stacked') {
                shortcode += ` layout="${settings.layout}"`;
            }
            
            if (settings.compliance && settings.compliance !== 'gdpr') {
                shortcode += ` compliance="${settings.compliance}"`;
            }
            
            if (settings.fields && settings.fields.length > 0) {
                shortcode += ` fields="${settings.fields.join(',')}"`;
            }
            
            if (settings.double_opt_in !== undefined) {
                shortcode += ` double_opt_in="${settings.double_opt_in ? 'true' : 'false'}"`;
            }
            
            shortcode += ']';
            
            return shortcode;
        }

        updateCopyButtonData() {
            const shortcode = $('#generated-shortcode-text').text().trim();
            $('.copy-shortcode-btn').data('shortcode', shortcode);
        }

        useTemplate(e) {
            e.preventDefault();
            
            const button = $(e.currentTarget);
            const templateData = button.data('template');
            
            if (!templateData) return;
            
            // Fill in the shortcode generator with template data
            if (templateData.title) $('#shortcode-title').val(templateData.title);
            if (templateData.button_text) $('#shortcode-button').val(templateData.button_text);
            if (templateData.layout) $('#shortcode-layout').val(templateData.layout);
            if (templateData.compliance) $('#shortcode-compliance').val(templateData.compliance);
            
            // Set fields
            $('#field-first-name, #field-last-name, #field-email, #field-phone').prop('checked', false);
            
            if (templateData.fields) {
                templateData.fields.forEach(field => {
                    $(`#field-${field.replace('_', '-')}`).prop('checked', true);
                });
            }
            
            // Set double opt-in
            if (templateData.double_opt_in !== undefined) {
                $('#option-double-optin').prop('checked', templateData.double_opt_in);
            }
            
            // Update the generated shortcode
            this.updateShortcodeGenerator();
            
            // Switch to shortcode helper tab
            window.location.hash = '#shortcodes';
            $('a[href*="view=shortcodes"]').click();
            
            this.showCopyFeedback('Template applied to shortcode generator!');
        }

        loadAnalyticsData() {
            // This would normally load analytics data via AJAX
            // For now, we'll just initialize any charts or data displays
            this.initializeCharts();
        }

        updateAnalyticsData() {
            const dateRange = $('#analytics-date-range').val();
            
            // Show loading state
            $('.performance-charts').addClass('loading');
            
            $.ajax({
                url: dpemailSignupForms.ajax_url,
                type: 'POST',
                data: {
                    action: 'dpemail_get_form_analytics',
                    date_range: dateRange,
                    nonce: dpemailSignupForms.nonce
                },
                success: (response) => {
                    if (response.success) {
                        this.updateChartsData(response.data);
                    } else {
                        this.showNotice('Failed to load analytics data', 'error');
                    }
                },
                error: () => {
                    this.showNotice('Failed to load analytics data', 'error');
                },
                complete: () => {
                    $('.performance-charts').removeClass('loading');
                }
            });
        }

        initializeCharts() {
            // Initialize chart placeholders
            this.createChartPlaceholder('#submissions-chart', 'Submissions Over Time');
            this.createChartPlaceholder('#conversion-chart', 'Conversion Rates by Page');
        }

        createChartPlaceholder(selector, title) {
            const canvas = $(selector);
            if (canvas.length) {
                const ctx = canvas[0].getContext('2d');
                ctx.fillStyle = '#f6f7f7';
                ctx.fillRect(0, 0, canvas.width(), canvas.height());
                
                ctx.fillStyle = '#646970';
                ctx.font = '16px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto';
                ctx.textAlign = 'center';
                ctx.fillText('Chart: ' + title, canvas.width() / 2, canvas.height() / 2);
                ctx.fillText('(Chart functionality coming soon)', canvas.width() / 2, (canvas.height() / 2) + 25);
            }
        }

        updateChartsData(data) {
            // This would update the charts with new data
            // For now, just refresh the placeholders
            this.initializeCharts();
        }

        exportFormData(e) {
            e.preventDefault();
            
            const button = $(e.currentTarget);
            button.prop('disabled', true).text('Exporting...');
            
            $.ajax({
                url: dpemailSignupForms.ajax_url,
                type: 'POST',
                data: {
                    action: 'dpemail_export_form_data',
                    nonce: dpemailSignupForms.nonce
                },
                success: (response) => {
                    if (response.success) {
                        // Handle the export download
                        if (response.data.download_url) {
                            window.location.href = response.data.download_url;
                        }
                        this.showNotice('Export completed successfully!', 'success');
                    } else {
                        this.showNotice(response.data || 'Export failed', 'error');
                    }
                },
                error: () => {
                    this.showNotice('Export failed', 'error');
                },
                complete: () => {
                    button.prop('disabled', false).text('Export Data');
                }
            });
        }

        showNotice(message, type) {
            const notice = $(`<div class="notice notice-${type} is-dismissible"><p>${message}</p></div>`);
            $('.wrap').prepend(notice);
            
            setTimeout(() => {
                notice.fadeOut(() => {
                    notice.remove();
                });
            }, 5000);
        }
    }

    // Initialize when document is ready
    $(document).ready(() => {
        new DpemailFormAnalytics();
    });

})(jQuery);

// Add CSS for interactive elements
document.addEventListener('DOMContentLoaded', function() {
    const style = document.createElement('style');
    style.textContent = `
        /* Loading state for charts */
        .performance-charts.loading {
            position: relative;
            opacity: 0.6;
            pointer-events: none;
        }
        
        .performance-charts.loading::after {
            content: '';
            position: absolute;
            top: 50%;
            left: 50%;
            width: 32px;
            height: 32px;
            border: 3px solid #f3f3f3;
            border-top: 3px solid #0073aa;
            border-radius: 50%;
            animation: spin 1s linear infinite;
            transform: translate(-50%, -50%);
            z-index: 10;
        }
        
        /* Interactive elements */
        .copy-shortcode-btn:hover,
        .copy-template-shortcode:hover {
            background: var(--dpemail-bg-lighter) !important;
            cursor: pointer;
        }
        
        .use-template:hover {
            background: #0073aa;
            border-color: #0073aa;
        }
        
        /* Shortcode generator enhancements */
        #shortcode-generator-form input:focus,
        #shortcode-generator-form select:focus {
            border-color: var(--dpemail-primary);
            box-shadow: 0 0 0 2px rgba(0, 115, 170, 0.1);
        }
        
        /* Template card interactions */
        .template-card:hover .template-actions .button {
            transform: none;
        }
        
        /* Chart canvas styling */
        canvas {
            border-radius: 4px;
            background: #f9f9f9;
        }
        
        /* Mobile responsive improvements */
        @media (max-width: 768px) {
            .shortcode-output {
                flex-direction: column;
            }
            
            .copy-shortcode-btn {
                width: 100%;
                justify-content: center;
                margin-top: 8px;
            }
        }
        
        @keyframes spin {
            0% { transform: translate(-50%, -50%) rotate(0deg); }
            100% { transform: translate(-50%, -50%) rotate(360deg); }
        }
    `;
    document.head.appendChild(style);
});