/* global dpemailEditor */
/*
 * Newsletter editor enhancements for dp-email-newsletter.
 *
 * Runs on the dpemail_newsletter post type only (loader lives in PHP).
 * Features:
 *   - M1.8 Preheader character counter
 *   - M1.9 In-editor Send Test Email sidebar panel (added in a later task)
 *   - M1.10 Plain-text preview modal (added in a later task)
 */
(function () {
    'use strict';
    if (typeof window === 'undefined' || !window.dpemailEditor) {
        return;
    }

    /**
     * Preheader character counter.
     * Attaches to any input with [data-dpemail-preheader-input="1"] and
     * updates the matching [data-dpemail-preheader-counter="1"] span on
     * every input event. Flips the span to .is-over when the length hits
     * the configured max (default 100).
     */
    function initPreheaderCounter() {
        var max = (window.dpemailEditor && window.dpemailEditor.preheaderMaxLength) || 100;
        var input = document.querySelector('[data-dpemail-preheader-input="1"]');
        var counter = document.querySelector('[data-dpemail-preheader-counter="1"]');
        if (!input || !counter) {
            return;
        }
        function update() {
            var len = input.value.length;
            counter.textContent = len + ' / ' + max;
            counter.classList.toggle('is-over', len >= max);
        }
        input.addEventListener('input', update);
        update();
    }

    // Meta boxes can render after DOMContentLoaded — run now if document is already
    // interactive, and also queue a late retry to catch async meta-box insertions.
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPreheaderCounter);
    } else {
        initPreheaderCounter();
    }
    setTimeout(initPreheaderCounter, 500);
})();

/*
 * M1.10 — Plain-text preview modal.
 *
 * Adds a second Gutenberg PluginDocumentSettingPanel "Plain Text Preview"
 * with a button that opens a Modal showing generate_newsletter_plain_text()
 * output. Calls the wp_ajax_dpemail_plain_text_preview endpoint registered
 * in NewsletterEditorEnhancements.php.
 */
(function registerPlainTextPreviewPanel() {
    if (typeof window === 'undefined' || !window.dpemailEditor) {
        return;
    }
    if (typeof wp === 'undefined' || !wp.plugins || !wp.editPost || !wp.element || !wp.components || !wp.i18n || !wp.data) {
        return;
    }

    var el = wp.element.createElement;
    var useState = wp.element.useState;
    var PluginDocumentSettingPanel = wp.editPost.PluginDocumentSettingPanel;
    var Button = wp.components.Button;
    var Modal = wp.components.Modal;
    var Spinner = wp.components.Spinner;
    var __ = wp.i18n.__;

    function PlainTextPreviewPanel() {
        var state = useState({
            open: false,
            loading: false,
            preview: '',
            error: null
        });
        var s = state[0];
        var setS = state[1];

        function openPreview() {
            var postId = wp.data.select('core/editor').getCurrentPostId();
            if (!postId) {
                setS({ open: true, loading: false, preview: '', error: __('Save the newsletter once before previewing.', 'dp-email-newsletter') });
                return;
            }

            setS({ open: true, loading: true, preview: '', error: null });

            var body = new FormData();
            body.append('action', 'dpemail_plain_text_preview');
            body.append('nonce', window.dpemailEditor.previewNonce);
            body.append('post_id', String(postId));

            fetch(window.dpemailEditor.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                body: body
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data && data.success) {
                        setS({ open: true, loading: false, preview: (data.data && data.data.preview) || '', error: null });
                    } else {
                        var err = (data && data.data) || __('Preview failed.', 'dp-email-newsletter');
                        setS({ open: true, loading: false, preview: '', error: typeof err === 'string' ? err : __('Preview failed.', 'dp-email-newsletter') });
                    }
                })
                .catch(function (err) {
                    setS({ open: true, loading: false, preview: '', error: err && err.message ? err.message : __('Network error.', 'dp-email-newsletter') });
                });
        }

        function closePreview() {
            setS({ open: false, loading: false, preview: '', error: null });
        }

        return el(PluginDocumentSettingPanel, {
            name: 'dpemail-plain-text-preview',
            title: __('Plain Text Preview', 'dp-email-newsletter'),
            className: 'dpemail-editor-panel'
        },
            el(Button, {
                variant: 'secondary',
                onClick: openPreview
            }, __('Preview Plain Text', 'dp-email-newsletter')),
            el('p', {
                style: { marginTop: '8px', fontSize: '11px', color: '#646970' }
            }, __('Shows exactly what subscribers see when "Use Plain Text Format" is enabled, including your custom footer override.', 'dp-email-newsletter')),
            s.open && el(Modal, {
                title: __('Plain Text Preview', 'dp-email-newsletter'),
                onRequestClose: closePreview,
                shouldCloseOnClickOutside: true
            },
                s.loading && el(Spinner, null),
                s.error && el('p', { style: { color: '#d63638' } }, s.error),
                !s.loading && !s.error && el('pre', {
                    style: {
                        whiteSpace: 'pre-wrap',
                        fontFamily: 'Menlo, Monaco, "Courier New", monospace',
                        fontSize: '13px',
                        background: '#f6f7f7',
                        padding: '16px',
                        border: '1px solid #dcdcde',
                        borderRadius: '4px',
                        maxHeight: '60vh',
                        overflow: 'auto',
                        maxWidth: '640px'
                    }
                }, s.preview)
            )
        );
    }

    wp.plugins.registerPlugin('dpemail-plain-text-preview', {
        render: PlainTextPreviewPanel,
        icon: null
    });
})();
