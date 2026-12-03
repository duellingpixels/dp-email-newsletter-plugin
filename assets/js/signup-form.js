/**
 * Newsletter Signup Form JavaScript
 * Handles form validation, submission, and user interaction
 */

(function($) {
    'use strict';

    // Form handler class
    class DpemailSignupForm {
        constructor(form) {
            this.form = $(form);
            this.submitBtn = this.form.find('.dpemail-submit-btn');
            this.messages = this.form.find('.dpemail-form-messages');
            this.settings = this.form.data('settings') || {};
            
            this.init();
        }
        
        init() {
            // Bind events
            this.form.on('submit', this.handleSubmit.bind(this));
            this.form.find('.dpemail-field-input').on('blur', this.validateField.bind(this));
            this.form.find('.dpemail-field-input').on('input', this.clearFieldError.bind(this));
            this.form.find('.dpemail-checkbox-input').on('change', this.validateCheckbox.bind(this));
            
            // Real-time email validation
            this.form.find('input[type="email"]').on('input', this.validateEmailField.bind(this));
            
            // Phone number formatting
            this.form.find('input[type="tel"]').on('input', this.formatPhoneNumber.bind(this));
            
            // Accessibility improvements
            this.enhanceAccessibility();

            this.prefillFromUrl();
        }

        prefillFromUrl() {
            var wrapper = this.form.closest('.dpemail-signup-form-wrapper');
            if (wrapper.attr('data-url-prefill') !== '1') return;

            var params = new URLSearchParams(window.location.search);
            var self = this;
            params.forEach(function (value, key) {
                var el = self.form.find('[name="' + key + '"]');
                if (!el.length) {
                    el = self.form.find('[name="custom_' + key + '"]');
                }
                if (el.length) el.val(value);
            });
        }
        
        handleSubmit(e) {
            e.preventDefault();
            
            if (this.submitBtn.hasClass('loading')) {
                return false;
            }
            
            // Validate all fields
            if (!this.validateForm()) {
                this.showError(newsletterSignup.strings.required_field);
                return false;
            }
            
            this.setLoading(true);
            this.clearMessages();
            
            // Get form data
            const formData = new FormData(this.form[0]);
            formData.append('action', 'dpemail_signup_form');
            
            // Submit via AJAX
            $.ajax({
                url: newsletterSignup.ajax_url,
                type: 'POST',
                data: formData,
                processData: false,
                contentType: false,
                success: this.handleSuccess.bind(this),
                error: this.handleError.bind(this)
            });
        }
        
        handleSuccess(response) {
            this.setLoading(false);
            
            if (response.success) {
                const data = response.data;
                
                if (data.type === 'confirmation_required') {
                    this.showInfo(data.message);
                    this.resetForm();
                } else if (data.type === 'subscribed') {
                    this.showSuccess(data.message);
                    this.resetForm();
                    
                    // Redirect if specified
                    if (data.redirect_url) {
                        setTimeout(() => {
                            window.location.href = data.redirect_url;
                        }, 2000);
                    }
                }
                
                // Track successful submission
                this.trackEvent('form_submission_success', {
                    form_id: this.form.attr('id'),
                    type: data.type
                });
                
            } else {
                this.handleFieldErrors(response.data);
            }
        }
        
        handleError(xhr, status, error) {
            this.setLoading(false);
            console.error('Signup form error:', error);
            this.showError(newsletterSignup.strings.error_message);
            
            // Track error
            this.trackEvent('form_submission_error', {
                form_id: this.form.attr('id'),
                error: error
            });
        }
        
        handleFieldErrors(errors) {
            if (typeof errors === 'string') {
                this.showError(errors);
                return;
            }
            
            let hasErrors = false;
            
            // Clear existing errors
            this.form.find('.dpemail-field-error').removeClass('visible').text('');
            this.form.find('.dpemail-field-input, .dpemail-checkbox-input').removeClass('error');

            // Show field-specific errors
            for (const [field, message] of Object.entries(errors)) {
                const fieldElement = this.form.find(`[name="${field}"]`);
                const errorElement = fieldElement.closest('.dpemail-field-group').find('.dpemail-field-error');
                
                if (errorElement.length) {
                    errorElement.text(message).addClass('visible');
                    fieldElement.addClass('error');
                    hasErrors = true;
                }
            }
            
            if (hasErrors) {
                // Focus first error field
                const firstErrorField = this.form.find('.dpemail-field-input.error, .dpemail-checkbox-input.error').first();
                if (firstErrorField.length) {
                    firstErrorField.focus();
                }
            }
        }
        
        validateForm() {
            let isValid = true;
            
            // Validate required fields
            this.form.find('[required]').each((index, element) => {
                if (!this.validateField({ target: element })) {
                    isValid = false;
                }
            });
            
            return isValid;
        }
        
        validateField(e) {
            const field = $(e.target);
            const value = field.val().trim();
            const fieldType = field.attr('type');
            const isRequired = field.prop('required');
            const fieldName = field.attr('name');
            
            // Clear previous error
            this.clearFieldError(e);
            
            // Required field validation
            if (isRequired && !value) {
                this.setFieldError(field, newsletterSignup.strings.required_field);
                return false;
            }
            
            // Skip validation if field is empty and not required
            if (!value && !isRequired) {
                return true;
            }
            
            // Field-specific validation
            switch (fieldType) {
                case 'email':
                    if (!this.isValidEmail(value)) {
                        this.setFieldError(field, newsletterSignup.strings.invalid_email);
                        return false;
                    }
                    break;
                    
                case 'tel':
                    if (!this.isValidPhone(value)) {
                        this.setFieldError(field, newsletterSignup.strings.invalid_phone);
                        return false;
                    }
                    break;
            }
            
            return true;
        }
        
        validateCheckbox(e) {
            const checkbox = $(e.target);
            const isRequired = checkbox.prop('required');
            const isChecked = checkbox.prop('checked');
            
            if (isRequired && !isChecked) {
                let message = newsletterSignup.strings.required_field;
                
                if (checkbox.attr('name') === 'privacy_consent') {
                    message = newsletterSignup.strings.privacy_required;
                }
                
                this.setFieldError(checkbox, message);
                return false;
            }
            
            this.clearFieldError({ target: checkbox[0] });
            return true;
        }
        
        validateEmailField(e) {
            const field = $(e.target);
            const value = field.val().trim();
            
            if (value && !this.isValidEmail(value)) {
                field.addClass('error');
            } else {
                field.removeClass('error');
            }
        }
        
        formatPhoneNumber(e) {
            const field = $(e.target);
            let value = field.val().replace(/\D/g, ''); // Remove non-digits
            
            // Format based on length (simple US format)
            if (value.length >= 6) {
                value = value.replace(/(\d{3})(\d{3})(\d{4})/, '($1) $2-$3');
            } else if (value.length >= 3) {
                value = value.replace(/(\d{3})(\d{0,3})/, '($1) $2');
            }
            
            field.val(value);
        }
        
        isValidEmail(email) {
            const regex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            return regex.test(email);
        }
        
        isValidPhone(phone) {
            // Remove all non-digit characters
            const digits = phone.replace(/\D/g, '');
            // Accept 7-15 digits (international range)
            return digits.length >= 7 && digits.length <= 15;
        }
        
        setFieldError(field, message) {
            const errorElement = field.closest('.dpemail-field-group').find('.dpemail-field-error');
            field.addClass('error');
            errorElement.text(message).addClass('visible');
        }
        
        clearFieldError(e) {
            const field = $(e.target);
            const errorElement = field.closest('.dpemail-field-group').find('.dpemail-field-error');
            field.removeClass('error');
            errorElement.removeClass('visible').text('');
        }
        
        setLoading(loading) {
            if (loading) {
                this.submitBtn.addClass('loading').prop('disabled', true);
            } else {
                this.submitBtn.removeClass('loading').prop('disabled', false);
            }
        }
        
        showMessage(message, type) {
            const messageHtml = `<div class="emailit-message dpemail-message ${type}">${message}</div>`;
            this.messages.html(messageHtml);

            // Auto-hide success messages after 5 seconds
            if (type === 'success') {
                setTimeout(() => {
                    this.messages.find('.dpemail-message.success').fadeOut();
                }, 5000);
            }
            
            // Scroll to message
            this.messages[0].scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
        
        showSuccess(message) {
            this.showMessage(message, 'success');
        }
        
        showError(message) {
            this.showMessage(message, 'error');
        }
        
        showInfo(message) {
            this.showMessage(message, 'info');
        }
        
        clearMessages() {
            this.messages.empty();
        }
        
        resetForm() {
            this.form[0].reset();
            this.form.find('.dpemail-field-error').removeClass('visible').text('');
            this.form.find('.dpemail-field-input, .dpemail-checkbox-input').removeClass('error');
        }
        
        enhanceAccessibility() {
            // Add ARIA labels and descriptions
            this.form.find('.dpemail-field-input').each(function() {
                const field = $(this);
                const label = field.closest('.dpemail-field-group').find('.dpemail-field-label');
                const error = field.closest('.dpemail-field-group').find('.dpemail-field-error');
                
                if (label.length && !field.attr('aria-labelledby')) {
                    const labelId = 'label-' + Math.random().toString(36).substr(2, 9);
                    label.attr('id', labelId);
                    field.attr('aria-labelledby', labelId);
                }
                
                if (error.length && !field.attr('aria-describedby')) {
                    const errorId = 'error-' + Math.random().toString(36).substr(2, 9);
                    error.attr('id', errorId);
                    field.attr('aria-describedby', errorId);
                }
            });
            
            // Add live region for messages
            if (!this.messages.attr('aria-live')) {
                this.messages.attr('aria-live', 'polite').attr('aria-atomic', 'true');
            }
        }
        
        trackEvent(eventName, data) {
            // Send analytics event if tracking is available
            if (typeof gtag !== 'undefined') {
                gtag('event', eventName, data);
            }
            
            // Custom tracking hook
            if (typeof window.dpemailAnalytics !== 'undefined') {
                window.dpemailAnalytics.trackEvent(eventName, data);
            }
        }
    }
    
    // Initialize forms when DOM is ready
    $(document).ready(function() {
        $('.dpemail-signup-form').each(function() {
            new DpemailSignupForm(this);
        });
    });
    
    // Handle dynamically added forms
    $(document).on('DOMNodeInserted', function(e) {
        if ($(e.target).hasClass('dpemail-signup-form') || $(e.target).find('.dpemail-signup-form').length) {
            $(e.target).find('.dpemail-signup-form').each(function() {
                if (!$(this).data('dpemail-initialized')) {
                    new DpemailSignupForm(this);
                    $(this).data('dpemail-initialized', true);
                }
            });
        }
    });
    
    // Export for use in other scripts (legacy name kept as alias)
    window.DpemailSignupForm = DpemailSignupForm;
    window.EmailitSignupForm = DpemailSignupForm;
    
})(jQuery);