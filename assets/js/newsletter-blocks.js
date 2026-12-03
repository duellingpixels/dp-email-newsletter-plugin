(function (blocks, blockEditor, components, i18n, element) {
    const { registerBlockType } = blocks;
    const { RichText, MediaUpload, InspectorControls, BlockControls, InnerBlocks, useBlockProps } = blockEditor;
    // Stable since WP 5.8; the experimental name covers older installs.
    const useInnerBlocksProps = blockEditor.useInnerBlocksProps || blockEditor.__experimentalUseInnerBlocksProps;
    const { Panel, PanelBody, Button, ButtonGroup, TextControl, SelectControl, RangeControl, ColorPalette } = components;
    const { __ } = i18n;
    const { createElement: el, Fragment } = element;

    // Shadow presets for email blocks
    var shadowPresets = {
        none: 'none',
        small: '0 1px 3px rgba(0,0,0,0.12)',
        medium: '0 2px 8px rgba(0,0,0,0.15)',
        large: '0 4px 16px rgba(0,0,0,0.2)'
    };

    // Build wrapper styles from dimension/border/shadow attributes.
    // Emits 0-valued dimensions so the user can reduce below a CSS default
    // (e.g., the old .wp-block-dpemail-* 20px margin rule). typeof-number check
    // keeps the function safe against undefined attrs on blocks that haven't
    // opted into dimensions yet.
    function buildWrapperStyles(attrs, opts) {
        opts = opts || {};
        var s = {};
        if (typeof attrs.marginTop === 'number') s.marginTop = attrs.marginTop + 'px';
        if (typeof attrs.marginBottom === 'number') s.marginBottom = attrs.marginBottom + 'px';
        if (opts.includeBorder !== false) {
            if (typeof attrs.borderWidth === 'number') {
                s.border = attrs.borderWidth + 'px solid ' + (attrs.borderColor || '#000000');
            }
            if (typeof attrs.borderRadius === 'number') s.borderRadius = attrs.borderRadius + 'px';
        }
        if (attrs.shadowPreset && attrs.shadowPreset !== 'none' && shadowPresets[attrs.shadowPreset]) {
            s.boxShadow = shadowPresets[attrs.shadowPreset];
        }
        return s;
    }

    // Dimensions panel (padding + margins)
    function dimensionsPanelControls(attrs, setAttrs, opts) {
        opts = opts || {};
        var controls = [];
        if (opts.showPadding !== false) {
            controls.push(el(RangeControl, {
                label: __('Padding (px)', 'dp-email-newsletter'),
                value: attrs.padding || 0,
                onChange: function (v) { setAttrs({ padding: v }); },
                min: 0, max: 60
            }));
        }
        controls.push(el(RangeControl, {
            label: __('Margin Top (px)', 'dp-email-newsletter'),
            value: attrs.marginTop || 0,
            onChange: function (v) { setAttrs({ marginTop: v }); },
            min: 0, max: 80
        }));
        controls.push(el(RangeControl, {
            label: __('Margin Bottom (px)', 'dp-email-newsletter'),
            value: attrs.marginBottom || 0,
            onChange: function (v) { setAttrs({ marginBottom: v }); },
            min: 0, max: 80
        }));
        return el(PanelBody, { title: __('Dimensions', 'dp-email-newsletter'), initialOpen: false }, controls);
    }

    // Border & Shadow panel
    function borderShadowPanelControls(attrs, setAttrs, opts) {
        opts = opts || {};
        var controls = [];
        if (opts.showBorder !== false) {
            controls.push(
                el(RangeControl, {
                    label: __('Border Width (px)', 'dp-email-newsletter'),
                    value: attrs.borderWidth || 0,
                    onChange: function (v) { setAttrs({ borderWidth: v }); },
                    min: 0, max: 10
                }),
                el('p', {}, __('Border Color', 'dp-email-newsletter')),
                el(ColorPalette, {
                    value: attrs.borderColor || '#000000',
                    onChange: function (v) { setAttrs({ borderColor: v || '#000000' }); }
                }),
                el(RangeControl, {
                    label: __('Border Radius (px)', 'dp-email-newsletter'),
                    value: attrs.borderRadius || 0,
                    onChange: function (v) { setAttrs({ borderRadius: v }); },
                    min: 0, max: 30
                })
            );
        }
        controls.push(el(SelectControl, {
            label: __('Box Shadow', 'dp-email-newsletter'),
            value: attrs.shadowPreset || 'none',
            options: [
                { label: __('None', 'dp-email-newsletter'), value: 'none' },
                { label: __('Small', 'dp-email-newsletter'), value: 'small' },
                { label: __('Medium', 'dp-email-newsletter'), value: 'medium' },
                { label: __('Large', 'dp-email-newsletter'), value: 'large' }
            ],
            onChange: function (v) { setAttrs({ shadowPreset: v }); }
        }));
        return el(PanelBody, { title: __('Border & Shadow', 'dp-email-newsletter'), initialOpen: false }, controls);
    }

    // Newsletter Header Block
    registerBlockType('dpemail/newsletter-header', {
        apiVersion: 2,
        title: __('Newsletter Header', 'dp-email-newsletter'),
        icon: 'heading',
        category: 'layout',
        attributes: {
            headerType: {
                type: 'string',
                default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.headerType : 'text'
            },
            logoUrl: {
                type: 'string',
                default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.logoUrl : ''
            },
            title: {
                type: 'string',
                default: newsletterBlocks.siteName
            },
            backgroundColor: {
                type: 'string',
                default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.headerBackgroundColor : '#ffffff'
            },
            textColor: {
                type: 'string',
                default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.headerTextColor : '#333333'
            },
            textSize: {
                type: 'number',
                default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.headerTextSize : 24
            },
            logoMaxHeight: { type: 'number', default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.logoMaxHeight : 60 },
            logoAlignment: { type: 'string', default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.logoAlignment : 'center' },
            padding: { type: 'number', default: 20 },
            marginTop: { type: 'number', default: 0 },
            marginBottom: { type: 'number', default: 0 },
            borderWidth: { type: 'number', default: 0 },
            borderColor: { type: 'string', default: '#000000' },
            borderRadius: { type: 'number', default: 0 },
            shadowPreset: { type: 'string', default: 'none' }
        },
        edit: function (props) {
            const { attributes, setAttributes } = props;
            const { headerType, logoUrl, title, backgroundColor, textColor, textSize, logoMaxHeight, padding, logoAlignment } = attributes;
            const showLogo = (headerType === 'logo' || headerType === 'logo_text') && logoUrl;
            const showText = headerType === 'text' || headerType === 'logo_text' || !logoUrl;
            const effectiveAlignment = (logoAlignment === 'left' || logoAlignment === 'right') ? logoAlignment : 'center';
            const alignMarginMap = {
                left: '0 auto 0 0',
                center: '0 auto',
                right: '0 0 0 auto'
            };

            // Attach wrapper styles to the outer Gutenberg block wrapper via useBlockProps so
            // user-configured padding/margin/border/shadow are visibly reflected in the editor
            // preview. Without this, inline styles would land on an inner div and be hidden by
            // the outer wrapper's CSS.
            const headerBlockProps = useBlockProps({
                className: 'dpemail-newsletter-header',
                style: Object.assign({
                    backgroundColor: backgroundColor,
                    color: textColor,
                    padding: (typeof padding === 'number' ? padding : 20) + 'px',
                    textAlign: effectiveAlignment,
                    borderBottom: '1px solid #eee'
                }, buildWrapperStyles(attributes))
            });

            return el(Fragment, {},
                el(InspectorControls, {},
                    el(PanelBody, { title: __('Header Settings', 'dp-email-newsletter') },
                        el('p', { style: { fontWeight: '600', marginBottom: '4px' } }, __('Header Style', 'dp-email-newsletter')),
                        el(ButtonGroup, { style: { marginBottom: '16px' } },
                            el(Button, {
                                isPrimary: headerType === 'text',
                                isSecondary: headerType !== 'text',
                                onClick: function () { setAttributes({ headerType: 'text' }); }
                            }, __('Text', 'dp-email-newsletter')),
                            el(Button, {
                                isPrimary: headerType === 'logo',
                                isSecondary: headerType !== 'logo',
                                onClick: function () { setAttributes({ headerType: 'logo' }); }
                            }, __('Logo', 'dp-email-newsletter')),
                            el(Button, {
                                isPrimary: headerType === 'logo_text',
                                isSecondary: headerType !== 'logo_text',
                                onClick: function () { setAttributes({ headerType: 'logo_text' }); }
                            }, __('Logo + Text', 'dp-email-newsletter'))
                        ),
                        el(TextControl, {
                            label: __('Title', 'dp-email-newsletter'),
                            value: title,
                            onChange: function (value) {
                                setAttributes({ title: value });
                            },
                            __nextHasNoMarginBottom: true,
                            __next40pxDefaultSize: true
                        }),
                        (headerType === 'logo' || headerType === 'logo_text') && el('p', {}, __('Logo Image', 'dp-email-newsletter')),
                        (headerType === 'logo' || headerType === 'logo_text') && el(MediaUpload, {
                            onSelect: function (media) {
                                setAttributes({ logoUrl: media.url });
                            },
                            allowedTypes: ['image'],
                            render: function (obj) {
                                return el(Button, {
                                    className: logoUrl ? 'button' : 'button button-large',
                                    onClick: obj.open
                                }, logoUrl ? __('Change Logo', 'dp-email-newsletter') : __('Select Logo', 'dp-email-newsletter'));
                            }
                        }),
                        (headerType === 'logo' || headerType === 'logo_text') && logoUrl && el(Button, {
                            className: 'button',
                            onClick: function () {
                                setAttributes({ logoUrl: '' });
                            }
                        }, __('Remove Logo', 'dp-email-newsletter')),
                        el('p', {}, __('Background Color', 'dp-email-newsletter')),
                        el(ColorPalette, {
                            value: backgroundColor,
                            onChange: function (value) {
                                setAttributes({ backgroundColor: value || '#ffffff' });
                            }
                        }),
                        el('p', {}, __('Text Color', 'dp-email-newsletter')),
                        el(ColorPalette, {
                            value: textColor,
                            onChange: function (value) {
                                setAttributes({ textColor: value || '#333333' });
                            }
                        }),
                        el(RangeControl, {
                            label: __('Text Size', 'dp-email-newsletter'),
                            value: textSize,
                            onChange: function (value) {
                                setAttributes({ textSize: value });
                            },
                            min: 12,
                            max: 48
                        }),
                        showLogo && el(RangeControl, {
                            label: __('Logo Max Height (px)', 'dp-email-newsletter'),
                            value: logoMaxHeight || 60,
                            onChange: function (value) {
                                setAttributes({ logoMaxHeight: value });
                            },
                            min: 20,
                            max: 200
                        }),
                        showLogo && el('p', {}, __('Logo Alignment', 'dp-email-newsletter')),
                        showLogo && el(ButtonGroup, {},
                            el(Button, {
                                isPrimary: effectiveAlignment === 'left',
                                isSecondary: effectiveAlignment !== 'left',
                                onClick: function () { setAttributes({ logoAlignment: 'left' }); }
                            }, __('Left', 'dp-email-newsletter')),
                            el(Button, {
                                isPrimary: effectiveAlignment === 'center',
                                isSecondary: effectiveAlignment !== 'center',
                                onClick: function () { setAttributes({ logoAlignment: 'center' }); }
                            }, __('Center', 'dp-email-newsletter')),
                            el(Button, {
                                isPrimary: effectiveAlignment === 'right',
                                isSecondary: effectiveAlignment !== 'right',
                                onClick: function () { setAttributes({ logoAlignment: 'right' }); }
                            }, __('Right', 'dp-email-newsletter'))
                        )
                    ),
                    dimensionsPanelControls(attributes, setAttributes),
                    borderShadowPanelControls(attributes, setAttributes)
                ),
                el('div', headerBlockProps,
                    showLogo && el('table', {
                        role: 'presentation',
                        border: 0,
                        cellSpacing: 0,
                        cellPadding: 0,
                        align: effectiveAlignment,
                        className: 'newsletter-logo-wrap',
                        style: {
                            borderCollapse: 'collapse',
                            margin: alignMarginMap[effectiveAlignment],
                            marginBottom: '15px'
                        }
                    },
                        el('tbody', {},
                            el('tr', {},
                                el('td', { style: { padding: 0 } },
                                    el('img', {
                                        src: logoUrl,
                                        alt: title,
                                        'data-dpemail-logo': '1',
                                        style: {
                                            display: 'block',
                                            maxHeight: (logoMaxHeight || 60) + 'px',
                                            width: 'auto',
                                            height: 'auto',
                                            border: 0
                                        }
                                    })
                                )
                            )
                        )
                    ),
                    showText && el(RichText, {
                        tagName: 'h1',
                        className: 'newsletter-title',
                        style: {
                            margin: '0',
                            fontSize: textSize + 'px',
                            fontWeight: 'bold',
                            color: textColor
                        },
                        value: title,
                        onChange: function (value) {
                            setAttributes({ title: value });
                        },
                        placeholder: __('Newsletter Title', 'dp-email-newsletter')
                    })
                )
            );
        },
        save: function () {
            return null; // Rendered in PHP
        }
    });

    // Newsletter Footer Block
    registerBlockType('dpemail/newsletter-footer', {
        apiVersion: 2,
        title: __('Newsletter Footer', 'dp-email-newsletter'),
        icon: 'admin-generic',
        category: 'layout',
        attributes: {
            companyName: {
                type: 'string',
                default: newsletterBlocks.siteName
            },
            address: {
                type: 'string',
                default: ''
            },
            websiteUrl: {
                type: 'string',
                default: typeof newsletterBlocks !== 'undefined' ? newsletterBlocks.siteUrl : ''
            },
            backgroundColor: {
                type: 'string',
                default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.footerBackgroundColor : '#f8f9fa'
            },
            textColor: {
                type: 'string',
                default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.footerTextColor : '#666666'
            },
            textSize: {
                type: 'number',
                default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.footerTextSize : 12
            },
            padding: { type: 'number', default: 30 },
            marginTop: { type: 'number', default: 30 },
            marginBottom: { type: 'number', default: 0 },
            borderWidth: { type: 'number', default: 0 },
            borderColor: { type: 'string', default: '#000000' },
            borderRadius: { type: 'number', default: 0 },
            shadowPreset: { type: 'string', default: 'none' },
            legalText: { type: 'string', default: '' }
        },
        edit: function (props) {
            const { attributes, setAttributes } = props;
            const { companyName, address, backgroundColor, textColor, textSize, websiteUrl, padding, legalText } = attributes;
            const defaultLegalText = (typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults && newsletterBlocks.defaults.footerLegalText) || 'You received this email because you are subscribed to our newsletter. {{UNSUBSCRIBE}}';
            const effectiveLegalText = (legalText && legalText.trim() !== '') ? legalText : defaultLegalText;

            // Attach wrapper styles to the outer block wrapper so dimension/border panels
            // visibly update the editor preview. See buildWrapperStyles for the merge rules.
            const footerBlockProps = useBlockProps({
                className: 'dpemail-newsletter-footer',
                style: Object.assign({
                    backgroundColor: backgroundColor,
                    color: textColor,
                    padding: (typeof padding === 'number' ? padding : 30) + 'px',
                    textAlign: 'center',
                    borderTop: '1px solid #eee',
                    fontSize: textSize + 'px'
                }, buildWrapperStyles(attributes))
            });

            return el(Fragment, {},
                el(InspectorControls, {},
                    el(PanelBody, { title: __('Footer Settings', 'dp-email-newsletter') },
                        el(TextControl, {
                            label: __('Company Name', 'dp-email-newsletter'),
                            value: companyName,
                            onChange: function (value) {
                                setAttributes({ companyName: value });
                            },
                            __nextHasNoMarginBottom: true,
                            __next40pxDefaultSize: true
                        }),
                        el('p', {}, __('Address', 'dp-email-newsletter')),
                        el('textarea', {
                            value: address,
                            onChange: function (event) {
                                setAttributes({ address: event.target.value });
                            },
                            rows: 3,
                            style: { width: '100%' }
                        }),
                        el(TextControl, {
                            label: __('Website URL', 'dp-email-newsletter'),
                            value: websiteUrl,
                            onChange: function (value) {
                                setAttributes({ websiteUrl: value });
                            },
                            __nextHasNoMarginBottom: true,
                            __next40pxDefaultSize: true
                        }),
                        el('p', {}, __('Background Color', 'dp-email-newsletter')),
                        el(ColorPalette, {
                            value: backgroundColor,
                            onChange: function (value) {
                                setAttributes({ backgroundColor: value || '#f8f9fa' });
                            }
                        }),
                        el('p', {}, __('Text Color', 'dp-email-newsletter')),
                        el(ColorPalette, {
                            value: textColor,
                            onChange: function (value) {
                                setAttributes({ textColor: value || '#666666' });
                            }
                        }),
                        el(RangeControl, {
                            label: __('Text Size', 'dp-email-newsletter'),
                            value: textSize,
                            onChange: function (value) {
                                setAttributes({ textSize: value });
                            },
                            min: 10,
                            max: 20
                        }),
                        el('p', { style: { marginTop: '16px', marginBottom: '4px', fontWeight: 600 } }, __('Legal / Unsubscribe Text', 'dp-email-newsletter')),
                        el('textarea', {
                            value: legalText,
                            placeholder: defaultLegalText,
                            onChange: function (event) {
                                setAttributes({ legalText: event.target.value });
                            },
                            rows: 3,
                            style: { width: '100%', fontFamily: 'inherit', fontSize: '12px' }
                        }),
                        el('p', { style: { fontSize: '11px', color: '#646970', marginTop: '4px' } },
                            __('Use {{UNSUBSCRIBE}} where the link should appear. Leave empty to use the global default. If the token is missing, the unsubscribe link is appended automatically for compliance.', 'dp-email-newsletter')
                        )
                    ),
                    dimensionsPanelControls(attributes, setAttributes),
                    borderShadowPanelControls(attributes, setAttributes)
                ),
                el('div', footerBlockProps,
                    el('div', { className: 'newsletter-company-info' },
                        el(RichText, {
                            tagName: 'p',
                            style: {
                                margin: '0 0 10px 0',
                                fontWeight: 'bold',
                                fontSize: textSize + 'px'
                            },
                            value: companyName,
                            onChange: function (value) {
                                setAttributes({ companyName: value });
                            },
                            placeholder: __('Company Name', 'dp-email-newsletter')
                        }),
                        address && el('p', {
                            style: {
                                margin: '0 0 15px 0',
                                fontSize: textSize + 'px'
                            }
                        }, address)
                    ),
                    el('div', {
                        className: 'newsletter-legal-links',
                        style: { fontSize: (textSize - 2) + 'px', marginTop: '20px' }
                    },
                        (function () {
                            const unsubAnchor = el('a', { href: '#', style: { color: textColor } }, __('Unsubscribe', 'dp-email-newsletter'));
                            const token = '{{UNSUBSCRIBE}}';
                            if (effectiveLegalText.indexOf(token) !== -1) {
                                const parts = effectiveLegalText.split(token);
                                return el('p', { style: { margin: '0' } }, parts[0], unsubAnchor, parts.slice(1).join(token));
                            }
                            return el('p', { style: { margin: '0' } }, effectiveLegalText + ' ', unsubAnchor);
                        })()
                    )
                )
            );
        },
        save: function () {
            return null; // Rendered in PHP
        }
    });

    // Newsletter Button Block
    registerBlockType('dpemail/newsletter-button', {
        apiVersion: 2,
        title: __('Newsletter Button', 'dp-email-newsletter'),
        icon: 'button',
        category: 'layout',
        attributes: {
            text: {
                type: 'string',
                default: __('Click Here', 'dp-email-newsletter')
            },
            url: {
                type: 'string',
                default: ''
            },
            backgroundColor: {
                type: 'string',
                default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.buttonBackgroundColor : '#0073aa'
            },
            textColor: {
                type: 'string',
                default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.buttonTextColor : '#ffffff'
            },
            borderRadius: {
                type: 'number',
                default: 4
            },
            alignment: {
                type: 'string',
                default: 'center'
            },
            textSize: {
                type: 'number',
                default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.buttonTextSize : 14
            },
            padding: {
                type: 'number',
                default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.buttonPadding : 12
            },
            borderWidth: {
                type: 'number',
                default: 0
            },
            borderColor: {
                type: 'string',
                default: '#000000'
            },
            marginTop: { type: 'number', default: 20 },
            marginBottom: { type: 'number', default: 20 },
            shadowPreset: { type: 'string', default: 'none' }
        },
        edit: function (props) {
            const { attributes, setAttributes } = props;
            const { text, url, backgroundColor, textColor, borderRadius, alignment, textSize, padding, borderWidth, borderColor } = attributes;

            const alignStyle = alignment === 'left' ? 'flex-start' :
                alignment === 'right' ? 'flex-end' : 'center';

            // Attach outer wrapper styles via useBlockProps. Border is handled on the inner <a>
            // (via the existing inline style block) so we exclude it here with includeBorder: false.
            const buttonBlockProps = useBlockProps({
                className: 'dpemail-newsletter-button',
                style: Object.assign({
                    display: 'flex',
                    justifyContent: alignStyle
                }, buildWrapperStyles(attributes, { includeBorder: false }))
            });

            return el(Fragment, {},
                el(InspectorControls, {},
                    el(PanelBody, { title: __('Button Settings', 'dp-email-newsletter') },
                        el(TextControl, {
                            label: __('Button Text', 'dp-email-newsletter'),
                            value: text,
                            onChange: function (value) {
                                setAttributes({ text: value });
                            },
                            __nextHasNoMarginBottom: true,
                            __next40pxDefaultSize: true
                        }),
                        el(TextControl, {
                            label: __('URL', 'dp-email-newsletter'),
                            value: url,
                            onChange: function (value) {
                                setAttributes({ url: value });
                            },
                            __nextHasNoMarginBottom: true,
                            __next40pxDefaultSize: true
                        }),
                        el(SelectControl, {
                            label: __('Alignment', 'dp-email-newsletter'),
                            value: alignment,
                            options: [
                                { label: __('Left', 'dp-email-newsletter'), value: 'left' },
                                { label: __('Center', 'dp-email-newsletter'), value: 'center' },
                                { label: __('Right', 'dp-email-newsletter'), value: 'right' }
                            ],
                            onChange: function (value) {
                                setAttributes({ alignment: value });
                            }
                        }),
                        el(RangeControl, {
                            label: __('Border Radius', 'dp-email-newsletter'),
                            value: borderRadius,
                            onChange: function (value) {
                                setAttributes({ borderRadius: value });
                            },
                            min: 0,
                            max: 20
                        }),
                        el('p', {}, __('Background Color', 'dp-email-newsletter')),
                        el(ColorPalette, {
                            value: backgroundColor,
                            onChange: function (value) {
                                setAttributes({ backgroundColor: value || '#0073aa' });
                            }
                        }),
                        el('p', {}, __('Text Color', 'dp-email-newsletter')),
                        el(ColorPalette, {
                            value: textColor,
                            onChange: function (value) {
                                setAttributes({ textColor: value || '#ffffff' });
                            }
                        }),
                        el(RangeControl, {
                            label: __('Text Size', 'dp-email-newsletter'),
                            value: textSize,
                            onChange: function (value) {
                                setAttributes({ textSize: value });
                            },
                            min: 10,
                            max: 24
                        }),
                        el(RangeControl, {
                            label: __('Padding', 'dp-email-newsletter'),
                            value: padding,
                            onChange: function (value) {
                                setAttributes({ padding: value });
                            },
                            min: 4,
                            max: 30
                        }),
                        el(RangeControl, {
                            label: __('Border Width', 'dp-email-newsletter'),
                            value: borderWidth,
                            onChange: function (value) {
                                setAttributes({ borderWidth: value });
                            },
                            min: 0,
                            max: 8
                        }),
                        el('p', {}, __('Border Color', 'dp-email-newsletter')),
                        el(ColorPalette, {
                            value: borderColor,
                            onChange: function (value) {
                                setAttributes({ borderColor: value || '#000000' });
                            }
                        })
                    ),
                    dimensionsPanelControls(attributes, setAttributes, { showPadding: false }),
                    borderShadowPanelControls(attributes, setAttributes, { showBorder: false })
                ),
                el('div', buttonBlockProps,
                    el(RichText, {
                        tagName: 'a',
                        style: {
                            display: 'inline-block',
                            backgroundColor: backgroundColor,
                            color: textColor,
                            padding: padding + 'px ' + (padding * 2) + 'px',
                            textDecoration: 'none',
                            borderRadius: borderRadius + 'px',
                            fontWeight: 'bold',
                            border: (borderWidth > 0 ? borderWidth + 'px solid ' + borderColor : 'none'),
                            fontSize: textSize + 'px'
                        },
                        value: text,
                        onChange: function (value) {
                            setAttributes({ text: value });
                        },
                        placeholder: __('Button Text', 'dp-email-newsletter')
                    })
                )
            );
        },
        save: function () {
            return null; // Rendered in PHP
        }
    });

    // WooCommerce Product Blocks (only register if WooCommerce is active)
    if (typeof newsletterBlocks !== 'undefined' && newsletterBlocks.woocommerceActive) {

        // Product Showcase Block
        registerBlockType('dpemail/product-showcase', {
            title: __('Product Showcase', 'dp-email-newsletter'),
            icon: 'store',
            category: 'widgets',
            attributes: {
                productId: {
                    type: 'number',
                    default: 0
                },
                productName: {
                    type: 'string',
                    default: ''
                },
                productDescription: {
                    type: 'string',
                    default: ''
                },
                productImage: {
                    type: 'string',
                    default: ''
                },
                productPrice: {
                    type: 'string',
                    default: ''
                },
                productUrl: {
                    type: 'string',
                    default: ''
                },
                showPrice: {
                    type: 'boolean',
                    default: true
                },
                showButton: {
                    type: 'boolean',
                    default: true
                },
                buttonText: {
                    type: 'string',
                    default: __('Shop Now', 'dp-email-newsletter')
                },
                buttonTextColor: {
                    type: 'string',
                    default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.buttonTextColor : '#ffffff'
                },
                buttonTextSize: {
                    type: 'number',
                    default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.buttonTextSize : 14
                },
                buttonBackgroundColor: {
                    type: 'string',
                    default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.buttonBackgroundColor : '#0073aa'
                },
                priceColor: {
                    type: 'string',
                    default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.textColor : '#333333'
                },
                backgroundColor: {
                    type: 'string',
                    default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.backgroundColor : '#ffffff'
                },
                padding: { type: 'number', default: 20 },
                marginTop: { type: 'number', default: 20 },
                marginBottom: { type: 'number', default: 20 },
                borderWidth: { type: 'number', default: 0 },
                borderColor: { type: 'string', default: '#000000' },
                borderRadius: { type: 'number', default: 8 },
                shadowPreset: { type: 'string', default: 'none' }
            },
            edit: function (props) {
                const { attributes, setAttributes } = props;
                const { productId, productName, productDescription, productImage, productPrice, productUrl, showPrice, showButton, buttonText, buttonTextColor, buttonTextSize, buttonBackgroundColor, priceColor, backgroundColor } = attributes;
                const [productSearch, setProductSearch] = wp.element.useState('');
                const [searchResults, setSearchResults] = wp.element.useState([]);
                const [isSearching, setIsSearching] = wp.element.useState(false);

                // Function to search products
                const searchProducts = function (searchTerm) {
                    if (searchTerm.length < 2) {
                        setSearchResults([]);
                        return;
                    }

                    setIsSearching(true);

                    // Debug logging
                    console.log('Searching for:', searchTerm);
                    console.log('newsletterBlocks object:', newsletterBlocks);
                    console.log('Nonce value:', newsletterBlocks ? newsletterBlocks.nonce : 'undefined');

                    wp.apiFetch({
                        path: '/dpemail/v1/products/search?search=' + encodeURIComponent(searchTerm) + '&per_page=10'
                    }).then(function (products) {
                        console.log('Search results:', products);
                        setSearchResults(products || []);
                        setIsSearching(false);
                    }).catch(function (error) {
                        console.error('Product search error:', error);
                        console.error('Error details:', {
                            message: error.message,
                            code: error.code,
                            data: error.data
                        });
                        setSearchResults([]);
                        setIsSearching(false);
                    });
                };

                // Function to select a product
                const selectProduct = function (product) {
                    setAttributes({
                        productId: product.id,
                        productName: product.name,
                        productDescription: product.short_description ? product.short_description.replace(/<[^>]*>/g, '') : '',
                        productImage: product.images && product.images[0] ? product.images[0].src : '',
                        productPrice: product.price_html || '',
                        productUrl: product.permalink || ''
                    });
                    setProductSearch(product.name);
                    setSearchResults([]);
                };

                return el(Fragment, {},
                    el(InspectorControls, {},
                        el(PanelBody, { title: __('Product Settings', 'dp-email-newsletter') },
                            el('div', { style: { marginBottom: '16px' } },
                                el('label', { style: { display: 'block', marginBottom: '8px', fontWeight: 'bold' } }, __('Search Products', 'dp-email-newsletter')),
                                el('input', {
                                    type: 'text',
                                    value: productSearch,
                                    placeholder: __('Type to search products...', 'dp-email-newsletter'),
                                    onChange: function (event) {
                                        const value = event.target.value;
                                        setProductSearch(value);
                                        searchProducts(value);
                                    },
                                    style: { width: '100%', padding: '8px', border: '1px solid #ddd', borderRadius: '4px' }
                                }),
                                isSearching && el('p', { style: { margin: '8px 0', fontStyle: 'italic' } }, __('Searching...', 'dp-email-newsletter')),
                                searchResults.length > 0 && el('div', {
                                    style: {
                                        maxHeight: '200px',
                                        overflowY: 'auto',
                                        border: '1px solid #ddd',
                                        borderRadius: '4px',
                                        marginTop: '8px'
                                    }
                                },
                                    searchResults.map(function (product) {
                                        return el('div', {
                                            key: product.id,
                                            onClick: function () { selectProduct(product); },
                                            style: {
                                                padding: '8px',
                                                borderBottom: '1px solid #eee',
                                                cursor: 'pointer',
                                                display: 'flex',
                                                alignItems: 'center'
                                            },
                                            onMouseEnter: function (e) { e.target.style.backgroundColor = '#f0f0f0'; },
                                            onMouseLeave: function (e) { e.target.style.backgroundColor = 'transparent'; }
                                        },
                                            product.images && product.images[0] && el('img', {
                                                src: product.images[0].src,
                                                alt: product.name,
                                                style: { width: '40px', height: '40px', objectFit: 'cover', marginRight: '8px', borderRadius: '4px' }
                                            }),
                                            el('div', {},
                                                el('div', { style: { fontWeight: 'bold', fontSize: '14px' } }, product.name),
                                                el('div', { style: { fontSize: '12px', color: '#666' } }, product.price_html ? product.price_html.replace(/<[^>]*>/g, '') : '')
                                            )
                                        );
                                    })
                                )
                            ),
                            productId > 0 && el('div', { style: { marginBottom: '16px', padding: '12px', border: '1px solid #ddd', borderRadius: '4px', backgroundColor: '#f9f9f9' } },
                                el('strong', {}, __('Selected Product:', 'dp-email-newsletter') + ' '),
                                el('span', {}, productName),
                                el('br'),
                                el(Button, {
                                    className: 'button button-secondary',
                                    onClick: function () {
                                        setAttributes({
                                            productId: 0,
                                            productName: '',
                                            productDescription: '',
                                            productImage: '',
                                            productPrice: '',
                                            productUrl: ''
                                        });
                                        setProductSearch('');
                                    },
                                    style: { marginTop: '8px' }
                                }, __('Remove Product', 'dp-email-newsletter'))
                            ),
                            el(TextControl, {
                                label: __('Button Text', 'dp-email-newsletter'),
                                value: buttonText,
                                onChange: function (value) {
                                    setAttributes({ buttonText: value });
                                },
                                __nextHasNoMarginBottom: true,
                                __next40pxDefaultSize: true
                            }),
                            el(RangeControl, {
                                label: __('Button Text Size (px)', 'dp-email-newsletter'),
                                value: buttonTextSize,
                                onChange: function (value) {
                                    setAttributes({ buttonTextSize: value });
                                },
                                min: 10,
                                max: 24
                            }),
                            el('p', {}, __('Button Background Color', 'dp-email-newsletter')),
                            el(ColorPalette, {
                                value: buttonBackgroundColor,
                                onChange: function (value) {
                                    setAttributes({ buttonBackgroundColor: value || '#0073aa' });
                                }
                            }),
                            el('p', {}, __('Button Text Color', 'dp-email-newsletter')),
                            el(ColorPalette, {
                                value: buttonTextColor,
                                onChange: function (value) {
                                    setAttributes({ buttonTextColor: value || '#ffffff' });
                                }
                            }),
                            el('p', {}, __('Product Description', 'dp-email-newsletter')),
                            el('textarea', {
                                value: productDescription,
                                onChange: function (event) {
                                    setAttributes({ productDescription: event.target.value });
                                },
                                placeholder: __('Enter product description...', 'dp-email-newsletter'),
                                rows: 3,
                                style: { width: '100%', marginBottom: '16px' }
                            }),
                            el('label', {},
                                el('input', {
                                    type: 'checkbox',
                                    checked: showPrice,
                                    onChange: function (event) {
                                        setAttributes({ showPrice: event.target.checked });
                                    }
                                }),
                                ' ' + __('Show Price', 'dp-email-newsletter')
                            ),
                            el('br'),
                            el('label', {},
                                el('input', {
                                    type: 'checkbox',
                                    checked: showButton,
                                    onChange: function (event) {
                                        setAttributes({ showButton: event.target.checked });
                                    }
                                }),
                                ' ' + __('Show Button', 'dp-email-newsletter')
                            ),
                            el('p', {}, __('Price Color', 'dp-email-newsletter')),
                            el(ColorPalette, {
                                value: priceColor,
                                onChange: function (value) {
                                    setAttributes({ priceColor: value || '#333333' });
                                }
                            }),
                            el('p', {}, __('Background Color', 'dp-email-newsletter')),
                            el(ColorPalette, {
                                value: backgroundColor,
                                onChange: function (value) {
                                    setAttributes({ backgroundColor: value || '#ffffff' });
                                }
                            })
                        ),
                        dimensionsPanelControls(attributes, setAttributes),
                        borderShadowPanelControls(attributes, setAttributes)
                    ),
                    el('div', {
                        className: 'dpemail-product-showcase',
                        style: Object.assign({
                            backgroundColor: backgroundColor,
                            padding: (attributes.padding || 20) + 'px',
                            border: '1px solid #eee',
                            textAlign: 'center'
                        }, buildWrapperStyles(attributes))
                    },
                        productId > 0 ? [
                            productImage && el('div', {
                                key: 'image',
                                style: { marginBottom: '15px' }
                            },
                                el('img', {
                                    src: productImage,
                                    alt: productName,
                                    style: { maxWidth: '100%', width: '100%', height: 'auto', display: 'block', margin: '0 auto' }
                                })
                            ),
                            el(RichText, {
                                key: 'title',
                                tagName: 'h3',
                                style: { margin: '0 0 10px 0', color: '#333' },
                                value: productName,
                                onChange: function (value) {
                                    setAttributes({ productName: value });
                                },
                                placeholder: __('Product Name', 'dp-email-newsletter')
                            }),
                            el(RichText, {
                                key: 'description',
                                tagName: 'p',
                                style: { margin: '0 0 15px 0', color: '#555', fontSize: '14px' },
                                value: productDescription,
                                onChange: function (value) {
                                    setAttributes({ productDescription: value });
                                },
                                placeholder: __('Product description...', 'dp-email-newsletter')
                            }),
                            showPrice && productPrice && el('div', {
                                key: 'price',
                                style: { fontSize: '18px', fontWeight: 'bold', color: priceColor, marginBottom: '15px' },
                                dangerouslySetInnerHTML: { __html: productPrice }
                            }),
                            showButton && el('div', {
                                key: 'button',
                                style: { marginTop: '15px' }
                            },
                                el('a', {
                                    href: '#',
                                    style: {
                                        display: 'inline-block',
                                        backgroundColor: buttonBackgroundColor,
                                        color: buttonTextColor,
                                        fontSize: buttonTextSize + 'px',
                                        padding: '12px 24px',
                                        textDecoration: 'none',
                                        borderRadius: '4px',
                                        fontWeight: 'bold'
                                    }
                                }, buttonText)
                            )
                        ] : el('p', {}, __('Please search and select a product to showcase.', 'dp-email-newsletter'))
                    )
                );
            },
            save: function () {
                return null; // Rendered in PHP
            }
        });

        // Product Grid Block
        registerBlockType('dpemail/product-grid', {
            title: __('Product Grid', 'dp-email-newsletter'),
            icon: 'grid-view',
            category: 'widgets',
            attributes: {
                numberOfProducts: {
                    type: 'number',
                    default: 4
                },
                columns: {
                    type: 'number',
                    default: 2
                },
                category: {
                    type: 'string',
                    default: ''
                },
                orderBy: {
                    type: 'string',
                    default: 'date'
                },
                showPrice: {
                    type: 'boolean',
                    default: true
                },
                padding: { type: 'number', default: 20 },
                marginTop: { type: 'number', default: 20 },
                marginBottom: { type: 'number', default: 20 },
                borderWidth: { type: 'number', default: 0 },
                borderColor: { type: 'string', default: '#000000' },
                borderRadius: { type: 'number', default: 0 },
                shadowPreset: { type: 'string', default: 'none' }
            },
            edit: function (props) {
                const { attributes, setAttributes } = props;
                const { numberOfProducts, columns, category, orderBy, showPrice } = attributes;

                return el(Fragment, {},
                    el(InspectorControls, {},
                        el(PanelBody, { title: __('Grid Settings', 'dp-email-newsletter') },
                            el(RangeControl, {
                                label: __('Number of Products', 'dp-email-newsletter'),
                                value: numberOfProducts,
                                onChange: function (value) {
                                    setAttributes({ numberOfProducts: value });
                                },
                                min: 1,
                                max: 12
                            }),
                            el(RangeControl, {
                                label: __('Columns', 'dp-email-newsletter'),
                                value: columns,
                                onChange: function (value) {
                                    setAttributes({ columns: value });
                                },
                                min: 1,
                                max: 4
                            }),
                            el(TextControl, {
                                label: __('Category Slug (optional)', 'dp-email-newsletter'),
                                value: category,
                                onChange: function (value) {
                                    setAttributes({ category: value });
                                },
                                __nextHasNoMarginBottom: true,
                                __next40pxDefaultSize: true
                            }),
                            el(SelectControl, {
                                label: __('Order By', 'dp-email-newsletter'),
                                value: orderBy,
                                options: [
                                    { label: __('Date', 'dp-email-newsletter'), value: 'date' },
                                    { label: __('Title', 'dp-email-newsletter'), value: 'title' },
                                    { label: __('Price', 'dp-email-newsletter'), value: 'meta_value_num' },
                                    { label: __('Random', 'dp-email-newsletter'), value: 'rand' }
                                ],
                                onChange: function (value) {
                                    setAttributes({ orderBy: value });
                                }
                            }),
                            el('label', {},
                                el('input', {
                                    type: 'checkbox',
                                    checked: showPrice,
                                    onChange: function (event) {
                                        setAttributes({ showPrice: event.target.checked });
                                    }
                                }),
                                ' ' + __('Show Prices', 'dp-email-newsletter')
                            )
                        ),
                        dimensionsPanelControls(attributes, setAttributes),
                        borderShadowPanelControls(attributes, setAttributes)
                    ),
                    el('div', {
                        className: 'dpemail-product-grid',
                        style: Object.assign({
                            padding: (attributes.padding || 20) + 'px',
                            border: '1px solid #eee',
                            textAlign: 'center'
                        }, buildWrapperStyles(attributes))
                    },
                        el('p', {}, __('Product Grid: ', 'dp-email-newsletter') + numberOfProducts + __(' products in ', 'dp-email-newsletter') + columns + __(' columns', 'dp-email-newsletter'))
                    )
                );
            },
            save: function () {
                return null; // Rendered in PHP
            }
        });

        // Sale Banner Block
        registerBlockType('dpemail/sale-banner', {
            title: __('Sale Banner', 'dp-email-newsletter'),
            icon: 'megaphone',
            category: 'widgets',
            attributes: {
                title: {
                    type: 'string',
                    default: __('Special Offer!', 'dp-email-newsletter')
                },
                subtitle: {
                    type: 'string',
                    default: __('Limited time only', 'dp-email-newsletter')
                },
                buttonText: {
                    type: 'string',
                    default: __('Shop Sale', 'dp-email-newsletter')
                },
                buttonUrl: {
                    type: 'string',
                    default: ''
                },
                backgroundColor: {
                    type: 'string',
                    default: '#e74c3c'
                },
                textColor: {
                    type: 'string',
                    default: '#ffffff'
                },
                padding: { type: 'number', default: 30 },
                marginTop: { type: 'number', default: 20 },
                marginBottom: { type: 'number', default: 20 },
                borderWidth: { type: 'number', default: 0 },
                borderColor: { type: 'string', default: '#000000' },
                borderRadius: { type: 'number', default: 8 },
                shadowPreset: { type: 'string', default: 'none' }
            },
            edit: function (props) {
                const { attributes, setAttributes } = props;
                const { title, subtitle, buttonText, buttonUrl, backgroundColor, textColor } = attributes;

                return el(Fragment, {},
                    el(InspectorControls, {},
                        el(PanelBody, { title: __('Banner Settings', 'dp-email-newsletter') },
                            el(TextControl, {
                                label: __('Title', 'dp-email-newsletter'),
                                value: title,
                                onChange: function (value) {
                                    setAttributes({ title: value });
                                },
                                __nextHasNoMarginBottom: true,
                                __next40pxDefaultSize: true
                            }),
                            el(TextControl, {
                                label: __('Subtitle', 'dp-email-newsletter'),
                                value: subtitle,
                                onChange: function (value) {
                                    setAttributes({ subtitle: value });
                                },
                                __nextHasNoMarginBottom: true,
                                __next40pxDefaultSize: true
                            }),
                            el(TextControl, {
                                label: __('Button Text', 'dp-email-newsletter'),
                                value: buttonText,
                                onChange: function (value) {
                                    setAttributes({ buttonText: value });
                                },
                                __nextHasNoMarginBottom: true,
                                __next40pxDefaultSize: true
                            }),
                            el(TextControl, {
                                label: __('Button URL', 'dp-email-newsletter'),
                                value: buttonUrl,
                                onChange: function (value) {
                                    setAttributes({ buttonUrl: value });
                                },
                                __nextHasNoMarginBottom: true,
                                __next40pxDefaultSize: true
                            }),
                            el('p', {}, __('Background Color', 'dp-email-newsletter')),
                            el(ColorPalette, {
                                value: backgroundColor,
                                onChange: function (value) {
                                    setAttributes({ backgroundColor: value || '#e74c3c' });
                                }
                            }),
                            el('p', {}, __('Text Color', 'dp-email-newsletter')),
                            el(ColorPalette, {
                                value: textColor,
                                onChange: function (value) {
                                    setAttributes({ textColor: value || '#ffffff' });
                                }
                            })
                        ),
                        dimensionsPanelControls(attributes, setAttributes),
                        borderShadowPanelControls(attributes, setAttributes)
                    ),
                    el('div', {
                        className: 'dpemail-sale-banner',
                        style: Object.assign({
                            backgroundColor: backgroundColor,
                            color: textColor,
                            padding: (attributes.padding || 30) + 'px',
                            textAlign: 'center'
                        }, buildWrapperStyles(attributes))
                    },
                        el(RichText, {
                            tagName: 'h2',
                            style: {
                                margin: '0 0 10px 0',
                                fontSize: '28px',
                                fontWeight: 'bold',
                                color: textColor
                            },
                            value: title,
                            onChange: function (value) {
                                setAttributes({ title: value });
                            },
                            placeholder: __('Sale Title', 'dp-email-newsletter')
                        }),
                        el(RichText, {
                            tagName: 'p',
                            style: {
                                margin: '0 0 20px 0',
                                fontSize: '16px',
                                color: textColor
                            },
                            value: subtitle,
                            onChange: function (value) {
                                setAttributes({ subtitle: value });
                            },
                            placeholder: __('Sale Subtitle', 'dp-email-newsletter')
                        }),
                        buttonUrl && el('a', {
                            href: buttonUrl,
                            style: {
                                display: 'inline-block',
                                backgroundColor: textColor,
                                color: backgroundColor,
                                padding: '15px 30px',
                                textDecoration: 'none',
                                borderRadius: '4px',
                                fontWeight: 'bold',
                                fontSize: '16px'
                            }
                        }, buttonText)
                    )
                );
            },
            save: function () {
                return null; // Rendered in PHP
            }
        });

        // Product Feature Block — one product, image beside or above the details.
        // Rendered in PHP from the live product; the name/image/price attributes
        // below only feed the editor preview.
        registerBlockType('dpemail/product-feature', {
            title: __('Product Feature', 'dp-email-newsletter'),
            description: __('Highlight a single product with its image, price and description.', 'dp-email-newsletter'),
            icon: 'star-filled',
            category: 'widgets',
            attributes: {
                productId: { type: 'number', default: 0 },
                productName: { type: 'string', default: '' },
                productImage: { type: 'string', default: '' },
                productPrice: { type: 'string', default: '' },
                productDescription: { type: 'string', default: '' },
                layout: { type: 'string', default: 'side-by-side' },
                showDescription: { type: 'boolean', default: true },
                showPrice: { type: 'boolean', default: true },
                backgroundColor: {
                    type: 'string',
                    default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.backgroundColor : '#ffffff'
                },
                marginTop: { type: 'number', default: 20 },
                marginBottom: { type: 'number', default: 20 },
                borderWidth: { type: 'number', default: 0 },
                borderColor: { type: 'string', default: '#000000' },
                borderRadius: { type: 'number', default: 8 },
                shadowPreset: { type: 'string', default: 'none' }
            },
            edit: function (props) {
                const { attributes, setAttributes } = props;
                const { productId, productName, productImage, productPrice, productDescription, layout, showDescription, showPrice, backgroundColor } = attributes;
                const [productSearch, setProductSearch] = wp.element.useState('');
                const [searchResults, setSearchResults] = wp.element.useState([]);
                const [isSearching, setIsSearching] = wp.element.useState(false);

                const searchProducts = function (searchTerm) {
                    if (searchTerm.length < 2) {
                        setSearchResults([]);
                        return;
                    }
                    setIsSearching(true);
                    wp.apiFetch({
                        path: '/dpemail/v1/products/search?search=' + encodeURIComponent(searchTerm) + '&per_page=10'
                    }).then(function (products) {
                        setSearchResults(products || []);
                        setIsSearching(false);
                    }).catch(function (error) {
                        console.error('Product search error:', error);
                        setSearchResults([]);
                        setIsSearching(false);
                    });
                };

                const selectProduct = function (product) {
                    setAttributes({
                        productId: product.id,
                        productName: product.name,
                        productImage: product.images && product.images[0] ? product.images[0].src : '',
                        productPrice: product.price_html || '',
                        productDescription: product.short_description ? product.short_description.replace(/<[^>]*>/g, '') : ''
                    });
                    setProductSearch(product.name);
                    setSearchResults([]);
                };

                const details = [
                    el('h3', { key: 'name', style: { margin: '0 0 10px 0', color: '#333' } }, productName),
                    showPrice && productPrice && el('div', {
                        key: 'price',
                        style: { fontSize: '20px', fontWeight: 'bold', color: '#e74c3c', marginBottom: '10px' },
                        dangerouslySetInnerHTML: { __html: productPrice }
                    }),
                    showDescription && productDescription && el('p', { key: 'desc', style: { margin: '0 0 15px 0', color: '#555', fontSize: '14px', lineHeight: 1.6 } }, productDescription),
                    el('span', {
                        key: 'button',
                        style: { display: 'inline-block', backgroundColor: '#0073aa', color: '#fff', padding: '10px 20px', borderRadius: '4px', fontWeight: 'bold', fontSize: '14px' }
                    }, __('View Product', 'dp-email-newsletter'))
                ];
                const image = productImage && el('img', {
                    src: productImage,
                    alt: productName,
                    style: { maxWidth: '100%', height: 'auto', display: 'block' }
                });

                return el(Fragment, {},
                    el(InspectorControls, {},
                        el(PanelBody, { title: __('Product', 'dp-email-newsletter') },
                            el('div', { style: { marginBottom: '16px' } },
                                el('label', { style: { display: 'block', marginBottom: '8px', fontWeight: 'bold' } }, __('Search Products', 'dp-email-newsletter')),
                                el('input', {
                                    type: 'text',
                                    value: productSearch,
                                    placeholder: __('Type to search products...', 'dp-email-newsletter'),
                                    onChange: function (event) {
                                        const value = event.target.value;
                                        setProductSearch(value);
                                        searchProducts(value);
                                    },
                                    style: { width: '100%', padding: '8px', border: '1px solid #ddd', borderRadius: '4px' }
                                }),
                                isSearching && el('p', { style: { margin: '8px 0', fontStyle: 'italic' } }, __('Searching...', 'dp-email-newsletter')),
                                searchResults.length > 0 && el('div', {
                                    style: { maxHeight: '200px', overflowY: 'auto', border: '1px solid #ddd', borderRadius: '4px', marginTop: '8px' }
                                },
                                    searchResults.map(function (product) {
                                        return el('div', {
                                            key: product.id,
                                            onClick: function () { selectProduct(product); },
                                            style: { padding: '8px', borderBottom: '1px solid #eee', cursor: 'pointer', display: 'flex', alignItems: 'center' }
                                        },
                                            product.images && product.images[0] && el('img', {
                                                src: product.images[0].src,
                                                alt: product.name,
                                                style: { width: '40px', height: '40px', objectFit: 'cover', marginRight: '8px', borderRadius: '4px' }
                                            }),
                                            el('div', {},
                                                el('div', { style: { fontWeight: 'bold', fontSize: '14px' } }, product.name),
                                                el('div', { style: { fontSize: '12px', color: '#666' } }, product.price_html ? product.price_html.replace(/<[^>]*>/g, '') : '')
                                            )
                                        );
                                    })
                                )
                            ),
                            productId > 0 && el('div', { style: { marginBottom: '16px', padding: '12px', border: '1px solid #ddd', borderRadius: '4px', backgroundColor: '#f9f9f9' } },
                                el('strong', {}, __('Selected Product:', 'dp-email-newsletter') + ' '),
                                el('span', {}, productName),
                                el('br'),
                                el(Button, {
                                    className: 'button button-secondary',
                                    onClick: function () {
                                        setAttributes({ productId: 0, productName: '', productImage: '', productPrice: '', productDescription: '' });
                                        setProductSearch('');
                                    },
                                    style: { marginTop: '8px' }
                                }, __('Remove Product', 'dp-email-newsletter'))
                            ),
                            el(SelectControl, {
                                label: __('Layout', 'dp-email-newsletter'),
                                value: layout,
                                options: [
                                    { label: __('Image beside details', 'dp-email-newsletter'), value: 'side-by-side' },
                                    { label: __('Image above details', 'dp-email-newsletter'), value: 'stacked' }
                                ],
                                onChange: function (value) { setAttributes({ layout: value }); }
                            }),
                            el('label', {},
                                el('input', {
                                    type: 'checkbox',
                                    checked: showPrice,
                                    onChange: function (event) { setAttributes({ showPrice: event.target.checked }); }
                                }),
                                ' ' + __('Show Price', 'dp-email-newsletter')
                            ),
                            el('br'),
                            el('label', {},
                                el('input', {
                                    type: 'checkbox',
                                    checked: showDescription,
                                    onChange: function (event) { setAttributes({ showDescription: event.target.checked }); }
                                }),
                                ' ' + __('Show Description', 'dp-email-newsletter')
                            ),
                            el('p', {}, __('Background Color', 'dp-email-newsletter')),
                            el(ColorPalette, {
                                value: backgroundColor,
                                onChange: function (value) { setAttributes({ backgroundColor: value || '#ffffff' }); }
                            })
                        ),
                        dimensionsPanelControls(attributes, setAttributes, { showPadding: false }),
                        borderShadowPanelControls(attributes, setAttributes)
                    ),
                    el('div', {
                        className: 'dpemail-product-feature',
                        style: Object.assign({ backgroundColor: backgroundColor, padding: '20px', border: '1px solid #eee' }, buildWrapperStyles(attributes))
                    },
                        productId > 0
                            ? (layout === 'side-by-side'
                                ? el('div', { style: { display: 'flex', gap: '20px', alignItems: 'flex-start' } },
                                    el('div', { style: { flex: '1 1 50%' } }, image),
                                    el('div', { style: { flex: '1 1 50%' } }, details)
                                )
                                : el('div', { style: { textAlign: 'center' } },
                                    el('div', { style: { marginBottom: '20px' } }, image),
                                    details
                                ))
                            : el('p', {}, __('Search for and select a product to feature.', 'dp-email-newsletter'))
                    )
                );
            },
            save: function () {
                return null; // Rendered in PHP
            }
        });
    }

    // Newsletter Menu Block
    registerBlockType('dpemail/newsletter-menu', {
        apiVersion: 2,
        title: __('Newsletter Menu', 'dp-email-newsletter'),
        icon: 'menu',
        category: 'layout',
        attributes: {
            items: { type: 'array', default: [] },
            alignment: { type: 'string', default: 'center' },
            textColor: { type: 'string', default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.textColor : '#333333' },
            linkColor: { type: 'string', default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.buttonBackgroundColor : '#0073aa' },
            fontSize: { type: 'number', default: typeof newsletterBlocks !== 'undefined' && newsletterBlocks.defaults ? newsletterBlocks.defaults.textSize : 14 },
            gap: { type: 'number', default: 16 },
            padding: { type: 'number', default: 0 },
            marginTop: { type: 'number', default: 10 },
            marginBottom: { type: 'number', default: 10 },
            borderWidth: { type: 'number', default: 0 },
            borderColor: { type: 'string', default: '#000000' },
            borderRadius: { type: 'number', default: 0 },
            shadowPreset: { type: 'string', default: 'none' }
        },
        edit: function (props) {
            const { attributes, setAttributes } = props;
            const { items, alignment, textColor, linkColor, fontSize, gap, padding } = attributes;
            const alignStyle = alignment === 'left' ? 'flex-start' : alignment === 'right' ? 'flex-end' : 'center';

            // Outer wrapper styles attached via useBlockProps so dimension panel changes
            // are visibly reflected in the editor preview.
            const menuBlockProps = useBlockProps({
                className: 'dpemail-newsletter-menu',
                style: Object.assign({
                    display: 'flex',
                    justifyContent: alignStyle,
                    gap: gap + 'px',
                    fontSize: fontSize + 'px',
                    color: textColor,
                    padding: (typeof padding === 'number' ? padding : 0) + 'px'
                }, buildWrapperStyles(attributes))
            });

            // Helper to update item
            const updateItem = function (index, key, value) {
                const newItems = items.slice();
                newItems[index] = Object.assign({}, newItems[index] || {}, { [key]: value });
                setAttributes({ items: newItems });
            };

            const addItem = function () {
                setAttributes({ items: [...items, { label: '', url: '' }] });
            };

            const removeItem = function (index) {
                const newItems = items.slice();
                newItems.splice(index, 1);
                setAttributes({ items: newItems });
            };

            return el(Fragment, {},
                el(InspectorControls, {},
                    el(PanelBody, { title: __('Menu Settings', 'dp-email-newsletter') },
                        el(SelectControl, {
                            label: __('Alignment', 'dp-email-newsletter'),
                            value: alignment,
                            options: [
                                { label: __('Left', 'dp-email-newsletter'), value: 'left' },
                                { label: __('Center', 'dp-email-newsletter'), value: 'center' },
                                { label: __('Right', 'dp-email-newsletter'), value: 'right' }
                            ],
                            onChange: function (value) { setAttributes({ alignment: value }); }
                        }),
                        el('p', {}, __('Text Color', 'dp-email-newsletter')),
                        el(ColorPalette, {
                            value: textColor,
                            onChange: function (value) { setAttributes({ textColor: value || '#333333' }); }
                        }),
                        el('p', {}, __('Link Color', 'dp-email-newsletter')),
                        el(ColorPalette, {
                            value: linkColor,
                            onChange: function (value) { setAttributes({ linkColor: value || '#0073aa' }); }
                        }),
                        el(RangeControl, {
                            label: __('Font Size (px)', 'dp-email-newsletter'),
                            value: fontSize,
                            onChange: function (value) { setAttributes({ fontSize: value }); },
                            min: 10,
                            max: 24
                        }),
                        el(RangeControl, {
                            label: __('Item Gap (px)', 'dp-email-newsletter'),
                            value: gap,
                            onChange: function (value) { setAttributes({ gap: value }); },
                            min: 0,
                            max: 40
                        })
                    ),
                    el(PanelBody, { title: __('Menu Items', 'dp-email-newsletter'), initialOpen: true },
                        el(Button, { className: 'button button-secondary', onClick: addItem }, __('Add Menu Item', 'dp-email-newsletter')),
                        (items && items.length > 0) && items.map(function (item, index) {
                            return el('div', { key: index, style: { marginTop: '12px', borderTop: '1px solid #eee', paddingTop: '12px' } },
                                el(TextControl, {
                                    label: __('Label', 'dp-email-newsletter'),
                                    value: item.label || '',
                                    onChange: function (value) { updateItem(index, 'label', value); }
                                }),
                                el(TextControl, {
                                    label: __('URL', 'dp-email-newsletter'),
                                    value: item.url || '',
                                    onChange: function (value) { updateItem(index, 'url', value); }
                                }),
                                el(Button, { className: 'button button-link-delete', onClick: function () { removeItem(index); } }, __('Remove', 'dp-email-newsletter'))
                            );
                        })
                    ),
                    dimensionsPanelControls(attributes, setAttributes),
                    borderShadowPanelControls(attributes, setAttributes)
                ),
                el('div', menuBlockProps,
                    (items && items.length > 0 ? items : [{ label: __('Home', 'dp-email-newsletter'), url: '#' }]).map(function (item, i) {
                        return el('span', { key: i },
                            el('a', {
                                href: item.url || '#',
                                style: { color: linkColor, textDecoration: 'none' }
                            }, item.label || __('Link', 'dp-email-newsletter'))
                        );
                    })
                )
            );
        },
        save: function () { return null; }
    });

    // Email Layout Blocks

    // Email Columns Block
    registerBlockType('dpemail/email-columns', {
        apiVersion: 2,
        title: __('Email Columns', 'dp-email-newsletter'),
        icon: 'columns',
        category: 'layout',
        attributes: {
            columns: {
                type: 'number',
                default: 2
            },
            columnGap: {
                type: 'number',
                default: 20
            },
            backgroundColor: {
                type: 'string',
                default: 'transparent'
            },
            padding: {
                type: 'number',
                default: 10
            },
            marginTop: { type: 'number', default: 20 },
            marginBottom: { type: 'number', default: 20 },
            borderWidth: { type: 'number', default: 0 },
            borderColor: { type: 'string', default: '#000000' },
            borderRadius: { type: 'number', default: 0 },
            shadowPreset: { type: 'string', default: 'none' }
        },
        edit: function (props) {
            const { attributes, setAttributes, clientId } = props;
            const { columns, columnGap, backgroundColor, padding } = attributes;

            // Access WordPress data selectors and dispatch functions safely
            const hasWpData = window.wp && window.wp.data;
            let replaceInnerBlocks, getBlocks;

            if (hasWpData) {
                const { useDispatch, useSelect } = window.wp.data;
                const dispatch = useDispatch('core/block-editor');
                const select = useSelect(function (select) {
                    return select('core/block-editor');
                });

                if (dispatch) replaceInnerBlocks = dispatch.replaceInnerBlocks;
                if (select) getBlocks = select.getBlocks;
            }

            const blockProps = useBlockProps({
                style: {
                    backgroundColor: backgroundColor !== 'transparent' ? backgroundColor : '#f9f9f9',
                    padding: `${padding}px`,
                    border: '1px dashed #ccc',
                    minHeight: '100px'
                }
            });

            // Generate template for columns based on the number selected
            const getColumnsTemplate = function () {
                var columnTemplates = [];
                for (var i = 0; i < columns; i++) {
                    columnTemplates.push(['core/column', {}, [
                        ['core/paragraph', {
                            placeholder: __('Add content to column ' + (i + 1) + '...', 'dp-email-newsletter')
                        }]
                    ]]);
                }
                return columnTemplates;
            };

            // Function to update columns when count changes
            const updateColumnsCount = function (newColumnCount) {
                setAttributes({ columns: newColumnCount });

                // Only try to update blocks if we have the necessary functions
                if (!replaceInnerBlocks || !getBlocks || !clientId) {
                    return;
                }

                try {
                    // Get the current inner blocks
                    const innerBlocks = getBlocks(clientId);

                    // Find the core/columns block
                    const columnsBlock = innerBlocks.find(function (block) {
                        return block.name === 'core/columns';
                    });

                    if (columnsBlock) {
                        // Create new column blocks
                        const newColumnBlocks = [];
                        const existingColumns = columnsBlock.innerBlocks || [];

                        for (var i = 0; i < newColumnCount; i++) {
                            if (i < existingColumns.length) {
                                // Keep existing content
                                newColumnBlocks.push(existingColumns[i]);
                            } else {
                                // Create new empty column using block creation API
                                if (window.wp && window.wp.blocks && window.wp.blocks.createBlock) {
                                    newColumnBlocks.push(window.wp.blocks.createBlock('core/column', {}, [
                                        window.wp.blocks.createBlock('core/paragraph', {
                                            placeholder: __('Add content to column ' + (i + 1) + '...', 'dp-email-newsletter')
                                        })
                                    ]));
                                }
                            }
                        }

                        // Update the columns block with new column count and inner blocks
                        if (window.wp && window.wp.blocks && window.wp.blocks.createBlock) {
                            const updatedColumnsBlock = window.wp.blocks.createBlock('core/columns', {
                                columns: newColumnCount,
                                style: {
                                    spacing: {
                                        blockGap: columnGap + 'px'
                                    }
                                }
                            }, newColumnBlocks);

                            // Replace the inner blocks
                            replaceInnerBlocks(clientId, [updatedColumnsBlock]);
                        }
                    }
                } catch (error) {
                    // Silently fail if there's an error - template will still work
                    console.warn('Column update failed, but block will still function:', error);
                }
            };

            return el(Fragment, {},
                el(InspectorControls, {},
                    el(PanelBody, { title: __('Column Settings', 'dp-email-newsletter') },
                        el(RangeControl, {
                            label: __('Number of Columns', 'dp-email-newsletter'),
                            value: columns,
                            onChange: updateColumnsCount,
                            min: 1,
                            max: 4
                        }),
                        !hasWpData && el('p', { style: { fontSize: '12px', color: '#666', marginTop: '8px' } },
                            __('Column count will apply to new blocks. To change existing blocks, remove and re-add the columns.', 'dp-email-newsletter')
                        ),
                        el(RangeControl, {
                            label: __('Column Gap (px)', 'dp-email-newsletter'),
                            value: columnGap,
                            onChange: function (value) {
                                setAttributes({ columnGap: value });
                            },
                            min: 0,
                            max: 50
                        }),
                        el(RangeControl, {
                            label: __('Padding (px)', 'dp-email-newsletter'),
                            value: padding,
                            onChange: function (value) {
                                setAttributes({ padding: value });
                            },
                            min: 0,
                            max: 50
                        }),
                        el(TextControl, {
                            label: __('Background Color', 'dp-email-newsletter'),
                            value: backgroundColor,
                            onChange: function (value) {
                                setAttributes({ backgroundColor: value });
                            }
                        })
                    ),
                    dimensionsPanelControls(attributes, setAttributes, { showPadding: false }),
                    borderShadowPanelControls(attributes, setAttributes)
                ),
                el('div', Object.assign({}, blockProps, { style: Object.assign({}, blockProps.style || {}, buildWrapperStyles(attributes)) }),
                    el('div', {
                        style: {
                            fontSize: '12px',
                            color: '#666',
                            marginBottom: '10px',
                            textAlign: 'center',
                            fontWeight: 'bold',
                            borderBottom: '1px solid #ddd',
                            paddingBottom: '8px'
                        }
                    }, __('Email Columns (Table-based for Email)', 'dp-email-newsletter')),
                    el(InnerBlocks, {
                        allowedBlocks: [
                            'core/columns',
                            'core/column',
                            'core/paragraph',
                            'core/heading',
                            'core/list',
                            'core/image',
                            'core/quote',
                            'dpemail/newsletter-button',
                            'dpemail/product-showcase'
                        ],
                        template: [
                            ['core/columns', {
                                columns: columns,
                                style: {
                                    spacing: {
                                        blockGap: columnGap + 'px'
                                    }
                                }
                            }, getColumnsTemplate()]
                        ],
                        templateLock: false
                    })
                )
            );
        },
        save: function () {
            return el('div', useBlockProps.save(), el(InnerBlocks.Content));
        }
    });

    // Email Grid Block
    registerBlockType('dpemail/email-grid', {
        apiVersion: 2,
        title: __('Email Grid', 'dp-email-newsletter'),
        icon: 'grid-view',
        category: 'layout',
        attributes: {
            columns: {
                type: 'number',
                default: 3
            },
            gap: {
                type: 'number',
                default: 15
            },
            backgroundColor: {
                type: 'string',
                default: 'transparent'
            },
            padding: { type: 'number', default: 15 },
            marginTop: { type: 'number', default: 20 },
            marginBottom: { type: 'number', default: 20 },
            borderWidth: { type: 'number', default: 0 },
            borderColor: { type: 'string', default: '#000000' },
            borderRadius: { type: 'number', default: 0 },
            shadowPreset: { type: 'string', default: 'none' }
        },
        edit: function (props) {
            const { attributes, setAttributes } = props;
            const { columns, gap, backgroundColor } = attributes;

            const blockProps = useBlockProps({
                style: {
                    display: 'grid',
                    gridTemplateColumns: `repeat(${columns}, 1fr)`,
                    gap: `${gap}px`,
                    backgroundColor: backgroundColor !== 'transparent' ? backgroundColor : '#f9f9f9',
                    padding: '15px',
                    border: '1px dashed #ccc',
                    minHeight: '120px'
                }
            });
            const wrapperProps = Object.assign({}, blockProps, { style: Object.assign({}, blockProps.style || {}, buildWrapperStyles(attributes)) });
            const innerBlocksConfig = {
                allowedBlocks: [
                    'core/paragraph',
                    'core/heading',
                    'core/list',
                    'core/image',
                    'core/quote',
                    'dpemail/newsletter-button',
                    'dpemail/product-showcase'
                ],
                template: [
                    ['core/paragraph', { placeholder: __('Add content to this grid layout...', 'dp-email-newsletter') }]
                ]
            };
            const innerBlocksProps = useInnerBlocksProps
                ? useInnerBlocksProps(wrapperProps, innerBlocksConfig)
                : Object.assign({}, wrapperProps, { children: el(InnerBlocks, innerBlocksConfig) });

            return el(Fragment, {},
                el(InspectorControls, {},
                    el(PanelBody, { title: __('Grid Settings', 'dp-email-newsletter') },
                        el(RangeControl, {
                            label: __('Number of Columns', 'dp-email-newsletter'),
                            value: columns,
                            onChange: function (value) {
                                setAttributes({ columns: value });
                            },
                            min: 1,
                            max: 6
                        }),
                        el(RangeControl, {
                            label: __('Gap (px)', 'dp-email-newsletter'),
                            value: gap,
                            onChange: function (value) {
                                setAttributes({ gap: value });
                            },
                            min: 0,
                            max: 30
                        }),
                        el(TextControl, {
                            label: __('Background Color', 'dp-email-newsletter'),
                            value: backgroundColor,
                            onChange: function (value) {
                                setAttributes({ backgroundColor: value });
                            }
                        })
                    ),
                    dimensionsPanelControls(attributes, setAttributes),
                    borderShadowPanelControls(attributes, setAttributes)
                ),
                // Inner blocks are mounted as direct children of the grid wrapper
                // (useInnerBlocksProps) so each one occupies its own grid cell.
                // Plain <InnerBlocks> adds a wrapper div, which would sit in the
                // first cell and stack every child inside it.
                el('div', innerBlocksProps)
            );
        },
        save: function () {
            return el('div', useBlockProps.save(), el(InnerBlocks.Content));
        }
    });

    // Email Container Block
    registerBlockType('dpemail/email-container', {
        apiVersion: 2,
        title: __('Email Container', 'dp-email-newsletter'),
        icon: 'align-center',
        category: 'layout',
        attributes: {
            backgroundColor: {
                type: 'string',
                default: 'transparent'
            },
            padding: {
                type: 'number',
                default: 20
            },
            borderRadius: {
                type: 'number',
                default: 0
            },
            borderColor: {
                type: 'string',
                default: 'transparent'
            },
            borderWidth: {
                type: 'number',
                default: 0
            },
            marginTop: { type: 'number', default: 20 },
            marginBottom: { type: 'number', default: 20 },
            shadowPreset: { type: 'string', default: 'none' }
        },
        edit: function (props) {
            const { attributes, setAttributes } = props;
            const { backgroundColor, padding, borderRadius, borderColor, borderWidth } = attributes;

            const blockProps = useBlockProps({
                style: {
                    backgroundColor: backgroundColor !== 'transparent' ? backgroundColor : 'transparent',
                    padding: `${padding}px`,
                    borderRadius: `${borderRadius}px`,
                    border: borderWidth > 0 ? `${borderWidth}px solid ${borderColor}` : '1px dashed #ccc',
                    minHeight: '100px'
                }
            });

            return el(Fragment, {},
                el(InspectorControls, {},
                    el(PanelBody, { title: __('Container Settings', 'dp-email-newsletter') },
                        el(RangeControl, {
                            label: __('Padding (px)', 'dp-email-newsletter'),
                            value: padding,
                            onChange: function (value) {
                                setAttributes({ padding: value });
                            },
                            min: 0,
                            max: 50
                        }),
                        el(RangeControl, {
                            label: __('Border Radius (px)', 'dp-email-newsletter'),
                            value: borderRadius,
                            onChange: function (value) {
                                setAttributes({ borderRadius: value });
                            },
                            min: 0,
                            max: 20
                        }),
                        el(RangeControl, {
                            label: __('Border Width (px)', 'dp-email-newsletter'),
                            value: borderWidth,
                            onChange: function (value) {
                                setAttributes({ borderWidth: value });
                            },
                            min: 0,
                            max: 10
                        }),
                        el(TextControl, {
                            label: __('Background Color', 'dp-email-newsletter'),
                            value: backgroundColor,
                            onChange: function (value) {
                                setAttributes({ backgroundColor: value });
                            }
                        }),
                        el(TextControl, {
                            label: __('Border Color', 'dp-email-newsletter'),
                            value: borderColor,
                            onChange: function (value) {
                                setAttributes({ borderColor: value });
                            }
                        })
                    ),
                    dimensionsPanelControls(attributes, setAttributes, { showPadding: false }),
                    borderShadowPanelControls(attributes, setAttributes, { showBorder: false })
                ),
                el('div', Object.assign({}, blockProps, { style: Object.assign({}, blockProps.style || {}, buildWrapperStyles(attributes, { includeBorder: false })) }),
                    el(InnerBlocks, {
                        allowedBlocks: [
                            'core/paragraph',
                            'core/heading',
                            'core/list',
                            'core/image',
                            'core/quote',
                            'dpemail/newsletter-button',
                            'dpemail/product-showcase'
                        ],
                        template: [
                            ['core/paragraph', { placeholder: __('Add content inside this container...', 'dp-email-newsletter') }]
                        ]
                    })
                )
            );
        },
        save: function () {
            return el('div', useBlockProps.save(), el(InnerBlocks.Content));
        }
    });

    // ─── Extend core blocks (Group, Heading, Paragraph) with email dimension/border/shadow controls ───

    (function () {
        var hooks = window.wp.hooks;
        var compose = window.wp.compose;
        if (!hooks || !compose) return;

        var coreBlocksToExtend = ['core/group', 'core/heading', 'core/paragraph'];

        // 1. Register custom attributes on core blocks
        hooks.addFilter('blocks.registerBlockType', 'dpemail/core-dimension-attrs', function (settings, name) {
            if (coreBlocksToExtend.indexOf(name) === -1) return settings;

            settings.attributes = Object.assign({}, settings.attributes, {
                dpemailPadding: { type: 'number', default: 0 },
                dpemailMarginTop: { type: 'number', default: 0 },
                dpemailMarginBottom: { type: 'number', default: 0 },
                dpemailBorderWidth: { type: 'number', default: 0 },
                dpemailBorderColor: { type: 'string', default: '#000000' },
                dpemailBorderRadius: { type: 'number', default: 0 },
                dpemailShadowPreset: { type: 'string', default: 'none' }
            });

            return settings;
        });

        // 2. Add InspectorControls panels
        hooks.addFilter('editor.BlockEdit', 'dpemail/core-dimension-controls', compose.createHigherOrderComponent(function (BlockEdit) {
            return function (props) {
                if (coreBlocksToExtend.indexOf(props.name) === -1) {
                    return el(BlockEdit, props);
                }

                var attrs = props.attributes;
                var setAttrs = props.setAttributes;

                // Map prefixed attributes to helper format
                var dimProxy = {
                    padding: attrs.dpemailPadding || 0,
                    marginTop: attrs.dpemailMarginTop || 0,
                    marginBottom: attrs.dpemailMarginBottom || 0
                };
                var dimSet = function (newAttrs) {
                    var mapped = {};
                    if ('padding' in newAttrs) mapped.dpemailPadding = newAttrs.padding;
                    if ('marginTop' in newAttrs) mapped.dpemailMarginTop = newAttrs.marginTop;
                    if ('marginBottom' in newAttrs) mapped.dpemailMarginBottom = newAttrs.marginBottom;
                    setAttrs(mapped);
                };

                var borderProxy = {
                    borderWidth: attrs.dpemailBorderWidth || 0,
                    borderColor: attrs.dpemailBorderColor || '#000000',
                    borderRadius: attrs.dpemailBorderRadius || 0,
                    shadowPreset: attrs.dpemailShadowPreset || 'none'
                };
                var borderSet = function (newAttrs) {
                    var mapped = {};
                    if ('borderWidth' in newAttrs) mapped.dpemailBorderWidth = newAttrs.borderWidth;
                    if ('borderColor' in newAttrs) mapped.dpemailBorderColor = newAttrs.borderColor;
                    if ('borderRadius' in newAttrs) mapped.dpemailBorderRadius = newAttrs.borderRadius;
                    if ('shadowPreset' in newAttrs) mapped.dpemailShadowPreset = newAttrs.shadowPreset;
                    setAttrs(mapped);
                };

                return el(Fragment, {},
                    el(BlockEdit, props),
                    el(InspectorControls, {},
                        dimensionsPanelControls(dimProxy, dimSet),
                        borderShadowPanelControls(borderProxy, borderSet)
                    )
                );
            };
        }, 'dpemailCoreDimensionControls'));

        // 3. Apply styles to editor preview
        hooks.addFilter('editor.BlockListBlock', 'dpemail/core-dimension-styles', compose.createHigherOrderComponent(function (BlockListBlock) {
            return function (props) {
                if (coreBlocksToExtend.indexOf(props.name) === -1) {
                    return el(BlockListBlock, props);
                }

                var attrs = props.attributes;
                var wrapperStyle = {};

                if (attrs.dpemailPadding) wrapperStyle.padding = attrs.dpemailPadding + 'px';
                if (attrs.dpemailMarginTop) wrapperStyle.marginTop = attrs.dpemailMarginTop + 'px';
                if (attrs.dpemailMarginBottom) wrapperStyle.marginBottom = attrs.dpemailMarginBottom + 'px';
                if (attrs.dpemailBorderWidth > 0) wrapperStyle.border = attrs.dpemailBorderWidth + 'px solid ' + (attrs.dpemailBorderColor || '#000000');
                if (attrs.dpemailBorderRadius > 0) wrapperStyle.borderRadius = attrs.dpemailBorderRadius + 'px';
                if (attrs.dpemailShadowPreset && attrs.dpemailShadowPreset !== 'none' && shadowPresets[attrs.dpemailShadowPreset]) {
                    wrapperStyle.boxShadow = shadowPresets[attrs.dpemailShadowPreset];
                }

                if (Object.keys(wrapperStyle).length === 0) {
                    return el(BlockListBlock, props);
                }

                return el(BlockListBlock, Object.assign({}, props, {
                    wrapperProps: Object.assign({}, props.wrapperProps, {
                        style: Object.assign({}, (props.wrapperProps && props.wrapperProps.style) || {}, wrapperStyle)
                    })
                }));
            };
        }, 'dpemailCoreDimensionStyles'));
    })();

})(
    window.wp.blocks,
    window.wp.blockEditor,
    window.wp.components,
    window.wp.i18n,
    window.wp.element
);