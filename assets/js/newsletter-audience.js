/**
 * Newsletter Audience & Sending Pane
 * Modern React-based audience selection interface for newsletter editor
 * Integrates with WordPress block editor plugin sidebar
 */

(function($) {
    'use strict';

    // Check if React and WordPress components are available
    if (typeof wp === 'undefined' || !wp.element || !wp.components || !wp.editPost || !wp.plugins) {
        console.error('DpemailWP: WordPress editor APIs not available for audience pane');
        return;
    }

    const { createElement: e, useState, useEffect, Fragment } = wp.element;
    const { Panel, PanelBody, PanelRow, RadioControl, SelectControl, TextareaControl, 
            DateTimePicker, Button, CheckboxControl, SearchControl, Spinner, Notice } = wp.components;
    const { PluginSidebar, PluginSidebarMoreMenuItem } = wp.editor || wp.editPost;
    const { registerPlugin } = wp.plugins;
    const { __ } = wp.i18n;

    /**
     * Main Audience Pane Component
     */
    function AudiencePane() {
        // Normalize initial settings data types
        const normalizeSettings = (rawSettings) => {
            const normalized = { ...rawSettings };
            
            // Ensure arrays exist and contain strings for consistent comparison
            normalized.selected_tags = (normalized.selected_tags || []).map(id => id.toString());
            normalized.selected_segments = (normalized.selected_segments || []).map(id => id.toString());
            normalized.selected_subscribers = (normalized.selected_subscribers || []).map(id => id.toString());
            
            
            return normalized;
        };
        
        // State management
        const [settings, setSettings] = useState(normalizeSettings(dpemailAudience.data.currentSettings));
        const [audienceCounts, setAudienceCounts] = useState(dpemailAudience.data.audienceCounts);
        const [availableTags, setAvailableTags] = useState(dpemailAudience.data.availableTags);
        const [availableSegments, setAvailableSegments] = useState(dpemailAudience.data.availableSegments);
        const [availableSubscribers, setAvailableSubscribers] = useState(dpemailAudience.data.availableSubscribers);
        const [isLoading, setIsLoading] = useState(false);
        const [error, setError] = useState(null);
        const [searchTerm, setSearchTerm] = useState('');
        const [searchResults, setSearchResults] = useState(null); // null = use preloaded list
        const [isSearching, setIsSearching] = useState(false);

        // Server-side subscriber search (debounced). Runs when the term has
        // 2+ chars so larger lists than the preloaded batch remain searchable.
        useEffect(() => {
            const term = searchTerm.trim();
            if (term.length < 2) {
                setSearchResults(null);
                return;
            }
            setIsSearching(true);
            const handle = setTimeout(() => {
                $.ajax({
                    url: dpemailAudience.ajaxUrl,
                    type: 'POST',
                    data: {
                        action: 'dpemail_search_subscribers',
                        nonce: dpemailAudience.nonce,
                        term: term,
                    },
                    success: function (response) {
                        setIsSearching(false);
                        if (response && response.success) {
                            setSearchResults(response.data.subscribers || []);
                        }
                    },
                    error: function () {
                        setIsSearching(false);
                    },
                });
            }, 300);
            return () => clearTimeout(handle);
        }, [searchTerm]);

        // Update settings and save to post meta
        const updateSetting = (key, value) => {
            const newSettings = { ...settings, [key]: value };
            setSettings(newSettings);
            saveSettings(newSettings);
        };

        // Save settings via AJAX
        const saveSettings = (newSettings) => {
            setIsLoading(true);
            setError(null);
            
            console.log('DpemailWP: Saving audience settings', {
                postId: dpemailAudience.data.postId,
                settings: newSettings,
                timestamp: new Date().toISOString()
            });
            
            // Convert nested objects/arrays to a format WordPress can handle
            const formData = {
                action: 'dpemail_save_audience_settings',
                post_id: dpemailAudience.data.postId,
                nonce: dpemailAudience.nonce
            };
            
            // Flatten settings array for form submission
            if (newSettings.send_to && Array.isArray(newSettings.send_to)) {
                newSettings.send_to.forEach((value, index) => {
                    formData['settings[send_to][' + index + ']'] = value;
                });
            } else if (newSettings.send_to) {
                formData['settings[send_to]'] = newSettings.send_to;
            }
            
            if (newSettings.selected_tags && Array.isArray(newSettings.selected_tags)) {
                newSettings.selected_tags.forEach((tagId, index) => {
                    formData['settings[selected_tags][' + index + ']'] = tagId;
                });
            }
            
            if (newSettings.selected_segments && Array.isArray(newSettings.selected_segments)) {
                newSettings.selected_segments.forEach((segmentId, index) => {
                    formData['settings[selected_segments][' + index + ']'] = segmentId;
                });
            }
            
            if (newSettings.selected_subscribers && Array.isArray(newSettings.selected_subscribers)) {
                newSettings.selected_subscribers.forEach((subscriberId, index) => {
                    formData['settings[selected_subscribers][' + index + ']'] = subscriberId;
                });
            }
            
            if (newSettings.custom_list !== undefined) {
                formData['settings[custom_list]'] = newSettings.custom_list;
            }
            
            if (newSettings.schedule_send !== undefined) {
                formData['settings[schedule_send]'] = newSettings.schedule_send ? '1' : '0';
            }
            
            if (newSettings.scheduled_date !== undefined) {
                formData['settings[scheduled_date]'] = newSettings.scheduled_date;
            }
            
            $.ajax({
                url: dpemailAudience.ajaxUrl,
                type: 'POST',
                data: formData,
                success: function(response) {
                    setIsLoading(false);
                    console.log('DpemailWP: Save response received', response);
                    
                    if (response.success) {
                        // Update audience counts if they changed
                        if (response.data.audienceCounts) {
                            setAudienceCounts(response.data.audienceCounts);
                        }
                        
                        // Log verification data
                        if (response.data.verification) {
                            console.log('DpemailWP: Save verification', response.data.verification);
                            
                            // Update local state with the verified saved data to ensure UI consistency
                            const verifiedSettings = {
                                send_to: response.data.verification.send_to_saved || newSettings.send_to,
                                selected_tags: response.data.verification.tags_saved || [],
                                selected_segments: response.data.verification.segments_saved || [],
                                selected_subscribers: response.data.verification.subscribers_saved || [],
                                custom_list: newSettings.custom_list,
                                schedule_send: newSettings.schedule_send,
                                scheduled_date: newSettings.scheduled_date
                            };
                            
                            // Convert arrays to strings for consistency
                            if (Array.isArray(verifiedSettings.selected_tags)) {
                                verifiedSettings.selected_tags = verifiedSettings.selected_tags.map(id => id.toString());
                            }
                            if (Array.isArray(verifiedSettings.selected_segments)) {
                                verifiedSettings.selected_segments = verifiedSettings.selected_segments.map(id => id.toString());
                            }
                            if (Array.isArray(verifiedSettings.selected_subscribers)) {
                                verifiedSettings.selected_subscribers = verifiedSettings.selected_subscribers.map(id => id.toString());
                            }
                            
                            // Update state with verified data
                            setSettings(verifiedSettings);
                            console.log('DpemailWP: Updated local state with verified data', verifiedSettings);
                        }
                        
                        // Force refresh of the WordPress editor to show updated meta
                        if (wp.data && wp.data.dispatch) {
                            const editPost = wp.data.dispatch('core/editor');
                            if (editPost && editPost.editPost) {
                                // Trigger a soft refresh of the post data
                                editPost.editPost({ meta: { _audience_update_timestamp: Date.now() } });
                            }
                        }
                        
                        // Clear any previous errors
                        setError(null);
                    } else {
                        const errorMessage = response.data || 'Failed to save settings';
                        console.error('DpemailWP: Save failed', errorMessage);
                        setError(errorMessage);
                    }
                },
                error: function(xhr, status, error) {
                    setIsLoading(false);
                    const errorMessage = 'Network error while saving settings: ' + error;
                    console.error('DpemailWP: AJAX error', {
                        status: status,
                        error: error,
                        response: xhr.responseText
                    });
                    setError(errorMessage);
                }
            });
        };

        // Refresh audience data
        const refreshAudienceData = () => {
            setIsLoading(true);
            
            $.ajax({
                url: dpemailAudience.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'dpemail_refresh_audience_data',
                    post_id: dpemailAudience.data.postId,
                    nonce: dpemailAudience.nonce
                },
                success: function(response) {
                    setIsLoading(false);
                    if (response.success) {
                        setAvailableTags(response.data.tags);
                        setAvailableSegments(response.data.segments);
                        setAvailableSubscribers(response.data.subscribers);
                        setAudienceCounts(response.data.audienceCounts);
                    } else {
                        setError(response.data || 'Failed to refresh data');
                    }
                },
                error: function() {
                    setIsLoading(false);
                    setError('Network error while refreshing data');
                }
            });
        };

        // When a server-side search is active (2+ chars), use those results.
        // Otherwise, filter the preloaded batch client-side.
        const filteredSubscribers = searchResults !== null
            ? searchResults
            : availableSubscribers.filter(subscriber =>
                subscriber.email.toLowerCase().includes(searchTerm.toLowerCase()) ||
                (subscriber.first_name && subscriber.first_name.toLowerCase().includes(searchTerm.toLowerCase())) ||
                (subscriber.last_name && subscriber.last_name.toLowerCase().includes(searchTerm.toLowerCase()))
            );

        // Audience selection options (now as checkboxes)
        const audienceOptions = [
            { 
                label: `${__('All Users', 'dp-email-newsletter')} (${audienceCounts.all_users || 0})`, 
                value: 'all_users' 
            },
            { 
                label: `${__('All Subscribers (active only)', 'dp-email-newsletter')} (${audienceCounts.subscribers || 0})`, 
                value: 'subscribers' 
            },
            { 
                label: `${__('Active Subscribers', 'dp-email-newsletter')} (${audienceCounts.active_subscribers || 0})`, 
                value: 'active_subscribers' 
            },
            { 
                label: __('Selected Tags', 'dp-email-newsletter'), 
                value: 'tags' 
            },
            { 
                label: __('Selected Segments', 'dp-email-newsletter'), 
                value: 'segments' 
            },
            { 
                label: __('Individual Subscribers', 'dp-email-newsletter'), 
                value: 'individual_subscribers' 
            }
        ];

        // Add WooCommerce option if available
        if (audienceCounts.customers) {
            audienceOptions.splice(3, 0, {
                label: `${__('WooCommerce Customers', 'dp-email-newsletter')} (${audienceCounts.customers})`,
                value: 'customers'
            });
        }

        // Convert send_to to array for multiple selections
        const selectedAudiences = Array.isArray(settings.send_to) 
            ? settings.send_to 
            : settings.send_to ? [settings.send_to] : [];

        return e(Fragment, {},
            // Error notice
            error && e(Notice, {
                status: 'error',
                onRemove: () => setError(null)
            }, error),

            // Loading indicator
            isLoading && e('div', { className: 'dpemail-loading-overlay' },
                e(Spinner),
                e('span', {}, __('Saving...', 'dp-email-newsletter'))
            ),

            // Main audience selection panel
            e(Panel, {},
                e(PanelBody, {
                    title: __('Audience Selection', 'dp-email-newsletter'),
                    initialOpen: true
                },
                    e(PanelRow, {},
                        e('div', { className: 'dpemail-audience-selection' },
                            e('h4', { style: { marginBottom: '12px' } }, __('Send To', 'dp-email-newsletter')),
                            e('p', { className: 'description', style: { marginBottom: '12px' } }, __('Newsletters only go to subscribers whose status is Active. An email address held in Subscribers as pending, lead, unsubscribed, bounced or complained is left out of every audience, including All Users and WooCommerce Customers. The counts shown are before those addresses are removed.', 'dp-email-newsletter')),
                            audienceOptions.map(option => 
                                e(CheckboxControl, {
                                    key: option.value,
                                    label: option.label,
                                    checked: selectedAudiences.includes(option.value),
                                    onChange: (checked) => {
                                        const newAudiences = checked 
                                            ? [...selectedAudiences, option.value]
                                            : selectedAudiences.filter(audience => audience !== option.value);
                                        updateSetting('send_to', newAudiences);
                                    }
                                })
                            )
                        )
                    ),

                    // Tags selection (when tags is selected)
                    selectedAudiences.includes('tags') && e(PanelRow, {},
                        e('div', { className: 'dpemail-tags-selection' },
                            e('h4', {}, __('Select Tags', 'dp-email-newsletter')),
                            availableTags.map(tag => 
                                e(CheckboxControl, {
                                    key: tag.id,
                                    label: `${tag.name} (${tag.subscriber_count || 0} subscribers)`,
                                    checked: settings.selected_tags.includes(tag.id.toString()) || settings.selected_tags.includes(tag.id),
                                    onChange: (checked) => {
                                        const selectedTags = checked 
                                            ? [...settings.selected_tags.filter(id => id != tag.id && id != tag.id.toString()), tag.id.toString()]
                                            : settings.selected_tags.filter(id => id != tag.id && id != tag.id.toString());
                                        updateSetting('selected_tags', selectedTags);
                                    }
                                })
                            )
                        )
                    ),

                    // Segments selection (when segments is selected)
                    selectedAudiences.includes('segments') && e(PanelRow, {},
                        e('div', { className: 'dpemail-segments-selection' },
                            e('h4', {}, __('Select Segments', 'dp-email-newsletter')),
                            availableSegments.map(segment => 
                                e(CheckboxControl, {
                                    key: segment.id,
                                    label: `${segment.name} (${segment.subscriber_count || 0} subscribers)`,
                                    help: segment.description,
                                    checked: settings.selected_segments.includes(segment.id.toString()) || settings.selected_segments.includes(segment.id),
                                    onChange: (checked) => {
                                        const selectedSegments = checked 
                                            ? [...settings.selected_segments.filter(id => id != segment.id && id != segment.id.toString()), segment.id.toString()]
                                            : settings.selected_segments.filter(id => id != segment.id && id != segment.id.toString());
                                        updateSetting('selected_segments', selectedSegments);
                                    }
                                })
                            )
                        )
                    ),

                    // Individual subscribers selection (when individual_subscribers is selected)
                    selectedAudiences.includes('individual_subscribers') && e(PanelRow, {},
                        e('div', { className: 'dpemail-subscribers-selection' },
                            e('h4', {}, __('Select Individual Subscribers', 'dp-email-newsletter')),
                            e(SearchControl, {
                                value: searchTerm,
                                onChange: setSearchTerm,
                                placeholder: __('Search subscribers by email or name...', 'dp-email-newsletter')
                            }),
                            e('div', { className: 'dpemail-subscribers-list', style: { maxHeight: '300px', overflowY: 'auto' } },
                                filteredSubscribers.slice(0, 50).map(subscriber => 
                                    e(CheckboxControl, {
                                        key: subscriber.id,
                                        label: `${subscriber.email} ${subscriber.first_name ? `(${subscriber.first_name} ${subscriber.last_name})` : ''} - Score: ${subscriber.engagement_score || 0}`,
                                        checked: settings.selected_subscribers.includes(subscriber.id.toString()) || settings.selected_subscribers.includes(subscriber.id),
                                        onChange: (checked) => {
                                            const selectedSubscribers = checked 
                                                ? [...settings.selected_subscribers.filter(id => id != subscriber.id && id != subscriber.id.toString()), subscriber.id.toString()]
                                                : settings.selected_subscribers.filter(id => id != subscriber.id && id != subscriber.id.toString());
                                            updateSetting('selected_subscribers', selectedSubscribers);
                                        }
                                    })
                                )
                            ),
                            isSearching && e('p', { style: { fontStyle: 'italic' } },
                                __('Searching…', 'dp-email-newsletter')
                            ),
                            !isSearching && searchResults !== null && filteredSubscribers.length === 0 && e('p', { style: { fontStyle: 'italic' } },
                                __('No subscribers match that search.', 'dp-email-newsletter')
                            ),
                            !isSearching && searchResults === null && filteredSubscribers.length > 50 && e('p', { style: { fontStyle: 'italic' } },
                                __('Showing first 50 of preloaded subscribers. Type 2+ characters to search all subscribers.', 'dp-email-newsletter')
                            )
                        )
                    ),

                    // Refresh button
                    e(PanelRow, {},
                        e(Button, {
                            variant: 'secondary',
                            onClick: refreshAudienceData,
                            disabled: isLoading
                        }, __('Refresh Audience Data', 'dp-email-newsletter'))
                    )
                )
            )
        );
    }

    /**
     * Newsletter Audience Plugin Sidebar Component
     */
    function NewsletterAudienceSidebar() {
        return e(PluginSidebar, {
            name: 'newsletter-audience-sidebar',
            title: __('Audience', 'dp-email-newsletter'),
            icon: 'groups'
        },
            e(AudiencePane)
        );
    }

    /**
     * Newsletter Audience Plugin with Menu Item
     */
    function NewsletterAudiencePlugin() {
        return e(Fragment, {},
            e(PluginSidebarMoreMenuItem, {
                target: 'newsletter-audience-sidebar',
                icon: 'groups'
            }, __('Audience', 'dp-email-newsletter')),
            e(NewsletterAudienceSidebar)
        );
    }

    /**
     * Initialize the audience pane
     */
    window.DpemailAudiencePane = {
        init: function() {
            try {
                // Wait for editor to be ready with retry mechanism
                let retryCount = 0;
                const maxRetries = 20;
                
                const waitForEditor = () => {
                    const editor = wp.data?.select('core/editor');
                    const postType = editor?.getCurrentPostType();
                    
                    console.log('DpemailWP: Initializing audience pane for post type:', postType, `(attempt ${retryCount + 1})`);
                    
                    if (postType === 'dpemail_newsletter') {
                        // Register the plugin sidebar
                        registerPlugin('dpemail-newsletter-audience', {
                            render: NewsletterAudiencePlugin,
                            icon: 'groups'
                        });
                        
                        console.log('DpemailWP: Newsletter audience sidebar registered successfully');
                        return true;
                    } else if (postType === null && retryCount < maxRetries) {
                        // Post type not ready yet, retry
                        retryCount++;
                        setTimeout(waitForEditor, 250);
                        return false;
                    } else if (postType !== 'dpemail_newsletter') {
                        console.log('DpemailWP: Not a newsletter post type, skipping audience pane');
                        return true;
                    }
                };
                
                waitForEditor();
                
            } catch (error) {
                console.error('DpemailWP: Error initializing audience pane:', error);
            }
        }
    };

})(jQuery);