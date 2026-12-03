/**
 * Contact Form Gutenberg Block
 * Allows editors to configure form fields without touching functions.php.
 */
(function (blocks, element, blockEditor, components, i18n) {
    var registerBlockType = blocks.registerBlockType;
    var createElement = element.createElement;
    var useState = element.useState;
    var useEffect = element.useEffect;
    var useBlockProps = blockEditor.useBlockProps;
    var InspectorControls = blockEditor.InspectorControls;
    var PanelBody = components.PanelBody;
    var TextControl = components.TextControl;
    var TextareaControl = components.TextareaControl;
    var ToggleControl = components.ToggleControl;
    var SelectControl = components.SelectControl;
    var Button = components.Button;
    var __ = i18n.__;

    var LOCKED_FIELDS = ['first_name', 'last_name', 'email', 'message'];
    var FIELD_TYPES = [
        { value: 'text',     label: __('Text', 'dp-email-newsletter') },
        { value: 'email',    label: __('Email', 'dp-email-newsletter') },
        { value: 'tel',      label: __('Phone', 'dp-email-newsletter') },
        { value: 'number',   label: __('Number', 'dp-email-newsletter') },
        { value: 'url',      label: __('URL', 'dp-email-newsletter') },
        { value: 'textarea', label: __('Text Area', 'dp-email-newsletter') },
        { value: 'select',   label: __('Dropdown', 'dp-email-newsletter') },
        { value: 'checkbox', label: __('Checkbox', 'dp-email-newsletter') },
        { value: 'hidden',   label: __('Hidden', 'dp-email-newsletter') },
    ];

    var defaultConfig = window.dpemailContactFormBlock || { defaultFields: [], restUrl: '', nonce: '' };
    var usedBlockIds = {}; // blockId -> owning clientId (duplicate detection within an editor session)

    function blankNewField() {
        return { name: '', label: '', type: 'text', required: false, placeholder: '', value: '', options: '' };
    }

    registerBlockType('dpemail/contact-form', {
        title: __('Contact Form', 'dp-email-newsletter'),
        icon: 'email-alt',
        category: 'dpemail',
        description: __('A configurable contact form with built-in and custom fields.', 'dp-email-newsletter'),
        keywords: [__('contact'), __('form'), __('email')],

        attributes: {
            title:            { type: 'string',  default: 'Contact Us' },
            showTitle:        { type: 'boolean', default: true },
            buttonText:       { type: 'string',  default: 'Send Message' },
            successMessage:   { type: 'string',  default: "Thank you! We'll be in touch shortly." },
            webhookUrl:       { type: 'string',  default: '' },
            fields:           { type: 'array',   default: [] },
            enableUrlPrefill:    { type: 'boolean', default: false },
            enableTurnstile:     { type: 'boolean', default: true },
            notificationEmails:  { type: 'string',  default: '' },
            blockId:             { type: 'string',  default: '' },
        },

        edit: function (props) {
            var attributes = props.attributes;
            var setAttributes = props.setAttributes;

            var fields = attributes.fields.length > 0
                ? attributes.fields
                : defaultConfig.defaultFields;

            // Sync default fields into attributes on first render
            useEffect(function () {
                if (attributes.fields.length === 0 && defaultConfig.defaultFields.length > 0) {
                    setAttributes({ fields: defaultConfig.defaultFields });
                }
            }, []);

            // Assign a stable, duplication-safe per-block id used to resolve this
            // exact block server-side on submission. Keyed by clientId so a remount
            // of the SAME instance keeps its id; only a genuine duplicate (same id,
            // different clientId) regenerates.
            useEffect(function () {
                var clientId = props.clientId;
                var id = attributes.blockId;
                if (!id || (usedBlockIds[id] && usedBlockIds[id] !== clientId)) {
                    id = 'cf-' + Math.random().toString(36).slice(2, 10) + Date.now().toString(36);
                    setAttributes({ blockId: id });
                }
                usedBlockIds[id] = clientId;
                return function () {
                    if (usedBlockIds[id] === clientId) {
                        delete usedBlockIds[id];
                    }
                };
            }, []);

            var _expandedState = useState(null);
            var expandedId     = _expandedState[0];
            var setExpandedId  = _expandedState[1];

            var _addFormState  = useState(false);
            var showAddForm    = _addFormState[0];
            var setShowAddForm = _addFormState[1];

            var _newFieldState = useState(blankNewField());
            var newField       = _newFieldState[0];
            var setNewField    = _newFieldState[1];


            var blockProps = useBlockProps({ className: 'dpemail-cf-preview' });

            function moveField(index, direction) {
                var newFields = fields.slice();
                var swapIndex = index + direction;
                if (swapIndex < 0 || swapIndex >= newFields.length) return;
                var tmp = newFields[index];
                newFields[index] = newFields[swapIndex];
                newFields[swapIndex] = tmp;
                setAttributes({ fields: newFields });
            }

            function toggleBuiltIn(fieldId, enabled) {
                setAttributes({
                    fields: fields.map(function (f) {
                        return f.id === fieldId ? Object.assign({}, f, { enabled: enabled }) : f;
                    }),
                });
            }

            function removeCustomField(fieldId) {
                setAttributes({ fields: fields.filter(function (f) { return f.id !== fieldId; }) });
            }

            function updateField(fieldId, changes) {
                setAttributes({
                    fields: fields.map(function (f) {
                        return f.id === fieldId ? Object.assign({}, f, changes) : f;
                    }),
                });
            }

            function handleAddField() {
                var name = (newField.name || '').trim().replace(/[^a-z0-9_]/gi, '_').toLowerCase();
                if (!name || !newField.label) return;

                var alreadyExists = fields.some(function (f) { return f.name === name; });
                if (alreadyExists) return;

                var options = newField.type === 'select'
                    ? newField.options.split('\n').map(function (o) { return o.trim(); }).filter(Boolean)
                    : [];

                var fieldObj = {
                    id:          'custom:' + name,
                    kind:        'custom',
                    name:        name,
                    label:       newField.label,
                    type:        newField.type,
                    required:    newField.required,
                    enabled:     true,
                    placeholder: newField.placeholder,
                    value:       newField.value,
                    options:     options,
                };

                setAttributes({ fields: fields.concat([fieldObj]) });
                setNewField(blankNewField());
                setShowAddForm(false);
            }

            // --- InspectorControls ---

            function renderFieldRow(field, index) {
                var isLocked   = field.kind === 'built_in' && LOCKED_FIELDS.indexOf(field.name) !== -1;
                var isExpanded = expandedId === field.id;

                var rowControl;
                if (isLocked) {
                    rowControl = createElement('span', { className: 'dpemail-cf-lock-icon', title: __('Required field', 'dp-email-newsletter') }, '🔒');
                } else if (field.kind === 'built_in') {
                    rowControl = createElement(ToggleControl, {
                        checked: field.enabled,
                        onChange: function (v) { toggleBuiltIn(field.id, v); },
                        label: null,
                    });
                } else {
                    rowControl = createElement(Button, {
                        isSmall: true,
                        isDestructive: true,
                        onClick: function (e) { e.stopPropagation(); removeCustomField(field.id); },
                        label: __('Remove field', 'dp-email-newsletter'),
                    }, '×');
                }

                var upBtn = createElement(Button, {
                    className: 'dpemail-cf-move-btn',
                    isSmall: true,
                    disabled: index === 0,
                    onClick: function (e) { e.stopPropagation(); moveField(index, -1); },
                    label: __('Move up', 'dp-email-newsletter'),
                }, '▲');

                var downBtn = createElement(Button, {
                    className: 'dpemail-cf-move-btn',
                    isSmall: true,
                    disabled: index === fields.length - 1,
                    onClick: function (e) { e.stopPropagation(); moveField(index, 1); },
                    label: __('Move down', 'dp-email-newsletter'),
                }, '▼');

                var row = createElement('div', {
                    key: field.id,
                    className: 'dpemail-cf-field-row',
                    onClick: function () { setExpandedId(isExpanded ? null : field.id); },
                },
                    createElement('div', { className: 'dpemail-cf-field-controls' }, upBtn, downBtn),
                    createElement('div', { className: 'dpemail-cf-field-row-body' },
                        createElement('span', { className: 'dpemail-cf-field-label' }, field.label || field.name),
                        createElement('span', { className: 'dpemail-cf-field-type-badge' }, field.type),
                    ),
                    createElement('div', { className: 'dpemail-cf-field-controls' }, rowControl),
                );

                if (!isExpanded) return row;

                // Detail editor
                var detail = createElement('div', { className: 'dpemail-cf-field-detail', key: field.id + '-detail' },
                    createElement(TextControl, {
                        label: __('Label', 'dp-email-newsletter'),
                        value: field.label || '',
                        onChange: function (v) { updateField(field.id, { label: v }); },
                    }),
                    field.type !== 'hidden' && createElement(TextControl, {
                        label: __('Placeholder', 'dp-email-newsletter'),
                        value: field.placeholder || '',
                        onChange: function (v) { updateField(field.id, { placeholder: v }); },
                    }),
                    field.kind === 'custom' && createElement(ToggleControl, {
                        label: __('Required', 'dp-email-newsletter'),
                        checked: !!field.required,
                        onChange: function (v) { updateField(field.id, { required: v }); },
                    }),
                    field.type === 'select' && createElement(TextareaControl, {
                        label: __('Options (one per line)', 'dp-email-newsletter'),
                        value: (field.options || []).join('\n'),
                        onChange: function (v) {
                            updateField(field.id, { options: v.split('\n').map(function (o) { return o.trim(); }).filter(Boolean) });
                        },
                        rows: 4,
                    }),
                    field.type === 'hidden' && createElement(TextControl, {
                        label: __('Hidden Value', 'dp-email-newsletter'),
                        value: field.value || '',
                        onChange: function (v) { updateField(field.id, { value: v }); },
                    }),
                );

                return [row, detail];
            }

            function renderAddForm() {
                return createElement('div', { className: 'dpemail-cf-add-form' },
                    createElement(TextControl, {
                        label: __('Field name (machine key)', 'dp-email-newsletter'),
                        value: newField.name,
                        onChange: function (v) {
                            setNewField(Object.assign({}, newField, {
                                name: v.replace(/[^a-z0-9_]/gi, '_').toLowerCase(),
                            }));
                        },
                        help: __('Letters, numbers, underscores only. ie _custom_field — Reuse an existing name for CRM consistency.', 'dp-email-newsletter'),
                    }),
                    createElement(TextControl, {
                        label: __('Label', 'dp-email-newsletter'),
                        value: newField.label,
                        onChange: function (v) { setNewField(Object.assign({}, newField, { label: v })); },
                    }),
                    createElement(SelectControl, {
                        label: __('Type', 'dp-email-newsletter'),
                        value: newField.type,
                        options: FIELD_TYPES,
                        onChange: function (v) { setNewField(Object.assign({}, newField, { type: v })); },
                    }),
                    createElement(ToggleControl, {
                        label: __('Required', 'dp-email-newsletter'),
                        checked: newField.required,
                        onChange: function (v) { setNewField(Object.assign({}, newField, { required: v })); },
                    }),
                    newField.type !== 'hidden' && createElement(TextControl, {
                        label: __('Placeholder', 'dp-email-newsletter'),
                        value: newField.placeholder,
                        onChange: function (v) { setNewField(Object.assign({}, newField, { placeholder: v })); },
                    }),
                    newField.type === 'hidden' && createElement(TextControl, {
                        label: __('Hidden Value', 'dp-email-newsletter'),
                        value: newField.value,
                        onChange: function (v) { setNewField(Object.assign({}, newField, { value: v })); },
                    }),
                    newField.type === 'select' && createElement(TextareaControl, {
                        label: __('Options (one per line)', 'dp-email-newsletter'),
                        value: newField.options,
                        onChange: function (v) { setNewField(Object.assign({}, newField, { options: v })); },
                        rows: 4,
                    }),
                    createElement('div', { className: 'dpemail-cf-add-form-actions' },
                        createElement(Button, {
                            variant: 'secondary',
                            onClick: function () { setShowAddForm(false); setNewField(blankNewField()); },
                        }, __('Cancel', 'dp-email-newsletter')),
                        createElement(Button, {
                            variant: 'primary',
                            onClick: handleAddField,
                            disabled: !newField.name.trim() || !newField.label.trim(),
                        }, __('Add Field', 'dp-email-newsletter')),
                    ),
                );
            }

            // --- Canvas preview helpers ---

            function previewInput(field) {
                if (field.type === 'select') {
                    return createElement('select', { className: 'dpemail-cf-preview-input', disabled: true },
                        (field.options || []).map(function (opt) {
                            return createElement('option', { key: opt }, opt);
                        })
                    );
                }
                var tag = field.type === 'textarea' ? 'textarea' : 'input';
                return createElement(tag, {
                    className: 'dpemail-cf-preview-input',
                    disabled: true,
                    type: field.type !== 'textarea' ? field.type : undefined,
                    readOnly: true,
                });
            }

            function renderPreviewField(field) {
                if (field.kind === 'built_in' && !field.enabled) return null;
                return createElement('div', { key: field.id, className: 'dpemail-cf-preview-field' },
                    createElement('label', { className: 'dpemail-cf-preview-label' },
                        field.label || field.name,
                        field.required && createElement('span', { style: { color: '#d63638' } }, ' *'),
                    ),
                    field.type !== 'hidden' && previewInput(field),
                );
            }

            return createElement(element.Fragment, {},
                // --- Sidebar ---
                createElement(InspectorControls, {},
                    createElement(PanelBody, { title: __('Form Settings', 'dp-email-newsletter'), initialOpen: true },
                        createElement(TextControl, {
                            label: __('Title', 'dp-email-newsletter'),
                            value: attributes.title,
                            onChange: function (v) { setAttributes({ title: v }); },
                        }),
                        createElement(ToggleControl, {
                            label: __('Show title', 'dp-email-newsletter'),
                            checked: attributes.showTitle,
                            onChange: function (v) { setAttributes({ showTitle: v }); },
                        }),
                        createElement(TextControl, {
                            label: __('Button text', 'dp-email-newsletter'),
                            value: attributes.buttonText,
                            onChange: function (v) { setAttributes({ buttonText: v }); },
                        }),
                        createElement(TextControl, {
                            label: __('Success message', 'dp-email-newsletter'),
                            value: attributes.successMessage,
                            onChange: function (v) { setAttributes({ successMessage: v }); },
                        }),
                        createElement(TextControl, {
                            label: __('Webhook URL', 'dp-email-newsletter'),
                            value: attributes.webhookUrl,
                            placeholder: 'https://',
                            onChange: function (v) { setAttributes({ webhookUrl: v }); },
                            help: __('POST with full submission JSON on each successful submit.', 'dp-email-newsletter'),
                        }),
                        createElement(TextControl, {
                            label: __('Notification email(s)', 'dp-email-newsletter'),
                            value: attributes.notificationEmails,
                            placeholder: 'name@example.com, sales@example.com',
                            onChange: function (v) { setAttributes({ notificationEmails: v }); },
                            help: __('Where submission notifications are sent. Separate multiple addresses with commas. Leave blank to use the default in plugin settings.', 'dp-email-newsletter'),
                        }),
                        createElement(ToggleControl, {
                            label: __('Enable URL prefill', 'dp-email-newsletter'),
                            help: __('When enabled, URL parameters prefill matching form fields (e.g. ?first_name=Jane&subject=Support).', 'dp-email-newsletter'),
                            checked: attributes.enableUrlPrefill,
                            onChange: function (v) { setAttributes({ enableUrlPrefill: v }); },
                        }),
                    ),

                    dpemailContactFormBlock.turnstileConfigured && createElement(PanelBody, { title: __('Security', 'dp-email-newsletter'), initialOpen: false },
                        createElement(ToggleControl, {
                            label: __('Cloudflare Turnstile', 'dp-email-newsletter'),
                            help: __('Show the Turnstile spam-protection widget on this form. Requires Turnstile keys to be configured in plugin settings.', 'dp-email-newsletter'),
                            checked: attributes.enableTurnstile,
                            onChange: function (v) { setAttributes({ enableTurnstile: v }); },
                        }),
                    ),

                    createElement(PanelBody, { title: __('Form Fields', 'dp-email-newsletter'), initialOpen: true },
                        createElement('div', { className: 'dpemail-cf-field-list' },
                            fields.map(function (field, index) { return renderFieldRow(field, index); }),
                        ),
                        !showAddForm && createElement(Button, {
                            variant: 'secondary',
                            style: { marginTop: '8px', width: '100%' },
                            onClick: function () { setShowAddForm(true); },
                        }, __('+ Add Custom Field', 'dp-email-newsletter')),
                        showAddForm && renderAddForm(),
                    ),
                ),

                // --- Canvas ---
                createElement('div', blockProps,
                    attributes.showTitle && attributes.title &&
                        createElement('h2', { className: 'dpemail-cf-preview-title' }, attributes.title),
                    fields.map(renderPreviewField),
                    createElement('p', { className: 'dpemail-cf-preview-notice' },
                        __('Preview — form is functional on the frontend.', 'dp-email-newsletter'),
                    ),
                ),
            );
        },

        save: function () {
            return null; // Dynamic block rendered by PHP
        },
    });

})(
    window.wp.blocks,
    window.wp.element,
    window.wp.blockEditor,
    window.wp.components,
    window.wp.i18n
);
