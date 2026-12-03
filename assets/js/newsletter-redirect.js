/**
 * Newsletter Publish Redirect Handler
 * Redirects to All Newsletters list after successful publish
 */

(function() {
    'use strict';

    // Check if React and WordPress components are available
    if (typeof wp === 'undefined' || !wp.element || !wp.data) {
        return;
    }
    
    if (!wp.plugins || !wp.plugins.registerPlugin) {
        return;
    }

    const { useEffect, useRef } = wp.element;
    const { useSelect, useDispatch } = wp.data;
    const { registerPlugin } = wp.plugins;
    const { __ } = wp.i18n;

    // Get redirect URL from WordPress localization
    const defaultRedirectUrl = (typeof dpemailNewsletterRedirect !== 'undefined' && dpemailNewsletterRedirect.editUrl) 
        ? dpemailNewsletterRedirect.editUrl
        : '/wp-admin/edit.php?post_type=dpemail_newsletter';

    /**
     * Newsletter Redirect Component
     */
    function NewsletterRedirectHandler() {
        const { postType, postStatus, isSavingPost, isAutosavingPost, postId } = useSelect((select) => {
            const editor = select('core/editor');
            return {
                postType: editor.getCurrentPostType(),
                postStatus: editor.getEditedPostAttribute('status'),
                isSavingPost: editor.isSavingPost(),
                isAutosavingPost: editor.isAutosavingPost(),
                postId: editor.getCurrentPostId()
            };
        });
        
        const currentPost = useSelect((select) => {
            return select('core/editor').getCurrentPost();
        }, [postId]);
        
        // Track previous save state to detect save completion
        const prevIsSaving = useRef(null);
        const prevPostStatus = useRef(null);
        const wasJustPublished = useRef(false); // Track if we saw the publish transition
        const redirectHandled = useRef(false);
        
        // Initialize previous state on first render
        useEffect(() => {
            if (prevIsSaving.current === null) {
                prevIsSaving.current = isSavingPost;
                prevPostStatus.current = postStatus;
            }
        }, []);

        useEffect(() => {
            // Only handle newsletter post type
            if (postType !== 'dpemail_newsletter') {
                return;
            }

            // Detect if status just transitioned to 'publish' (first publish)
            const justPublished = prevPostStatus.current !== 'publish' && postStatus === 'publish';
            
            // If we see the publish transition, mark it
            if (justPublished) {
                wasJustPublished.current = true;
            }
            
            // Detect when save transitions from saving to not saving (save completed)
            const saveCompleted = prevIsSaving.current === true && !isSavingPost && !isAutosavingPost;
            
            // Update previous states
            prevIsSaving.current = isSavingPost;
            prevPostStatus.current = postStatus;

            // Check if save just completed AND we recently saw a publish transition
            const shouldRedirect = saveCompleted && wasJustPublished.current && postStatus === 'publish' && !redirectHandled.current;
            
            if (shouldRedirect) {
                // Clear the flag so we don't redirect again
                wasJustPublished.current = false;
                // Get redirect URL from REST response or post meta
                let redirectUrl = null;
                
                // Try to get from REST response data if available
                if (currentPost && currentPost.dpemail_redirect_url) {
                    performRedirect(currentPost.dpemail_redirect_url);
                } else {
                    // Fallback to checking REST response via API
                    const editorPostId = wp.data.select('core/editor').getCurrentPostId();
                    if (editorPostId) {
                        // Use WordPress REST API URL
                        const apiUrl = (typeof wpApiSettings !== 'undefined' && wpApiSettings.root) 
                            ? wpApiSettings.root + 'wp/v2/dpemail_newsletter/' + editorPostId
                            : '/wp-json/wp/v2/dpemail_newsletter/' + editorPostId;
                        
                        fetch(apiUrl)
                            .then(response => {
                                if (!response.ok) {
                                    throw new Error('REST API response not OK');
                                }
                                return response.json();
                            })
                            .then(data => {
                                if (data && data.dpemail_redirect_url) {
                                    performRedirect(data.dpemail_redirect_url);
                                } else {
                                    // Default fallback
                                    performRedirect(defaultRedirectUrl);
                                }
                            })
                            .catch(() => {
                                // Fallback on error
                                performRedirect(defaultRedirectUrl);
                            });
                    } else {
                        // Fallback if no post ID
                        performRedirect(defaultRedirectUrl);
                    }
                }
            } else {
                // Reset the wasJustPublished flag if save completed but post is not published
                // (e.g., if user cancelled publish or there was an error)
                if (saveCompleted && postStatus !== 'publish') {
                    wasJustPublished.current = false;
                }
            }
        }, [postType, postStatus, isSavingPost, isAutosavingPost, currentPost, postId]);

        // Helper function to perform redirect
        function performRedirect(url) {
            if (redirectHandled.current) {
                return;
            }
            
            redirectHandled.current = true;
            
            // Small delay to ensure save is fully complete
            setTimeout(() => {
                window.location.href = url;
            }, 300);
        }

        // This component doesn't render anything visible
        return null;
    }

    /**
     * Initialize the redirect plugin
     */
    // Register the plugin
    registerPlugin('dpemail-newsletter-redirect', {
        render: NewsletterRedirectHandler,
        icon: null
    });

})();

