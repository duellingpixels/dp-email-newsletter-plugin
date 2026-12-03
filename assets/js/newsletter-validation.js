/**
 * Newsletter Pre-Publish Validation Panel
 * Shows validation checks and audience summary before publishing
 */

(function($) {
    'use strict';

    // Check if React and WordPress components are available
    if (typeof wp === 'undefined' || !wp.element || !wp.components || !wp.plugins) {
        console.error('DpemailWP: WordPress editor APIs not available for validation panel');
        return;
    }
    
    if (!wp.editPost && !wp.editor) {
        console.error('DpemailWP: Neither wp.editPost nor wp.editor available for validation panel');
        return;
    }

    const { createElement: e, useState, useEffect, Fragment } = wp.element;
    const { Panel, PanelBody, PanelRow, Button, Spinner, Notice } = wp.components;
    const { PluginPrePublishPanel } = wp.editor || wp.editPost;
    const { registerPlugin } = wp.plugins;
    const { useSelect } = wp.data;
    const { __, sprintf } = wp.i18n;

    /**
     * Newsletter Validation Panel Component
     */
    function NewsletterValidationPanel() {
        const [audienceData, setAudienceData] = useState(null);
        const [validationErrors, setValidationErrors] = useState([]);
        const [isLoading, setIsLoading] = useState(true);

        // Get post data from WordPress
        const { postType, postId, postTitle } = useSelect((select) => {
            const editor = select('core/editor');
            return {
                postType: editor.getCurrentPostType(),
                postId: editor.getCurrentPostId(),
                postTitle: editor.getEditedPostAttribute('title')
            };
        });

        // Load audience and validation data
        useEffect(() => {
            if (postType === 'dpemail_newsletter' && postId) {
                loadValidationData();
            }
        }, [postType, postId]);

        const loadValidationData = () => {
            setIsLoading(true);
            
            $.ajax({
                url: dpemailValidation.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'dpemail_get_validation_data',
                    post_id: postId,
                    nonce: dpemailValidation.nonce
                },
                success: function(response) {
                    setIsLoading(false);
                    if (response.success) {
                        setAudienceData(response.data.audience);
                        setValidationErrors(response.data.validation_errors);
                    }
                },
                error: function() {
                    setIsLoading(false);
                }
            });
        };

        // Don't render if not a newsletter
        if (postType !== 'dpemail_newsletter') {
            return null;
        }

        // Get subject line from DOM (since it's in a meta box)
        const getSubjectLine = () => {
            const subjectInput = document.getElementById('dpemail_subject');
            return subjectInput ? subjectInput.value.trim() : '';
        };

        const subjectLine = getSubjectLine();
        const hasSubject = subjectLine.length > 0 || postTitle.length > 0;

        return e(Fragment, {},
            e('div', { className: 'dpemail-validation-panel' },
                e('h3', { style: { marginBottom: '15px', fontSize: '16px' } }, 
                    __('Newsletter Pre-Publish Check', 'dp-email-newsletter')
                ),
                
                // Loading state
                isLoading && e('div', { style: { textAlign: 'center', padding: '10px' } },
                    e(Spinner),
                    e('span', { style: { marginLeft: '8px' } }, __('Loading validation...', 'dp-email-newsletter'))
                ),

                // Validation checks
                !isLoading && e('div', { className: 'validation-checks' },
                    // Subject line check
                    e('div', { 
                        className: 'validation-item',
                        style: { 
                            padding: '8px 12px',
                            marginBottom: '8px',
                            borderRadius: '4px',
                            border: '1px solid ' + (hasSubject ? '#00a32a' : '#d63638'),
                            backgroundColor: hasSubject ? '#f0f8f0' : '#fef7f7'
                        }
                    },
                        e('div', { style: { display: 'flex', alignItems: 'center' } },
                            e('span', { 
                                style: { 
                                    marginRight: '8px',
                                    fontSize: '16px',
                                    color: hasSubject ? '#00a32a' : '#d63638'
                                }
                            }, hasSubject ? '✓' : '✗'),
                            e('strong', {}, __('Subject Line', 'dp-email-newsletter')),
                            !hasSubject && e('span', { 
                                style: { marginLeft: '8px', color: '#d63638', fontSize: '13px' } 
                            }, __('Required', 'dp-email-newsletter'))
                        ),
                        hasSubject && e('div', { style: { fontSize: '13px', marginTop: '4px', color: '#666' } },
                            subjectLine || sprintf(__('Will use post title: "%s"', 'dp-email-newsletter'), postTitle)
                        )
                    ),

                    // Audience check
                    audienceData && e('div', { 
                        className: 'validation-item',
                        style: { 
                            padding: '8px 12px',
                            marginBottom: '8px',
                            borderRadius: '4px',
                            border: '1px solid ' + (audienceData.recipient_count > 0 ? '#00a32a' : '#d63638'),
                            backgroundColor: audienceData.recipient_count > 0 ? '#f0f8f0' : '#fef7f7'
                        }
                    },
                        e('div', { style: { display: 'flex', alignItems: 'center' } },
                            e('span', { 
                                style: { 
                                    marginRight: '8px',
                                    fontSize: '16px',
                                    color: audienceData.recipient_count > 0 ? '#00a32a' : '#d63638'
                                }
                            }, audienceData.recipient_count > 0 ? '✓' : '✗'),
                            e('strong', {}, __('Audience Selected', 'dp-email-newsletter'))
                        ),
                        e('div', { style: { fontSize: '13px', marginTop: '4px', color: '#666' } },
                            audienceData.recipient_count > 0 
                                ? sprintf(__('%d recipients: %s', 'dp-email-newsletter'), audienceData.recipient_count, audienceData.summary)
                                : __('No audience selected', 'dp-email-newsletter')
                        )
                    )
                ),

                // Overall status
                !isLoading && e('div', { 
                    style: { 
                        marginTop: '15px',
                        padding: '12px',
                        borderRadius: '4px',
                        backgroundColor: (hasSubject && audienceData?.recipient_count > 0) ? '#e7f3ff' : '#fff3cd',
                        border: '1px solid ' + ((hasSubject && audienceData?.recipient_count > 0) ? '#72aee6' : '#ffeaa7')
                    }
                },
                    e('p', { style: { margin: '0', fontSize: '13px' } },
                        (hasSubject && audienceData?.recipient_count > 0)
                            ? __('✅ Newsletter is ready to publish and send!', 'dp-email-newsletter')
                            : __('⚠️ Please complete the required fields before publishing.', 'dp-email-newsletter')
                    )
                )
            )
        );
    }

    /**
     * Pre-Publish Panel Component
     */
    function NewsletterPrePublishValidation() {
        return e(PluginPrePublishPanel, {
            className: 'dpemail-validation-panel',
            title: __('Newsletter Validation', 'dp-email-newsletter'),
            initialOpen: true
        },
            e(NewsletterValidationPanel)
        );
    }

    /**
     * Newsletter Validation Plugin
     */
    function NewsletterValidationPlugin() {
        return e(NewsletterPrePublishValidation);
    }

    /**
     * Initialize the validation panel
     */
    window.DpemailValidationPanel = {
        init: function() {
            try {
                // Check if we're on a newsletter edit screen
                const postType = wp.data?.select('core/editor')?.getCurrentPostType();
                
                console.log('DpemailWP: Initializing validation panel for post type:', postType);
                
                if (postType === 'dpemail_newsletter') {
                    // Register the plugin
                    registerPlugin('dpemail-newsletter-validation', {
                        render: NewsletterValidationPlugin,
                        icon: 'yes-alt'
                    });
                    
                    console.log('DpemailWP: Newsletter validation panel registered successfully');
                } else {
                    console.log('DpemailWP: Not a newsletter post type, skipping validation panel');
                }
            } catch (error) {
                console.error('DpemailWP: Error initializing validation panel:', error);
            }
        }
    };

})(jQuery);