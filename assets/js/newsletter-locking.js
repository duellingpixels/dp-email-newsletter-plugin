/**
 * Newsletter Editor Locking
 * Prevents editing of newsletters that have been sent
 */

(function($) {
    'use strict';

    // Check if React and WordPress components are available
    if (typeof wp === 'undefined' || !wp.element || !wp.data) {
        console.error('DpemailWP: WordPress editor APIs not available for newsletter locking');
        return;
    }

    const { createElement: e, useState, useEffect } = wp.element;
    const { useSelect, useDispatch } = wp.data;
    const { __ } = wp.i18n;

    /**
     * Newsletter Locking Component
     */
    function NewsletterLockingController() {
        const { postType, postStatus, isSentNewsletter } = useSelect((select) => {
            const editor = select('core/editor');
            const postId = editor.getCurrentPostId();
            const currentPostType = editor.getCurrentPostType();
            const currentPostStatus = editor.getEditedPostAttribute('status');
            
            // Check if this newsletter has been sent
            const isSent = currentPostStatus === 'sent' || 
                          dpemailLocking?.data?.isNewsletterSent === true;
            
            return {
                postType: currentPostType,
                postStatus: currentPostStatus,
                isSentNewsletter: currentPostType === 'dpemail_newsletter' && isSent
            };
        });

        const { lockPostSaving, unlockPostSaving } = useDispatch('core/editor');

        useEffect(() => {
            if (isSentNewsletter) {
                // Lock the editor for sent newsletters
                lockPostSaving('newsletter-sent');
                
                // Add visual indicators
                addSentNewsletterNotice();
                disableEditorControls();
                
                console.log('DpemailWP: Newsletter editor locked - newsletter has been sent');
            } else {
                // Unlock if not a sent newsletter
                unlockPostSaving('newsletter-sent');
                removeSentNewsletterNotice();
                enableEditorControls();
            }
        }, [isSentNewsletter, lockPostSaving, unlockPostSaving]);

        // This component doesn't render anything visible
        return null;
    }

    /**
     * Add visual notice that newsletter has been sent
     */
    function addSentNewsletterNotice() {
        // Remove existing notice first
        removeSentNewsletterNotice();
        
        // Add notice to editor
        const editorHeader = document.querySelector('.edit-post-header');
        if (editorHeader) {
            const notice = document.createElement('div');
            notice.className = 'dpemail-sent-notice';
            notice.innerHTML = `
                <div style="
                    background: #d4edda; 
                    border: 1px solid #c3e6cb; 
                    color: #155724; 
                    padding: 10px 15px; 
                    margin: 0; 
                    border-radius: 4px;
                    font-size: 13px;
                    display: flex;
                    align-items: center;
                    justify-content: space-between;
                ">
                    <span>
                        <strong>📧 ${__('Newsletter Sent', 'dp-email-newsletter')}</strong> - 
                        ${__('This newsletter has been sent and is now read-only to prevent accidental changes.', 'dp-email-newsletter')}
                    </span>
                </div>
            `;
            editorHeader.insertAdjacentElement('afterend', notice);
        }
    }

    /**
     * Remove sent newsletter notice
     */
    function removeSentNewsletterNotice() {
        const existingNotice = document.querySelector('.dpemail-sent-notice');
        if (existingNotice) {
            existingNotice.remove();
        }
    }

    /**
     * Disable editor controls for sent newsletters
     */
    function disableEditorControls() {
        // Add CSS to make editor appear read-only
        const style = document.createElement('style');
        style.id = 'dpemail-sent-newsletter-styles';
        style.textContent = `
            .post-type-dpemail_newsletter .block-editor-writing-flow,
            .post-type-dpemail_newsletter .block-editor-block-list__layout {
                pointer-events: none;
                opacity: 0.7;
            }
            .post-type-dpemail_newsletter .edit-post-header-toolbar,
            .post-type-dpemail_newsletter .block-editor-inserter,
            .post-type-dpemail_newsletter .block-editor-block-toolbar {
                pointer-events: none;
                opacity: 0.5;
            }
            .post-type-dpemail_newsletter .dpemail-sent-notice {
                z-index: 9999;
            }
        `;
        document.head.appendChild(style);
    }

    /**
     * Enable editor controls
     */
    function enableEditorControls() {
        const style = document.getElementById('dpemail-sent-newsletter-styles');
        if (style) {
            style.remove();
        }
    }

    /**
     * Initialize newsletter locking
     */
    window.DpemailNewsletterLocking = {
        init: function() {
            try {
                // Check if we're on a newsletter edit screen
                const postType = wp.data?.select('core/editor')?.getCurrentPostType();
                
                if (postType === 'dpemail_newsletter') {
                    // Create a React component to handle the locking
                    const lockingElement = document.createElement('div');
                    lockingElement.id = 'dpemail-newsletter-locking';
                    lockingElement.style.display = 'none';
                    document.body.appendChild(lockingElement);
                    
                    // Render the locking controller
                    wp.element.render(
                        wp.element.createElement(NewsletterLockingController),
                        lockingElement
                    );
                    
                    console.log('DpemailWP: Newsletter locking controller initialized');
                } else {
                    console.log('DpemailWP: Not a newsletter post type, skipping locking');
                }
            } catch (error) {
                console.error('DpemailWP: Error initializing newsletter locking:', error);
            }
        }
    };

})(jQuery);