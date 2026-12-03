/**
 * Contact Form Frontend JavaScript
 * Handles form submission, validation, and user feedback
 *
 * @since 3.0.0
 */

(function init($) {
    'use strict';

    if (!$) {
        // Script optimisers (e.g. Cloudflare Rocket Loader) can execute this file
        // before jQuery despite the enqueue dependency. Poll briefly and boot
        // once jQuery arrives instead of throwing a ReferenceError.
        var tries = 0;
        var timer = window.setInterval(function () {
            tries += 1;
            if (window.jQuery) {
                window.clearInterval(timer);
                init(window.jQuery);
            } else if (tries > 200) {
                window.clearInterval(timer);
            }
        }, 50);
        return;
    }

    /**
     * Contact Form Handler
     */
    class ContactFormHandler {
        constructor(formElement) {
            this.$form = $(formElement);
            this.$submitBtn = this.$form.find('.dpemail-submit-btn');
            this.$messages = this.$form.find('.dpemail-form-messages');
            this.originalBtnText = this.$submitBtn.find('.btn-text, .dpemail-btn-text').text() || this.$submitBtn.text();

            this.init();
        }

        /**
         * A translated string from the plugin, or the English fallback.
         */
        str(key, fallback) {
            const strings = (window.dpemailContactForm && dpemailContactForm.strings) || {};
            return strings[key] || fallback;
        }

        /**
         * The field's visible label, without the required star, for error messages.
         */
        fieldLabel($field) {
            const aria = $field.attr('aria-label');
            if (aria) return aria;
            const id = $field.attr('id');
            let $label = id ? this.$form.find('label[for="' + id + '"]') : $();
            if (!$label.length) $label = $field.closest('label');
            if (!$label.length) return '';
            const $copy = $label.clone();
            $copy.find('.required, input, select, textarea').remove();
            return $copy.text().replace(/\s+/g, ' ').trim();
        }

        /**
         * Initialize form handler
         */
        init() {
            // Bind form submission
            this.$form.on('submit', (e) => this.handleSubmit(e));

            // Real-time validation
            this.$form.find('input, textarea, select').on('blur', (e) => {
                this.validateField($(e.target));
            });

            // Clear errors on input
            this.$form.find('input, textarea, select').on('input', (e) => {
                this.clearFieldError($(e.target));
            });

            this.prefillFromUrl();
            this.captureSource();
        }

        /**
         * Record where this enquiry is coming from, so the business can tell which button or page sent it.
         * - A button can tag its link: /contact/?enquiry=sydney-banner. The tag is kept on the page address
         *   the form posts (source_url). Every other query parameter is dropped, so nothing personal from a
         *   prefilled link is stored.
         * - The page the visitor was on before this one goes in page_referrer, without its query string.
         * The page itself is usually served from a cache, so this has to be read in the browser.
         * A failure here must never stop the form working.
         */
        captureSource() {
            this.enquirySource = '';
            try {
                var tag = (new URLSearchParams(window.location.search).get('enquiry') || '')
                    .toLowerCase().replace(/[^a-z0-9-]/g, '').slice(0, 60);
                this.enquirySource = tag;

                var page = window.location.origin + window.location.pathname + (tag ? '?enquiry=' + tag : '');
                this.$form.find('[name="source_url"]').val(page.slice(0, 500));

                var before = '';
                if (document.referrer) {
                    var from = new URL(document.referrer);
                    before = (from.origin + from.pathname).slice(0, 500);
                }
                var field = this.$form.find('[name="page_referrer"]');
                if (!field.length) {
                    // A cached page rendered before this field existed.
                    field = $('<input type="hidden" name="page_referrer">').appendTo(this.$form);
                }
                field.val(before);
            } catch (err) {
                console.error('DPEmail Contact Form: could not record the enquiry source', err);
            }
        }

        prefillFromUrl() {
            var wrapper = this.$form.closest('.dpemail-contact-form-wrapper');
            if (wrapper.attr('data-url-prefill') !== '1') return;

            var params = new URLSearchParams(window.location.search);
            var self = this;
            params.forEach(function (value, key) {
                var el = self.$form.find('[name="' + key + '"]');
                if (!el.length) {
                    el = self.$form.find('[name="custom_' + key + '"]');
                }
                if (el.length) el.val(value);
            });
        }

        /**
         * Handle form submission
         */
        async handleSubmit(e) {
            e.preventDefault();

            // Clear previous messages
            this.clearMessages();

            // Validate all fields. On a failure, list every problem at the top and move focus there,
            // so keyboard and screen reader users hear how many problems there are and can jump to each.
            const problems = this.validateForm();
            if (problems.length) {
                this.showErrorSummary(problems);
                return;
            }

            // Disable submit button
            this.setLoading(true);

            // Prepare form data
            const formData = new FormData(this.$form[0]);
            formData.append('action', 'dpemail_contact_form');
            formData.append('nonce', dpemailContactForm.nonce);

            try {
                const response = await $.ajax({
                    url: dpemailContactForm.ajax_url,
                    type: 'POST',
                    data: formData,
                    processData: false,
                    contentType: false
                });

                if (response.success) {
                    this.handleSuccess(response.data);
                } else {
                    this.setLoading(false);
                    this.handleError(response.data);
                }
            } catch (error) {
                console.error('DPEmail Contact Form Error:', error);
                this.setLoading(false);
                this.showMessage(
                    dpemailContactForm.strings.error_message || 'An error occurred. Please try again.',
                    'error'
                );
            }
        }

        /**
         * Validate entire form
         */
        validateForm() {
            const problems = [];
            const $fields = this.$form.find('input:not([type="hidden"]), textarea, select');

            $fields.each((index, field) => {
                const $field = $(field);
                if (!this.validateField($field)) {
                    problems.push({ $field: $field, message: $field.data('dpemailError') || '' });
                }
            });

            return problems;
        }

        /**
         * Validate individual field
         */
        validateField($field) {
            const fieldName = $field.attr('name');
            const fieldValue = $field.val().trim();
            const isRequired = $field.prop('required');

            // Skip validation for hidden fields and non-required empty fields
            if ($field.attr('type') === 'hidden' || (!isRequired && !fieldValue)) {
                return true;
            }

            let error = '';

            // Required field validation: the message names the field.
            if (isRequired && !fieldValue) {
                const label = this.fieldLabel($field);
                error = label
                    ? this.str('field_required', 'Fill in "%s" to send the form.').replace('%s', label)
                    : this.str('field_required_plain', 'This field is required.');
            }

            // Email validation
            if (fieldName === 'email' && fieldValue) {
                if (!this.isValidEmail(fieldValue)) {
                    error = this.str('invalid_email', 'Enter an email address in the form name@example.com.');
                }
            }

            // Phone validation with country code
            if (fieldName === 'phone' && fieldValue) {
                var $country = this.$form.find('[name="phone_country"]');
                var countryCode = $country.length ? $country.val() : '';
                if (!this.isValidPhone(fieldValue, countryCode)) {
                    error = this.str('invalid_phone', 'Enter a phone number with 7 to 15 digits, for example 0412 345 678.');
                }
            }

            // Checkbox validation
            if ($field.attr('type') === 'checkbox' && isRequired && !$field.is(':checked')) {
                const label = this.fieldLabel($field);
                error = label
                    ? this.str('checkbox_required', 'Tick "%s" to continue.').replace('%s', label)
                    : this.str('field_required_plain', 'This field is required.');
            }

            if (error) {
                this.showFieldError($field, error);
                return false;
            } else {
                this.clearFieldError($field);
                return true;
            }
        }

        /**
         * Validate email format
         */
        isValidEmail(email) {
            const re = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            return re.test(email);
        }

        /**
         * Validate phone format using country-specific patterns
         */
        isValidPhone(phone, countryCode) {
            // Strip non-digits for pattern matching
            const digits = phone.replace(/\D/g, '');

            // Must contain only valid characters
            if (!/^[\d\s\-\(\)\+]+$/.test(phone)) {
                return false;
            }

            // Use country-specific pattern if available
            if (countryCode && dpemailContactForm.phone_patterns && dpemailContactForm.phone_patterns[countryCode]) {
                try {
                    const pattern = new RegExp(dpemailContactForm.phone_patterns[countryCode]);
                    // People type the number as they dial it at home, with the leading 0
                    // (0412 345 678). The patterns describe it without that 0, so accept both.
                    return pattern.test(digits) || (digits.charAt(0) === '0' && pattern.test(digits.slice(1)));
                } catch (e) {
                    // Fall through to generic validation
                }
            }

            // Generic fallback: 7-15 digits (ITU-T E.164)
            return digits.length >= 7 && digits.length <= 15;
        }

        /**
         * Show field error
         */
        showFieldError($field, message) {
            // The field is marked invalid for screen readers and points at its message, and the message
            // carries a visible "Error:" word and icon, so the error is not shown by the red border alone.
            $field.addClass('error').attr('aria-invalid', 'true').data('dpemailError', message);
            let $errorDiv = $field.siblings('.dpemail-field-error');
            if (!$errorDiv.length) {
                $errorDiv = $('<div class="dpemail-field-error"></div>');
                $field.after($errorDiv);
            }
            const errorId = ($field.attr('id') || ('dpemail-field-' + Math.random().toString(36).slice(2))) + '-error';
            $errorDiv.attr('id', errorId).empty()
                .append($('<span class="dpemail-field-error-prefix"></span>').text(this.str('error_prefix', 'Error:') + ' '))
                .append(document.createTextNode(message))
                .addClass('show');
            const ids = ($field.attr('aria-describedby') || '').split(/\s+/).filter(Boolean);
            if (ids.indexOf(errorId) === -1) ids.push(errorId);
            $field.attr('aria-describedby', ids.join(' '));
        }

        /**
         * Clear field error
         */
        clearFieldError($field) {
            $field.removeClass('error').removeAttr('aria-invalid').removeData('dpemailError');
            const $errorDiv = $field.siblings('.dpemail-field-error');
            const errorId = $errorDiv.attr('id');
            $errorDiv.removeClass('show').text('');
            if (errorId) {
                const ids = ($field.attr('aria-describedby') || '').split(/\s+/).filter((id) => id && id !== errorId);
                if (ids.length) $field.attr('aria-describedby', ids.join(' '));
                else $field.removeAttr('aria-describedby');
            }
        }

        /**
         * Show message to user
         */
        showMessage(message, type = 'info') {
            // Built as text, so a message can never inject markup. The messages box is a polite live region,
            // so a screen reader reads the success or error message out without the page reloading.
            // It goes in already visible: text added while hidden is not read out by every screen reader.
            const $message = $('<div></div>').addClass('dpemail-message show ' + type).text(message);
            this.$messages.empty().append($message);

            // Scroll to message
            $('html, body').animate({
                scrollTop: this.$messages.offset().top - 100
            }, 300);
        }

        /**
         * List every problem at the top of the form, each a link to its field, then move focus to the list.
         */
        showErrorSummary(problems) {
            const count = problems.length;
            const heading = count === 1
                ? this.str('summary_one', 'There is 1 problem with the form:')
                : this.str('summary_many', 'There are %d problems with the form:').replace('%d', String(count));
            const $summary = $('<div class="dpemail-message error dpemail-error-summary show" tabindex="-1"></div>');
            $summary.append($('<p class="dpemail-error-summary-title"></p>').text(heading));
            const $list = $('<ul class="dpemail-error-summary-list"></ul>');
            problems.forEach((p) => {
                const id = p.$field.attr('id');
                const $item = $('<li></li>');
                if (id) {
                    $('<a></a>').attr('href', '#' + id).text(p.message).on('click', (e) => {
                        e.preventDefault();
                        p.$field.trigger('focus');
                    }).appendTo($item);
                } else {
                    $item.text(p.message);
                }
                $list.append($item);
            });
            $summary.append($list);
            this.$messages.empty().append($summary);
            $('html, body').animate({ scrollTop: this.$messages.offset().top - 100 }, 300);
            $summary.trigger('focus');
        }

        /**
         * Clear all messages
         */
        clearMessages() {
            this.$messages.empty();
        }

        /**
         * Handle successful submission
         */
        handleSuccess(data) {
            const message = data.message || dpemailContactForm.strings.success_message ||
                           'Thank you for contacting us! We will be in touch soon.';

            this.trackLead();

            this.showMessage(message, 'success');
            this.setSubmitted();

            // Reset form
            this.$form[0].reset();

            // Reset Turnstile if present
            if (typeof turnstile !== 'undefined') {
                const turnstileWidget = this.$form.find('.cf-turnstile');
                if (turnstileWidget.length) {
                    turnstile.reset(turnstileWidget[0]);
                }
            }

            // Track event (if WP-Tao is available)
            if (typeof wptao !== 'undefined' && typeof wptao.track === 'function') {
                wptao.track('contact_form_submitted', {
                    form_id: this.$form.attr('id')
                });
            }
        }

        /**
         * Tell Google Analytics an enquiry was sent, using its standard "generate_lead" event.
         * The form saves without reloading the page, so Analytics cannot see the submission by itself.
         * form_id is the form block's id (e.g. "dpemail-hire-preview"), so sites with several forms can tell them apart.
         * A tracking failure must never stop the visitor seeing their success message.
         */
        trackLead() {
            try {
                const params = {
                    form_id: this.$form.find('[name="dpemail_block_id"]').val() || this.$form.attr('id') || ''
                };
                if (this.enquirySource) {
                    // The tag from the button's link, e.g. "sydney-banner", so Analytics can count leads per button.
                    params.enquiry_source = this.enquirySource;
                }
                if (typeof window.gtag === 'function') {
                    window.gtag('event', 'generate_lead', params);
                } else if (Array.isArray(window.dataLayer)) {
                    // Sites running Google Tag Manager without gtag.
                    window.dataLayer.push(Object.assign({ event: 'generate_lead' }, params));
                }
            } catch (err) {
                console.error('DPEmail Contact Form: analytics tracking failed', err);
            }
        }

        /**
         * Handle error response
         */
        handleError(data) {
            let message = dpemailContactForm.strings.error_message || 'An error occurred. Please try again.';

            if (typeof data === 'string') {
                message = data;
            } else if (data && data.message) {
                message = data.message;
            } else if (Array.isArray(data)) {
                message = data.join(' ');
            }

            this.showMessage(message, 'error');

            // Reset Turnstile if present
            if (typeof turnstile !== 'undefined') {
                const turnstileWidget = this.$form.find('.cf-turnstile');
                if (turnstileWidget.length) {
                    turnstile.reset(turnstileWidget[0]);
                }
            }
        }

        /**
         * Set loading state
         */
        setLoading(loading) {
            if (loading) {
                this.$submitBtn.prop('disabled', true).addClass('loading');
            } else {
                this.$submitBtn.prop('disabled', false).removeClass('loading');
            }
        }

        setSubmitted() {
            const label = (dpemailContactForm.strings && dpemailContactForm.strings.submitted) || 'Submitted';
            this.$submitBtn.prop('disabled', true).removeClass('loading');
            this.$submitBtn.find('.btn-text, .dpemail-btn-text').text(label);

            setTimeout(() => {
                const $btnText = this.$submitBtn.find('.btn-text, .dpemail-btn-text');
                if ($btnText.length) {
                    $btnText.text(this.originalBtnText);
                } else {
                    this.$submitBtn.text(this.originalBtnText);
                }
                this.$submitBtn.prop('disabled', false);
            }, 4000);
        }
    }

    /**
     * Initialize all contact forms on page
     */
    $(document).ready(function() {
        $('.dpemail-contact-form').each(function() {
            new ContactFormHandler(this);
        });

        // Script optimisers (e.g. Cloudflare Rocket Loader) can defeat Turnstile's
        // auto-render, leaving the widget container empty so no token is issued.
        // Poll briefly and render any still-empty containers explicitly.
        var tsAttempts = 0;
        var tsTimer = window.setInterval(function () {
            tsAttempts += 1;
            var pending = Array.prototype.filter.call(
                document.querySelectorAll('.cf-turnstile'),
                function (el) { return el.childElementCount === 0 && !el.dataset.dpemailTsRendered; }
            );
            if (!pending.length || tsAttempts > 100) {
                window.clearInterval(tsTimer);
                return;
            }
            if (window.turnstile) {
                pending.forEach(function (el) {
                    if (el.dataset.sitekey) {
                        el.dataset.dpemailTsRendered = '1';
                        window.turnstile.render(el, { sitekey: el.dataset.sitekey });
                    }
                });
            }
        }, 100);
    });

})(window.jQuery);
