jQuery(document).ready(function($) {
    // Newsletter admin functionality
    
    // Handle AJAX for newsletter preview
    $(document).on('click', '#dpemail-preview-newsletter', function(e) {
        e.preventDefault();
        
        var button = $(this);
        
        // Check if dpemailNewsletter object is available
        if (typeof dpemailNewsletter === 'undefined' || typeof dpemailNewsletter.strings === 'undefined') {
            console.error('Dpemail newsletter data not available', typeof dpemailNewsletter, dpemailNewsletter);
            alert('Configuration error. Please refresh the page and try again.');
            return;
        }
        
        button.prop('disabled', true).text(dpemailNewsletter.strings.loading || 'Loading...');
        
        // Open preview in new window using localized data
        var previewUrl = dpemailNewsletter.ajaxUrl + 
            '?action=dpemail_preview_newsletter' +
            '&post_id=' + dpemailNewsletter.postId + 
            '&nonce=' + dpemailNewsletter.previewNonce;
            
        console.log('Preview URL:', previewUrl);
        console.log('Preview Nonce:', dpemailNewsletter.previewNonce);
        
        var previewWindow = window.open(previewUrl, 'newsletter-preview', 'width=800,height=600,scrollbars=yes,resizable=yes');
        
        if (previewWindow) {
            button.prop('disabled', false).text(dpemailNewsletter.strings.previewNewsletter || 'Preview Newsletter');
        } else {
            alert('Please allow popups for this site to preview newsletters.');
            button.prop('disabled', false).text(dpemailNewsletter.strings.previewNewsletter || 'Preview Newsletter');
        }
    });
    
    // Handle AJAX for test email sending
    $(document).on('click', '#dpemail-send-test', function(e) {
        e.preventDefault();
        
        var button = $(this);
        var testEmail = $('#test-email').val();
        var results = $('#preview-results');
        
        // Check if dpemailNewsletter object is available
        if (typeof dpemailNewsletter === 'undefined' || typeof dpemailNewsletter.strings === 'undefined') {
            console.error('Dpemail newsletter data not available', typeof dpemailNewsletter, dpemailNewsletter);
            alert('Configuration error. Please refresh the page and try again.');
            return;
        }
        
        if (!testEmail) {
            alert(dpemailNewsletter.strings.enterTestEmail || 'Please enter a test email address');
            return;
        }
        
        button.prop('disabled', true).text(dpemailNewsletter.strings.sending || 'Sending...');
        results.html('<div class="notice notice-info"><p>' + (dpemailNewsletter.strings.sendingTestEmail || 'Sending test email...') + '</p></div>');
        
        $.post(dpemailNewsletter.ajaxUrl, {
            action: 'dpemail_send_test_newsletter',
            post_id: dpemailNewsletter.postId,
            test_email: testEmail,
            nonce: dpemailNewsletter.testNonce
        }, function(response) {
            button.prop('disabled', false).text(dpemailNewsletter.strings.sendTestEmail || 'Send Test Email');
            
            if (response.success) {
                results.html('<div class="notice notice-success"><p>' + response.data.message + '</p></div>');
            } else {
                results.html('<div class="notice notice-error"><p>' + (response.data || 'Failed to send test email.') + '</p></div>');
            }
        }).fail(function() {
            button.prop('disabled', false).text((dpemailNewsletter && dpemailNewsletter.strings && dpemailNewsletter.strings.sendTestEmail) || 'Send Test Email');
            results.html('<div class="notice notice-error"><p>Error sending test email. Please try again.</p></div>');
        });
    });
    
    // Handle audience selection changes
    $('input[name="dpemail_send_to"]').change(function() {
        var customListContainer = $('#custom-list-container');
        
        if ($(this).val() === 'custom_list') {
            customListContainer.show();
        } else {
            customListContainer.hide();
        }
    });
    
    // Handle scheduling changes
    $('input[name="dpemail_schedule_send"]').change(function() {
        var scheduledDateContainer = $('#scheduled-date-container');
        
        if ($(this).val() === '1') {
            scheduledDateContainer.show();
        } else {
            scheduledDateContainer.hide();
        }
    });
    
    // Newsletter send confirmation
    $(document).on('click', '#dpemail-send-newsletter-now', function(e) {
        e.preventDefault();
        
        if (!confirm('Are you sure you want to send this newsletter now? This action cannot be undone.')) {
            return;
        }
        
        var button = $(this);
        var postId = $('#post_ID').val();
        var results = $('#send-newsletter-results');
        
        button.prop('disabled', true).text('Sending...');
        results.html('<div class="notice notice-info"><p>Starting newsletter send...</p></div>');
        
        $.post(ajaxurl, {
            action: 'dpemail_send_newsletter',
            post_id: postId,
            nonce: $('#dpemail_send_nonce').val()
        }, function(response) {
            if (response.success) {
                results.html('<div class="notice notice-success"><p>' + response.data.message + '</p></div>');
                // Reload page after successful send
                setTimeout(function() {
                    location.reload();
                }, 2000);
            } else {
                button.prop('disabled', false).text('Send Newsletter Now');
                results.html('<div class="notice notice-error"><p>' + (response.data || 'Failed to send newsletter.') + '</p></div>');
            }
        }).fail(function() {
            button.prop('disabled', false).text('Send Newsletter Now');
            results.html('<div class="notice notice-error"><p>Error sending newsletter. Please try again.</p></div>');
        });
    });
    
    // Auto-save before newsletter send
    $(document).on('click', '#dpemail-send-newsletter-now', function(e) {
        // Trigger WordPress autosave before sending
        if (typeof wp !== 'undefined' && wp.autosave) {
            wp.autosave.server.triggerSave();
        }
    });
    
    // Validate required fields before allowing send
    function validateNewsletterForm() {
        var errors = [];
        
        var subject = $('#dpemail_subject').val();
        if (!subject || subject.trim() === '') {
            errors.push('Subject line is required.');
        }
        
        var fromEmail = $('#dpemail_from_email').val();
        if (!fromEmail || !isValidEmail(fromEmail)) {
            errors.push('Valid from email is required.');
        }
        
        var content = '';
        if (typeof wp !== 'undefined' && wp.data && wp.data.select('core/editor')) {
            content = wp.data.select('core/editor').getEditedPostContent();
        }
        
        if (!content || content.trim() === '') {
            errors.push('Newsletter content is required.');
        }
        
        return errors;
    }
    
    function isValidEmail(email) {
        var re = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
        return re.test(email);
    }
    
    // Add validation to send button
    $(document).on('click', '#dpemail-send-newsletter-now', function(e) {
        var errors = validateNewsletterForm();
        
        if (errors.length > 0) {
            e.preventDefault();
            alert('Please fix the following errors before sending:\n\n' + errors.join('\n'));
            return false;
        }
    });
    
    // Initialize form state on page load
    $(document).ready(function() {
        // Trigger change events to set initial visibility
        $('input[name="dpemail_send_to"]:checked').trigger('change');
        $('input[name="dpemail_schedule_send"]:checked').trigger('change');
    });
});