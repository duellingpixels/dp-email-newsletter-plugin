/**
 * Admin Contact Forms JavaScript
 * Handles admin page interactions for contact form submissions
 *
 * @since 3.0.0
 */

(function($) {
    'use strict';

    const ContactFormsAdmin = {
        /**
         * Initialize
         */
        init() {
            this.bindEvents();
            this.bindNonceRefresh();
            console.log('DPEmail Admin Contact Forms: Initialized');

            // "View" link in a notification email lands here with ?id=<submission>.
            // wp_localize_script delivers the value as a string, and the string
            // "0" is truthy — coerce before deciding whether to auto-open.
            const openSubmissionId = parseInt(dpemailContactForms.open_submission, 10);
            if (openSubmissionId > 0) {
                this.viewSubmission(openSubmissionId);
            }
        },

        /**
         * Keep the nonce current.
         *
         * WordPress hashes nonces against the session token, so a security
         * plugin rotating that token invalidates the nonce printed into this
         * page while the user is still perfectly well logged in. The heartbeat
         * hands us a replacement roughly every minute, which keeps a tab that
         * has been sitting open — a phone, usually — working.
         */
        bindNonceRefresh() {
            $(document).on('heartbeat-send', (e, data) => {
                data.dpemail_contact_forms_refresh_nonce = 1;
            });

            $(document).on('heartbeat-tick', (e, data) => {
                if (data.dpemail_contact_forms_nonce) {
                    dpemailContactForms.nonce = data.dpemail_contact_forms_nonce;
                }
            });
        },

        /**
         * Ask the heartbeat for a nonce right now.
         *
         * Resolves true once a different nonce arrives, false if the heartbeat
         * is unavailable or does not answer in time.
         */
        refreshNonce() {
            return new Promise((resolve) => {
                if (typeof wp === 'undefined' || !wp.heartbeat) {
                    resolve(false);
                    return;
                }

                const previous = dpemailContactForms.nonce;

                const done = (result) => {
                    clearTimeout(timer);
                    $(document).off('heartbeat-tick', onTick);
                    resolve(result);
                };

                const onTick = () => done(dpemailContactForms.nonce !== previous);
                const timer = setTimeout(() => done(false), 10000);

                $(document).on('heartbeat-tick', onTick);
                wp.heartbeat.connectNow();
            });
        },

        /**
         * POST to admin-ajax with the current nonce.
         *
         * A rejected nonce is recoverable: pull a fresh one off the heartbeat
         * and replay the request once before surfacing the failure.
         */
        async request(data, allowRetry = true) {
            const response = await $.ajax({
                url: dpemailContactForms.ajax_url,
                type: 'POST',
                data: { ...data, nonce: dpemailContactForms.nonce }
            });

            const rejectedNonce = !response.success
                && response.data
                && response.data.code === 'invalid_nonce';

            if (rejectedNonce && allowRetry && await this.refreshNonce()) {
                return this.request(data, false);
            }

            return response;
        },

        /**
         * Bind event handlers
         */
        bindEvents() {
            // View submission details
            $(document).on('click', '.view-submission', (e) => {
                e.preventDefault();
                const submissionId = $(e.currentTarget).data('submission-id');
                this.viewSubmission(submissionId);
            });

            // Close modal
            $(document).on('click', '.dpemail-modal-close, .dpemail-modal-overlay', () => {
                this.closeModal();
            });

            // Prevent modal content clicks from closing modal
            $(document).on('click', '.dpemail-modal-content', (e) => {
                e.stopPropagation();
            });

            // Mark as responded
            $(document).on('click', '.mark-responded', (e) => {
                e.preventDefault();
                const submissionId = $(e.currentTarget).data('submission-id');
                this.updateSubmissionStatus(submissionId, 'responded');
            });

            // Delete submission from modal
            $(document).on('click', '.delete-submission', (e) => {
                e.preventDefault();
                const submissionId = $(e.currentTarget).data('submission-id');
                this.deleteSingleSubmission(submissionId);
            });

            // Select all checkbox
            $('#cb-select-all').on('change', function() {
                $('.submission-checkbox').prop('checked', $(this).prop('checked'));
            });

            // Bulk actions
            const $bulkActionBtn = $('#doaction');
            console.log('Bulk action button found:', $bulkActionBtn.length);
            $bulkActionBtn.on('click', (e) => {
                e.preventDefault();
                console.log('Bulk action button click event fired');
                this.handleBulkAction();
            });

            // Export CSV
            $('#export-submissions').on('click', (e) => {
                e.preventDefault();
                this.exportToCSV();
            });

            // Escape key closes modal
            $(document).on('keydown', (e) => {
                if (e.key === 'Escape') {
                    this.closeModal();
                }
            });
        },

        /**
         * View submission details
         */
        async viewSubmission(submissionId) {
            console.log('viewSubmission called with ID:', submissionId);
            const $modal = $('#submission-modal');
            const $content = $('#submission-detail-content');

            console.log('Modal element found:', $modal.length);
            console.log('Content element found:', $content.length);

            // Show modal with loading state
            $content.html('<div class="loading">Loading...</div>');
            $modal.addClass('show');

            try {
                console.log('Making AJAX request to:', dpemailContactForms.ajax_url);
                const response = await this.request({
                    action: 'dpemail_get_submission',
                    submission_id: submissionId
                });

                console.log('Submission detail response:', response);
                console.log('Response success:', response.success);
                console.log('Response data:', response.data);
                console.log('Response HTML length:', response.data && response.data.html ? response.data.html.length : 'no html');

                if (response.success) {
                    console.log('Setting content HTML...');
                    $content.html(response.data.html);
                    console.log('Content set, HTML length:', $content.html().length);
                    console.log('Modal visibility:', $modal.css('display'));
                    console.log('Modal has show class:', $modal.hasClass('show'));

                    // Update row to mark as read
                    const $row = $(`.submission-row[data-submission-id="${submissionId}"]`);
                    $row.removeClass('unread');

                    console.log('Modal should now be visible');
                } else {
                    const errorMsg = response.data && response.data.message ? response.data.message : dpemailContactForms.strings.error_loading;
                    console.error('View submission failed:', errorMsg);
                    $content.html(`<div class="notice notice-error"><p>${errorMsg}</p></div>`);
                }
            } catch (error) {
                console.error('Error loading submission:', error);
                console.error('Error details:', error.responseText);
                $content.html(`<div class="notice notice-error"><p>${dpemailContactForms.strings.error_loading}</p></div>`);
            }
        },

        /**
         * Close modal
         */
        closeModal() {
            $('#submission-modal').removeClass('show');
        },

        /**
         * Update submission status
         */
        async updateSubmissionStatus(submissionId, status) {
            try {
                const response = await this.request({
                    action: 'dpemail_update_submission_status',
                    submission_id: submissionId,
                    status: status
                });

                if (response.success) {
                    // Close modal and reload page to reflect changes
                    this.closeModal();
                    location.reload();
                } else {
                    alert(response.data.message || 'Error updating status');
                }
            } catch (error) {
                console.error('Error updating submission status:', error);
                alert('Error updating status');
            }
        },

        /**
         * Delete single submission
         */
        async deleteSingleSubmission(submissionId) {
            if (!confirm('Are you sure you want to delete this submission?')) {
                return;
            }

            try {
                const response = await this.request({
                    action: 'dpemail_bulk_action_submissions',
                    bulk_action: 'delete',
                    submission_ids: [submissionId]
                });

                if (response.success) {
                    // Close modal and reload page
                    this.closeModal();
                    location.reload();
                } else {
                    alert(response.data.message || 'Error deleting submission');
                }
            } catch (error) {
                console.error('Error deleting submission:', error);
                alert('Error deleting submission');
            }
        },

        /**
         * Handle bulk actions
         */
        async handleBulkAction() {
            console.log('Bulk action button clicked');
            const action = $('#bulk-action-selector-top').val();
            console.log('Selected action:', action);

            if (action === '-1') {
                alert('Please select a bulk action');
                return;
            }

            const submissionIds = [];
            $('.submission-checkbox:checked').each(function() {
                submissionIds.push($(this).val());
            });
            console.log('Selected submissions:', submissionIds);

            if (submissionIds.length === 0) {
                alert('Please select at least one submission');
                return;
            }

            // Confirm delete action
            if (action === 'delete') {
                const confirmMessage = dpemailContactForms.strings.confirm_bulk_delete.replace('%d', submissionIds.length);
                if (!confirm(confirmMessage)) {
                    return;
                }
            }

            try {
                const response = await this.request({
                    action: 'dpemail_bulk_action_submissions',
                    bulk_action: action,
                    submission_ids: submissionIds
                });

                console.log('Bulk action response:', response);

                if (response.success) {
                    // Reload page to show changes
                    location.reload();
                } else {
                    const errorMsg = response.data && response.data.message ? response.data.message : 'Error performing bulk action';
                    console.error('Bulk action failed:', errorMsg);
                    alert(errorMsg);
                }
            } catch (error) {
                console.error('Error performing bulk action:', error);
                console.error('Error details:', error.responseText);
                alert('Error performing bulk action. Check console for details.');
            }
        },

        /**
         * Export submissions to CSV
         */
        async exportToCSV() {
            const $btn = $('#export-submissions');
            const originalText = $btn.text();

            // Get current filters
            const filters = {
                filter_status: $('[name="filter_status"]').val(),
                filter_subject: $('[name="filter_subject"]').val(),
                filter_verified: $('[name="filter_verified"]').val(),
                search: $('[name="s"]').val(),
                date_from: $('[name="date_from"]').val(),
                date_to: $('[name="date_to"]').val()
            };

            // Show loading state
            $btn.text('Exporting...').prop('disabled', true);

            try {
                const response = await this.request({
                    action: 'dpemail_export_submissions_csv',
                    ...filters
                });

                if (response.success) {
                    // Create temporary link to download file
                    const $link = $('<a>')
                        .attr('href', response.data.download_url)
                        .attr('download', response.data.filename)
                        .appendTo('body');

                    $link[0].click();
                    $link.remove();

                    // Show success message
                    this.showNotice(dpemailContactForms.strings.export_success, 'success');
                } else {
                    this.showNotice(response.data.message || dpemailContactForms.strings.export_error, 'error');
                }
            } catch (error) {
                console.error('Error exporting submissions:', error);
                this.showNotice(dpemailContactForms.strings.export_error, 'error');
            } finally {
                // Restore button state
                $btn.text(originalText).prop('disabled', false);
            }
        },

        /**
         * Show admin notice
         */
        showNotice(message, type = 'info') {
            const $notice = $(`
                <div class="notice notice-${type} is-dismissible">
                    <p>${message}</p>
                </div>
            `);

            $('.wrap h1').after($notice);

            // Auto-dismiss after 5 seconds
            setTimeout(() => {
                $notice.fadeOut(() => $notice.remove());
            }, 5000);

            // Make dismissible
            $notice.on('click', '.notice-dismiss', function() {
                $notice.fadeOut(() => $notice.remove());
            });

            // Scroll to notice
            $('html, body').animate({
                scrollTop: $notice.offset().top - 100
            }, 300);
        }
    };

    // Initialize when document is ready
    $(document).ready(() => {
        ContactFormsAdmin.init();
    });

})(jQuery);
