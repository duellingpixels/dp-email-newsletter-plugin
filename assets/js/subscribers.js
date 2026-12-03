jQuery(document).ready(function ($) {

    // Modal functionality
    const subscriberModal = $('#subscriber-modal');
    const subscriberForm = $('#subscriber-form');

    // Open add subscriber modal
    $('#add-subscriber-btn').on('click', function (e) {
        e.preventDefault();
        openSubscriberModal();
    });

    // Open edit subscriber modal
    $(document).on('click', '.edit-subscriber', function (e) {
        e.preventDefault();
        const subscriberId = $(this).data('id');
        openSubscriberModal(subscriberId);
    });

    // Open view subscriber details modal
    $(document).on('click', '.view-subscriber', function (e) {
        e.preventDefault();
        const subscriberId = $(this).data('id');
        openSubscriberViewModal(subscriberId);
    });

    // Close modal
    $('.dpemail-modal-close').on('click', function () {
        closeSubscriberModal();
    });

    // Close modal when clicking outside
    subscriberModal.on('click', function (e) {
        if (e.target === this) {
            closeSubscriberModal();
        }
    });

    // Select all functionality
    $('#select-all-subscribers').on('change', function () {
        $('input[name="subscriber[]"]').prop('checked', this.checked);
        updateBulkActionsState();
    });

    // Individual checkbox change
    $(document).on('change', 'input[name="subscriber[]"]', function () {
        updateBulkActionsState();
    });

    // Bulk action selector change
    $('#bulk-action-selector').on('change', function () {
        const action = $(this).val();
        const tagSelector = $('#bulk-tag-selector');

        // Show/hide tag selector for tag-related actions
        if (action === 'add-tag' || action === 'remove-tag') {
            tagSelector.show();
        } else {
            tagSelector.hide();
        }
    });

    // Bulk actions
    $('#apply-bulk-action').on('click', function () {
        const action = $('#bulk-action-selector').val();
        const selectedSubscribers = getSelectedSubscribers();

        if (!action) {
            alert('Please select an action.');
            return;
        }

        if (selectedSubscribers.length === 0) {
            alert('Please select at least one subscriber.');
            return;
        }

        if (action === 'delete' && !confirm(dpemailSubscribers.confirmBulkDelete)) {
            return;
        }

        // Handle tag actions that need tag selection
        if (action === 'add-tag' || action === 'remove-tag') {
            const tagId = $('#bulk-tag-selector').val();
            if (!tagId) {
                alert('Please select a tag.');
                return;
            }
            performBulkAction(action, selectedSubscribers, { tag_id: parseInt(tagId) });
        } else {
            performBulkAction(action, selectedSubscribers);
        }
    });

    // Delete subscriber
    $(document).on('click', '.delete-subscriber', function (e) {
        e.preventDefault();

        if (!confirm(dpemailSubscribers.confirmDelete)) {
            return;
        }

        const subscriberId = $(this).data('id');
        deleteSubscriber(subscriberId);
    });

    // Submit subscriber form
    subscriberForm.on('submit', function (e) {
        e.preventDefault();
        saveSubscriber();
    });

    // Add tag form
    $('#add-tag-form').on('submit', function (e) {
        e.preventDefault();
        addTag();
    });

    // Edit tag
    $(document).on('click', '.edit-tag', function (e) {
        e.preventDefault();
        const $tagItem = $(this).closest('.tag-item');
        const tagId = $tagItem.data('tag-id');
        const currentName = $tagItem.find('.tag-name').text().trim();
        const currentColor = rgb2hex($tagItem.find('.tag-color').css('background-color')) || '#0073aa';

        // Replace tag info with inline edit form
        const $tagInfo = $tagItem.find('.tag-info');
        const $buttons = $tagItem.find('.dpemail-button-group');
        const originalInfoHtml = $tagInfo.html();
        const originalButtonsHtml = $buttons.html();

        // Build inputs via jQuery so special characters in tag names (",<,>,&)
        // cannot break the injected HTML.
        const $nameInput = $('<input>', {
            type: 'text',
            class: 'edit-tag-name',
            value: currentName,
        }).css('margin-right', '8px');
        const $colorInput = $('<input>', {
            type: 'color',
            class: 'edit-tag-color',
            value: currentColor,
        });
        $tagInfo.empty().append($nameInput).append($colorInput);

        const $saveBtn = $('<button>', {
            type: 'button',
            class: 'button button-small button-primary save-tag-edit',
            text: 'Save',
        });
        const $cancelBtn = $('<button>', {
            type: 'button',
            class: 'button button-small cancel-tag-edit',
            text: 'Cancel',
        });
        $buttons.empty().append($saveBtn).append(' ').append($cancelBtn);

        // Save
        $tagItem.find('.save-tag-edit').on('click', function (ev) {
            ev.preventDefault();
            const newName = $tagItem.find('.edit-tag-name').val();
            const newColor = $tagItem.find('.edit-tag-color').val();
            if (!newName) { alert('Tag name is required.'); return; }
            editTag(tagId, newName, newColor);
        });

        // Cancel
        $tagItem.find('.cancel-tag-edit').on('click', function (ev) {
            ev.preventDefault();
            $tagInfo.html(originalInfoHtml);
            $buttons.html(originalButtonsHtml);
        });
    });

    // Delete tag
    $(document).on('click', '.delete-tag', function (e) {
        e.preventDefault();
        if (!confirm('Are you sure you want to delete this tag?')) {
            return;
        }

        const tagId = $(this).closest('.tag-item').data('tag-id');
        deleteTag(tagId);
    });

    // Create segment
    $('#create-segment-btn').on('click', function () {
        openSegmentCreationModal();
    });

    // Segment action buttons
    $(document).on('click', '.edit-segment', function () {
        const segmentId = $(this).data('segment-id');
        editSegment(segmentId);
    });

    $(document).on('click', '.view-segment-subscribers', function () {
        const segmentId = $(this).data('segment-id');
        viewSegmentSubscribers(segmentId);
    });

    $(document).on('click', '.delete-segment', function () {
        if (confirm('Are you sure you want to delete this segment?')) {
            const segmentId = $(this).data('segment-id');
            deleteSegment(segmentId);
        }
    });

    /**
     * Open subscriber modal
     */
    function openSubscriberModal(subscriberId = null) {
        if (subscriberId) {
            $('#subscriber-modal-title').text('Edit Subscriber');
            loadSubscriberData(subscriberId);
        } else {
            $('#subscriber-modal-title').text('Add Subscriber');
            subscriberForm[0].reset();
            $('#subscriber-id').val('');
        }

        subscriberModal.show();
    }

    /**
     * Close subscriber modal
     */
    function closeSubscriberModal() {
        subscriberModal.hide();
        subscriberForm[0].reset();
    }

    /**
     * Open subscriber view modal (read-only)
     */
    function openSubscriberViewModal(subscriberId) {
        if (!subscriberId) {
            return;
        }

        // Use the existing modal in HTML
        const viewModal = $('#subscriber-detail-modal');
        const content = $('#subscriber-detail-content');

        // Reset content to loading state
        content.html('<div class="loading-spinner">Loading subscriber details...</div>');

        // Show modal
        viewModal.show();

        // Load subscriber data
        loadSubscriberDetails(subscriberId);

        // Handle modal close (already bound in document.ready, but ensure it works)
        viewModal.find('.dpemail-modal-close').off('click').on('click', function () {
            viewModal.hide();
        });

        // Close when clicking outside
        viewModal.off('click').on('click', function (e) {
            if (e.target === this) {
                viewModal.hide();
            }
        });
    }

    /**
     * Load subscriber details for view modal
     */
    function loadSubscriberDetails(subscriberId) {
        $.ajax({
            url: dpemailSubscribers.ajaxUrl,
            type: 'POST',
            data: {
                action: 'dpemail_get_subscriber_details',
                nonce: dpemailSubscribers.nonce,
                subscriber_id: subscriberId
            },
            success: function (response) {
                if (response.success) {
                    const data = response.data;
                    renderSubscriberDetails(data.subscriber, data.events, data.summary);
                } else {
                    $('#subscriber-detail-content').html('<div class="notice notice-error"><p>Failed to load subscriber details.</p></div>');
                }
            },
            error: function () {
                $('#subscriber-detail-content').html('<div class="notice notice-error"><p>Error loading subscriber details.</p></div>');
            }
        });
    }

    /**
     * Render subscriber details in view modal
     */
    function renderSubscriberDetails(subscriber, events, summary) {
        const tagsHtml = subscriber.tags && subscriber.tags.length > 0
            ? subscriber.tags.map(tag => `<span class="tag-badge">${tag.name}</span>`).join(' ')
            : '<em>No tags assigned</em>';

        const createdDate = subscriber.created_at ? new Date(subscriber.created_at).toLocaleDateString() : 'Unknown';
        const lastActivity = subscriber.last_activity
            ? new Date(subscriber.last_activity).toLocaleDateString()
            : 'Never';

        // Build engagement summary stats
        const eventCounts = summary.event_counts || {};
        const totalEvents = summary.total_events || 0;
        const engagementScore = summary.engagement_score || subscriber.engagement_score || 0;

        const eng       = (dpemailSubscribers.engagement) || { floor: -20, cap: 100, thresholds: { high: 15, medium: 7, low: 2 } };
        const engRange  = eng.cap - eng.floor;
        const engPct    = engRange > 0 ? Math.max(0, Math.min(100, ((engagementScore - eng.floor) / engRange) * 100)) : 0;
        const engTier   = engagementScore >= eng.thresholds.high   ? 'high'
                        : engagementScore >= eng.thresholds.medium ? 'medium'
                        : engagementScore >= eng.thresholds.low    ? 'low'
                        : engagementScore >= 0                     ? 'poor'
                        : 'negative';

        // Build event timeline
        let eventsHtml = '';
        if (events && events.length > 0) {
            eventsHtml = events.map(event => {
                const eventDate = new Date(event.created_at);
                const eventIcon = getEventIcon(event.type);
                const eventClass = `event-${event.type}`;
                const urlInfo = event.url ? `<br><small>URL: <a href="${event.url}" target="_blank">${event.url}</a></small>` : '';

                return `
                    <div class="event-item ${eventClass}">
                        <div class="event-icon">${eventIcon}</div>
                        <div class="event-details">
                            <div class="event-type">${event.type.charAt(0).toUpperCase() + event.type.slice(1)}</div>
                            <div class="event-date">${eventDate.toLocaleString()}</div>
                            ${event.subject ? `<div class="event-subject">${event.subject}</div>` : ''}
                            ${urlInfo}
                        </div>
                    </div>
                `;
            }).join('');
        } else {
            eventsHtml = '<p class="no-events">No email events found for this subscriber in the last 90 days.</p>';
        }

        const html = `
            <div class="subscriber-detail-grid">
                <div class="subscriber-detail-main">
                    <div class="dpemail-card">
                        <div class="dpemail-card-header">
                            <h3>Basic Information</h3>
                        </div>
                        <div class="dpemail-card-body">
                            <div class="detail-row">
                                <div class="detail-label">Email:</div>
                                <div class="detail-value"><a href="mailto:${subscriber.email}">${subscriber.email}</a></div>
                            </div>
                            <div class="detail-row">
                                <div class="detail-label">Name:</div>
                                <div class="detail-value">${subscriber.first_name || ''} ${subscriber.last_name || ''}</div>
                            </div>
                            <div class="detail-row">
                                <div class="detail-label">Status:</div>
                                <div class="detail-value">
                                    <span class="dpemail-status-badge dpemail-status-${subscriber.status}">${subscriber.status}</span>
                                </div>
                            </div>
                            <div class="detail-row">
                                <div class="detail-label">Source:</div>
                                <div class="detail-value">${subscriber.source || 'Unknown'}</div>
                            </div>
                            <div class="detail-row">
                                <div class="detail-label">WordPress User:</div>
                                <div class="detail-value">${subscriber.user_id ? `ID: ${subscriber.user_id}` : '<em>Not linked</em>'}</div>
                            </div>
                            <div class="detail-row">
                                <div class="detail-label">Tags:</div>
                                <div class="detail-value">${tagsHtml}</div>
                            </div>
                        </div>
                    </div>

                    <div class="dpemail-card">
                        <div class="dpemail-card-header">
                            <h3>Engagement Summary (Last 90 Days)</h3>
                        </div>
                        <div class="dpemail-card-body">
                            <div class="engagement-stats-grid">
                                <div class="stat-box">
                                    <div class="stat-value">${eventCounts.sent || 0}</div>
                                    <div class="stat-label">Emails Sent</div>
                                </div>
                                <div class="stat-box">
                                    <div class="stat-value">${eventCounts.opened || 0}</div>
                                    <div class="stat-label">Opens</div>
                                </div>
                                <div class="stat-box">
                                    <div class="stat-value">${eventCounts.clicked || 0}</div>
                                    <div class="stat-label">Clicks</div>
                                </div>
                                <div class="stat-box">
                                    <div class="stat-value">${eventCounts.bounced || 0}</div>
                                    <div class="stat-label">Bounces</div>
                                </div>
                            </div>
                            <div class="detail-row" style="margin-top: 20px;">
                                <div class="detail-label">Engagement Score:</div>
                                <div class="detail-value">
                                    <div class="engagement-score-large">
                                        <span class="score engagement-tier-${engTier}">${engagementScore}</span>
                                        <div class="engagement-bar">
                                            <div class="engagement-fill engagement-tier-${engTier}" style="width: ${engPct.toFixed(1)}%"></div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    ${subscriber.total_orders > 0 ? `
                    <div class="dpemail-card">
                        <div class="dpemail-card-header">
                            <h3>E-commerce Data</h3>
                        </div>
                        <div class="dpemail-card-body">
                            <div class="detail-row">
                                <div class="detail-label">Total Orders:</div>
                                <div class="detail-value">${subscriber.total_orders || 0}</div>
                            </div>
                            <div class="detail-row">
                                <div class="detail-label">Lifetime Value:</div>
                                <div class="detail-value">$${parseFloat(subscriber.lifetime_value || 0).toFixed(2)}</div>
                            </div>
                            <div class="detail-row">
                                <div class="detail-label">Last Order:</div>
                                <div class="detail-value">${subscriber.last_order_date ? new Date(subscriber.last_order_date).toLocaleDateString() : 'Never'}</div>
                            </div>
                        </div>
                    </div>
                    ` : ''}
                </div>

                <div class="subscriber-detail-sidebar">
                    <div class="dpemail-card">
                        <div class="dpemail-card-header">
                            <h3>Activity Timeline</h3>
                        </div>
                        <div class="dpemail-card-body">
                            <div class="event-timeline">
                                ${eventsHtml}
                            </div>
                        </div>
                    </div>

                    <div class="dpemail-card">
                        <div class="dpemail-card-header">
                            <h3>Key Dates</h3>
                        </div>
                        <div class="dpemail-card-body">
                            <div class="detail-row">
                                <div class="detail-label">Created:</div>
                                <div class="detail-value">${createdDate}</div>
                            </div>
                            <div class="detail-row">
                                <div class="detail-label">Opt-in:</div>
                                <div class="detail-value">${subscriber.opt_in_date ? new Date(subscriber.opt_in_date).toLocaleDateString() : 'Unknown'}</div>
                            </div>
                            <div class="detail-row">
                                <div class="detail-label">Last Activity:</div>
                                <div class="detail-value">${lastActivity}</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        `;

        $('#subscriber-detail-content').html(html);
    }

    /**
     * Get icon for event type
     */
    function getEventIcon(eventType) {
        const icons = {
            'sent': '📧',
            'delivered': '✅',
            'opened': '👁️',
            'clicked': '🖱️',
            'bounced': '⚠️',
            'complained': '🚫',
            'unsubscribed': '👋'
        };
        return icons[eventType] || '📌';
    }


    /**
     * Load subscriber data for editing
     */
    function loadSubscriberData(subscriberId) {
        $.ajax({
            url: dpemailSubscribers.ajaxUrl,
            type: 'POST',
            data: {
                action: 'dpemail_get_subscriber',
                nonce: dpemailSubscribers.nonce,
                subscriber_id: subscriberId
            },
            success: function (response) {
                if (response.success) {
                    const subscriber = response.data;
                    $('#subscriber-id').val(subscriber.id);
                    $('#subscriber-email').val(subscriber.email);
                    $('#subscriber-first-name').val(subscriber.first_name);
                    $('#subscriber-last-name').val(subscriber.last_name);
                    $('#subscriber-status').val(subscriber.status);

                    // Set tags
                    $('input[name="tags[]"]').prop('checked', false);
                    if (subscriber.tags) {
                        subscriber.tags.forEach(function (tag) {
                            $('input[name="tags[]"][value="' + tag.id + '"]').prop('checked', true);
                        });
                    }
                }
            }
        });
    }

    /**
     * Save subscriber
     */
    function saveSubscriber() {
        const formData = subscriberForm.serialize();
        const action = $('#subscriber-id').val() ? 'dpemail_update_subscriber' : 'dpemail_add_subscriber';

        $.ajax({
            url: dpemailSubscribers.ajaxUrl,
            type: 'POST',
            data: formData + '&action=' + action + '&nonce=' + dpemailSubscribers.nonce,
            success: function (response) {
                if (response.success) {
                    closeSubscriberModal();
                    location.reload(); // Refresh the page to show changes
                } else {
                    alert('Error: ' + (response.data || 'An error occurred'));
                }
            },
            error: function () {
                alert('An error occurred while saving the subscriber.');
            }
        });
    }

    /**
     * Delete subscriber
     */
    function deleteSubscriber(subscriberId) {
        const requestData = {
            action: 'dpemail_delete_subscriber',
            nonce: dpemailSubscribers.nonce,
            subscriber_id: subscriberId
        };

        // Debug logging
        console.log('Delete subscriber request:', requestData);

        $.ajax({
            url: dpemailSubscribers.ajaxUrl,
            type: 'POST',
            data: requestData,
            success: function (response) {
                console.log('Delete subscriber response:', response);
                if (response.success) {
                    $('tr[data-subscriber-id="' + subscriberId + '"]').fadeOut(function () {
                        $(this).remove();
                    });
                } else {
                    alert('Error: ' + (response.data || 'Failed to delete subscriber'));
                }
            },
            error: function (xhr, status, error) {
                console.error('Delete subscriber error:', { xhr, status, error });
                console.error('Response text:', xhr.responseText);
                alert('Error: Failed to delete subscriber. Check console for details.');
            }
        });
    }

    /**
     * Get selected subscribers
     */
    function getSelectedSubscribers() {
        const selected = [];
        $('input[name="subscriber[]"]:checked').each(function () {
            selected.push($(this).val());
        });
        return selected;
    }

    /**
     * Update bulk actions state
     */
    function updateBulkActionsState() {
        const selectedCount = getSelectedSubscribers().length;
        $('#apply-bulk-action').prop('disabled', selectedCount === 0);
    }

    /**
     * Perform bulk action
     */
    function performBulkAction(action, subscriberIds, additionalData = {}) {
        const requestData = {
            action: 'dpemail_bulk_action_subscribers',
            nonce: dpemailSubscribers.nonce,
            bulk_action: action,
            subscriber_ids: subscriberIds,
            ...additionalData // Include additional data for tag actions
        };

        // Debug logging
        console.log('Bulk action request:', requestData);

        $.ajax({
            url: dpemailSubscribers.ajaxUrl,
            type: 'POST',
            data: requestData,
            success: function (response) {
                if (response.success) {
                    const results = response.data;
                    let message = `Bulk action completed successfully!\n`;
                    message += `Success: ${results.success}\n`;
                    message += `Failed: ${results.failed}\n`;

                    if (results.errors && results.errors.length > 0) {
                        message += `\nErrors:\n${results.errors.join('\n')}`;
                    }

                    if (results.warnings && results.warnings.length > 0) {
                        message += `\nWarnings:\n${results.warnings.join('\n')}`;
                    }

                    alert(message);

                    // Refresh the page to show changes
                    location.reload();
                } else {
                    alert('Error: ' + (response.data || 'Bulk action failed'));
                }
            },
            error: function (xhr, status, error) {
                console.error('Bulk action error:', { xhr, status, error });
                console.error('Response text:', xhr.responseText);
                alert('Error: Failed to perform bulk action. Please try again. Check console for details.');
            }
        });
    }

    /**
     * Add tag
     */
    function addTag() {
        const tagName = $('input[name="tag_name"]').val();
        const tagColor = $('input[name="tag_color"]').val();

        if (!tagName) {
            alert('Please enter a tag name.');
            return;
        }

        $.ajax({
            url: dpemailSubscribers.ajaxUrl,
            type: 'POST',
            data: {
                action: 'dpemail_add_tag',
                nonce: dpemailSubscribers.nonce,
                tag_name: tagName,
                tag_color: tagColor
            },
            success: function (response) {
                if (response.success) {
                    location.reload();
                } else {
                    alert('Error: ' + (response.data || 'Failed to add tag'));
                }
            }
        });
    }

    /**
     * Delete tag
     */
    function deleteTag(tagId) {
        $.ajax({
            url: dpemailSubscribers.ajaxUrl,
            type: 'POST',
            data: {
                action: 'dpemail_delete_tag',
                nonce: dpemailSubscribers.nonce,
                tag_id: tagId
            },
            success: function (response) {
                if (response.success) {
                    $('.tag-item[data-tag-id="' + tagId + '"]').fadeOut(function () {
                        $(this).remove();
                    });
                } else {
                    alert('Error: ' + (response.data || 'Failed to delete tag'));
                }
            }
        });
    }

    /**
     * Edit tag
     */
    function editTag(tagId, newName, newColor) {
        $.ajax({
            url: dpemailSubscribers.ajaxUrl,
            type: 'POST',
            data: {
                action: 'dpemail_edit_tag',
                nonce: dpemailSubscribers.nonce,
                tag_id: tagId,
                tag_name: newName,
                tag_color: newColor
            },
            success: function (response) {
                if (response.success) {
                    location.reload();
                } else {
                    alert('Error: ' + (response.data || 'Failed to update tag'));
                }
            }
        });
    }

    /**
     * Convert rgb() string to hex
     */
    function rgb2hex(rgb) {
        if (!rgb || rgb.indexOf('#') === 0) return rgb;
        var parts = rgb.match(/\d+/g);
        if (!parts || parts.length < 3) return '#0073aa';
        return '#' + parts.slice(0, 3).map(function (x) {
            return ('0' + parseInt(x).toString(16)).slice(-2);
        }).join('');
    }

    /**
     * Open segment creation modal
     */
    function openSegmentCreationModal() {
        const modal = $('<div class="dpemail-modal" id="segment-modal">').html(`
            <div class="dpemail-modal-content">
                <div class="dpemail-modal-header">
                    <h2>Create New Segment</h2>
                    <button class="dpemail-modal-close">&times;</button>
                </div>
                <div class="dpemail-modal-body">
                    <form id="segment-form">
                        <div class="dpemail-form-group">
                            <label for="segment-name">Segment Name *</label>
                            <input type="text" id="segment-name" name="segment_name" required>
                        </div>
                        
                        <div class="dpemail-form-group">
                            <label for="segment-description">Description</label>
                            <textarea id="segment-description" name="segment_description" rows="3"></textarea>
                        </div>
                        
                        <div class="dpemail-form-group">
                            <label>Segment Conditions</label>
                            <div class="segment-conditions">
                                <div class="condition-row">
                                    <select name="condition_field[]">
                                        <option value="status">Status</option>
                                        <option value="engagement_score">Engagement Score</option>
                                        <option value="created_at">Subscription Date</option>
                                        <option value="last_activity">Last Activity</option>
                                        <option value="total_orders">Total Orders</option>
                                        <option value="lifetime_value">Lifetime Value</option>
                                    </select>
                                    <select name="condition_operator[]">
                                        <option value="equals">Equals</option>
                                        <option value="not_equals">Not Equals</option>
                                        <option value="greater_than">Greater Than</option>
                                        <option value="less_than">Less Than</option>
                                        <option value="contains">Contains</option>
                                    </select>
                                    <input type="text" name="condition_value[]" placeholder="Value">
                                    <button type="button" class="button add-condition">+</button>
                                </div>
                            </div>
                        </div>
                        
                        <div class="dpemail-button-group dpemail-button-group-end">
                            <button type="button" class="button dpemail-modal-close">Cancel</button>
                            <button type="submit" class="button button-primary">Create Segment</button>
                        </div>
                    </form>
                </div>
            </div>
        `);

        $('body').append(modal);
        modal.show();

        // Handle form submission
        $('#segment-form').on('submit', function (e) {
            e.preventDefault();
            createSegment();
        });

        // Handle modal close
        $('.dpemail-modal-close').on('click', function () {
            modal.remove();
        });

        // Handle adding conditions
        $('.add-condition').on('click', function () {
            const conditionRow = $(this).closest('.condition-row').clone();
            conditionRow.find('input').val('');
            conditionRow.find('.add-condition').removeClass('add-condition').addClass('remove-condition').text('-');
            $('.segment-conditions').append(conditionRow);
        });

        // Handle removing conditions
        $(document).on('click', '.remove-condition', function () {
            $(this).closest('.condition-row').remove();
        });
    }

    /**
     * Create segment
     */
    function createSegment() {
        const formData = $('#segment-form').serialize();

        $.ajax({
            url: dpemailSubscribers.ajaxUrl,
            type: 'POST',
            data: formData + '&action=dpemail_create_segment&nonce=' + dpemailSubscribers.nonce,
            success: function (response) {
                if (response.success) {
                    $('#segment-modal').remove();
                    location.reload();
                } else {
                    alert('Error: ' + (response.data || 'Failed to create segment'));
                }
            },
            error: function () {
                alert('An error occurred while creating the segment.');
            }
        });
    }

    /**
     * Edit segment
     */
    function editSegment(segmentId) {
        // Get segment data first
        $.ajax({
            url: dpemailSubscribers.ajaxUrl,
            type: 'POST',
            data: {
                action: 'dpemail_get_segment',
                segment_id: segmentId,
                nonce: dpemailSubscribers.nonce
            },
            success: function (response) {
                if (response.success) {
                    openSegmentEditModal(response.data);
                } else {
                    alert('Error: ' + (response.data || 'Failed to load segment'));
                }
            },
            error: function () {
                alert('An error occurred while loading the segment.');
            }
        });
    }

    /**
     * Open segment edit modal
     */
    function openSegmentEditModal(segment) {
        const modal = $('<div class="dpemail-modal" id="segment-edit-modal">').html(`
            <div class="dpemail-modal-content">
                <div class="dpemail-modal-header">
                    <h2>Edit Segment</h2>
                    <button class="dpemail-modal-close">&times;</button>
                </div>
                <div class="dpemail-modal-body">
                    <form id="segment-edit-form">
                        <input type="hidden" name="segment_id" value="${segment.id}">
                        <div class="dpemail-form-group">
                            <label for="segment-name-edit">Segment Name *</label>
                            <input type="text" id="segment-name-edit" name="segment_name" value="${segment.name}" required>
                        </div>
                        
                        <div class="dpemail-form-group">
                            <label for="segment-description-edit">Description</label>
                            <textarea id="segment-description-edit" name="segment_description" rows="3">${segment.description || ''}</textarea>
                        </div>
                        
                        <div class="dpemail-form-group">
                            <label>Segment Conditions</label>
                            <div class="segment-conditions">
                                ${renderConditions(segment.conditions)}
                            </div>
                        </div>
                        
                        <div class="dpemail-button-group dpemail-button-group-end">
                            <button type="button" class="button dpemail-modal-close">Cancel</button>
                            <button type="submit" class="button button-primary">Update Segment</button>
                        </div>
                    </form>
                </div>
            </div>
        `);

        $('body').append(modal);
        modal.show();

        // Handle form submission
        $('#segment-edit-form').on('submit', function (e) {
            e.preventDefault();
            updateSegment();
        });

        // Handle modal close
        $('.dpemail-modal-close').on('click', function () {
            modal.remove();
        });

        // Handle adding conditions
        $('.add-condition').on('click', function () {
            const conditionRow = $(this).closest('.condition-row').clone();
            conditionRow.find('input').val('');
            conditionRow.find('.add-condition').removeClass('add-condition').addClass('remove-condition').text('-');
            $('.segment-conditions').append(conditionRow);
        });

        // Handle removing conditions
        $(document).on('click', '.remove-condition', function () {
            $(this).closest('.condition-row').remove();
        });
    }

    /**
     * Render conditions for edit modal
     */
    function renderConditions(conditions) {
        if (!conditions || conditions.length === 0) {
            return `
                <div class="condition-row">
                    <select name="condition_field[]">
                        <option value="status">Status</option>
                        <option value="engagement_score">Engagement Score</option>
                        <option value="created_at">Subscription Date</option>
                        <option value="last_activity">Last Activity</option>
                        <option value="total_orders">Total Orders</option>
                        <option value="lifetime_value">Lifetime Value</option>
                    </select>
                    <select name="condition_operator[]">
                        <option value="equals">Equals</option>
                        <option value="not_equals">Not Equals</option>
                        <option value="greater_than">Greater Than</option>
                        <option value="less_than">Less Than</option>
                        <option value="contains">Contains</option>
                    </select>
                    <input type="text" name="condition_value[]" placeholder="Value">
                    <button type="button" class="button add-condition">+</button>
                </div>
            `;
        }

        return conditions.map((condition, index) => `
            <div class="condition-row">
                <select name="condition_field[]">
                    <option value="status" ${condition.field === 'status' ? 'selected' : ''}>Status</option>
                    <option value="engagement_score" ${condition.field === 'engagement_score' ? 'selected' : ''}>Engagement Score</option>
                    <option value="created_at" ${condition.field === 'created_at' ? 'selected' : ''}>Subscription Date</option>
                    <option value="last_activity" ${condition.field === 'last_activity' ? 'selected' : ''}>Last Activity</option>
                    <option value="total_orders" ${condition.field === 'total_orders' ? 'selected' : ''}>Total Orders</option>
                    <option value="lifetime_value" ${condition.field === 'lifetime_value' ? 'selected' : ''}>Lifetime Value</option>
                </select>
                <select name="condition_operator[]">
                    <option value="equals" ${condition.operator === 'equals' ? 'selected' : ''}>Equals</option>
                    <option value="not_equals" ${condition.operator === 'not_equals' ? 'selected' : ''}>Not Equals</option>
                    <option value="greater_than" ${condition.operator === 'greater_than' ? 'selected' : ''}>Greater Than</option>
                    <option value="less_than" ${condition.operator === 'less_than' ? 'selected' : ''}>Less Than</option>
                    <option value="contains" ${condition.operator === 'contains' ? 'selected' : ''}>Contains</option>
                </select>
                <input type="text" name="condition_value[]" value="${condition.value}" placeholder="Value">
                <button type="button" class="button ${index === 0 ? 'add-condition' : 'remove-condition'}">${index === 0 ? '+' : '-'}</button>
            </div>
        `).join('');
    }

    /**
     * Update segment
     */
    function updateSegment() {
        const formData = $('#segment-edit-form').serialize();

        $.ajax({
            url: dpemailSubscribers.ajaxUrl,
            type: 'POST',
            data: formData + '&action=dpemail_update_segment&nonce=' + dpemailSubscribers.nonce,
            success: function (response) {
                if (response.success) {
                    $('#segment-edit-modal').remove();
                    location.reload();
                } else {
                    alert('Error: ' + (response.data || 'Failed to update segment'));
                }
            },
            error: function () {
                alert('An error occurred while updating the segment.');
            }
        });
    }

    /**
     * View segment subscribers
     */
    function viewSegmentSubscribers(segmentId) {
        $.ajax({
            url: dpemailSubscribers.ajaxUrl,
            type: 'POST',
            data: {
                action: 'dpemail_get_segment_subscribers',
                segment_id: segmentId,
                nonce: dpemailSubscribers.nonce
            },
            success: function (response) {
                if (response.success) {
                    openSegmentSubscribersModal(response.data);
                } else {
                    alert('Error: ' + (response.data || 'Failed to load segment subscribers'));
                }
            },
            error: function () {
                alert('An error occurred while loading segment subscribers.');
            }
        });
    }

    /**
     * Open segment subscribers modal
     */
    function openSegmentSubscribersModal(data) {
        const modal = $('<div class="dpemail-modal" id="segment-subscribers-modal">').html(`
            <div class="dpemail-modal-content">
                <div class="dpemail-modal-header">
                    <h2>Segment Subscribers: ${data.segment.name}</h2>
                    <button class="dpemail-modal-close">&times;</button>
                </div>
                <div class="dpemail-modal-body">
                    <p><strong>Total Subscribers:</strong> ${data.subscribers.length}</p>
                    <div class="dpemail-table-container">
                        <table class="wp-list-table widefat fixed striped">
                            <thead>
                                <tr>
                                    <th>Email</th>
                                    <th>Name</th>
                                    <th>Status</th>
                                    <th>Engagement</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${data.subscribers.map(subscriber => `
                                    <tr>
                                        <td>${subscriber.email}</td>
                                        <td>${subscriber.first_name} ${subscriber.last_name}</td>
                                        <td><span class="dpemail-status-badge dpemail-status-${subscriber.status}">${subscriber.status}</span></td>
                                        <td>${subscriber.engagement_score}/${(dpemailSubscribers.engagement || {cap:100}).cap}</td>
                                    </tr>
                                `).join('')}
                            </tbody>
                        </table>
                    </div>
                    <div class="dpemail-button-group dpemail-button-group-end">
                        <button type="button" class="button dpemail-modal-close">Close</button>
                    </div>
                </div>
            </div>
        `);

        $('body').append(modal);
        modal.show();

        // Handle modal close
        $('.dpemail-modal-close').on('click', function () {
            modal.remove();
        });
    }

    /**
     * Delete segment
     */
    function deleteSegment(segmentId) {
        $.ajax({
            url: dpemailSubscribers.ajaxUrl,
            type: 'POST',
            data: {
                action: 'dpemail_delete_segment',
                segment_id: segmentId,
                nonce: dpemailSubscribers.nonce
            },
            success: function (response) {
                if (response.success) {
                    location.reload();
                } else {
                    alert('Error: ' + (response.data || 'Failed to delete segment'));
                }
            },
            error: function () {
                alert('An error occurred while deleting the segment.');
            }
        });
    }

    // Verify All Unverified button
    $('#verify-all-unverified').on('click', function () {
        if (!confirm('This will verify all unverified subscriber emails via Zeruh. This may take a while for large lists. Continue?')) {
            return;
        }

        var button = $(this);
        var progressSpan = $('#verify-progress');
        var totalVerified = 0;
        var totalFailed = 0;
        var totalUndeliverable = 0;

        button.prop('disabled', true);
        progressSpan.show().text('Starting verification...');

        function runBatch(offset) {
            $.ajax({
                url: dpemailSubscribers.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'dpemail_verify_all_unverified',
                    nonce: dpemailSubscribers.nonce,
                    offset: offset
                },
                success: function (response) {
                    if (response.success) {
                        var data = response.data;

                        if (data.done && data.total === 0) {
                            progressSpan.text('All emails already verified!');
                            button.prop('disabled', false);
                            return;
                        }

                        totalVerified += data.batch_verified || 0;
                        totalFailed += data.batch_failed || 0;
                        totalUndeliverable += data.batch_undeliverable || 0;

                        var progressText = 'Verified: ' + totalVerified;
                        if (data.remaining > 0) {
                            progressText += ' | Remaining: ' + data.remaining;
                        }
                        progressSpan.text(progressText);

                        if (!data.done) {
                            runBatch(data.next_offset);
                        } else {
                            var summary = 'Verification complete! ';
                            summary += 'Verified: ' + totalVerified;
                            if (totalFailed > 0) summary += ' | Failed: ' + totalFailed;
                            if (totalUndeliverable > 0) summary += ' | Undeliverable: ' + totalUndeliverable;
                            progressSpan.text(summary);
                            button.prop('disabled', false);

                            // Reload after a short delay to update badges
                            setTimeout(function () { location.reload(); }, 2000);
                        }
                    } else {
                        progressSpan.text('Error: ' + (response.data || 'Verification failed'));
                        button.prop('disabled', false);
                    }
                },
                error: function () {
                    progressSpan.text('Server error during verification. Please try again.');
                    button.prop('disabled', false);
                }
            });
        }

        runBatch(0);
    });

    // Initialize bulk actions state
    updateBulkActionsState();
});