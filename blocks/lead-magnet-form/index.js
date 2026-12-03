(function (blocks, element, blockEditor, components, i18n) {
    var el = element.createElement;
    var __ = i18n.__;
    var useBlockProps = blockEditor.useBlockProps;
    var InspectorControls = blockEditor.InspectorControls;
    var MediaUpload = blockEditor.MediaUpload;
    var MediaUploadCheck = blockEditor.MediaUploadCheck;
    var PanelBody = components.PanelBody;
    var TextControl = components.TextControl;
    var ToggleControl = components.ToggleControl;
    var Button = components.Button;

    blocks.registerBlockType('dpemail/lead-magnet-form', {
        title: __('Lead Magnet / File Download Form', 'dp-email-newsletter'),
        icon: 'download',
        category: 'dpemail',
        description: __('Capture a subscriber and email them a gated download link.', 'dp-email-newsletter'),
        keywords: [__('lead'), __('download'), __('whitepaper'), __('form')],

        attributes: {
            showTitle:      { type: 'boolean', default: true },
            title:          { type: 'string',  default: 'Download the white paper' },
            description:    { type: 'string',  default: '' },
            buttonText:     { type: 'string',  default: 'Get the download' },
            showFirstName:  { type: 'boolean', default: true },
            showPhone:      { type: 'boolean', default: false },
            showSubscribe:  { type: 'boolean', default: true },
            subscribeLabel: { type: 'string',  default: 'Subscribe me to the newsletter' },
            doubleOptIn:    { type: 'boolean', default: false },
            fileId:         { type: 'number',  default: 0 },
            fileName:       { type: 'string',  default: '' },
            fileUrl:        { type: 'string',  default: '' },
            emailSubject:   { type: 'string',  default: '' },
            emailIntro:     { type: 'string',  default: '' },
            downloadTags:   { type: 'string',  default: '' },
            linkExpiryDays: { type: 'number',  default: 7 }
        },

        edit: function (props) {
            var a = props.attributes;
            var set = props.setAttributes;

            var fileControl = el(MediaUploadCheck, {},
                el(MediaUpload, {
                    onSelect: function (media) {
                        set({ fileId: media.id, fileName: media.filename || media.title, fileUrl: media.url });
                    },
                    value: a.fileId,
                    render: function (o) {
                        return el('div', {},
                            a.fileId
                                ? el('p', {}, __('Selected file: ', 'dp-email-newsletter') + (a.fileName || ('#' + a.fileId)))
                                : el('p', {}, __('No file selected.', 'dp-email-newsletter')),
                            el(Button, { variant: 'secondary', onClick: o.open },
                                a.fileId ? __('Replace file', 'dp-email-newsletter') : __('Select a file to deliver', 'dp-email-newsletter')),
                            a.fileId ? el(Button, {
                                variant: 'tertiary', isDestructive: true,
                                onClick: function () { set({ fileId: 0, fileName: '', fileUrl: '' }); }
                            }, __('Remove', 'dp-email-newsletter')) : null
                        );
                    }
                })
            );

            return el('div', useBlockProps(),
                el(InspectorControls, {},
                    el(PanelBody, { title: __('Download file', 'dp-email-newsletter'), initialOpen: true }, fileControl),
                    el(PanelBody, { title: __('Form', 'dp-email-newsletter'), initialOpen: false },
                        el(ToggleControl, { label: __('Show title', 'dp-email-newsletter'), checked: a.showTitle, onChange: function (v) { set({ showTitle: v }); } }),
                        el(TextControl, { label: __('Title', 'dp-email-newsletter'), value: a.title, onChange: function (v) { set({ title: v }); } }),
                        el(TextControl, { label: __('Button text', 'dp-email-newsletter'), value: a.buttonText, onChange: function (v) { set({ buttonText: v }); } }),
                        el(ToggleControl, { label: __('Ask for first name', 'dp-email-newsletter'), checked: a.showFirstName, onChange: function (v) { set({ showFirstName: v }); } }),
                        el(ToggleControl, { label: __('Ask for phone', 'dp-email-newsletter'), checked: a.showPhone, onChange: function (v) { set({ showPhone: v }); } }),
                        el(ToggleControl, { label: __('Require email confirmation (double opt-in)', 'dp-email-newsletter'), checked: a.doubleOptIn, onChange: function (v) { set({ doubleOptIn: v }); } }),
                        el(ToggleControl, { label: __('Show subscribe checkbox', 'dp-email-newsletter'), checked: a.showSubscribe, onChange: function (v) { set({ showSubscribe: v }); } }),
                        a.showSubscribe ? el(TextControl, { label: __('Subscribe checkbox label', 'dp-email-newsletter'), value: a.subscribeLabel, onChange: function (v) { set({ subscribeLabel: v }); } }) : null
                    ),
                    el(PanelBody, { title: __('Email & link', 'dp-email-newsletter'), initialOpen: false },
                        el(TextControl, { label: __('Email subject', 'dp-email-newsletter'), value: a.emailSubject, onChange: function (v) { set({ emailSubject: v }); } }),
                        el(TextControl, { label: __('Email intro', 'dp-email-newsletter'), value: a.emailIntro, onChange: function (v) { set({ emailIntro: v }); } }),
                        el(TextControl, { label: __('Tag(s), comma-separated', 'dp-email-newsletter'), value: a.downloadTags, onChange: function (v) { set({ downloadTags: v }); } }),
                        el(TextControl, { label: __('Link expiry (days, 0 = never)', 'dp-email-newsletter'), type: 'number', value: a.linkExpiryDays, onChange: function (v) { set({ linkExpiryDays: parseInt(v || '0', 10) }); } })
                    )
                ),
                el('div', { className: 'dpemail-lm-editor-preview' },
                    a.showTitle ? el('h3', {}, a.title) : null,
                    a.description ? el('p', {}, a.description) : null,
                    a.showFirstName ? el('p', {}, el('label', {}, __('First name', 'dp-email-newsletter')), el('input', { type: 'text', disabled: true })) : null,
                    el('p', {}, el('label', {}, __('Email', 'dp-email-newsletter')), el('input', { type: 'email', disabled: true })),
                    a.showPhone ? el('p', {}, el('label', {}, __('Phone', 'dp-email-newsletter')), el('input', { type: 'tel', disabled: true })) : null,
                    a.showSubscribe ? el('p', {}, el('label', {}, el('input', { type: 'checkbox', disabled: true }), ' ' + a.subscribeLabel)) : null,
                    el('p', {}, el('button', { type: 'button', disabled: true }, a.buttonText)),
                    a.fileId ? null : el('p', { style: { color: '#b32d2e' } }, __('Select a file to deliver before publishing.', 'dp-email-newsletter'))
                )
            );
        },

        save: function () {
            return null; // Dynamic block rendered by PHP
        }
    });
})(window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.i18n);
