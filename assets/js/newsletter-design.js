/**
 * Newsletter Design Override Sidebar
 * Dedicated sidebar for newsletter-specific design customization
 */

(function($) {
    'use strict';

    // Check if React and WordPress components are available
    if (typeof wp === 'undefined' || !wp.element || !wp.components || !wp.plugins) {
        console.error('DpemailWP: WordPress editor APIs not available for design override pane');
        return;
    }
    
    if (!wp.editPost && !wp.editor) {
        console.error('DpemailWP: Neither wp.editPost nor wp.editor available for design override pane');
        return;
    }

    const { createElement: e, useState, useEffect, Fragment } = wp.element;
    const { Panel, PanelBody, PanelRow, Button, Spinner, Notice, ColorPalette, BaseControl, RangeControl, TextControl } = wp.components;
    const { PluginSidebar, PluginSidebarMoreMenuItem } = wp.editor || wp.editPost;
    const { registerPlugin } = wp.plugins;
    const { __, sprintf } = wp.i18n;

    /**
     * Design Override Panel Component
     */
    function DesignOverridePane() {
        // Normalize initial settings data types and populate defaults
        const normalizeSettings = (rawSettings) => {
            const normalized = { ...rawSettings };
            const globalDefaults = dpemailDesign.data.globalDefaults || {};
            
            // Initialize design override fields with defaults if not present
            const designFields = [
                'body_background_color', 'newsletter_background_color', 'header_background_color',
                'footer_background_color', 'text_color', 'header_text_color', 'footer_text_color',
                'button_background_color', 'button_text_color',
                'text_size', 'button_text_size', 'button_padding', 'header_text_size', 'footer_text_size',
                'container_shadow'
            ];
            designFields.forEach(field => {
                if (normalized[field] === undefined || normalized[field] === '') {
                    // Use override value if set, otherwise use global default for display
                    normalized[field] = normalized[field] || globalDefaults[field] || '';
                }
            });
            
            return normalized;
        };

        // State management
        const [settings, setSettings] = useState(normalizeSettings(dpemailDesign.data.currentSettings));
        const [isLoading, setIsLoading] = useState(false);
        const [error, setError] = useState(null);

        // Get default Gutenberg color palette
        const getColorPalette = () => {
            // WordPress default color palette
            const defaultColors = [
                { name: 'Black', color: '#000000' },
                { name: 'Cyan bluish gray', color: '#abb8c3' },
                { name: 'White', color: '#ffffff' },
                { name: 'Pale pink', color: '#f78da7' },
                { name: 'Vivid red', color: '#cf2e2e' },
                { name: 'Luminous vivid orange', color: '#ff6900' },
                { name: 'Luminous vivid amber', color: '#fcb900' },
                { name: 'Light green cyan', color: '#7bdcb5' },
                { name: 'Vivid green cyan', color: '#00d084' },
                { name: 'Pale cyan blue', color: '#8ed1fc' },
                { name: 'Vivid cyan blue', color: '#0693e3' },
                { name: 'Vivid purple', color: '#9b51e0' },
            ];

            // Try to get theme colors from WordPress settings
            const themeColors = wp.data?.select('core/block-editor')?.getSettings()?.colors || [];
            
            return themeColors.length > 0 ? themeColors : defaultColors;
        };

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
            
            console.log('DpemailWP: Saving design settings', {
                postId: dpemailDesign.data.postId,
                settings: newSettings,
                timestamp: new Date().toISOString()
            });
            
            $.ajax({
                url: dpemailDesign.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'dpemail_save_design_settings',
                    post_id: dpemailDesign.data.postId,
                    settings: newSettings,
                    nonce: dpemailDesign.nonce
                },
                success: function(response) {
                    setIsLoading(false);
                    console.log('DpemailWP: Design save response received', response);
                    
                    if (response.success) {
                        // Update local state with verified data if available
                        if (response.data.verification) {
                            console.log('DpemailWP: Design save verification', response.data.verification);
                        }
                        
                        // Clear any previous errors
                        setError(null);
                    } else {
                        const errorMessage = response.data || 'Failed to save design settings';
                        console.error('DpemailWP: Design save failed', errorMessage);
                        setError(errorMessage);
                    }
                },
                error: function(xhr, status, error) {
                    setIsLoading(false);
                    const errorMessage = 'Network error while saving design settings: ' + error;
                    console.error('DpemailWP: Design AJAX error', {
                        status: status,
                        error: error,
                        response: xhr.responseText
                    });
                    setError(errorMessage);
                }
            });
        };

        return e(Fragment, {},
            // Error notice
            error && e(Notice, {
                status: 'error',
                onRemove: () => setError(null)
            }, error),

            // Loading indicator
            isLoading && e('div', { className: 'emailit-loading-overlay' },
                e(Spinner),
                e('span', {}, __('Saving...', 'dp-email-newsletter'))
            ),

            // Main design override panel
            e(Panel, {},
                e(PanelBody, {
                    title: __('Design Override', 'dp-email-newsletter'),
                    initialOpen: true
                },
                    e('div', { className: 'dpemail-design-override' },
                        e('p', { style: { fontSize: '13px', color: '#646970', marginBottom: '15px' } },
                            __('Override global design settings for this newsletter only. Leave empty to use global defaults.', 'dp-email-newsletter')
                        ),
                        
                        // Background Colors
                        e('h4', { style: { marginBottom: '10px', fontSize: '14px' } }, __('Background Colors', 'dp-email-newsletter')),
                        
                        e(PanelRow, {},
                            e(BaseControl, {
                                label: __('Body Background', 'dp-email-newsletter'),
                                help: dpemailDesign.data.globalDefaults.body_background_color ? 
                                    sprintf(__('Default: %s', 'dp-email-newsletter'), dpemailDesign.data.globalDefaults.body_background_color) : 
                                    null
                            },
                                e(ColorPalette, {
                                    colors: getColorPalette(),
                                    value: settings.body_background_color,
                                    onChange: (color) => updateSetting('body_background_color', color || ''),
                                    disableCustomColors: false,
                                    clearable: true
                                })
                            )
                        ),
                        
                        e(PanelRow, {},
                            e(BaseControl, {
                                label: __('Newsletter Background', 'dp-email-newsletter'),
                                help: dpemailDesign.data.globalDefaults.newsletter_background_color ? 
                                    sprintf(__('Default: %s', 'dp-email-newsletter'), dpemailDesign.data.globalDefaults.newsletter_background_color) : 
                                    null
                            },
                                e(ColorPalette, {
                                    colors: getColorPalette(),
                                    value: settings.newsletter_background_color,
                                    onChange: (color) => updateSetting('newsletter_background_color', color || ''),
                                    disableCustomColors: false,
                                    clearable: true
                                })
                            )
                        ),
                        
                        e(PanelRow, {},
                            e(BaseControl, {
                                label: __('Header Background', 'dp-email-newsletter'),
                                help: dpemailDesign.data.globalDefaults.header_background_color ? 
                                    sprintf(__('Default: %s', 'dp-email-newsletter'), dpemailDesign.data.globalDefaults.header_background_color) : 
                                    null
                            },
                                e(ColorPalette, {
                                    colors: getColorPalette(),
                                    value: settings.header_background_color,
                                    onChange: (color) => updateSetting('header_background_color', color || ''),
                                    disableCustomColors: false,
                                    clearable: true
                                })
                            )
                        ),
                        
                        e(PanelRow, {},
                            e(BaseControl, {
                                label: __('Footer Background', 'dp-email-newsletter'),
                                help: dpemailDesign.data.globalDefaults.footer_background_color ? 
                                    sprintf(__('Default: %s', 'dp-email-newsletter'), dpemailDesign.data.globalDefaults.footer_background_color) : 
                                    null
                            },
                                e(ColorPalette, {
                                    colors: getColorPalette(),
                                    value: settings.footer_background_color,
                                    onChange: (color) => updateSetting('footer_background_color', color || ''),
                                    disableCustomColors: false,
                                    clearable: true
                                })
                            )
                        ),
                        
                        // Text Colors
                        e('h4', { style: { marginBottom: '10px', fontSize: '14px', marginTop: '20px' } }, __('Text Colors', 'dp-email-newsletter')),
                        
                        e(PanelRow, {},
                            e(BaseControl, {
                                label: __('Body Text', 'dp-email-newsletter'),
                                help: dpemailDesign.data.globalDefaults.text_color ? 
                                    sprintf(__('Default: %s', 'dp-email-newsletter'), dpemailDesign.data.globalDefaults.text_color) : 
                                    null
                            },
                                e(ColorPalette, {
                                    colors: getColorPalette(),
                                    value: settings.text_color,
                                    onChange: (color) => updateSetting('text_color', color || ''),
                                    disableCustomColors: false,
                                    clearable: true
                                })
                            )
                        ),
                        
                        e(PanelRow, {},
                            e(BaseControl, {
                                label: __('Header Text', 'dp-email-newsletter'),
                                help: dpemailDesign.data.globalDefaults.header_text_color ? 
                                    sprintf(__('Default: %s', 'dp-email-newsletter'), dpemailDesign.data.globalDefaults.header_text_color) : 
                                    null
                            },
                                e(ColorPalette, {
                                    colors: getColorPalette(),
                                    value: settings.header_text_color,
                                    onChange: (color) => updateSetting('header_text_color', color || ''),
                                    disableCustomColors: false,
                                    clearable: true
                                })
                            )
                        ),
                        
                        e(PanelRow, {},
                            e(BaseControl, {
                                label: __('Footer Text', 'dp-email-newsletter'),
                                help: dpemailDesign.data.globalDefaults.footer_text_color ? 
                                    sprintf(__('Default: %s', 'dp-email-newsletter'), dpemailDesign.data.globalDefaults.footer_text_color) : 
                                    null
                            },
                                e(ColorPalette, {
                                    colors: getColorPalette(),
                                    value: settings.footer_text_color,
                                    onChange: (color) => updateSetting('footer_text_color', color || ''),
                                    disableCustomColors: false,
                                    clearable: true
                                })
                            )
                        ),
                        
                        // Button Colors
                        e('h4', { style: { marginBottom: '10px', fontSize: '14px', marginTop: '20px' } }, __('Button Colors', 'dp-email-newsletter')),
                        
                        e(PanelRow, {},
                            e(BaseControl, {
                                label: __('Button Background', 'dp-email-newsletter'),
                                help: dpemailDesign.data.globalDefaults.button_background_color ? 
                                    sprintf(__('Default: %s', 'dp-email-newsletter'), dpemailDesign.data.globalDefaults.button_background_color) : 
                                    null
                            },
                                e(ColorPalette, {
                                    colors: getColorPalette(),
                                    value: settings.button_background_color,
                                    onChange: (color) => updateSetting('button_background_color', color || ''),
                                    disableCustomColors: false,
                                    clearable: true
                                })
                            )
                        ),
                        
                        e(PanelRow, {},
                            e(BaseControl, {
                                label: __('Button Text', 'dp-email-newsletter'),
                                help: dpemailDesign.data.globalDefaults.button_text_color ? 
                                    sprintf(__('Default: %s', 'dp-email-newsletter'), dpemailDesign.data.globalDefaults.button_text_color) : 
                                    null
                            },
                                e(ColorPalette, {
                                    colors: getColorPalette(),
                                    value: settings.button_text_color,
                                    onChange: (color) => updateSetting('button_text_color', color || ''),
                                    disableCustomColors: false,
                                    clearable: true
                                })
                            )
                        ),
                        
                        // Text Sizes
                        e('h4', { style: { marginBottom: '10px', fontSize: '14px', marginTop: '20px' } }, __('Text Sizes', 'dp-email-newsletter')),
                        
                        e(PanelRow, {},
                            e(BaseControl, {
                                label: __('Default Text Size (px)', 'dp-email-newsletter'),
                                help: dpemailDesign.data.globalDefaults.text_size ? 
                                    sprintf(__('Default: %dpx', 'dp-email-newsletter'), dpemailDesign.data.globalDefaults.text_size) : 
                                    null
                            },
                                e(RangeControl, {
                                    value: parseInt(settings.text_size) || dpemailDesign.data.globalDefaults.text_size || 14,
                                    onChange: (value) => updateSetting('text_size', value || ''),
                                    min: 8,
                                    max: 48,
                                    step: 1
                                })
                            )
                        ),
                        
                        e(PanelRow, {},
                            e(BaseControl, {
                                label: __('Header Text Size (px)', 'dp-email-newsletter'),
                                help: dpemailDesign.data.globalDefaults.header_text_size ? 
                                    sprintf(__('Default: %dpx', 'dp-email-newsletter'), dpemailDesign.data.globalDefaults.header_text_size) : 
                                    null
                            },
                                e(RangeControl, {
                                    value: parseInt(settings.header_text_size) || dpemailDesign.data.globalDefaults.header_text_size || 24,
                                    onChange: (value) => updateSetting('header_text_size', value || ''),
                                    min: 12,
                                    max: 72,
                                    step: 1
                                })
                            )
                        ),
                        
                        e(PanelRow, {},
                            e(BaseControl, {
                                label: __('Footer Text Size (px)', 'dp-email-newsletter'),
                                help: dpemailDesign.data.globalDefaults.footer_text_size ? 
                                    sprintf(__('Default: %dpx', 'dp-email-newsletter'), dpemailDesign.data.globalDefaults.footer_text_size) : 
                                    null
                            },
                                e(RangeControl, {
                                    value: parseInt(settings.footer_text_size) || dpemailDesign.data.globalDefaults.footer_text_size || 12,
                                    onChange: (value) => updateSetting('footer_text_size', value || ''),
                                    min: 8,
                                    max: 24,
                                    step: 1
                                })
                            )
                        ),
                        
                        // Button Settings
                        e('h4', { style: { marginBottom: '10px', fontSize: '14px', marginTop: '20px' } }, __('Button Settings', 'dp-email-newsletter')),
                        
                        e(PanelRow, {},
                            e(BaseControl, {
                                label: __('Button Text Size (px)', 'dp-email-newsletter'),
                                help: dpemailDesign.data.globalDefaults.button_text_size ? 
                                    sprintf(__('Default: %dpx', 'dp-email-newsletter'), dpemailDesign.data.globalDefaults.button_text_size) : 
                                    null
                            },
                                e(RangeControl, {
                                    value: parseInt(settings.button_text_size) || dpemailDesign.data.globalDefaults.button_text_size || 14,
                                    onChange: (value) => updateSetting('button_text_size', value || ''),
                                    min: 8,
                                    max: 32,
                                    step: 1
                                })
                            )
                        ),
                        
                        e(PanelRow, {},
                            e(BaseControl, {
                                label: __('Button Padding (px)', 'dp-email-newsletter'),
                                help: dpemailDesign.data.globalDefaults.button_padding ? 
                                    sprintf(__('Default: %dpx', 'dp-email-newsletter'), dpemailDesign.data.globalDefaults.button_padding) : 
                                    null
                            },
                                e(RangeControl, {
                                    value: parseInt(settings.button_padding) || dpemailDesign.data.globalDefaults.button_padding || 12,
                                    onChange: (value) => updateSetting('button_padding', value || ''),
                                    min: 0,
                                    max: 50,
                                    step: 1
                                })
                            )
                        ),
                        
                        // Container Settings
                        e('h4', { style: { marginBottom: '10px', fontSize: '14px', marginTop: '20px' } }, __('Container Settings', 'dp-email-newsletter')),
                        
                        e(PanelRow, {},
                            e(BaseControl, {
                                label: __('Container Shadow', 'dp-email-newsletter'),
                                help: dpemailDesign.data.globalDefaults.container_shadow ? 
                                    sprintf(__('Default: %s', 'dp-email-newsletter'), dpemailDesign.data.globalDefaults.container_shadow) : 
                                    null
                            },
                                e(TextControl, {
                                    value: settings.container_shadow || '',
                                    onChange: (value) => updateSetting('container_shadow', value || ''),
                                    placeholder: dpemailDesign.data.globalDefaults.container_shadow || '0 4px 8px rgba(0, 0, 0, 0.1)',
                                    help: __('CSS box-shadow value (e.g., "0 4px 8px rgba(0, 0, 0, 0.1)")', 'dp-email-newsletter')
                                })
                            )
                        ),
                        
                        // Reset button
                        e(PanelRow, {},
                            e(Button, {
                                variant: 'secondary',
                                isSmall: true,
                                onClick: () => {
                                    const resetSettings = { ...settings };
                                    // Clear all design overrides
                                    ['body_background_color', 'newsletter_background_color', 'header_background_color', 
                                     'footer_background_color', 'text_color', 'header_text_color', 'footer_text_color',
                                     'button_background_color', 'button_text_color', 'text_size', 'button_text_size',
                                     'button_padding', 'header_text_size', 'footer_text_size', 'container_shadow'].forEach(key => {
                                        resetSettings[key] = '';
                                    });
                                    setSettings(resetSettings);
                                    saveSettings(resetSettings);
                                },
                                style: { marginTop: '15px' }
                            }, __('Reset to Global Defaults', 'dp-email-newsletter'))
                        )
                    )
                )
            )
        );
    }

    /**
     * Newsletter Design Override Sidebar Component
     */
    function NewsletterDesignSidebar() {
        return e(PluginSidebar, {
            name: 'newsletter-design-sidebar',
            title: __('Design Override', 'dp-email-newsletter'),
            icon: 'art'
        },
            e(DesignOverridePane)
        );
    }

    /**
     * Newsletter Design Override Plugin with Menu Item
     */
    function NewsletterDesignPlugin() {
        return e(Fragment, {},
            e(PluginSidebarMoreMenuItem, {
                target: 'newsletter-design-sidebar',
                icon: 'art'
            }, __('Design Override', 'dp-email-newsletter')),
            e(NewsletterDesignSidebar)
        );
    }

    /**
     * Initialize the design override pane
     */
    window.DpemailDesignPane = {
        init: function() {
            try {
                // Wait for editor to be ready with retry mechanism
                let retryCount = 0;
                const maxRetries = 20;
                
                const waitForEditor = () => {
                    const editor = wp.data?.select('core/editor');
                    const postType = editor?.getCurrentPostType();
                    
                    console.log('DpemailWP: Initializing design override pane for post type:', postType, `(attempt ${retryCount + 1})`);
                    
                    if (postType === 'dpemail_newsletter') {
                        // Register the plugin sidebar
                        registerPlugin('dpemail-newsletter-design', {
                            render: NewsletterDesignPlugin,
                            icon: 'art'
                        });
                        
                        console.log('DpemailWP: Newsletter design override sidebar registered successfully');
                        return true;
                    } else if (postType === null && retryCount < maxRetries) {
                        // Post type not ready yet, retry
                        retryCount++;
                        setTimeout(waitForEditor, 250);
                        return false;
                    } else if (postType !== 'dpemail_newsletter') {
                        console.log('DpemailWP: Not a newsletter post type, skipping design override pane');
                        return true;
                    }
                };
                
                waitForEditor();
                
            } catch (error) {
                console.error('DpemailWP: Error initializing design override pane:', error);
            }
        }
    };

})(jQuery);