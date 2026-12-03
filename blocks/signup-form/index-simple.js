/**
 * Simple Newsletter Signup Form Block
 * Basic version to test block registration
 */

(function (blocks, element, blockEditor, components, i18n) {
    const { registerBlockType, registerBlockStyle } = blocks;
    const { createElement: el, Fragment } = element;
    const { useBlockProps, InspectorControls, RichText } = blockEditor;
    const { PanelBody, TextControl, SelectControl, ToggleControl, ColorPalette } = components;
    const { __ } = i18n;

    const blockConfig = {
        title: __('Newsletter Signup Form', 'dp-email-newsletter'),
        icon: 'email-alt',
        category: 'dpemail',
        description: __('Add a newsletter signup form', 'dp-email-newsletter'),
        keywords: [__('newsletter'), __('signup'), __('email'), __('form')],
        attributes: {
            showTitle: {
                type: 'boolean',
                default: true
            },
            title: {
                type: 'string',
                default: __('Newsletter Signup', 'dp-email-newsletter')
            },
            description: {
                type: 'string',
                default: ''
            },
            buttonText: {
                type: 'string',
                default: __('Subscribe', 'dp-email-newsletter')
            },
            layout: {
                type: 'string',
                default: 'stacked'
            },
            primaryColor: {
                type: 'string',
                default: '#007cba'
            },
            showFirstName: {
                type: 'boolean',
                default: true
            },
            showLastName: {
                type: 'boolean',
                default: true
            },
            showPhone: {
                type: 'boolean',
                default: false
            },
            doubleOptIn: {
                type: 'boolean',
                default: true
            },
            enableUrlPrefill: {
                type: 'boolean',
                default: false
            },
            showDataProcessingNotice: {
                type: 'boolean',
                default: true
            },
            showWithdrawalNotice: {
                type: 'boolean',
                default: true
            },
            showPrivacyCheckbox: {
                type: 'boolean',
                default: true
            }
        },

        edit: function (props) {
            const { attributes, setAttributes } = props;
            const {
                showTitle,
                title,
                description,
                buttonText,
                layout,
                primaryColor,
                showFirstName,
                showLastName,
                showPhone,
                doubleOptIn,
                enableUrlPrefill,
                showDataProcessingNotice,
                showWithdrawalNotice,
                showPrivacyCheckbox
            } = attributes;

            const blockProps = useBlockProps({
                className: 'emailit-signup-form-editor dpemail-signup-form-editor',
                style: {
                    '--dpemail-primary-color': primaryColor,
                    border: '2px dashed #007cba',
                    padding: '20px',
                    borderRadius: '4px'
                }
            });

            return el(Fragment, {},
                // Inspector Controls
                el(InspectorControls, {},
                    el(PanelBody, { title: __('Form Settings', 'dp-email-newsletter'), initialOpen: true },
                        el(ToggleControl, {
                            label: __('Show title', 'dp-email-newsletter'),
                            checked: showTitle,
                            onChange: (value) => setAttributes({ showTitle: value })
                        }),
                        el(TextControl, {
                            label: __('Button Text', 'dp-email-newsletter'),
                            value: buttonText,
                            onChange: (value) => setAttributes({ buttonText: value })
                        }),
                        el(SelectControl, {
                            label: __('Layout', 'dp-email-newsletter'),
                            value: layout,
                            options: [
                                { label: __('Stacked', 'dp-email-newsletter'), value: 'stacked' },
                                { label: __('Inline', 'dp-email-newsletter'), value: 'inline' }
                            ],
                            onChange: (value) => setAttributes({ layout: value })
                        }),
                        el(ToggleControl, {
                            label: __('Enable URL prefill', 'dp-email-newsletter'),
                            help: __('When enabled, URL parameters prefill matching form fields (e.g. ?first_name=Jane&email=jane@example.com).', 'dp-email-newsletter'),
                            checked: enableUrlPrefill,
                            onChange: (value) => setAttributes({ enableUrlPrefill: value })
                        })
                    ),
                    el(PanelBody, { title: __('Fields', 'dp-email-newsletter'), initialOpen: false },
                        el(ToggleControl, {
                            label: __('Show First Name', 'dp-email-newsletter'),
                            checked: showFirstName,
                            onChange: (value) => setAttributes({ showFirstName: value })
                        }),
                        el(ToggleControl, {
                            label: __('Show Last Name', 'dp-email-newsletter'),
                            checked: showLastName,
                            onChange: (value) => setAttributes({ showLastName: value })
                        }),
                        el(ToggleControl, {
                            label: __('Show Phone Number', 'dp-email-newsletter'),
                            checked: showPhone,
                            onChange: (value) => setAttributes({ showPhone: value })
                        })
                    ),
                    el(PanelBody, { title: __('Email Confirmation', 'dp-email-newsletter'), initialOpen: false },
                        el(ToggleControl, {
                            label: __('Double Opt-in Required', 'dp-email-newsletter'),
                            help: __('When enabled, subscribers must confirm their email address before becoming active.', 'dp-email-newsletter'),
                            checked: doubleOptIn,
                            onChange: (value) => setAttributes({ doubleOptIn: value })
                        })
                    ),
                    el(PanelBody, { title: __('Legal Notices', 'dp-email-newsletter'), initialOpen: false },
                        el(ToggleControl, {
                            label: __('Show privacy checkbox', 'dp-email-newsletter'),
                            help: __('Display the privacy policy consent checkbox.', 'dp-email-newsletter'),
                            checked: showPrivacyCheckbox,
                            onChange: (value) => setAttributes({ showPrivacyCheckbox: value })
                        }),
                        el(ToggleControl, {
                            label: __('Show data processing notice', 'dp-email-newsletter'),
                            help: __('Display the "Your personal data will be used…" notice.', 'dp-email-newsletter'),
                            checked: showDataProcessingNotice,
                            onChange: (value) => setAttributes({ showDataProcessingNotice: value })
                        }),
                        el(ToggleControl, {
                            label: __('Show unsubscribe notice', 'dp-email-newsletter'),
                            help: __('Display the "You can unsubscribe at any time…" line.', 'dp-email-newsletter'),
                            checked: showWithdrawalNotice,
                            onChange: (value) => setAttributes({ showWithdrawalNotice: value })
                        })
                    ),
                    el(PanelBody, { title: __('Colors', 'dp-email-newsletter'), initialOpen: false },
                        el('div', {},
                            el('label', { style: { marginBottom: '8px', display: 'block' } }, __('Primary Color', 'dp-email-newsletter')),
                            el(ColorPalette, {
                                value: primaryColor,
                                onChange: (value) => setAttributes({ primaryColor: value })
                            })
                        )
                    )
                ),

                // Block Content
                el('div', blockProps,
                    el('div', { className: 'emailit-form-preview dpemail-form-preview' },
                        // Title
                        showTitle && el(RichText, {
                            tagName: 'h3',
                            placeholder: __('Newsletter Signup', 'dp-email-newsletter'),
                            value: title,
                            onChange: (value) => setAttributes({ title: value }),
                            style: { marginBottom: '15px' }
                        }),

                        // Description
                        el(RichText, {
                            tagName: 'p',
                            placeholder: __('Enter a description...', 'dp-email-newsletter'),
                            value: description,
                            onChange: (value) => setAttributes({ description: value }),
                            style: { marginBottom: '20px', opacity: 0.8 }
                        }),

                        // Form Fields Preview
                        el('div', {
                            className: 'emailit-form-fields dpemail-form-fields',
                            style: {
                                display: layout === 'inline' ? 'flex' : 'block',
                                gap: layout === 'inline' ? '15px' : '0',
                                marginBottom: '20px'
                            }
                        },
                            // First Name
                            showFirstName && el('div', {
                                className: 'emailit-field-group dpemail-field-group',
                                style: {
                                    marginBottom: layout === 'stacked' ? '15px' : '0',
                                    flex: layout === 'inline' ? '1' : 'none'
                                }
                            },
                                el('label', { style: { display: 'block', marginBottom: '5px', fontWeight: '500' } },
                                    __('First Name', 'dp-email-newsletter')
                                ),
                                el('input', {
                                    type: 'text',
                                    placeholder: __('Enter your first name', 'dp-email-newsletter'),
                                    disabled: true,
                                    style: {
                                        width: '100%',
                                        padding: '10px',
                                        border: '1px solid #ddd',
                                        borderRadius: '4px',
                                        backgroundColor: '#f8f9fa',
                                        cursor: 'not-allowed'
                                    }
                                })
                            ),

                            // Last Name
                            showLastName && el('div', {
                                className: 'emailit-field-group dpemail-field-group',
                                style: {
                                    marginBottom: layout === 'stacked' ? '15px' : '0',
                                    flex: layout === 'inline' ? '1' : 'none'
                                }
                            },
                                el('label', { style: { display: 'block', marginBottom: '5px', fontWeight: '500' } },
                                    __('Last Name', 'dp-email-newsletter')
                                ),
                                el('input', {
                                    type: 'text',
                                    placeholder: __('Enter your last name', 'dp-email-newsletter'),
                                    disabled: true,
                                    style: {
                                        width: '100%',
                                        padding: '10px',
                                        border: '1px solid #ddd',
                                        borderRadius: '4px',
                                        backgroundColor: '#f8f9fa',
                                        cursor: 'not-allowed'
                                    }
                                })
                            ),

                            // Email (always shown)
                            el('div', {
                                className: 'emailit-field-group dpemail-field-group',
                                style: {
                                    marginBottom: layout === 'stacked' ? '15px' : '0',
                                    flex: layout === 'inline' ? '1' : 'none'
                                }
                            },
                                el('label', { style: { display: 'block', marginBottom: '5px', fontWeight: '500' } },
                                    __('Email Address', 'dp-email-newsletter'),
                                    el('span', { style: { color: '#d63638' } }, ' *')
                                ),
                                el('input', {
                                    type: 'email',
                                    placeholder: __('Enter your email address', 'dp-email-newsletter'),
                                    disabled: true,
                                    style: {
                                        width: '100%',
                                        padding: '10px',
                                        border: '1px solid #ddd',
                                        borderRadius: '4px',
                                        backgroundColor: '#f8f9fa',
                                        cursor: 'not-allowed'
                                    }
                                })
                            ),

                            // Phone
                            showPhone && el('div', {
                                className: 'emailit-field-group dpemail-field-group',
                                style: {
                                    marginBottom: layout === 'stacked' ? '15px' : '0',
                                    flex: layout === 'inline' ? '1' : 'none'
                                }
                            },
                                el('label', { style: { display: 'block', marginBottom: '5px', fontWeight: '500' } },
                                    __('Phone Number', 'dp-email-newsletter')
                                ),
                                el('input', {
                                    type: 'tel',
                                    placeholder: __('Enter your phone number', 'dp-email-newsletter'),
                                    disabled: true,
                                    style: {
                                        width: '100%',
                                        padding: '10px',
                                        border: '1px solid #ddd',
                                        borderRadius: '4px',
                                        backgroundColor: '#f8f9fa',
                                        cursor: 'not-allowed'
                                    }
                                })
                            )
                        ),

                        // Privacy Checkbox
                        el('div', {
                            className: 'emailit-field-group dpemail-field-group',
                            style: { marginBottom: '20px' }
                        },
                            el('label', {
                                style: {
                                    display: 'flex',
                                    alignItems: 'flex-start',
                                    gap: '10px',
                                    cursor: 'default'
                                }
                            },
                                el('input', {
                                    type: 'checkbox',
                                    disabled: true,
                                    style: { marginTop: '2px', cursor: 'not-allowed' }
                                }),
                                el('span', { style: { fontSize: '14px' } },
                                    __('I consent to receive marketing emails', 'dp-email-newsletter'),
                                    el('span', { style: { color: '#d63638' } }, ' *')
                                )
                            )
                        ),

                        // Submit Button
                        el('button', {
                            type: 'button',
                            disabled: true,
                            style: {
                                backgroundColor: primaryColor,
                                color: '#ffffff',
                                border: 'none',
                                borderRadius: '4px',
                                padding: '15px 30px',
                                fontSize: '16px',
                                fontWeight: '600',
                                cursor: 'not-allowed',
                                width: '100%',
                                opacity: 0.8
                            }
                        }, buttonText),

                        // Preview Notice
                        el('p', {
                            style: {
                                marginTop: '15px',
                                fontSize: '12px',
                                color: '#666',
                                fontStyle: 'italic',
                                textAlign: 'center'
                            }
                        }, __('This is a preview. The form will be functional on the frontend.', 'dp-email-newsletter'))
                    )
                )
            );
        },

        save: function () {
            // Dynamic block - rendered in PHP
            return null;
        }
    };

    // Canonical block
    registerBlockType('dpemail/signup-form', blockConfig);

    // Legacy alias: old posts containing <!-- wp:emailit/signup-form --> must
    // still open in the editor. Hidden from the inserter.
    registerBlockType('emailit/signup-form', Object.assign({}, blockConfig, {
        supports: Object.assign({}, blockConfig.supports, { inserter: false }),
    }));

    ['dpemail/signup-form', 'emailit/signup-form'].forEach(function (name) {
        registerBlockStyle(name, { name: 'primary', label: 'Primary', isDefault: true });
        registerBlockStyle(name, { name: 'secondary', label: 'Secondary' });
    });

})(
    window.wp.blocks,
    window.wp.element,
    window.wp.blockEditor,
    window.wp.components,
    window.wp.i18n
);
