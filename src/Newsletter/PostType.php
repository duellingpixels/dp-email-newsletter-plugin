<?php

declare(strict_types=1);

namespace DpemailWP\Newsletter;

use DpemailWP\Services\EmailServiceFactory;
use DpemailWP\Utils\EmailStyleNormalizer;
use DpemailWP\Utils\Logger;
use DpemailWP\Utils\ThemeTokens;
use Exception;

class PostType
{
    public const POST_TYPE = 'dpemail_newsletter';

    private \DpemailWP\Utils\Logger $logger;

    public function __construct()
    {
        $this->logger = new Logger();

        add_action('init', $this->register_post_type(...));
        add_action('add_meta_boxes', $this->add_meta_boxes(...));
        add_action('save_post', $this->save_newsletter_meta(...));
        add_action('post_submitbox_misc_actions', $this->add_send_button(...));
        add_action('wp_ajax_dpemail_send_newsletter', $this->handle_send_newsletter(...));
        add_action('wp_ajax_dpemail_preview_newsletter', $this->handle_preview_newsletter(...));
        add_action('wp_ajax_nopriv_dpemail_preview_newsletter', $this->handle_preview_newsletter(...));
        add_action('wp_ajax_dpemail_send_test_newsletter', $this->handle_send_test_newsletter(...));
        add_action('admin_enqueue_scripts', $this->enqueue_admin_scripts(...));

        // Auto-send newsletter when published (if not scheduled)
        add_action('transition_post_status', $this->handle_newsletter_publish(...), 10, 3);

        // REST API hooks for redirect after publish
        add_action('rest_after_insert_' . self::POST_TYPE, $this->handle_rest_after_insert(...), 10, 3);
        add_filter('rest_prepare_' . self::POST_TYPE, $this->add_redirect_url_to_response(...), 10, 3);

        // Restrict blocks for email compatibility
        add_filter('allowed_block_types_all', $this->allowed_block_types(...), 10, 2);

        // Offer the 768px size in the image block's Resolution menu on newsletter screens
        add_filter('image_size_names_choose', $this->offer_email_image_sizes(...));

        // Add custom columns to admin list
        add_filter('manage_' . self::POST_TYPE . '_posts_columns', $this->add_custom_columns(...));
        add_action('manage_' . self::POST_TYPE . '_posts_custom_column', $this->render_custom_columns(...), 10, 2);

        // Add admin notices for newsletter queue status
        add_action('admin_notices', $this->show_newsletter_queue_notices(...));

        // Add newsletter editor assets for the dedicated audience pane
        add_action('admin_enqueue_scripts', $this->add_newsletter_editor_assets(...));

        // AJAX handlers for audience pane
        add_action('wp_ajax_dpemail_save_audience_settings', $this->handle_save_audience_settings(...));
        add_action('wp_ajax_dpemail_refresh_audience_data', $this->handle_refresh_audience_data(...));
        add_action('wp_ajax_dpemail_search_subscribers', $this->handle_search_subscribers(...));


        // AJAX handlers for design override
        add_action('wp_ajax_dpemail_save_design_settings', $this->handle_save_design_settings(...));

        // AJAX handlers for validation
        add_action('wp_ajax_dpemail_get_validation_data', $this->handle_get_validation_data(...));

        // Add editor locking for sent newsletters
        add_action('admin_enqueue_scripts', $this->add_newsletter_locking_assets(...));
    }

    public function register_post_type(): void
    {
        $args = [
            'label' => __('Newsletters', 'dp-email-newsletter'),
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => false, // We'll handle menu through Settings
            'show_in_rest' => true,
            'supports' => ['title', 'editor', 'custom-fields', 'revisions'],
            'capability_type' => 'post',
            'capabilities' => [
                'edit_post' => 'manage_dpemail_newsletters',
                'edit_posts' => 'manage_dpemail_newsletters',
                'edit_others_posts' => 'manage_dpemail_newsletters',
                'publish_posts' => 'send_dpemail_newsletters',
                'read_post' => 'read_dpemail_newsletters',
                'read_private_posts' => 'read_dpemail_newsletters',
                'delete_post' => 'delete_dpemail_newsletters',
            ],
            'labels' => [
                'name' => __('Newsletters', 'dp-email-newsletter'),
                'singular_name' => __('Newsletter', 'dp-email-newsletter'),
                'add_new' => __('Add New Newsletter', 'dp-email-newsletter'),
                'add_new_item' => __('Add New Newsletter', 'dp-email-newsletter'),
                'edit_item' => __('Edit Newsletter', 'dp-email-newsletter'),
                'new_item' => __('New Newsletter', 'dp-email-newsletter'),
                'view_item' => __('View Newsletter', 'dp-email-newsletter'),
                'search_items' => __('Search Newsletters', 'dp-email-newsletter'),
                'not_found' => __('No newsletters found', 'dp-email-newsletter'),
                'not_found_in_trash' => __('No newsletters found in trash', 'dp-email-newsletter'),
            ],
            'template' => [
                ['dpemail/newsletter-header'],
                ['core/group', [
                    'className' => 'dpemail-newsletter-content',
                ], [
                    ['core/paragraph', [
                        'placeholder' => __('Start writing your newsletter content...', 'dp-email-newsletter'),
                    ]],
                ]],
                ['dpemail/newsletter-footer'],
            ],
            'template_lock' => false,
        ];

        register_post_type(self::POST_TYPE, $args);

        // Register newsletter status
        register_post_status('scheduled', [
            'label' => __('Scheduled', 'dp-email-newsletter'),
            'public' => false,
            'exclude_from_search' => false,
            'show_in_admin_all_list' => true,
            'show_in_admin_status_list' => true,
            'label_count' => _n_noop(
                'Scheduled <span class="count">(%s)</span>',
                'Scheduled <span class="count">(%s)</span>',
                'dp-email-newsletter',
            ),
        ]);

        register_post_status('sending', [
            'label' => __('Sending', 'dp-email-newsletter'),
            'public' => false,
            'exclude_from_search' => false,
            'show_in_admin_all_list' => true,
            'show_in_admin_status_list' => true,
            'label_count' => _n_noop(
                'Sending <span class="count">(%s)</span>',
                'Sending <span class="count">(%s)</span>',
                'dp-email-newsletter',
            ),
        ]);

        register_post_status('sent', [
            'label' => __('Sent', 'dp-email-newsletter'),
            'public' => false,
            'exclude_from_search' => false,
            'show_in_admin_all_list' => true,
            'show_in_admin_status_list' => true,
            'label_count' => _n_noop(
                'Sent <span class="count">(%s)</span>',
                'Sent <span class="count">(%s)</span>',
                'dp-email-newsletter',
            ),
        ]);

        // 'failed' is assigned by SendQueue reconciliation when a send fails. It must
        // be registered with show_in_admin_all_list => true, otherwise WordPress
        // excludes these posts from the newsletter admin list and they appear "lost".
        register_post_status('failed', [
            'label' => __('Failed', 'dp-email-newsletter'),
            'public' => false,
            'exclude_from_search' => false,
            'show_in_admin_all_list' => true,
            'show_in_admin_status_list' => true,
            'label_count' => _n_noop(
                'Failed <span class="count">(%s)</span>',
                'Failed <span class="count">(%s)</span>',
                'dp-email-newsletter',
            ),
        ]);
    }

    public function add_meta_boxes(): void
    {
        add_meta_box(
            'dpemail-newsletter-preview',
            __('Preview & Test', 'dp-email-newsletter'),
            $this->render_preview_meta_box(...),
            self::POST_TYPE,
            'side',
            'high',
        );

        add_meta_box(
            'dpemail-newsletter-settings',
            __('Newsletter Settings', 'dp-email-newsletter'),
            $this->render_settings_meta_box(...),
            self::POST_TYPE,
            'side',
            'default',
        );

        // Note: Audience & Sending is now handled by the dedicated pane system
        // See add_newsletter_editor_assets() for the new implementation

        add_meta_box(
            'dpemail-newsletter-merge-tags',
            __('Merge Tags', 'dp-email-newsletter'),
            $this->render_merge_tags_meta_box(...),
            self::POST_TYPE,
            'side',
            'low',
        );

        add_meta_box(
            'dpemail-newsletter-stats',
            __('Newsletter Statistics', 'dp-email-newsletter'),
            $this->render_stats_meta_box(...),
            self::POST_TYPE,
            'normal',
            'default',
        );
    }

    /**
     * Render the merge tags reference meta box.
     *
     * Lists the tags recognized by SendQueue::personalize_text and
     * SendQueue::inject_unsubscribe_token. Clicking a tag copies it to the
     * clipboard so it can be pasted into the subject, body, or a block.
     */
    public function render_merge_tags_meta_box(): void
    {
        $tags = [
            ['{{first_name}}',       __("Subscriber's first name", 'dp-email-newsletter')],
            ['{{last_name}}',        __("Subscriber's last name", 'dp-email-newsletter')],
            ['{{recipient_name}}',   __('Full name (falls back to email)', 'dp-email-newsletter')],
            ['{{recipient_email}}',  __("Subscriber's email address", 'dp-email-newsletter')],
            ['{{site_name}}',        __('This site name', 'dp-email-newsletter')],
            ['{{site_url}}',         __('This site home URL', 'dp-email-newsletter')],
            ['{{UNSUBSCRIBE_URL}}',  __('Per-recipient unsubscribe URL', 'dp-email-newsletter')],
        ];
        ?>
        <p style="margin: 0 0 10px 0; color: #50575e; font-size: 12px;">
            <?php _e('Click a tag to copy it. Paste it into the subject or body.', 'dp-email-newsletter'); ?>
        </p>
        <ul class="dpemail-merge-tags" style="list-style: none; margin: 0; padding: 0;">
            <?php foreach ($tags as [$tag, $desc]): ?>
                <li style="margin: 0 0 6px 0; display: flex; align-items: baseline; gap: 8px;">
                    <button type="button"
                            class="dpemail-merge-tag button button-small"
                            data-tag="<?php echo esc_attr($tag); ?>"
                            style="font-family: Menlo, Consolas, monospace; font-size: 11px; padding: 2px 6px; flex: 0 0 auto;">
                        <?php echo esc_html($tag); ?>
                    </button>
                    <span style="color: #50575e; font-size: 12px; line-height: 1.4;"><?php echo esc_html($desc); ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
        <p class="dpemail-merge-tag-feedback" style="margin: 8px 0 0 0; color: #00a32a; font-size: 12px; min-height: 1em;" aria-live="polite"></p>
        <script>
        (function () {
            var feedback = document.querySelector('.dpemail-merge-tag-feedback');
            var timer;
            document.querySelectorAll('.dpemail-merge-tag').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var tag = btn.getAttribute('data-tag');
                    var done = function () {
                        if (!feedback) return;
                        feedback.textContent = '<?php echo esc_js(__('Copied ', 'dp-email-newsletter')); ?>' + tag;
                        clearTimeout(timer);
                        timer = setTimeout(function () { feedback.textContent = ''; }, 2000);
                    };
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(tag).then(done, function () {});
                    } else {
                        var ta = document.createElement('textarea');
                        ta.value = tag;
                        document.body.appendChild(ta);
                        ta.select();
                        try { document.execCommand('copy'); done(); } catch (e) {}
                        document.body.removeChild(ta);
                    }
                });
            });
        })();
        </script>
        <?php
    }

    public function render_settings_meta_box($post): void
    {
        wp_nonce_field('dpemail_newsletter_meta', 'dpemail_newsletter_nonce');

        $subject = get_post_meta($post->ID, '_dpemail_subject', true);
        $preheader = get_post_meta($post->ID, '_dpemail_preheader', true);
        $use_plain_text = get_post_meta($post->ID, '_dpemail_use_plain_text', true);
        $plain_text_footer = get_post_meta($post->ID, '_dpemail_plain_text_footer', true);

        // Get global settings for email defaults
        $settings = get_option('dpemail_wp_settings', []);
        $default_from_name = $settings['default_from_name'] ?? get_bloginfo('name');
        $default_from_email = $settings['default_from_email'] ?? get_option('admin_email');
        $default_reply_to = $settings['default_reply_to'] ?? get_option('admin_email');

        ?>
        <div class="dpemail-newsletter-settings-panel">
            <div class="setting-row">
                <label for="dpemail_subject" class="setting-label">
                    <?php _e('Subject Line', 'dp-email-newsletter'); ?>
                    <span style="color: #d63638;">*</span>
                    <span id="subject-validation-indicator" style="margin-left: 8px;"></span>
                </label>
                <input type="text" id="dpemail_subject" name="dpemail_subject"
                       value="<?php echo esc_attr($subject); ?>" class="widefat" required />
                <p class="description"><?php _e('The email subject line (required for newsletter sending)', 'dp-email-newsletter'); ?></p>
            </div>

            <div class="setting-row">
                <label for="dpemail_preheader" class="setting-label"><?php _e('Preheader Text', 'dp-email-newsletter'); ?></label>
                <input type="text" id="dpemail_preheader" name="dpemail_preheader"
                       value="<?php echo esc_attr($preheader); ?>" class="widefat" maxlength="100"
                       data-dpemail-preheader-input="1" />
                <span class="dpemail-preheader-counter" data-dpemail-preheader-counter="1" aria-live="polite">0 / 100</span>
                <p class="description"><?php _e('Preview text shown in email clients (max 100 chars)', 'dp-email-newsletter'); ?></p>
            </div>

            <div class="setting-row">
                <label class="setting-label">
                    <input type="checkbox" id="dpemail_use_plain_text" name="dpemail_use_plain_text"
                           value="1" <?php checked($use_plain_text, '1'); ?> />
                    <?php _e('Use Plain Text Format', 'dp-email-newsletter'); ?>
                </label>
                <p class="description"><?php _e('Send this newsletter as plain text instead of HTML.', 'dp-email-newsletter'); ?></p>
            </div>

            <div class="setting-row dpemail-plain-text-footer-row"<?php echo empty($use_plain_text) ? ' style="display: none;"' : ''; ?>>
                <label for="dpemail_plain_text_footer" class="setting-label">
                    <?php _e('Plain Text Footer Override', 'dp-email-newsletter'); ?>
                </label>
                <textarea id="dpemail_plain_text_footer" name="dpemail_plain_text_footer" class="widefat" rows="4" placeholder="<?php esc_attr_e('Leave blank to use the default footer', 'dp-email-newsletter'); ?>"><?php echo esc_textarea($plain_text_footer); ?></textarea>
                <p class="description">
                    <?php _e('Custom footer text for plain text emails. Replaces the default "You received this email from…" signature when filled.', 'dp-email-newsletter'); ?>
                    <br>
                    <strong><?php _e('Note:', 'dp-email-newsletter'); ?></strong>
                    <?php _e('The unsubscribe link is always appended below this text — it cannot be removed because GDPR and the Australian Spam Act require a working opt-out in every commercial email.', 'dp-email-newsletter'); ?>
                </p>
            </div>
        </div>

        <script>
        (function(){
            var checkbox = document.getElementById('dpemail_use_plain_text');
            var row = document.querySelector('.dpemail-plain-text-footer-row');
            if (!checkbox || !row) { return; }
            function sync() {
                row.style.display = checkbox.checked ? '' : 'none';
            }
            checkbox.addEventListener('change', sync);
            sync();
        })();
        </script>

        <div class="email-settings-info">
            <h4><?php _e('Email Settings', 'dp-email-newsletter'); ?></h4>
            <p><?php _e('From Name, From Email, and Reply-To settings are configured globally in the plugin settings.', 'dp-email-newsletter'); ?></p>
            <div class="current-defaults">
                <strong><?php _e('Current defaults:', 'dp-email-newsletter'); ?></strong>
                <ul>
                    <li><?php printf(__('From Name: %s', 'dp-email-newsletter'), '<strong>' . esc_html($default_from_name) . '</strong>'); ?></li>
                    <li><?php printf(__('From Email: %s', 'dp-email-newsletter'), '<strong>' . esc_html($default_from_email) . '</strong>'); ?></li>
                    <li><?php printf(__('Reply-To: %s', 'dp-email-newsletter'), '<strong>' . esc_html($default_reply_to) . '</strong>'); ?></li>
                </ul>
            </div>
            <p><a href="<?php echo admin_url('admin.php?page=dpemail-wp-settings'); ?>" class="button button-secondary"><?php _e('Change Email Settings', 'dp-email-newsletter'); ?></a></p>
        </div>

        <style>
        .dpemail-newsletter-settings-panel {
            margin-bottom: 20px;
        }
        .dpemail-newsletter-settings-panel .setting-row {
            margin-bottom: 15px;
        }
        .dpemail-newsletter-settings-panel .setting-label {
            display: block;
            font-weight: 600;
            margin-bottom: 5px;
            color: #23282d;
        }
        .dpemail-newsletter-settings-panel .widefat {
            width: 100%;
            margin-bottom: 3px;
        }
        .dpemail-newsletter-settings-panel .description {
            margin: 3px 0 0 0;
            font-size: 13px;
            color: #646970;
            font-style: normal;
        }
        .email-settings-info {
            padding: 15px;
            background: #f9f9f9;
            border-left: 4px solid #0073aa;
            border-radius: 0 4px 4px 0;
        }
        .email-settings-info h4 {
            margin: 0 0 10px 0;
            color: #23282d;
            font-size: 14px;
        }
        .email-settings-info p {
            margin: 0 0 10px 0;
            font-size: 13px;
            line-height: 1.4;
        }
        .email-settings-info .current-defaults {
            margin: 10px 0;
        }
        .email-settings-info ul {
            margin: 5px 0 10px 20px;
            font-size: 13px;
        }
        .email-settings-info li {
            margin: 3px 0;
        }
        </style>
        <?php
    }

    public function render_audience_meta_box($post): void
    {
        // No default audience: the sender must consciously choose who receives the
        // newsletter. An empty selection is blocked at send time by
        // validate_newsletter_for_sending(), preventing accidental send-to-everyone.
        $send_to = get_post_meta($post->ID, '_dpemail_send_to', true) ?: '';
        $custom_list = get_post_meta($post->ID, '_dpemail_custom_list', true);
        $schedule_send = get_post_meta($post->ID, '_dpemail_schedule_send', true);
        $scheduled_date = get_post_meta($post->ID, '_dpemail_scheduled_date', true);
        get_post_meta($post->ID, '_dpemail_send_immediately', true);

        // Get user counts for different audience types
        $user_counts = $this->get_audience_counts();

        ?>
        <div class="dpemail-audience-settings">
            <div class="audience-section">
                <h4 class="section-title"><?php _e('Send To', 'dp-email-newsletter'); ?></h4>
                <p class="description"><?php _e('Newsletters only go to subscribers whose status is Active. An email address held in Subscribers as pending, lead, unsubscribed, bounced or complained is left out of every audience, including All Users and WooCommerce Customers. The counts shown are before those addresses are removed.', 'dp-email-newsletter'); ?></p>

                <div class="radio-group">
                    <label class="radio-option">
                        <input type="radio" name="dpemail_send_to" value="all_users" <?php checked($send_to, 'all_users'); ?> />
                        <span class="radio-label"><?php printf(__('All Users (%d)', 'dp-email-newsletter'), $user_counts['all_users']); ?></span>
                    </label>

                    <label class="radio-option">
                        <input type="radio" name="dpemail_send_to" value="subscribers" <?php checked($send_to, 'subscribers'); ?> />
                        <span class="radio-label"><?php printf(__('Subscribers Only (%d)', 'dp-email-newsletter'), $user_counts['subscribers']); ?></span>
                    </label>

                    <?php if (class_exists('WooCommerce')): ?>
                    <label class="radio-option">
                        <input type="radio" name="dpemail_send_to" value="customers" <?php checked($send_to, 'customers'); ?> />
                        <span class="radio-label"><?php printf(__('WooCommerce Customers (%d)', 'dp-email-newsletter'), $user_counts['customers']); ?></span>
                    </label>
                    <?php endif; ?>

                    <label class="radio-option">
                        <input type="radio" name="dpemail_send_to" value="custom_list" <?php checked($send_to, 'custom_list'); ?> />
                        <span class="radio-label"><?php _e('Custom Email List', 'dp-email-newsletter'); ?></span>
                    </label>
                </div>

                <div id="custom-list-container" class="custom-list-section" style="<?php echo $send_to === 'custom_list' ? '' : 'display: none;'; ?>">
                    <textarea name="dpemail_custom_list" rows="4" class="custom-list-textarea"
                              placeholder="<?php _e('Enter email addresses, one per line', 'dp-email-newsletter'); ?>"><?php echo esc_textarea($custom_list); ?></textarea>
                    <p class="field-description"><?php _e('One email per line', 'dp-email-newsletter'); ?></p>
                </div>
            </div>

            <div class="scheduling-section">
                <h4 class="section-title"><?php _e('Scheduling', 'dp-email-newsletter'); ?></h4>

                <div class="radio-group">
                    <label class="radio-option">
                        <input type="radio" name="dpemail_schedule_send" value="0" <?php checked($schedule_send, '0'); ?> />
                        <span class="radio-label"><?php _e('Send when published', 'dp-email-newsletter'); ?></span>
                    </label>

                    <label class="radio-option">
                        <input type="radio" name="dpemail_schedule_send" value="1" <?php checked($schedule_send, '1'); ?> />
                        <span class="radio-label"><?php _e('Schedule for later', 'dp-email-newsletter'); ?></span>
                    </label>
                </div>

                <div id="scheduled-date-container" class="scheduled-date-section" style="<?php echo $schedule_send ? '' : 'display: none;'; ?>">
                    <label for="dpemail_scheduled_date" class="date-label"><?php _e('Scheduled Date & Time:', 'dp-email-newsletter'); ?></label>
                    <input type="datetime-local" id="dpemail_scheduled_date" name="dpemail_scheduled_date"
                           value="<?php echo esc_attr($scheduled_date); ?>" class="scheduled-date-input" />
                </div>
            </div>
        </div>

        <script>
        jQuery(document).ready(function($) {
            const subjectInput = $('#dpemail_subject');
            const indicator = $('#subject-validation-indicator');

            function updateSubjectValidation() {
                const subject = subjectInput.val().trim();
                const postTitle = $('#title').val().trim();

                if (subject.length > 0) {
                    indicator.html('<span style="color: #00a32a;">✓</span>');
                    subjectInput.removeClass('dpemail-invalid');
                } else if (postTitle.length > 0) {
                    indicator.html('<span style="color: #f0b849;">⚠ Using post title</span>');
                    subjectInput.removeClass('dpemail-invalid');
                } else {
                    indicator.html('<span style="color: #d63638;">✗ Required</span>');
                    subjectInput.addClass('dpemail-invalid');
                }
            }

            // Real-time validation
            subjectInput.on('input', updateSubjectValidation);
            $('#title').on('input', updateSubjectValidation);

            // Initial validation
            updateSubjectValidation();
        });
        </script>

        <style>
        .dpemail-invalid {
            border-color: #d63638 !important;
            box-shadow: 0 0 0 1px #d63638 !important;
        }
        </style>

        <style>
        .dpemail-audience-settings {
            font-size: 13px;
        }
        .dpemail-audience-settings .audience-section,
        .dpemail-audience-settings .scheduling-section {
            margin-bottom: 20px;
        }
        .dpemail-audience-settings .section-title {
            margin: 0 0 12px 0;
            font-size: 14px;
            font-weight: 600;
            color: #23282d;
            border-bottom: 1px solid #ddd;
            padding-bottom: 5px;
        }
        .dpemail-audience-settings .radio-group {
            margin-bottom: 10px;
        }
        .dpemail-audience-settings .radio-option {
            display: block;
            margin-bottom: 8px;
            cursor: pointer;
            font-size: 13px;
            line-height: 1.4;
        }
        .dpemail-audience-settings .radio-option input[type="radio"] {
            margin: 0 8px 0 0;
            vertical-align: top;
            margin-top: 2px;
        }
        .dpemail-audience-settings .radio-option .radio-label {
            display: inline-block;
            vertical-align: top;
            color: #23282d;
        }
        .dpemail-audience-settings .radio-option:hover .radio-label {
            color: #0073aa;
        }
        .dpemail-audience-settings .custom-list-section {
            margin-top: 12px;
            padding: 12px;
            background: #f9f9f9;
            border-radius: 4px;
            border: 1px solid #ddd;
        }
        .dpemail-audience-settings .custom-list-textarea {
            width: 100%;
            font-size: 13px;
            padding: 8px;
            border: 1px solid #8c8f94;
            border-radius: 3px;
            resize: vertical;
            font-family: monospace;
        }
        .dpemail-audience-settings .field-description {
            margin: 5px 0 0 0;
            color: #646970;
            font-size: 12px;
            font-style: italic;
        }
        .dpemail-audience-settings .scheduled-date-section {
            margin-top: 12px;
            padding: 12px;
            background: #f9f9f9;
            border-radius: 4px;
            border: 1px solid #ddd;
        }
        .dpemail-audience-settings .date-label {
            display: block;
            font-weight: 600;
            margin-bottom: 6px;
            color: #23282d;
            font-size: 13px;
        }
        .dpemail-audience-settings .scheduled-date-input {
            width: 100%;
            padding: 6px 8px;
            font-size: 13px;
            border: 1px solid #8c8f94;
            border-radius: 3px;
        }
        </style>

        <script>
        jQuery(document).ready(function($) {
            $('input[name="dpemail_send_to"]').change(function() {
                if ($(this).val() === 'custom_list') {
                    $('#custom-list-container').show();
                } else {
                    $('#custom-list-container').hide();
                }
            });

            $('input[name="dpemail_schedule_send"]').change(function() {
                if ($(this).val() === '1') {
                    $('#scheduled-date-container').show();
                } else {
                    $('#scheduled-date-container').hide();
                }
            });
        });
        </script>
        <?php
    }

    public function render_stats_meta_box($post): void
    {
        if ($post->post_status === 'auto-draft' || $post->post_status === 'draft') {
            echo '<p>' . __('Statistics will be available after the newsletter is sent.', 'dp-email-newsletter') . '</p>';
            return;
        }

        $stats = $this->get_newsletter_stats($post->ID);

        ?>
        <div class="dpemail-newsletter-stats">
            <div class="stats-grid">
                <div class="stat-item">
                    <div class="stat-number"><?php echo dpemail_num($stats['total_sent']); ?></div>
                    <div class="stat-label"><?php _e('Total Sent', 'dp-email-newsletter'); ?></div>
                </div>

                <div class="stat-item">
                    <div class="stat-number"><?php echo dpemail_num($stats['delivered']); ?></div>
                    <div class="stat-label"><?php _e('Delivered', 'dp-email-newsletter'); ?></div>
                </div>

                <div class="stat-item">
                    <div class="stat-number"><?php echo dpemail_num($stats['opened']); ?></div>
                    <div class="stat-label"><?php _e('Opened', 'dp-email-newsletter'); ?></div>
                </div>

                <div class="stat-item">
                    <div class="stat-number"><?php echo dpemail_num($stats['clicked']); ?></div>
                    <div class="stat-label"><?php _e('Clicked', 'dp-email-newsletter'); ?></div>
                </div>

                <div class="stat-item">
                    <div class="stat-number">
                        <?php echo $stats['total_sent'] > 0 ? round(($stats['opened'] / $stats['total_sent']) * 100, 1) . '%' : '0%'; ?>
                    </div>
                    <div class="stat-label"><?php _e('Open Rate', 'dp-email-newsletter'); ?></div>
                </div>

                <div class="stat-item">
                    <div class="stat-number">
                        <?php echo $stats['total_sent'] > 0 ? round(($stats['clicked'] / $stats['total_sent']) * 100, 1) . '%' : '0%'; ?>
                    </div>
                    <div class="stat-label"><?php _e('Click Rate', 'dp-email-newsletter'); ?></div>
                </div>
            </div>

            <?php if ($stats['total_sent'] > 0): ?>
                <div class="recent-activity">
                    <h4><?php _e('Recent Activity', 'dp-email-newsletter'); ?></h4>
                    <?php $this->render_recent_newsletter_activity($post->ID); ?>
                </div>
            <?php endif; ?>
        </div>

        <style>
        .dpemail-newsletter-stats .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
            gap: 15px;
            margin-bottom: 20px;
        }
        .dpemail-newsletter-stats .stat-item {
            text-align: center;
            padding: 15px;
            background: #f9f9f9;
            border-radius: 4px;
        }
        .dpemail-newsletter-stats .stat-number {
            font-size: 24px;
            font-weight: bold;
            color: #0073aa;
        }
        .dpemail-newsletter-stats .stat-label {
            font-size: 12px;
            color: #666;
            text-transform: uppercase;
        }
        .dpemail-newsletter-stats .recent-activity {
            border-top: 1px solid #ddd;
            padding-top: 15px;
        }
        </style>
        <?php
    }

    public function render_preview_meta_box($post): void
    {
        ?>
        <div class="dpemail-newsletter-preview">
            <p class="preview-description"><?php _e('Preview and test your newsletter before sending.', 'dp-email-newsletter'); ?></p>

            <div class="preview-actions">
                <div class="preview-button-row">
                    <button type="button" id="dpemail-preview-newsletter" class="button button-primary button-large">
                        <?php _e('Preview Newsletter', 'dp-email-newsletter'); ?>
                    </button>
                </div>

                <div class="test-email-section">
                    <label for="test-email" class="test-email-label"><?php _e('Send Test Email:', 'dp-email-newsletter'); ?></label>
                    <div class="test-email-row">
                        <input type="email" id="test-email" placeholder="<?php _e('email@example.com', 'dp-email-newsletter'); ?>" class="test-email-input" />
                        <button type="button" id="dpemail-send-test" class="button button-secondary">
                            <?php _e('Send', 'dp-email-newsletter'); ?>
                        </button>
                    </div>
                </div>
            </div>

            <div id="preview-results"></div>
        </div>

        <style>
        .dpemail-newsletter-preview {
            font-size: 13px;
        }
        .dpemail-newsletter-preview .preview-description {
            margin: 0 0 15px 0;
            color: #646970;
            line-height: 1.4;
        }
        .dpemail-newsletter-preview .preview-actions {
            margin-bottom: 15px;
        }
        .dpemail-newsletter-preview .preview-button-row {
            margin-bottom: 15px;
        }
        .dpemail-newsletter-preview .preview-button-row .button-large {
            width: 100%;
            text-align: center;
            padding: 8px 12px;
            font-size: 13px;
        }
        .dpemail-newsletter-preview .test-email-section {
            border-top: 1px solid #ddd;
            padding-top: 15px;
        }
        .dpemail-newsletter-preview .test-email-label {
            display: block;
            font-weight: 600;
            margin-bottom: 8px;
            color: #23282d;
            font-size: 13px;
        }
        .dpemail-newsletter-preview .test-email-row {
            display: flex;
            gap: 8px;
            align-items: center;
        }
        .dpemail-newsletter-preview .test-email-input {
            flex: 1;
            padding: 6px 8px;
            font-size: 13px;
            border: 1px solid #8c8f94;
            border-radius: 3px;
        }
        .dpemail-newsletter-preview .test-email-row .button {
            padding: 6px 12px;
            font-size: 13px;
            white-space: nowrap;
            flex-shrink: 0;
        }
        .dpemail-newsletter-preview #preview-results {
            margin-top: 15px;
        }
        .dpemail-newsletter-preview #preview-results .notice {
            margin: 5px 0;
            padding: 8px 12px;
        }
        .dpemail-newsletter-preview #preview-results .notice p {
            margin: 0;
            font-size: 13px;
        }

        /* Hide sorting arrows for newsletter sidebar components */
        #dpemail-newsletter-settings .handle-order-higher,
        #dpemail-newsletter-settings .handle-order-lower,
        #dpemail-newsletter-preview .handle-order-higher,
        #dpemail-newsletter-preview .handle-order-lower,
        #dpemail-newsletter-settings .order-higher-indicator,
        #dpemail-newsletter-settings .order-lower-indicator,
        #dpemail-newsletter-preview .order-higher-indicator,
        #dpemail-newsletter-preview .order-lower-indicator {
            display: none !important;
        }
        </style>

        <?php
    }

    public function add_send_button($post): void
    {
        if ($post->post_type !== self::POST_TYPE) {
            return;
        }

        if ($post->post_status === 'sent') {
            echo '<div class="misc-pub-section">';
            echo '<span style="color: green; font-weight: bold;">✓ ' . __('Newsletter Sent', 'dp-email-newsletter') . '</span>';
            echo '</div>';
            return;
        }

        if ($post->post_status === 'sending') {
            echo '<div class="misc-pub-section">';
            echo '<span style="color: orange; font-weight: bold;">⏳ ' . __('Newsletter Sending...', 'dp-email-newsletter') . '</span>';
            echo '</div>';
            return;
        }

        // Show information about newsletter sending workflow
        if ($post->post_status === 'draft' || $post->post_status === 'auto-draft') {
            ?>
            <div class="misc-pub-section">
                <div style="padding: 8px; background: #f0f8ff; border: 1px solid #007cba; border-radius: 4px; font-size: 13px;">
                    <strong><?php _e('Newsletter Sending:', 'dp-email-newsletter'); ?></strong><br>
                    <?php _e('📧 Publish to save, then click "Send Newsletter Now" below', 'dp-email-newsletter'); ?>
                </div>
            </div>

            <!-- Manual send button for drafts -->
            <button type="button" id="dpemail-send-newsletter-now" class="button button-secondary" style="margin-top: 8px; width: 100%;">
                <?php _e('Send Newsletter Now', 'dp-email-newsletter'); ?>
            </button>

            <div id="send-newsletter-results" style="margin-top: 10px;"></div>

            <script>
            jQuery(document).ready(function($) {
                $('#dpemail-send-newsletter-now').click(function() {
                    var button = $(this);
                    var results = $('#send-newsletter-results');

                    button.prop('disabled', true).text('<?php _e('Sending...', 'dp-email-newsletter'); ?>');
                    results.html('<div class="notice notice-info"><p><?php _e('Starting newsletter send...', 'dp-email-newsletter'); ?></p></div>');

                    $.post(ajaxurl, {
                        action: 'dpemail_send_newsletter',
                        post_id: <?php echo $post->ID; ?>,
                        nonce: '<?php echo wp_create_nonce('dpemail_send_newsletter'); ?>'
                    }, function(response) {
                        if (response.success) {
                            results.html('<div class="notice notice-success"><p>' + response.data.message + '</p></div>');
                            setTimeout(function() {
                                window.location.href = '<?php echo admin_url('edit.php?post_type=dpemail_newsletter'); ?>';
                            }, 2000);
                        } else {
                            button.prop('disabled', false).text('<?php _e('Send Newsletter Now', 'dp-email-newsletter'); ?>');
                            results.html('<div class="notice notice-error"><p>' + (response.data || 'Unknown error') + '</p></div>');
                        }
                    });
                });
            });
            </script>
            <?php
        } elseif ($post->post_status === 'future') {
            $scheduled_date = mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $post->post_date);
            ?>
            <div class="misc-pub-section">
                <div style="padding: 8px; background: #fff3cd; border: 1px solid #ffeaa7; border-radius: 4px; font-size: 13px;">
                    <strong><?php _e('Newsletter Scheduled:', 'dp-email-newsletter'); ?></strong><br>
                    <?php printf(__('⏰ Will send on %s', 'dp-email-newsletter'), $scheduled_date); ?>
                </div>
            </div>
            <?php
        } elseif ($post->post_status === 'publish') {
            ?>
            <div class="misc-pub-section">
                <div style="padding: 8px; background: #d4edda; border: 1px solid #28a745; border-radius: 4px; font-size: 13px;">
                    <strong><?php _e('Newsletter Published:', 'dp-email-newsletter'); ?></strong><br>
                    <?php _e('✅ Should be sent to audience', 'dp-email-newsletter'); ?>
                </div>

                <!-- Keep the manual send button as backup -->
                <button type="button" id="dpemail-send-newsletter-now" class="button button-secondary" style="margin-top: 8px;">
                    <?php _e('Send Again (Manual)', 'dp-email-newsletter'); ?>
                </button>

                <div id="send-newsletter-results" style="margin-top: 10px;"></div>
            </div>

            <script>
            jQuery(document).ready(function($) {
                $('#dpemail-send-newsletter-now').click(function() {
                    if (!confirm('<?php _e('Are you sure you want to manually send this newsletter again? This may result in duplicate emails.', 'dp-email-newsletter'); ?>')) {
                        return;
                    }

                    var button = $(this);
                    var results = $('#send-newsletter-results');

                    button.prop('disabled', true).text('<?php _e('Sending...', 'dp-email-newsletter'); ?>');
                    results.html('<div class="notice notice-info"><p><?php _e('Starting manual send...', 'dp-email-newsletter'); ?></p></div>');

                    $.post(ajaxurl, {
                        action: 'dpemail_send_newsletter',
                        post_id: <?php echo $post->ID; ?>,
                        nonce: '<?php echo wp_create_nonce('dpemail_send_newsletter'); ?>'
                    }, function(response) {
                        if (response.success) {
                            results.html('<div class="notice notice-success"><p>' + response.data.message + '</p></div>');
                            setTimeout(function() {
                                location.reload();
                            }, 2000);
                        } else {
                            button.prop('disabled', false).text('<?php _e('Send Again (Manual)', 'dp-email-newsletter'); ?>');
                            results.html('<div class="notice notice-error"><p>' + (response.data || 'Unknown error') + '</p></div>');
                        }
                    });
                });
            });
            </script>
            <?php
        }
    }

    public function save_newsletter_meta($post_id): void
    {
        // Only process newsletter post types
        if (get_post_type($post_id) !== self::POST_TYPE) {
            return;
        }

        // Debug logging for traditional save
        $post_action = isset($_POST['action']) ? sanitize_key(wp_unslash($_POST['action'])) : 'unknown';
        $this->logger->debug('Traditional newsletter save triggered', [
            'post_id' => $post_id,
            'nonce_present' => isset($_POST['dpemail_newsletter_nonce']),
            'send_to_in_post' => isset($_POST['dpemail_send_to']),
            'current_send_to_meta' => get_post_meta($post_id, '_dpemail_send_to', true),
            'post_action' => $post_action,
            'post_status' => get_post_status($post_id),
        ]);

        // Skip if this is coming from the React audience pane (which uses its own AJAX save)
        if (isset($_POST['from_audience_pane']) || !isset($_POST['dpemail_newsletter_nonce'])) {
            $this->logger->debug('Traditional save skipped: audience pane or missing nonce');
            return;
        }

        $newsletter_nonce = isset($_POST['dpemail_newsletter_nonce']) ? sanitize_text_field(wp_unslash($_POST['dpemail_newsletter_nonce'])) : '';
        if (!wp_verify_nonce($newsletter_nonce, 'dpemail_newsletter_meta')) {
            $this->logger->info('Traditional save skipped: invalid nonce');
            return;
        }

        if (\defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            $this->logger->info('Traditional save skipped: autosave');
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            $this->logger->info('Traditional save skipped: insufficient permissions');
            return;
        }

        // Save basic newsletter settings (but preserve audience settings if they exist)
        $basic_fields = [
            'dpemail_subject',
            'dpemail_preheader',
            'dpemail_use_plain_text',
        ];

        // Multi-line textarea fields need sanitize_textarea_field to preserve newlines.
        if (isset($_POST['dpemail_plain_text_footer'])) {
            update_post_meta(
                $post_id,
                '_dpemail_plain_text_footer',
                sanitize_textarea_field(wp_unslash($_POST['dpemail_plain_text_footer'])),
            );
        }

        foreach ($basic_fields as $field) {
            if (isset($_POST[$field])) {
                $value = sanitize_text_field($_POST[$field]);
                update_post_meta($post_id, '_' . $field, $value);

                // Debug log for subject line saving
                if ($field === 'dpemail_subject') {
                    $this->logger->info('Subject line saved', [
                        'post_id' => $post_id,
                        'subject_value' => $value,
                        'post_status' => get_post_status($post_id),
                    ]);
                }
            }
        }

        // Only save audience settings if they don't already exist (to avoid overriding AJAX saves)
        $existing_send_to = get_post_meta($post_id, '_dpemail_send_to', true);
        if (empty($existing_send_to) && isset($_POST['dpemail_send_to'])) {
            // Save legacy audience fields for backward compatibility
            $legacy_fields = [
                'dpemail_send_to',
                'dpemail_custom_list',
                'dpemail_schedule_send',
                'dpemail_scheduled_date',
            ];

            foreach ($legacy_fields as $field) {
                if (isset($_POST[$field])) {
                    update_post_meta($post_id, '_' . $field, sanitize_text_field($_POST[$field]));
                }
            }
        }

        // Log what was saved or preserved
        $this->logger->debug('Traditional newsletter save completed', [
            'post_id' => $post_id,
            'existing_send_to' => $existing_send_to,
            'preserved_audience_settings' => !empty($existing_send_to),
        ]);

        // This method now focuses on basic newsletter fields and preserves audience settings
        // The AJAX handler (handle_save_audience_settings) handles all audience-related data
    }

    /**
     * @return mixed[]
     */
    public function add_custom_columns($columns): array
    {
        $new_columns = [];

        foreach ($columns as $key => $value) {
            $new_columns[$key] = $value;

            if ($key === 'title') {
                $new_columns['subject'] = __('Subject', 'dp-email-newsletter');
                $new_columns['audience'] = __('Audience', 'dp-email-newsletter');
                $new_columns['stats'] = __('Stats', 'dp-email-newsletter');
            }
        }

        return $new_columns;
    }

    public function render_custom_columns($column, $post_id): void
    {
        switch ($column) {
            case 'subject':
                $subject = get_post_meta($post_id, '_dpemail_subject', true);
                echo esc_html($subject ?: '—');
                break;

            case 'audience':
                $send_to = get_post_meta($post_id, '_dpemail_send_to', true);

                // Handle multi-select audience (array format)
                if (\is_array($send_to)) {
                    $audience_labels = [];
                    foreach ($send_to as $audience_type) {
                        $audience_labels[] = $this->get_audience_label($audience_type, $post_id);
                    }
                    echo esc_html(implode(', ', $audience_labels));
                } else {
                    // Handle single audience (backwards compatibility)
                    echo esc_html($this->get_audience_label($send_to, $post_id));
                }
                break;

            case 'stats':
                $post = get_post($post_id);
                if ($post->post_status === 'sent') {
                    $stats = $this->get_newsletter_stats($post_id);
                    printf(
                        __('%s sent, %s opened', 'dp-email-newsletter'),
                        dpemail_num($stats['total_sent']),
                        dpemail_num($stats['opened']),
                    );
                } else {
                    echo '—';
                }
                break;
        }
    }

    public function enqueue_admin_scripts($hook): void
    {
        if ($hook === 'post.php' || $hook === 'post-new.php') {
            global $post;
            if ($post && $post->post_type === self::POST_TYPE) {
                wp_enqueue_script(
                    'dpemail-newsletter-admin',
                    DPEMAIL_WP_URL . 'assets/js/newsletter-admin.js',
                    ['jquery'],
                    DPEMAIL_WP_VERSION,
                );

                // Localize script with nonces and AJAX URL
                wp_localize_script('dpemail-newsletter-admin', 'dpemailNewsletter', [
                    'ajaxUrl' => admin_url('admin-ajax.php'),
                    'postId' => $post ? $post->ID : 0,
                    'editUrl' => admin_url('edit.php?post_type=' . self::POST_TYPE),
                    'previewNonce' => wp_create_nonce('dpemail_preview_newsletter'),
                    'testNonce' => wp_create_nonce('dpemail_send_test_newsletter'),
                    'sendNonce' => wp_create_nonce('dpemail_send_newsletter'),
                    'strings' => [
                        'loading' => __('Loading...', 'dp-email-newsletter'),
                        'sending' => __('Sending...', 'dp-email-newsletter'),
                        'previewNewsletter' => __('Preview Newsletter', 'dp-email-newsletter'),
                        'sendTestEmail' => __('Send Test Email', 'dp-email-newsletter'),
                        'enterTestEmail' => __('Please enter a test email address', 'dp-email-newsletter'),
                        'sendingTestEmail' => __('Sending test email...', 'dp-email-newsletter'),
                        'confirmSend' => __('Are you sure you want to send this newsletter now?', 'dp-email-newsletter'),
                        'startingSend' => __('Starting newsletter send...', 'dp-email-newsletter'),
                        'sendNewsletterNow' => __('Send Newsletter Now', 'dp-email-newsletter'),
                    ],
                ]);
            }
        }
    }

    /**
     * Get human-readable label for audience type
     */
    private function get_audience_label($audience_type, $post_id)
    {
        if (!$audience_type) {
            return '—';
        }

        $labels = [
            'all_users' => __('All Users', 'dp-email-newsletter'),
            'subscribers' => __('All Subscribers (active only)', 'dp-email-newsletter'),
            'active_subscribers' => __('Active Subscribers', 'dp-email-newsletter'),
            'customers' => __('WooCommerce Customers', 'dp-email-newsletter'),
            'tags' => $this->get_tags_label($post_id),
            'segments' => $this->get_segments_label($post_id),
            'individual_subscribers' => $this->get_individual_subscribers_label($post_id),
            'custom_list' => __('Custom List', 'dp-email-newsletter'),
        ];

        return $labels[$audience_type] ?? ucwords(str_replace('_', ' ', $audience_type));
    }

    /**
     * Get label for selected tags
     */
    private function get_tags_label($post_id)
    {
        $selected_tags = get_post_meta($post_id, '_dpemail_selected_tags', true) ?: [];
        if (empty($selected_tags)) {
            return __('Tags (none selected)', 'dp-email-newsletter');
        }

        global $wpdb;
        $tag_ids = implode(',', array_map('intval', $selected_tags));
        $tags_table = \DpemailWP\Database\TableResolver::get('tags');
        $tags = $wpdb->get_col("SELECT name FROM $tags_table WHERE id IN ($tag_ids)");

        if (\count($tags) > 2) {
            return \sprintf(__('Tags (%d selected)', 'dp-email-newsletter'), \count($tags));
        }

        return __('Tags: ', 'dp-email-newsletter') . implode(', ', $tags);
    }

    /**
     * Get label for selected segments
     */
    private function get_segments_label($post_id)
    {
        $selected_segments = get_post_meta($post_id, '_dpemail_selected_segments', true) ?: [];
        if (empty($selected_segments)) {
            return __('Segments (none selected)', 'dp-email-newsletter');
        }

        global $wpdb;
        $segment_ids = implode(',', array_map('intval', $selected_segments));
        $segments_table = \DpemailWP\Database\TableResolver::get('segments');
        $segments = $wpdb->get_col("SELECT name FROM $segments_table WHERE id IN ($segment_ids)");

        if (\count($segments) > 2) {
            return \sprintf(__('Segments (%d selected)', 'dp-email-newsletter'), \count($segments));
        }

        return __('Segments: ', 'dp-email-newsletter') . implode(', ', $segments);
    }

    /**
     * Get label for individual subscribers
     */
    private function get_individual_subscribers_label($post_id)
    {
        $selected_subscribers = get_post_meta($post_id, '_dpemail_selected_subscribers', true) ?: [];
        if (empty($selected_subscribers)) {
            return __('Individual (none selected)', 'dp-email-newsletter');
        }

        return \sprintf(__('Individual (%d selected)', 'dp-email-newsletter'), \count($selected_subscribers));
    }

    private function get_audience_counts(): array
    {
        global $wpdb;

        $counts = [
            'all_users' => 0,
            'subscribers' => 0,
            'active_subscribers' => 0,
            'customers' => 0,
        ];

        // All users
        $user_counts = count_users();
        $counts['all_users'] = isset($user_counts['total_users']) ? (int) $user_counts['total_users'] : 0;

        // All subscribers: active only, matching the get_subscribers query in SendQueue
        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');
        $counts['subscribers'] = $wpdb->get_var("SELECT COUNT(*) FROM $subscribers_table WHERE status = 'active'");

        // Active subscribers only
        $counts['active_subscribers'] = $wpdb->get_var("SELECT COUNT(*) FROM $subscribers_table WHERE status = 'active'");

        // WooCommerce customers (matching the actual query logic)
        if (class_exists('WooCommerce')) {
            $counts['customers'] = (int) $wpdb->get_var("
                SELECT COUNT(DISTINCT user_id)
                FROM {$wpdb->prefix}wc_customer_lookup
                WHERE user_id > 0
            ");
        }

        return $counts;
    }

    private function get_newsletter_stats($post_id)
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');
        $queue_table = \DpemailWP\Database\TableResolver::get('queue');

        // Get email IDs for this newsletter from the queue table
        // Then find corresponding events in the events table
        $email_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT e.email_id
            FROM $events_table e
            INNER JOIN $queue_table q ON e.recipient = q.recipient_email
            WHERE q.newsletter_id = %d
            AND e.event_type = 'sent'",
            $post_id,
        ));

        if (empty($email_ids)) {
            return [
                'total_sent' => 0,
                'delivered' => 0,
                'opened' => 0,
                'clicked' => 0,
                'bounced' => 0,
            ];
        }

        $email_ids_placeholder = implode(',', array_fill(0, \count($email_ids), '%s'));

        $stats = $wpdb->get_row($wpdb->prepare(
            "SELECT
                SUM(CASE WHEN event_type = 'sent' THEN 1 ELSE 0 END) as total_sent,
                SUM(CASE WHEN event_type = 'delivered' THEN 1 ELSE 0 END) as delivered,
                SUM(CASE WHEN event_type = 'opened' THEN 1 ELSE 0 END) as opened,
                SUM(CASE WHEN event_type = 'clicked' THEN 1 ELSE 0 END) as clicked,
                SUM(CASE WHEN event_type = 'bounced' THEN 1 ELSE 0 END) as bounced
            FROM $events_table
            WHERE email_id IN ($email_ids_placeholder)",
            $email_ids,
        ), ARRAY_A);

        return $stats ?: [
            'total_sent' => 0,
            'delivered' => 0,
            'opened' => 0,
            'clicked' => 0,
            'bounced' => 0,
        ];
    }

    private function render_recent_newsletter_activity($post_id): void
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');

        // Fetch recent events for this newsletter by joining events to queue via recipient and sent records
        // Fall back to events for recipients who received this newsletter (based on queue table)
        $queue_table = \DpemailWP\Database\TableResolver::get('queue');

        // Prefer matching by email_ids sent for this newsletter if available
        $sent_email_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT event_data
             FROM $events_table
             WHERE event_type = 'sent' AND subject IS NOT NULL AND recipient IN (
                SELECT recipient_email FROM $queue_table WHERE newsletter_id = %d
             )",
            $post_id,
        ));

        if (!empty($sent_email_ids)) {
            // Attempt to parse email_ids from event_data JSON
            $ids = [];
            foreach ($sent_email_ids as $row) {
                $decoded = json_decode((string) $row, true);
                if (\is_array($decoded) && !empty($decoded['email_id'])) {
                    $ids[] = $decoded['email_id'];
                }
            }
            $ids = array_unique(array_filter($ids));
            if ($ids !== []) {
                $placeholders = implode(',', array_fill(0, \count($ids), '%s'));
                $query = $wpdb->prepare(
                    "SELECT event_type, recipient, created_at FROM $events_table
                     WHERE email_id IN ($placeholders)
                     ORDER BY created_at DESC LIMIT 10",
                    $ids,
                );
                $recent_events = $wpdb->get_results($query);
            }
        }

        if (!isset($recent_events)) {
            // Fallback join by recipient
            $recent_events = $wpdb->get_results($wpdb->prepare(
                "SELECT e.event_type, e.recipient, e.created_at
                FROM $events_table e
                INNER JOIN $queue_table q ON q.recipient_email = e.recipient AND q.newsletter_id = %d
                ORDER BY e.created_at DESC
                LIMIT 10",
                $post_id,
            ));
        }

        if (empty($recent_events)) {
            echo '<p>' . __('No activity yet.', 'dp-email-newsletter') . '</p>';
            return;
        }

        echo '<ul>';
        foreach ($recent_events as $event) {
            $time_diff = human_time_diff(strtotime($event->created_at));
            echo '<li>';
            echo '<strong>' . ucfirst($event->event_type) . ':</strong> ';
            echo esc_html($event->recipient) . ' ';
            echo '<span style="color: #666;">(' . $time_diff . ' ago)</span>';
            echo '</li>';
        }
        echo '</ul>';
    }

    public function handle_send_newsletter(): void
    {
        check_ajax_referer('dpemail_send_newsletter', 'nonce');

        if (!current_user_can('send_dpemail_newsletters')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $post_id = \intval($_POST['post_id'] ?? 0);
        $post = get_post($post_id);

        if (!$post || $post->post_type !== self::POST_TYPE) {
            wp_send_json_error(__('Invalid newsletter', 'dp-email-newsletter'));
        }

        // Validate newsletter is ready to send
        $validation = $this->validate_newsletter_for_sending($post_id);
        if (!$validation['valid']) {
            wp_send_json_error(implode(' ', $validation['errors']));
        }

        // Queue the newsletter for sending
        $send_queue = new SendQueue();
        $result = $send_queue->queue_newsletter($post_id);

        if ($result) {
            // Update post status
            wp_update_post([
                'ID' => $post_id,
                'post_status' => 'sending',
            ]);

            $this->logger->info('Newsletter queued for sending', [
                'newsletter_id' => $post_id,
                'user_id' => get_current_user_id(),
            ]);

            wp_send_json_success([
                'message' => __('Newsletter has been queued for sending!', 'dp-email-newsletter'),
            ]);
        } else {
            wp_send_json_error(__('Failed to queue newsletter for sending', 'dp-email-newsletter'));
        }
    }

    /**
     * Handle automatic newsletter sending when published
     */
    public function handle_newsletter_publish($new_status, $old_status, $post): void
    {
        // Only handle newsletter post type
        if ($post->post_type !== self::POST_TYPE) {
            return;
        }

        $this->logger->debug('Newsletter status transition detected', [
            'newsletter_id' => $post->ID,
            'old_status' => $old_status,
            'new_status' => $new_status,
        ]);

        // Handle different status transitions
        if ($new_status === 'future' && $old_status !== 'future') {
            // Newsletter is being scheduled for future
            $this->handle_scheduled_newsletter($post);
        } elseif ($new_status === 'publish' && $old_status === 'future') {
            // WP cron published a scheduled newsletter — dispatch the send
            $this->auto_send_after_publish($post);
        }
    }

    /**
     * Handle REST API after insert to detect publish transitions
     */
    public function handle_rest_after_insert($post, $request, $creating): void
    {
        // Set redirect URL meta when newsletter is published via REST API
        if ($post->post_status === 'publish') {
            // Include post ID in redirect URL so we can show notices
            $redirect_url = admin_url('edit.php?post_type=' . self::POST_TYPE . '&newsletter_queued=' . $post->ID);
            update_post_meta($post->ID, '_dpemail_redirect_url', $redirect_url);

            // Queue newsletter for sending after publish completes
            // This happens AFTER the post is saved, so it won't cause draft issues
            $this->auto_send_after_publish($post);
        }
    }

    /**
     * Auto-send newsletter after publish completes (called from REST API hook)
     */
    private function auto_send_after_publish($post): void
    {
        // Skip if this is a completion status update from SendQueue
        if (get_post_meta($post->ID, '_dpemail_completion_in_progress', true)) {
            $this->logger->info('Newsletter status change from completion process, skipping auto-send', [
                'newsletter_id' => $post->ID,
            ]);
            return;
        }

        // Also check if newsletter was already queued or sent. Completion can
        // move a newsletter back to publish; that must not auto-send again.
        global $wpdb;
        $queue_table = \DpemailWP\Database\TableResolver::get('queue');
        $existing_queue = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $queue_table WHERE newsletter_id = %d AND status IN ('pending', 'sending', 'sent')",
            $post->ID,
        ));

        if ($existing_queue > 0) {
            $this->logger->info('Newsletter already in queue, skipping auto-send', [
                'newsletter_id' => $post->ID,
                'existing_queue_items' => $existing_queue,
            ]);
            return;
        }

        $this->logger->info('Newsletter published via REST API - queuing for sending', [
            'newsletter_id' => $post->ID,
        ]);

        // Validate newsletter for sending
        $validation = $this->validate_newsletter_for_sending($post->ID);
        if (!$validation['valid']) {
            $this->logger->error('Newsletter published but validation failed', [
                'newsletter_id' => $post->ID,
                'errors' => $validation['errors'],
            ]);

            // Update redirect URL to include validation error flag
            update_post_meta($post->ID, '_dpemail_redirect_url', admin_url('edit.php?post_type=' . self::POST_TYPE . '&newsletter_validation_error=' . $post->ID));
            set_transient('newsletter_validation_error_' . $post->ID, $validation['errors'], 60);
            return;
        }

        // Queue newsletter for immediate sending
        $send_queue = new SendQueue();
        $queued = $send_queue->queue_newsletter($post->ID);

        if ($queued) {
            // Update post status to 'sending'
            wp_update_post([
                'ID' => $post->ID,
                'post_status' => 'sending',
            ]);

            // Trigger immediate queue processing for faster sending
            if (\DpemailWP\Utils\Dependencies::scheduler_available() && !as_next_scheduled_action('dpemail_wp_process_newsletter_queue_frequent', [], 'dpemail')) {
                as_schedule_single_action(time() + 5, 'dpemail_wp_process_newsletter_queue_frequent', [], 'dpemail');
            }

            $this->logger->info('Newsletter automatically queued for sending after publish', [
                'newsletter_id' => $post->ID,
            ]);

            // Update redirect URL to include success flag
            update_post_meta($post->ID, '_dpemail_redirect_url', admin_url('edit.php?post_type=' . self::POST_TYPE . '&newsletter_queued=' . $post->ID));
            set_transient('newsletter_queued_' . $post->ID, true, 60);
        } else {
            $this->logger->error('Failed to queue newsletter on publish', [
                'newsletter_id' => $post->ID,
            ]);

            // Update redirect URL to include error flag
            update_post_meta($post->ID, '_dpemail_redirect_url', admin_url('edit.php?post_type=' . self::POST_TYPE . '&newsletter_error=' . $post->ID));
            set_transient('newsletter_queue_error_' . $post->ID, true, 60);
        }
    }

    /**
     * Add redirect URL to REST API response when newsletter is published
     */
    public function add_redirect_url_to_response($response, $post, $request)
    {
        // Only add redirect URL if post is published
        if ($post->post_status === 'publish') {
            $redirect_url = get_post_meta($post->ID, '_dpemail_redirect_url', true);
            if (!$redirect_url) {
                $redirect_url = admin_url('edit.php?post_type=' . self::POST_TYPE);
            }
            $response->data['dpemail_redirect_url'] = $redirect_url;
        }

        return $response;
    }

    /**
     * Show admin notices for newsletter queue status
     */
    public function show_newsletter_queue_notices(): void
    {
        // Only show on newsletters list page
        $screen = get_current_screen();
        if (!$screen || $screen->post_type !== self::POST_TYPE) {
            return;
        }

        // Check for queue success notice
        if (isset($_GET['newsletter_queued'])) {
            $post_id = \intval(wp_unslash($_GET['newsletter_queued']));
            if (get_transient('newsletter_queued_' . $post_id)) {
                delete_transient('newsletter_queued_' . $post_id);
                ?>
                <div class="notice notice-success is-dismissible">
                    <p><?php _e('Newsletter has been queued for sending!', 'dp-email-newsletter'); ?></p>
                </div>
                <?php
            }
        }

        // Check for queue error notice
        if (isset($_GET['newsletter_error'])) {
            $post_id = \intval(wp_unslash($_GET['newsletter_error']));
            if (get_transient('newsletter_queue_error_' . $post_id)) {
                delete_transient('newsletter_queue_error_' . $post_id);
                ?>
                <div class="notice notice-error is-dismissible">
                    <p><?php _e('Failed to queue newsletter for sending. Please try again.', 'dp-email-newsletter'); ?></p>
                </div>
                <?php
            }
        }

        // Check for validation error notice
        if (isset($_GET['newsletter_validation_error'])) {
            $post_id = \intval(wp_unslash($_GET['newsletter_validation_error']));
            $errors = get_transient('newsletter_validation_error_' . $post_id);
            if ($errors) {
                delete_transient('newsletter_validation_error_' . $post_id);
                ?>
                <div class="notice notice-error is-dismissible">
                    <p><strong><?php _e('Newsletter Publishing Error:', 'dp-email-newsletter'); ?></strong> <?php echo esc_html(implode(', ', (array) $errors)); ?></p>
                </div>
                <?php
            }
        }
    }

    /**
     * Handle scheduled newsletter setup
     */
    private function handle_scheduled_newsletter($post): void
    {
        $this->logger->info('Newsletter scheduled for future publishing', [
            'newsletter_id' => $post->ID,
            'post_date' => $post->post_date,
        ]);

        // Clear any legacy scheduling meta since we're using WordPress native scheduling
        delete_post_meta($post->ID, '_dpemail_schedule_send');
        delete_post_meta($post->ID, '_dpemail_scheduled_date');

        // Add admin notice
        add_action('admin_notices', function () use ($post): void {
            $scheduled_date = mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $post->post_date);
            echo '<div class="notice notice-info"><p>';
            echo \sprintf(__('Newsletter scheduled to publish and send on %s', 'dp-email-newsletter'), $scheduled_date);
            echo '</p></div>';
        });

        $this->logger->info('Newsletter scheduled - will auto-send when published', [
            'newsletter_id' => $post->ID,
            'scheduled_date' => $post->post_date,
        ]);
    }


    /**
     * Handle newsletter preview AJAX request
     */
    public function handle_preview_newsletter(): void
    {
        // Verify nonce for GET request
        $preview_nonce = isset($_GET['nonce']) ? sanitize_text_field(wp_unslash($_GET['nonce'])) : '';
        if ($preview_nonce === '' || !wp_verify_nonce($preview_nonce, 'dpemail_preview_newsletter')) {
            wp_die(__('Security check failed', 'dp-email-newsletter'));
        }

        if (!current_user_can('edit_posts')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        // Reduce cache/memory pressure and avoid buffering issues for the preview response
        if (!\defined('DONOTCACHEPAGE')) {
            \define('DONOTCACHEPAGE', true);
        }
        if (\function_exists('nocache_headers')) {
            nocache_headers();
        }
        if (\function_exists('wp_suspend_cache_addition')) {
            wp_suspend_cache_addition(true);
        }
        @ini_set('zlib.output_compression', '0');
        // Clear existing output buffers to prevent ob_end_flush warnings on hosts
        while (\function_exists('ob_get_level') && ob_get_level() > 0) {
            @ob_end_clean();
        }

        $post_id = isset($_GET['post_id']) ? \intval(wp_unslash($_GET['post_id'])) : 0;
        $post = get_post($post_id);

        if (!$post || $post->post_type !== self::POST_TYPE) {
            wp_die(__('Invalid newsletter', 'dp-email-newsletter'));
        }

        // Check if using plain text format
        $use_plain_text = get_post_meta($post_id, '_dpemail_use_plain_text', true);

        if ($use_plain_text) {
            // Generate plain text content for preview
            $newsletter_content = $this->generate_newsletter_plain_text($post_id);
        } else {
            // Generate HTML content
            $newsletter_content = $this->generate_newsletter_html($post_id);
        }

        // Output as standalone HTML page.
        //
        // IMPORTANT: The email HTML is rendered inside an <iframe srcdoc="..."> so the
        // browser's email rendering is fully isolated from the preview page's CSS.
        // Previously we echoed the full email HTML (including its own <!DOCTYPE> +
        // <html><head><style>...) directly inside a <div>, which produced nested
        // <html> tags. Browsers recover from that by hoisting the inner <head>/<style>
        // and flattening the tree, but the box-model and font-inheritance from the
        // preview page's outer CSS would leak into the email. That made the preview
        // look different from how Gmail or other real email clients render it.
        //
        // With srcdoc, the iframe parses the email HTML as its own document, exactly
        // as a mail client would. The preview header bar sits outside the iframe.

        $tokens = ThemeTokens::forNewsletter($post_id);
        ?>
        <!DOCTYPE html>
        <html>
        <head>
            <title><?php echo esc_html(get_post_meta($post_id, '_dpemail_subject', true) ?: get_the_title($post_id)); ?></title>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <style>
                html, body { margin: 0; padding: 0; height: 100%; font-family: Arial, sans-serif; background: <?php echo esc_attr($tokens->get('body_background')); ?>; }
                .preview-header { background: <?php echo esc_attr($tokens->get('button_background')); ?>; color: <?php echo esc_attr($tokens->get('button_text')); ?>; padding: 10px 20px; font-size: 14px; line-height: 1.4; }
                .preview-header-meta { float: right; opacity: 0.85; font-size: 12px; }
                .preview-frame-wrapper { padding: 0; height: calc(100vh - 42px); }
                iframe.preview-frame { display: block; width: 100%; height: 100%; border: 0; background: <?php echo esc_attr($tokens->get('content_background')); ?>; }
                .preview-plain-text { max-width: 700px; margin: 20px auto; background: <?php echo esc_attr($tokens->get('content_background')); ?>; box-shadow: 0 2px 10px rgba(0,0,0,0.1); padding: 20px; font-family: 'Menlo','Monaco','Courier New',monospace; font-size: 13px; line-height: 1.6; white-space: pre-wrap; color: #333; }
            </style>
        </head>
        <body>
            <div class="preview-header">
                <?php _e('Newsletter Preview', 'dp-email-newsletter'); ?>: <?php echo esc_html(get_the_title($post_id)); ?>
                <?php if ($use_plain_text): ?>
                    <span class="preview-header-meta">Plain Text</span>
                <?php else: ?>
                    <span class="preview-header-meta">HTML · rendered in isolated iframe (matches email client)</span>
                <?php endif; ?>
            </div>
            <?php if ($use_plain_text): ?>
                <pre class="preview-plain-text"><?php echo esc_html($newsletter_content); ?></pre>
            <?php else: ?>
                <div class="preview-frame-wrapper">
                    <iframe class="preview-frame"
                            title="<?php echo esc_attr(__('Newsletter HTML preview', 'dp-email-newsletter')); ?>"
                            sandbox="allow-same-origin"
                            srcdoc="<?php echo esc_attr($newsletter_content); ?>"></iframe>
                </div>
            <?php endif; ?>
        </body>
        </html>
        <?php
        exit;
    }

    /**
     * Handle send test newsletter AJAX request
     */
    public function handle_send_test_newsletter(): void
    {
        check_ajax_referer('dpemail_send_test_newsletter', 'nonce');

        if (!current_user_can('edit_posts')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $post_id = \intval($_POST['post_id'] ?? 0);
        $test_email = isset($_POST['test_email']) ? sanitize_email(wp_unslash($_POST['test_email'])) : '';

        if (!$test_email || !is_email($test_email)) {
            wp_send_json_error(__('Invalid test email address', 'dp-email-newsletter'));
        }

        $post = get_post($post_id);
        if (!$post || $post->post_type !== self::POST_TYPE) {
            wp_send_json_error(__('Invalid newsletter', 'dp-email-newsletter'));
        }

        // Prepare email data using global settings
        $subject = get_post_meta($post_id, '_dpemail_subject', true) ?: get_the_title($post_id);

        // Get global email settings
        $settings = get_option('dpemail_wp_settings', []);
        $from_name = $settings['default_from_name'] ?? get_bloginfo('name');
        $from_email = $settings['default_from_email'] ?? get_option('admin_email');
        $reply_to = $settings['default_reply_to'] ?? $from_email;

        // Check if using plain text format
        $use_plain_text = get_post_meta($post_id, '_dpemail_use_plain_text', true);

        // Per-recipient unsubscribe URL (same token scheme as inject_unsubscribe_token)
        $unsubscribe_url = add_query_arg([
            'dpemail_action' => 'unsubscribe',
            'email' => base64_encode($test_email),
            'token' => wp_hash($test_email . 'unsubscribe'),
        ], home_url());

        // RFC 2369 + RFC 8058. Only include mailto fallback when we have a monitored inbox.
        $list_unsub_value = '<' . $unsubscribe_url . '>';
        $mailto = SendQueue::pick_monitored_address($reply_to, (string) get_option('admin_email'));
        if ($mailto !== '') {
            $list_unsub_value .= ', <mailto:' . $mailto . '?subject=unsubscribe>';
        }

        $email_data = [
            'to' => $test_email,
            'subject' => '[TEST] ' . $subject,
            'from_email' => $from_email,
            'from_name' => $from_name,
            'headers' => [
                'Reply-To: ' . $reply_to,
                'List-Unsubscribe: ' . $list_unsub_value,
                'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
            ],
        ];

        // Build a mock queue item for personalization in test emails.
        // If the test address matches a real subscriber, populate name fields
        // so merge tags like {{first_name}} resolve the same way they will at send time.
        global $wpdb;
        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');
        $subscriber_row = $wpdb->get_row($wpdb->prepare(
            "SELECT first_name, last_name FROM $subscribers_table WHERE email = %s LIMIT 1",
            $test_email,
        ));
        $first_name = $subscriber_row->first_name ?? '';
        $last_name = $subscriber_row->last_name ?? '';
        $recipient_name = trim($first_name . ' ' . $last_name);

        $mock_queue_item = (object) [
            'recipient_email' => $test_email,
            'recipient_name'  => $recipient_name,
            'first_name'      => $first_name,
            'last_name'       => $last_name,
            'newsletter_id'   => $post_id,
        ];

        // Reuse SendQueue personalization so merge tags work in test emails
        $send_queue = new SendQueue();

        if ($use_plain_text) {
            $plain_text = $this->generate_newsletter_plain_text($post_id);
            $plain_text = $send_queue->personalize_for_test($plain_text, $mock_queue_item);
            $email_data['text_message'] = $plain_text;
            // Provide an HTML version with standard email-safe font and left-aligned footer
            $email_data['message'] = $this->generate_plain_text_html_wrapper($plain_text, $post_id);
        } else {
            $html_content = $this->generate_newsletter_html($post_id);

            // Personalize merge tags
            $html_content = $send_queue->personalize_for_test($html_content, $mock_queue_item);

            // Inject unsubscribe token (or append fallback)
            $html_content = $send_queue->inject_unsubscribe_for_test($html_content, $mock_queue_item);

            // Process images for email compatibility
            $html_content = $send_queue->process_images_for_test($html_content);

            // Inline CSS for email-client compatibility
            if (!class_exists(\DpemailWP\Utils\CssInliner::class)) {
                require_once DPEMAIL_WP_PATH . 'src/Utils/CssInliner.php';
            }
            $html_content = \DpemailWP\Utils\CssInliner::inlineEmailCss($html_content);

            $email_data['message'] = $html_content;

            // Plain-text alternative for multipart/alternative delivery.
            $plain_alt = $this->generate_newsletter_plain_text($post_id);
            $plain_alt = $send_queue->personalize_for_test($plain_alt, $mock_queue_item);
            $email_data['text_message'] = $plain_alt;
        }

        // Debug: Log email data being sent to API
        $this->logger->info('Email data being sent to API', [
            'post_id' => $post_id,
            'test_email' => $test_email,
            'message_length' => \strlen((string) $email_data['message']),
            'message_has_doctype' => str_contains((string) $email_data['message'], '<!DOCTYPE'),
            'message_has_table' => str_contains((string) $email_data['message'], '<table role="presentation"'),
            'message_first_200_chars' => substr((string) $email_data['message'], 0, 200),
        ]);

        // Send via active email service provider
        try {
            $api_client = EmailServiceFactory::create();
            $result = $api_client->send_email($email_data);

            if (is_wp_error($result)) {
                wp_send_json_error(__('Failed to send test email: ', 'dp-email-newsletter') . $result->get_error_message());
            } else {
                wp_send_json_success([
                    'message' => \sprintf(__('Test email sent successfully to %s', 'dp-email-newsletter'), $test_email),
                ]);
            }
        } catch (Exception $e) {
            wp_send_json_error(__('Failed to send test email: ', 'dp-email-newsletter') . $e->getMessage());
        }
    }

    /**
     * Convert HTML content to plain text format
     */
    private function html_to_plain_text($html): string
    {
        // Remove script and style elements completely
        $html = preg_replace('/<(script|style)[^>]*>.*?<\/\1>/si', '', (string) $html);

        // Convert common HTML elements to plain text equivalents
        $html = str_replace(['<br>', '<br/>', '<br />'], "\n", $html);
        $html = str_replace(['</p>', '</div>'], "\n\n", $html);
        $html = str_replace(['</h1>', '</h2>', '</h3>', '</h4>', '</h5>', '</h6>'], "\n\n", $html);
        $html = str_replace(['</li>'], "\n", $html);
        // Prefix list items with dash bullets
        $html = preg_replace('/<li\b[^>]*>([\s\S]*?)<\/li>/i', '- $1</li>', $html);

        // Convert links to plain text format
        $html = preg_replace('/<a[^>]+href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/i', '$2 ($1)', $html);

        // Convert images to alt text (handle both with and without alt attributes)
        // First, try to extract alt text
        $html = preg_replace_callback('/<img[^>]+alt=["\']([^"\']*)["\'][^>]*>/i', function ($matches): string {
            $alt_text = trim((string) $matches[1]);
            if ($alt_text !== '' && $alt_text !== '0') {
                return '[Image: ' . $alt_text . ']';
            }
            return '[Image]';
        }, $html);
        // Handle images without alt attribute (extract src filename as fallback)
        $html = preg_replace_callback('/<img[^>]+src=["\']([^"\']*)["\'][^>]*>/i', function ($matches): string {
            // Try to extract alt first
            if (preg_match('/alt=["\']([^"\']*)["\']/i', (string) $matches[0], $alt_match) && !\in_array(trim($alt_match[1]), ['', '0'], true)) {
                return '[Image: ' . trim($alt_match[1]) . ']';
            }
            // Fallback to filename from src
            $src = $matches[1];
            $filename = basename(parse_url($src, PHP_URL_PATH));
            if ($filename !== '' && $filename !== '0') {
                return '[Image: ' . $filename . ']';
            }
            return '[Image]';
        }, $html);
        // Catch any remaining img tags
        $html = preg_replace('/<img[^>]*>/i', '[Image]', $html);

        // Strip all remaining HTML tags
        $html = strip_tags($html);

        // Clean up whitespace
        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $html = preg_replace('/\n\s*\n\s*\n+/', "\n\n", $html); // Replace multiple line breaks with double
        $html = trim((string) $html);

        return $html;
    }

    /**
     * Generate newsletter plain text for sending
     */
    public function generate_newsletter_plain_text($post_id): string
    {
        $post = get_post($post_id);
        if (!$post) {
            return '';
        }

        // Get newsletter metadata
        get_post_meta($post_id, '_dpemail_subject', true) ?: get_the_title($post_id);
        $preheader = get_post_meta($post_id, '_dpemail_preheader', true);

        // Get global email settings
        $settings = get_option('dpemail_wp_settings', []);
        $from_name = $settings['default_from_name'] ?? get_bloginfo('name');

        // Process content blocks and convert to plain text
        //
        // Mirrors the same withNewsletter() scoping in generate_newsletter_html():
        // block render callbacks reached from extract_and_process_newsletter_blocks()
        // resolve design tokens via current()/global() without this scope, missing
        // this newsletter's design overrides.
        $processed_content = ThemeTokens::withNewsletter(
            $post_id,
            fn (): array => $this->extract_and_process_newsletter_blocks($post->post_content)
        );

        // Convert HTML content to plain text
        $header_text = $this->html_to_plain_text($processed_content['header']);
        $content_text = $this->html_to_plain_text($processed_content['content']);

        // Build plain text email
        $plain_text = '';

        // Add preheader if present
        if ($preheader) {
            $plain_text .= $preheader . "\n\n";
        }

        // Add header if present
        if ($header_text) {
            $plain_text .= $header_text . "\n\n";
        }

        // Add main content only (exclude footer blocks)
        $plain_text .= $content_text;

        // Footer: use custom override if set, otherwise the default "You received this…" signature.
        // Note: the unsubscribe link is appended separately by SendQueue::add_unsubscribe_link_plain_text()
        // regardless of which footer is used — removing it is a compliance risk we explicitly disallow.
        $custom_footer = get_post_meta($post_id, '_dpemail_plain_text_footer', true);
        $plain_text .= "\n\n---\n\n";
        if (\is_string($custom_footer) && trim($custom_footer) !== '') {
            return $plain_text . trim($custom_footer);
        }

        $plain_text .= \sprintf(__('You received this email from %s', 'dp-email-newsletter'), $from_name) . "\n";

        return $plain_text . (get_bloginfo('name') . ': ' . home_url());
    }

    /**
     * Generate HTML wrapper for plain text content with email-safe styling
     */
    public function generate_plain_text_html_wrapper($plain_text, ?int $post_id = null): string
    {
        // No $post_id means no newsletter post to scope to (e.g. a caller that never
        // had one to pass); resolve against the global admin default in that case.
        $tokens = $post_id !== null ? ThemeTokens::forNewsletter($post_id) : ThemeTokens::global();

        // Use email-safe fonts: Arial, Helvetica, sans-serif
        $html = '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">';
        $html .= '<html xmlns="http://www.w3.org/1999/xhtml">';
        $html .= '<head>';
        $html .= '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />';
        $html .= '<meta name="viewport" content="width=device-width, initial-scale=1.0"/>';
        $html .= '<style type="text/css">';
        $html .= 'body { margin: 0; padding: 0; font-family: Arial, Helvetica, sans-serif; font-size: 14px; line-height: 1.6; color: ' . esc_attr($tokens->get('text')) . '; background-color: ' . esc_attr($tokens->get('body_background')) . '; }';
        $html .= '.container { width: 100%; max-width: 600px; margin: 0 auto; background-color: ' . esc_attr($tokens->get('content_background')) . '; padding: 20px; box-sizing: border-box; }';
        $html .= '.content { white-space: pre-wrap; font-family: Arial, Helvetica, sans-serif; font-size: 14px; line-height: 1.6; color: ' . esc_attr($tokens->get('text')) . '; text-align: left; }';
        $html .= '</style>';
        $html .= '</head>';
        $html .= '<body>';
        $html .= '<table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">';
        $html .= '<tr><td>';
        $html .= '<div class="container">';
        $html .= '<div class="content">' . esc_html($plain_text) . '</div>';
        $html .= '</div>';
        $html .= '</td></tr>';
        $html .= '</table>';
        $html .= '</body>';

        return $html . '</html>';
    }

    /**
     * Generate newsletter HTML for sending or preview
     */
    public function generate_newsletter_html($post_id): string|false
    {
        $post = get_post($post_id);
        if (!$post) {
            return '';
        }

        // Extract header and footer blocks from content, keep only content area
        //
        // Block render callbacks receive $attributes only, and
        // extract_and_process_newsletter_blocks() calls render_block() without a post
        // ID. This scope is the only route by which those callbacks can see this
        // newsletter's design overrides.
        $processed_content = ThemeTokens::withNewsletter(
            $post_id,
            fn (): array => $this->extract_and_process_newsletter_blocks($post->post_content)
        );
        // Inline common Gutenberg text styles (alignment, font-size) for email/preview compatibility
        $processed_content['content'] = $this->inline_gutenberg_styles($processed_content['content']);
        $processed_content['header'] = $this->inline_gutenberg_styles($processed_content['header']);
        $processed_content['footer'] = $this->inline_gutenberg_styles($processed_content['footer']);

        // Process images for email compatibility (apply width constraints and table wrapping)
        $processed_content['content'] = $this->process_images_for_email($processed_content['content']);
        $processed_content['header'] = $this->process_images_for_email($processed_content['header']);
        $processed_content['footer'] = $this->process_images_for_email($processed_content['footer']);

        // Get newsletter metadata
        $preheader = get_post_meta($post_id, '_dpemail_preheader', true);
        $subject = get_post_meta($post_id, '_dpemail_subject', true) ?: get_the_title($post_id);

        // Get global email settings
        $settings = get_option('dpemail_wp_settings', []);
        $from_name = $settings['default_from_name'] ?? get_bloginfo('name');

        $tokens = ThemeTokens::forNewsletter($post_id);

        // container_shadow is not a colour token and keeps its existing handling.
        $design_overrides = get_post_meta($post_id, '_dpemail_design_overrides', true) ?: [];
        if (!empty($design_overrides['container_shadow'])) {
            $settings['default_container_shadow'] = $design_overrides['container_shadow'];
        }

        // Build email-compatible HTML
        ob_start();
        ?>
        <!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
        <html xmlns="http://www.w3.org/1999/xhtml">
        <head>
            <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
            <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
            <title><?php echo esc_html($subject); ?></title>
            <?php if ($preheader): ?>
            <style type="text/css">
                .preheader { display: none !important; visibility: hidden; mso-hide: all; font-size: 1px; color: transparent; line-height: 1px; max-height: 0px; max-width: 0px; opacity: 0; overflow: hidden; }
            </style>
            <?php endif; ?>
            <style type="text/css">
                /* Email styles */
                body { margin: 0; padding: 0; width: 100% !important; min-width: 100%; background-color: <?php echo esc_attr($tokens->get('body_background')); ?>; }
                table { border-collapse: collapse; mso-table-lspace: 0pt; mso-table-rspace: 0pt; }
                img { height: auto; line-height: 100%; outline: none; text-decoration: none; border: 0; }
                .container { width: 100%; max-width: 600px; margin: 0 auto; background-color: <?php echo esc_attr($tokens->get('content_background')); ?>; box-shadow: <?php echo esc_attr($settings['default_container_shadow'] ?? '0 4px 8px rgba(0, 0, 0, 0.1)'); ?>; }
                .content { padding: 40px 30px; font-family: Arial, Helvetica, sans-serif; font-size: 15px; line-height: 1.6; color: <?php echo esc_attr($tokens->get('text')); ?>; }
                .content p, .content li, .content h1, .content h2, .content h3, .content h4, .content h5, .content h6 { font-family: Arial, Helvetica, sans-serif; }
                .header { }
                .footer { background-color: <?php echo esc_attr($tokens->get('footer_background')); ?>; color: <?php echo esc_attr($tokens->get('footer_text')); ?>; padding: 20px; text-align: center; font-size: 12px; }
                h1, h2, h3, h4, h5, h6 { margin: 0 0 10px 0; color: <?php echo esc_attr($tokens->get('text')); ?>; }
                p { margin: 0 0 15px 0; line-height: 1.6; color: <?php echo esc_attr($tokens->get('text')); ?>; }
                a { color: <?php echo esc_attr($tokens->get('link')); ?>; text-decoration: underline; }
                ul, ol { margin: 0 0 15px 20px; }
                li { margin-bottom: 8px; }
                .button { display: inline-block; padding: 12px 24px; background-color: <?php echo esc_attr($tokens->get('button_background')); ?>; color: <?php echo esc_attr($tokens->get('button_text')); ?> !important; text-decoration: none; border-radius: 4px; }
                /* Fallback for Gutenberg text alignment classes in preview/email */
                .has-text-align-left { text-align: left !important; }
                .has-text-align-center { text-align: center !important; }
                .has-text-align-right { text-align: right !important; }
                /* Reset browser default margins for figure/wp-block-image */
                figure, .wp-block-image { margin: 0 !important; }
                .wp-block-image img { margin: 0 !important; height: auto; display: inline-block; }
            </style>
        </head>
        <body>
            <?php if ($preheader): ?>
            <div class="preheader"><?php echo esc_html($preheader); ?></div>
            <?php endif; ?>

            <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
                <tr>
                    <td>
                        <div class="container">
                            <div class="header">
                                <?php echo $processed_content['header']; ?>
                            </div>
                            <div class="content">
                                <?php echo $processed_content['content']; ?>
                            </div>
                            <?php if (!empty($processed_content['footer'])): ?>
                                <div class="footer">
                                    <?php echo $processed_content['footer']; ?>
                                </div>
                            <?php elseif (empty($processed_content['has_nested_footer'])): ?>
                                <div class="footer">
                                    <p><?php printf(__('You received this email from %s', 'dp-email-newsletter'), esc_html($from_name)); ?></p>
                                    <p><a href="<?php echo home_url(); ?>"><?php echo esc_html(get_bloginfo('name')); ?></a></p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            </table>
        </body>
        </html>
        <?php
        $html_output = ob_get_clean();

        // Debug: Log HTML structure details
        $this->logger->info('Generated newsletter HTML structure', [
            'post_id' => $post_id,
            'html_length' => \strlen($html_output),
            'has_doctype' => str_contains($html_output, '<!DOCTYPE'),
            'has_table_wrapper' => str_contains($html_output, '<table role="presentation"'),
            'has_container_div' => str_contains($html_output, 'class="container"'),
            'first_100_chars' => substr($html_output, 0, 100),
        ]);

        return $html_output;
    }

    /**
     * Process images for email compatibility - apply width constraints and table wrapping
     * This is called on content before it's inserted into the email template
     */
    private function process_images_for_email($content): string|array|null|int|float|false
    {
        if (empty($content)) {
            return $content;
        }

        // First, handle figure tags that wrap images (Gutenberg creates these)
        // Replace figure tags with just the image content, preserving any caption
        $content = preg_replace_callback(
            '/<figure[^>]*class=["\'][^"\']*wp-block-image[^"\']*["\'][^>]*>([\s\S]*?)<\/figure>/i',
            function ($matches): string {
                $figure_content = $matches[1];
                // Extract caption if present
                $caption = '';
                if (preg_match('/<figcaption[^>]*>([\s\S]*?)<\/figcaption>/i', $figure_content, $cap_match)) {
                    $caption = '<p style="font-size: 12px; color: #666; text-align: center; margin: 5px 0 0 0; font-style: italic;">' . strip_tags($cap_match[1]) . '</p>';
                    $figure_content = preg_replace('/<figcaption[^>]*>[\s\S]*?<\/figcaption>/i', '', $figure_content);
                }

                // The figure carries the block's spacing and alignment. Unwrapping it
                // blindly threw both away, which is why the Dimensions and alignment
                // controls appeared to do nothing in the inbox.
                return \DpemailWP\Utils\EmailImageMarkup::figureToTable(
                    $matches[0],
                    (string) $figure_content,
                    $caption
                );
            },
            (string) $content,
        );

        // First pass: Fix images for email compatibility - ensure strict width constraints
        $content = preg_replace_callback(
            '/<img([^>]*?)>/i',
            function ($matches): string {
                $img_attributes = $matches[1];
                $img_tag = $matches[0];

                // Skip logo images — they use max-height sizing, not full width
                if (str_contains($img_attributes, 'data-dpemail-logo')) {
                    return $img_tag;
                }

                // Extract existing style attribute if present
                $existing_style = '';
                if (preg_match('/style=["\']([^"\']*)["\']/i', $img_attributes, $style_matches)) {
                    $existing_style = $style_matches[1];
                }

                // Email-safe styles that keep any width set in the editor. The previous
                // 'width: 100% !important' overrode author widths and stretched every
                // image to the full column.
                $combined_style = \DpemailWP\Utils\EmailImageMarkup::mergeImageStyle($existing_style);

                // Use DOMDocument to properly parse and preserve all attributes
                // This avoids regex issues with URLs containing special characters
                $dom = new \DOMDocument();
                libxml_use_internal_errors(true);
                $dom->loadHTML('<?xml encoding="UTF-8"?>' . $img_tag, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
                libxml_clear_errors();

                $img_nodes = $dom->getElementsByTagName('img');
                if ($img_nodes->length > 0) {
                    $img_node = $img_nodes->item(0);

                    // Preserve all existing attributes
                    $attributes_to_preserve = [];
                    if ($img_node->hasAttributes()) {
                        foreach ($img_node->attributes as $attr) {
                            $attributes_to_preserve[$attr->nodeName] = $attr->nodeValue;
                        }
                    }

                    // Update style and width
                    $attributes_to_preserve['style'] = $combined_style;

                    // Cap an oversized width, but don't invent one — injecting width="600"
                    // forced every unsized image to the full column.
                    if (isset($attributes_to_preserve['width'])) {
                        $existing_width = \intval($attributes_to_preserve['width']);
                        if ($existing_width > 600) {
                            $attributes_to_preserve['width'] = '600';
                        }
                    }

                    // Rebuild attributes string
                    $new_attributes = '';
                    foreach ($attributes_to_preserve as $key => $value) {
                        $new_attributes .= ' ' . esc_attr($key) . '="' . esc_attr($value) . '"';
                    }

                    return '<img' . $new_attributes . '>';
                }

                // Fallback if DOMDocument fails - use safer regex approach
                // Build attribute string manually, preserving src first
                $new_attributes = '';
                if (preg_match('/src\s*=\s*["\']([^"\']*)["\']/', $img_attributes, $src_match)) {
                    $new_attributes .= ' src="' . esc_attr($src_match[1]) . '"';
                }
                if (preg_match('/alt\s*=\s*["\']([^"\']*)["\']/', $img_attributes, $alt_match)) {
                    $new_attributes .= ' alt="' . esc_attr($alt_match[1]) . '"';
                }
                if (preg_match('/class\s*=\s*["\']([^"\']*)["\']/', $img_attributes, $class_match)) {
                    $new_attributes .= ' class="' . esc_attr($class_match[1]) . '"';
                }
                // Add style; no forced width attribute — see the DOM branch above.
                $new_attributes .= ' style="' . esc_attr($combined_style) . '"';

                return '<img' . $new_attributes . '>';
            },
            $content,
        );

        // Second pass: Wrap images in table-cell containers for better email client support
        $content = preg_replace_callback(
            '/(<img[^>]*>)/i',
            function ($matches): string {
                $img_tag = $matches[1];
                // Skip logo images — they sit inside the header and don't need table wrapping
                if (str_contains($img_tag, 'data-dpemail-logo')) {
                    return $img_tag;
                }
                // Skip images the figure pass already wrapped, so their spacing and
                // alignment aren't buried inside a second, hardcoded centred table.
                if (\DpemailWP\Utils\EmailImageMarkup::isAlreadyWrapped($img_tag)) {
                    return $img_tag;
                }
                // Only wrap if not already wrapped in a table
                if (!str_contains($img_tag, '<table') && !str_contains($img_tag, 'role="presentation"')) {
                    // Ensure the image itself is constrained
                    // If image doesn't have max-width style, add it
                    if (!str_contains($img_tag, 'max-width')) {
                        if (preg_match('/style=["\']([^"\']*)["\']/i', $img_tag, $style_match)) {
                            $new_style = \DpemailWP\Utils\EmailImageMarkup::mergeImageStyle($style_match[1]);
                            $img_tag = preg_replace('/style=["\'][^"\']*["\']/i', 'style="' . esc_attr($new_style) . '"', $img_tag);
                        } else {
                            $img_tag = preg_replace('/<img/i', '<img style="' . esc_attr(\DpemailWP\Utils\EmailImageMarkup::mergeImageStyle('')) . '"', $img_tag);
                        }
                    }
                    // Wrap in a constrained table
                    return \sprintf(
                        '<table role="presentation" width="100%%" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="max-width: 100%%; width: 100%%; margin: 0 auto; background-color: #ffffff; border-collapse: collapse;"><tr><td align="center" bgcolor="#ffffff" style="padding: 0; width: 100%%; max-width: 100%%; background-color: #ffffff;"><div style="max-width: 100%%; width: 100%%; overflow: hidden; background-color: #ffffff;">%s</div></td></tr></table>',
                        $img_tag,
                    );
                }
                return $img_tag;
            },
            $content,
        );

        return $content;
    }

    /**
     * Extract header and footer blocks from content and process them separately
     */
    private function extract_and_process_newsletter_blocks($post_content): array
    {
        // Parse blocks from post content
        $blocks = parse_blocks($post_content);

        $header_html = '';
        $footer_html = '';
        $content_blocks = [];

        // Process each block and separate header, footer, and content
        foreach ($blocks as $block) {
            if ($block['blockName'] === 'dpemail/newsletter-header') {
                // Render the header block
                $header_html = render_block($block);
            } elseif ($block['blockName'] === 'dpemail/newsletter-footer') {
                // Extract footer block separately
                $footer_html = render_block($block);
            } else {
                // All other blocks go to content (excluding footer blocks)
                $content_blocks[] = $block;
            }
        }

        // A newsletter-footer block nested inside a Group/Columns/etc. wouldn't
        // be caught above because parse_blocks only walks the top level. In that
        // case the block still renders inline via the content tree — so the
        // wrapper template must skip its fallback footer to avoid double footers.
        $has_nested_footer = ($footer_html === '' && $this->blocks_contain_footer($blocks));

        // Convert content blocks back to HTML
        $content_html = '';
        foreach ($content_blocks as $block) {
            $content_html .= render_block($block);
        }

        // Apply minimal content processing for email compatibility
        // Note: We don't use 'the_content' filter here as it can break email formatting
        $content_html = do_shortcode($content_html);

        return [
            'header' => $header_html,
            'content' => $content_html,
            'footer' => $footer_html,
            'has_nested_footer' => $has_nested_footer,
        ];
    }

    /**
     * Recursively check whether any block in the tree is a newsletter-footer.
     * Handles nesting inside Group, Columns, Row, or any container block.
     */
    private function blocks_contain_footer(array $blocks): bool
    {
        foreach ($blocks as $block) {
            if (($block['blockName'] ?? '') === 'dpemail/newsletter-footer') {
                return true;
            }
            if (!empty($block['innerBlocks']) && $this->blocks_contain_footer($block['innerBlocks'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Convert common Gutenberg classes to inline styles (alignment, font size)
     * so preview and email clients render correctly without external CSS.
     */
    private function inline_gutenberg_styles($html): string|array|null|int|float|false
    {
        if (empty($html)) {
            return $html;
        }

        // Template tokens like {{UNSUBSCRIBE_URL}} appear inside href attributes.
        // PHP's DOMDocument URL-encodes braces in href values on loadHTML/saveHTML
        // round-trip ({ → %7B, } → %7D), which breaks downstream token replacement
        // in SendQueue::inject_unsubscribe_token() — the result is a broken unsubscribe
        // link in real emails (a GDPR/Spam Act compliance issue) plus a duplicated
        // compliance-fallback footer. Swap tokens for ASCII-safe placeholders before
        // parsing, restore after saveHTML.
        $token_placeholders = [
            '{{UNSUBSCRIBE_URL}}' => 'DPEMAILTOKENUNSUBURLPLACEHOLDER1',
            '%%UNSUBSCRIBE_URL%%' => 'DPEMAILTOKENUNSUBURLPLACEHOLDER2',
            '[[UNSUBSCRIBE_URL]]' => 'DPEMAILTOKENUNSUBURLPLACEHOLDER3',
        ];
        $html = str_replace(array_keys($token_placeholders), array_values($token_placeholders), (string) $html);

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        // mb_convert_encoding(..., 'HTML-ENTITIES', 'UTF-8') is deprecated in PHP 8.2+.
        // mb_encode_numericentity with the non-ASCII range is the non-deprecated equivalent.
        $dom->loadHTML(
            mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8'),
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD,
        );
        libxml_clear_errors();

        $xpath = new \DOMXPath($dom);
        $nodes = $xpath->query('//*[@class]');

        $fontMap = [
            'small' => '13px',
            'medium' => '16px',
            'large' => '24px',
            'x-large' => '32px',
            'xx-large' => '48px',
        ];

        foreach ($nodes as $node) {
            $class = ' ' . trim($node->getAttribute('class')) . ' ';
            $style = $node->getAttribute('style');

            // Text alignment
            if (str_contains($class, ' has-text-align-center ') && stripos((string) $style, 'text-align') === false) {
                $style = EmailStyleNormalizer::appendDeclaration((string) $style, 'text-align: center;');
            } elseif (str_contains($class, ' has-text-align-right ') && stripos((string) $style, 'text-align') === false) {
                $style = EmailStyleNormalizer::appendDeclaration((string) $style, 'text-align: right;');
            } elseif (str_contains($class, ' has-text-align-left ') && stripos((string) $style, 'text-align') === false) {
                $style = EmailStyleNormalizer::appendDeclaration((string) $style, 'text-align: left;');
            }

            // Font size classes (has-*-font-size)
            if (preg_match('/has-([a-z\-]+)-font-size/i', $class, $m)) {
                $token = strtolower($m[1]);
                if (isset($fontMap[$token]) && stripos((string) $style, 'font-size') === false) {
                    $style = EmailStyleNormalizer::appendDeclaration((string) $style, 'font-size: ' . $fontMap[$token] . ';');
                }
            }

            // Apply updated style if changed
            if ($style !== $node->getAttribute('style')) {
                $node->setAttribute('style', trim((string) $style));
            }
        }

        $result = $dom->saveHTML();
        // Remove empty tbody artifacts if any
        $result = preg_replace('/<tbody[^>]*>\s*<\/tbody>/', '', (string) $result);
        // Restore protected tokens from their ASCII-safe placeholders.
        $result = str_replace(
            array_values($token_placeholders),
            array_keys($token_placeholders),
            (string) $result,
        );
        return $result;
    }

    private function validate_newsletter_for_sending($post_id): array
    {
        $errors = [];

        // Check required fields - use subject or fallback to post title
        $subject = get_post_meta($post_id, '_dpemail_subject', true);
        $post_title = get_the_title($post_id);

        if (empty($subject) && empty($post_title)) {
            $errors[] = __('Subject line or post title is required.', 'dp-email-newsletter');
        }

        // Debug log the subject checking
        $this->logger->info('Newsletter validation - subject check', [
            'post_id' => $post_id,
            'meta_subject' => $subject,
            'post_title' => $post_title,
            'will_use' => $subject ?: $post_title,
        ]);

        // Check global email settings
        $settings = get_option('dpemail_wp_settings', []);
        $from_email = $settings['default_from_email'] ?? get_option('admin_email');
        if (empty($from_email) || !is_email($from_email)) {
            $errors[] = __('Valid default from email is required. Please configure it in the plugin settings.', 'dp-email-newsletter');
        }

        // Check content
        $post = get_post($post_id);
        if (empty($post->post_content)) {
            $errors[] = __('Newsletter content is required.', 'dp-email-newsletter');
        }

        // Check audience (handle both single and multi-select format)
        $send_to = get_post_meta($post_id, '_dpemail_send_to', true);
        if (empty($send_to)) {
            $errors[] = __('Audience selection is required.', 'dp-email-newsletter');
        } else {
            // Handle array format (multi-select) or single string format
            $audiences = \is_array($send_to) ? $send_to : [$send_to];

            if (\in_array('custom_list', $audiences, true)) {
                $custom_list = get_post_meta($post_id, '_dpemail_custom_list', true);
                if (empty($custom_list)) {
                    $errors[] = __('Custom email list is required when selected.', 'dp-email-newsletter');
                }
            }
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
        ];
    }

    /**
     * Restrict blocks to email-compatible ones only
     */
    public function allowed_block_types($allowed_blocks, $editor_context)
    {
        // If no post context, leave unchanged
        if (!isset($editor_context->post)) {
            return $allowed_blocks;
        }

        // For non-newsletter post types, allow the Newsletter Menu block globally
        if ($editor_context->post->post_type !== self::POST_TYPE) {
            if ($allowed_blocks === true) {
                // All blocks already allowed
                return true;
            }
            if (\is_array($allowed_blocks)) {
                $allowed_blocks[] = 'dpemail/newsletter-menu';
                return array_values(array_unique($allowed_blocks));
            }
            return $allowed_blocks;
        }

        // Email-compatible blocks only
        $allowed = [
            // Core text blocks (email-safe)
            'core/paragraph',
            'core/heading',
            'core/list',
            'core/quote',
            'core/preformatted',

            // Core media blocks (limited)
            'core/image',
            'core/cover',

            // Core utility blocks (email-safe)
            'core/spacer',
            'core/separator',

            // Core common blocks (limited)
            'core/html', // For advanced users who know email HTML

            // Our custom newsletter blocks
            'dpemail/newsletter-header',
            'dpemail/newsletter-footer',
            'dpemail/newsletter-button',
            'dpemail/newsletter-menu',

            // Email-specific layout blocks (table-based)
            'dpemail/email-columns',
            'dpemail/email-grid',
            'dpemail/email-container',
        ];

        // Add WooCommerce blocks if WooCommerce is active
        if (class_exists('WooCommerce')) {
            return array_merge($allowed, [
                // Custom WooCommerce newsletter blocks
                'dpemail/product-showcase',
                'dpemail/product-grid',
                'dpemail/product-feature',
                'dpemail/sale-banner',
            ]);
        }

        return $allowed;
    }

    /**
     * Add the 768px "medium_large" size to the image block's Resolution menu
     * on newsletter edit screens.
     *
     * WordPress generates medium_large on every site by default but never lists
     * it by name. Sites that switch Medium and Large off to save disk are left
     * with only a cropped Thumbnail and the full-size original, neither of which
     * suits a ~600px-wide email. The 768px version is the right size and already
     * exists, so just make it selectable.
     *
     * @param array<string,string> $sizes slug => label
     * @return array<string,string>
     */
    public function offer_email_image_sizes(array $sizes): array
    {
        if (isset($sizes['medium_large']) || !$this->is_newsletter_edit_screen()) {
            return $sizes;
        }

        $label = __('Medium Large (768px)', 'dp-email-newsletter');
        $out = [];
        foreach ($sizes as $slug => $name) {
            if ($slug === 'full') {
                $out['medium_large'] = $label;
            }
            $out[$slug] = $name;
            if ($slug === 'medium') {
                $out['medium_large'] = $label;
            }
        }
        if (!isset($out['medium_large'])) {
            $out['medium_large'] = $label;
        }

        return $out;
    }

    private function is_newsletter_edit_screen(): bool
    {
        if (!\function_exists('get_current_screen')) {
            return false;
        }
        $screen = get_current_screen();

        return \is_object($screen)
            && $screen->base === 'post'
            && $screen->post_type === self::POST_TYPE;
    }

    /**
     * Add newsletter editor assets for the dedicated audience pane
     */
    public function add_newsletter_editor_assets($hook): void
    {
        global $post;

        // Only load on newsletter edit screens
        if ($hook !== 'post.php' && $hook !== 'post-new.php') {
            return;
        }

        if (!$post || $post->post_type !== self::POST_TYPE) {
            return;
        }

        // Enqueue the newsletter audience pane assets
        wp_enqueue_script(
            'dpemail-newsletter-audience',
            plugin_dir_url(__FILE__) . '../../assets/js/newsletter-audience.js',
            // wp-editor required for PluginSidebar on WP 6.6+ (moved out of wp-edit-post).
            ['jquery', 'wp-element', 'wp-components', 'wp-i18n', 'wp-data', 'wp-edit-post', 'wp-editor', 'wp-plugins'],
            '1.0.2',
            true,
        );

        wp_enqueue_style(
            'dpemail-newsletter-audience',
            plugin_dir_url(__FILE__) . '../../assets/css/newsletter-audience.css',
            ['wp-components'],
            '1.0.0',
        );

        // Get existing meta data
        // No default audience: the sender must consciously choose who receives the
        // newsletter. An empty selection is blocked at send time by
        // validate_newsletter_for_sending(), preventing accidental send-to-everyone.
        $send_to = get_post_meta($post->ID, '_dpemail_send_to', true) ?: '';
        $custom_list = get_post_meta($post->ID, '_dpemail_custom_list', true);
        $schedule_send = get_post_meta($post->ID, '_dpemail_schedule_send', true);
        $scheduled_date = get_post_meta($post->ID, '_dpemail_scheduled_date', true);
        $selected_tags = get_post_meta($post->ID, '_dpemail_selected_tags', true) ?: [];
        $selected_segments = get_post_meta($post->ID, '_dpemail_selected_segments', true) ?: [];
        $selected_subscribers = get_post_meta($post->ID, '_dpemail_selected_subscribers', true) ?: [];
        $design_overrides = get_post_meta($post->ID, '_dpemail_design_overrides', true) ?: [];

        // Get available options for the pane
        $audience_data = [
            'postId' => $post->ID,
            'currentSettings' => array_merge([
                'send_to' => $send_to,
                'custom_list' => $custom_list,
                'schedule_send' => $schedule_send,
                'scheduled_date' => $scheduled_date,
                'selected_tags' => $selected_tags,
                'selected_segments' => $selected_segments,
                'selected_subscribers' => $selected_subscribers,
            ], $design_overrides),
            'audienceCounts' => $this->get_audience_counts(),
            'availableTags' => $this->get_available_tags(),
            'availableSegments' => $this->get_available_segments(),
            'availableSubscribers' => $this->get_available_subscribers(),
        ];

        wp_localize_script('dpemail-newsletter-audience', 'dpemailAudience', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('dpemail_audience_nonce'),
            'data' => $audience_data,
            'strings' => [
                'audience' => __('Audience', 'dp-email-newsletter'),
                'selectAudience' => __('Select Audience', 'dp-email-newsletter'),
                'sendingOptions' => __('Sending Options', 'dp-email-newsletter'),
                'loading' => __('Loading...', 'dp-email-newsletter'),
                'error' => __('Error loading data', 'dp-email-newsletter'),
                'allUsers' => __('All Users', 'dp-email-newsletter'),
                'subscribers' => __('Subscribers', 'dp-email-newsletter'),
                'tags' => __('Tags', 'dp-email-newsletter'),
                'segments' => __('Segments', 'dp-email-newsletter'),
                'customList' => __('Custom List', 'dp-email-newsletter'),
                'sendNow' => __('Send when published', 'dp-email-newsletter'),
                'scheduleLater' => __('Schedule for later', 'dp-email-newsletter'),
                'scheduledDate' => __('Scheduled Date & Time', 'dp-email-newsletter'),
            ],
        ]);


        // Enqueue the newsletter design override sidebar
        wp_enqueue_script(
            'dpemail-newsletter-design',
            plugin_dir_url(__FILE__) . '../../assets/js/newsletter-design.js',
            // wp-editor required for PluginSidebar on WP 6.6+ (moved out of wp-edit-post).
            ['jquery', 'wp-element', 'wp-components', 'wp-i18n', 'wp-data', 'wp-edit-post', 'wp-editor', 'wp-plugins'],
            '1.0.2',
            true,
        );

        // Enqueue the newsletter redirect handler
        wp_enqueue_script(
            'dpemail-newsletter-redirect',
            plugin_dir_url(__FILE__) . '../../assets/js/newsletter-redirect.js',
            ['jquery', 'wp-element', 'wp-data', 'wp-edit-post', 'wp-plugins'],
            DPEMAIL_WP_VERSION,
            true,
        );

        // Localize script with redirect URL (using different variable name to avoid overwriting dpemailNewsletter)
        wp_localize_script('dpemail-newsletter-redirect', 'dpemailNewsletterRedirect', [
            'editUrl' => admin_url('edit.php?post_type=' . self::POST_TYPE),
        ]);

        // Get global settings for default values
        $global_settings = get_option('dpemail_wp_settings', []);

        wp_localize_script('dpemail-newsletter-design', 'dpemailDesign', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('dpemail_design_nonce'),
            'data' => [
                'postId' => $post->ID,
                'currentSettings' => $design_overrides,
                'globalDefaults' => [
                    'body_background_color' => ThemeTokens::global()->get('body_background'),
                    'newsletter_background_color' => ThemeTokens::global()->get('content_background'),
                    'header_background_color' => ThemeTokens::global()->get('header_background'),
                    'footer_background_color' => ThemeTokens::global()->get('footer_background'),
                    'text_color' => ThemeTokens::global()->get('text'),
                    'header_text_color' => ThemeTokens::global()->get('header_text'),
                    'footer_text_color' => ThemeTokens::global()->get('footer_text'),
                    'button_background_color' => ThemeTokens::global()->get('button_background'),
                    'button_text_color' => ThemeTokens::global()->get('button_text'),
                    'text_size' => $global_settings['default_text_size'] ?? 14,
                    'button_text_size' => $global_settings['default_button_text_size'] ?? 14,
                    'button_padding' => $global_settings['default_button_padding'] ?? 12,
                    'header_text_size' => $global_settings['default_header_text_size'] ?? 24,
                    'footer_text_size' => $global_settings['default_footer_text_size'] ?? 12,
                    'container_shadow' => $global_settings['default_container_shadow'] ?? '0 4px 8px rgba(0, 0, 0, 0.1)',
                ],
            ],
            'strings' => [
                'loading' => __('Loading...', 'dp-email-newsletter'),
                'error' => __('Error loading data', 'dp-email-newsletter'),
                'designOverride' => __('Design Override', 'dp-email-newsletter'),
                'backgroundColors' => __('Background Colors', 'dp-email-newsletter'),
                'textColors' => __('Text Colors', 'dp-email-newsletter'),
                'buttonColors' => __('Button Colors', 'dp-email-newsletter'),
            ],
        ]);

        // Enqueue the newsletter validation pre-publish panel
        wp_enqueue_script(
            'dpemail-newsletter-validation',
            plugin_dir_url(__FILE__) . '../../assets/js/newsletter-validation.js',
            // wp-editor is required for PluginPrePublishPanel on WP 6.6+ (moved out of
            // wp-edit-post, removed there in WP 7.0). Without it the panel silently fails.
            ['jquery', 'wp-element', 'wp-components', 'wp-i18n', 'wp-data', 'wp-edit-post', 'wp-editor', 'wp-plugins'],
            '1.0.2', // bump: add wp-editor dependency (WP 7.0 pre-publish panel fix)
            true,
        );

        wp_localize_script('dpemail-newsletter-validation', 'dpemailValidation', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('dpemail_validation_nonce'),
            'postId' => $post->ID,
            'strings' => [
                'loading' => __('Loading...', 'dp-email-newsletter'),
                'error' => __('Error loading data', 'dp-email-newsletter'),
                'validation' => __('Newsletter Validation', 'dp-email-newsletter'),
                'subjectRequired' => __('Subject Line Required', 'dp-email-newsletter'),
                'audienceRequired' => __('Audience Selection Required', 'dp-email-newsletter'),
            ],
        ]);

        // Add the audience pane initialization script to the editor
        add_action('admin_footer', $this->render_audience_pane_init(...));
    }

    /**
     * Get available tags for audience selection
     */
    private function get_available_tags()
    {
        global $wpdb;
        $tags_table = \DpemailWP\Database\TableResolver::get('tags');

        $tags = $wpdb->get_results(
            "SELECT id, name, subscriber_count FROM $tags_table ORDER BY name ASC",
        );

        return $tags ?: [];
    }

    /**
     * Get available segments for audience selection
     */
    private function get_available_segments()
    {
        global $wpdb;
        $segments_table = \DpemailWP\Database\TableResolver::get('segments');

        $segments = $wpdb->get_results(
            "SELECT id, name, description, subscriber_count, is_active FROM $segments_table
             WHERE is_active = 1 ORDER BY name ASC",
        );

        return $segments ?: [];
    }

    /**
     * Get available subscribers for audience selection
     */
    private function get_available_subscribers($limit = 500)
    {
        global $wpdb;
        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');

        // Newest first so recently-added subscribers appear in the preloaded batch;
        // include pending so subscribers awaiting double-opt-in are selectable.
        $subscribers = $wpdb->get_results($wpdb->prepare(
            "SELECT id, email, first_name, last_name, status, engagement_score
             FROM $subscribers_table
             WHERE status IN ('active', 'pending')
             ORDER BY created_at DESC
             LIMIT %d",
            $limit,
        ));

        return $subscribers ?: [];
    }

    /**
     * Render the audience pane initialization script in admin footer
     */
    public function render_audience_pane_init(): void
    {
        ?>
        <script>
        // Initialize the audience pane when WordPress editor is ready
        (function() {
            // Wait for WordPress editor to be fully loaded
            const initializeAudiencePane = () => {
                if (typeof wp !== 'undefined' &&
                    wp.data &&
                    wp.data.select('core/editor') &&
                    wp.data.select('core/editor').getCurrentPostType &&
                    typeof DpemailAudiencePane !== 'undefined') {

                    // Small delay to ensure editor is fully ready (after design pane)
                    setTimeout(() => {
                        DpemailAudiencePane.init();
                    }, 400);
                } else {
                    // Retry if editor not ready yet
                    setTimeout(initializeAudiencePane, 500);
                }
            };

            // Start initialization when DOM is ready
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', initializeAudiencePane);
            } else {
                initializeAudiencePane();
            }
        })();


        // Initialize design override pane as well
        (function() {
            const initializeDesignPane = () => {
                if (typeof wp !== 'undefined' &&
                    wp.data &&
                    wp.data.select('core/editor') &&
                    wp.data.select('core/editor').getCurrentPostType &&
                    typeof DpemailDesignPane !== 'undefined') {

                    setTimeout(() => {
                        DpemailDesignPane.init();
                    }, 350);
                } else {
                    setTimeout(initializeDesignPane, 500);
                }
            };

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', initializeDesignPane);
            } else {
                initializeDesignPane();
            }
        })();

        // Initialize validation panel as well (with longer delay to avoid conflicts)
        (function() {
            const initializeValidationPanel = () => {
                if (typeof wp !== 'undefined' &&
                    wp.data &&
                    wp.data.select('core/editor') &&
                    wp.data.select('core/editor').getCurrentPostType &&
                    typeof DpemailValidationPanel !== 'undefined') {

                    setTimeout(() => {
                        DpemailValidationPanel.init();
                    }, 300); // Longer delay to ensure other panels load first
                } else {
                    setTimeout(initializeValidationPanel, 500);
                }
            };

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', initializeValidationPanel);
            } else {
                initializeValidationPanel();
            }
        })();
        </script>
        <?php
    }

    /**
     * Handle saving audience settings via AJAX
     */
    public function handle_save_audience_settings(): void
    {
        $settings_for_log = isset($_POST['settings']) && \is_array($_POST['settings'])
            ? map_deep(wp_unslash($_POST['settings']), 'sanitize_text_field')
            : [];

        // Debug logging
        $this->logger->info('Audience settings save request received', [
            'post_id' => isset($_POST['post_id']) ? \intval(wp_unslash($_POST['post_id'])) : 'not_set',
            'settings_raw' => $settings_for_log,
            'nonce_present' => isset($_POST['nonce']),
        ]);

        check_ajax_referer('dpemail_audience_nonce', 'nonce');

        if (!current_user_can('edit_posts')) {
            $this->logger->error('Audience save failed: insufficient permissions');
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $post_id = \intval($_POST['post_id'] ?? 0);
        $request_data = map_deep(wp_unslash($_POST), 'sanitize_text_field');

        // Parse settings from WordPress form data array notation
        $settings = [];
        if (isset($request_data['settings']) && \is_array($request_data['settings'])) {
            $settings = $request_data['settings'];
        } else {
            // Handle flat array format from JavaScript (settings[field][index])
            foreach ($request_data as $key => $value) {
                if (str_starts_with($key, 'settings[')) {
                    preg_match('/settings\[([^\]]+)\](?:\[(\d+)\])?/', $key, $matches);
                    if ($matches !== []) {
                        $field = $matches[1];
                        $index = isset($matches[2]) ? \intval($matches[2]) : null;

                        if ($index !== null) {
                            if (!isset($settings[$field]) || !\is_array($settings[$field])) {
                                $settings[$field] = [];
                            }
                            $settings[$field][$index] = sanitize_text_field((string) $value);
                        } elseif ($field === 'schedule_send') {
                            $settings[$field] = ($value === '1' || $value === 'true' || $value === true);
                        } else {
                            $settings[$field] = sanitize_text_field((string) $value);
                        }
                    }
                }
            }
        }

        if (!$post_id || get_post_type($post_id) !== self::POST_TYPE) {
            $this->logger->error('Audience save failed: invalid newsletter', [
                'post_id' => $post_id,
                'post_type' => get_post_type($post_id),
            ]);
            wp_send_json_error(__('Invalid newsletter', 'dp-email-newsletter'));
        }

        // Sanitize and save settings.
        // No "all_users" fallback: when every audience checkbox is unticked the
        // pane sends no send_to key, and that must persist as an empty audience —
        // not silently re-select All Users (which re-ticked the box in the UI).
        $send_to_raw = $settings['send_to'] ?? [];

        // Handle both single values and arrays for audience selection
        $send_to = \is_array($send_to_raw) ? array_map('sanitize_text_field', $send_to_raw) : sanitize_text_field($send_to_raw);

        $custom_list = sanitize_textarea_field($settings['custom_list'] ?? '');
        $schedule_send = (bool) ($settings['schedule_send'] ?? false);
        $scheduled_date = sanitize_text_field($settings['scheduled_date'] ?? '');
        $selected_tags = array_map('intval', $settings['selected_tags'] ?? []);
        $selected_segments = array_map('intval', $settings['selected_segments'] ?? []);
        $selected_subscribers = array_map('intval', $settings['selected_subscribers'] ?? []);

        // Handle color override settings
        $color_fields = [
            'body_background_color', 'newsletter_background_color', 'header_background_color',
            'footer_background_color', 'text_color', 'header_text_color', 'footer_text_color',
            'button_background_color', 'button_text_color',
        ];

        $color_overrides = [];
        foreach ($color_fields as $field) {
            if (isset($settings[$field])) {
                $color_value = sanitize_hex_color($settings[$field]);
                // Also support rgba/hsla colors
                if (!$color_value && !empty($settings[$field])) {
                    $color_value = sanitize_text_field($settings[$field]);
                    // Basic validation for rgba/hsla format
                    if (!preg_match('/^(rgba?|hsla?)\([^)]+\)$/', $color_value)) {
                        $color_value = '';
                    }
                }
                $color_overrides[$field] = $color_value;
            }
        }

        // Update post meta with enhanced error checking
        $meta_updates = [
            '_dpemail_send_to' => $send_to,
            '_dpemail_custom_list' => $custom_list,
            '_dpemail_schedule_send' => $schedule_send,
            '_dpemail_scheduled_date' => $scheduled_date,
            '_dpemail_selected_tags' => $selected_tags,
            '_dpemail_selected_segments' => $selected_segments,
            '_dpemail_selected_subscribers' => $selected_subscribers,
            '_dpemail_color_overrides' => $color_overrides,
        ];

        $update_results = [];
        foreach ($meta_updates as $meta_key => $meta_value) {
            $result = update_post_meta($post_id, $meta_key, $meta_value);
            $update_results[$meta_key] = $result;
        }

        // Set a flag to indicate this post has been saved via audience pane
        update_post_meta($post_id, '_dpemail_audience_pane_saved', current_time('mysql'));

        // Debug what was saved
        $this->logger->info('Audience settings saved successfully', [
            'post_id' => $post_id,
            'send_to' => $send_to,
            'selected_tags_count' => \count($selected_tags),
            'selected_segments_count' => \count($selected_segments),
            'selected_subscribers_count' => \count($selected_subscribers),
            'meta_update_results' => $update_results,
            'save_timestamp' => current_time('mysql'),
        ]);

        // Calculate audience count for the current selection
        $audience_count = $this->calculate_current_audience_count($send_to, [
            'custom_list' => $custom_list,
            'selected_tags' => $selected_tags,
            'selected_segments' => $selected_segments,
            'selected_subscribers' => $selected_subscribers,
        ]);

        // Verify the data was actually saved by reading it back
        $verification = [
            'send_to_saved' => get_post_meta($post_id, '_dpemail_send_to', true),
            'tags_saved' => get_post_meta($post_id, '_dpemail_selected_tags', true),
            'segments_saved' => get_post_meta($post_id, '_dpemail_selected_segments', true),
            'subscribers_saved' => get_post_meta($post_id, '_dpemail_selected_subscribers', true),
        ];

        $this->logger->info('Save verification completed', [
            'post_id' => $post_id,
            'verification_data' => $verification,
        ]);

        wp_send_json_success([
            'message' => __('Audience settings saved', 'dp-email-newsletter'),
            'audience_count' => $audience_count,
            'audienceCounts' => $this->get_audience_counts(),
            'verification' => $verification,
            'timestamp' => current_time('mysql'),
        ]);
    }

    /**
     * Handle refreshing audience data via AJAX
     */
    public function handle_refresh_audience_data(): void
    {
        check_ajax_referer('dpemail_audience_nonce', 'nonce');

        if (!current_user_can('manage_dpemail_newsletters')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $post_id = \intval($_POST['post_id'] ?? 0);

        if (!$post_id || get_post_type($post_id) !== self::POST_TYPE) {
            wp_send_json_error(__('Invalid newsletter', 'dp-email-newsletter'));
        }

        wp_send_json_success([
            'tags' => $this->get_available_tags(),
            'segments' => $this->get_available_segments(),
            'subscribers' => $this->get_available_subscribers(),
            'audienceCounts' => $this->get_audience_counts(),
        ]);
    }

    /**
     * Search subscribers by email or name for the audience picker.
     * Used once the preloaded batch is exhausted — queries the DB directly
     * so even very large subscriber lists remain discoverable.
     */
    public function handle_search_subscribers(): void
    {
        check_ajax_referer('dpemail_audience_nonce', 'nonce');

        if (!current_user_can('manage_dpemail_newsletters')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $term = isset($_POST['term']) ? trim(sanitize_text_field(wp_unslash($_POST['term']))) : '';
        if (\strlen($term) < 2) {
            wp_send_json_success(['subscribers' => []]);
        }

        global $wpdb;
        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');
        $like = '%' . $wpdb->esc_like($term) . '%';

        $subscribers = $wpdb->get_results($wpdb->prepare(
            "SELECT id, email, first_name, last_name, status, engagement_score
             FROM $subscribers_table
             WHERE status IN ('active', 'pending')
               AND (email LIKE %s OR first_name LIKE %s OR last_name LIKE %s)
             ORDER BY created_at DESC
             LIMIT 50",
            $like,
            $like,
            $like,
        ));

        wp_send_json_success(['subscribers' => $subscribers ?: []]);
    }

    /**
     * Calculate audience count for current selection
     */
    private function calculate_current_audience_count($send_to, $options = []): int|float
    {
        global $wpdb;

        // Handle array of audience types
        if (\is_array($send_to)) {
            $total_count = 0;
            foreach ($send_to as $audience_type) {
                $total_count += $this->calculate_current_audience_count($audience_type, $options);
            }
            return $total_count;
        }

        switch ($send_to) {
            case 'all_users':
                $user_counts = count_users();
                return isset($user_counts['total_users']) ? (int) $user_counts['total_users'] : 0;

            case 'subscribers':
                $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');
                return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$subscribers_table} WHERE status = 'active'");

            case 'active_subscribers':
                $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');
                return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$subscribers_table} WHERE status = 'active'");

            case 'customers':
                if (!class_exists('WooCommerce')) {
                    return 0;
                }
                return (int) $wpdb->get_var("
                    SELECT COUNT(DISTINCT user_id)
                    FROM {$wpdb->prefix}wc_customer_lookup
                    WHERE user_id > 0
                ");

            case 'tags':
                if (empty($options['selected_tags'])) {
                    return 0;
                }
                $tag_ids = implode(',', array_map('intval', $options['selected_tags']));
                $subscriber_tags_table = \DpemailWP\Database\TableResolver::get('subscriber_tags');
                return (int) $wpdb->get_var("
                    SELECT COUNT(DISTINCT subscriber_id)
                    FROM {$subscriber_tags_table}
                    WHERE tag_id IN ({$tag_ids})
                ");

            case 'segments':
                if (empty($options['selected_segments'])) {
                    return 0;
                }
                $segments_table = \DpemailWP\Database\TableResolver::get('segments');
                $segment_ids = implode(',', array_map('intval', $options['selected_segments']));
                $total = 0;
                $segments = $wpdb->get_results("
                    SELECT subscriber_count
                    FROM {$segments_table}
                    WHERE id IN ({$segment_ids})
                ");
                foreach ($segments as $segment) {
                    $total += (int) $segment->subscriber_count;
                }
                return $total;

            case 'individual_subscribers':
                return \count($options['selected_subscribers'] ?? []);

            case 'custom_list':
                if (empty($options['custom_list'])) {
                    return 0;
                }
                $emails = array_filter(array_map('trim', explode("\n", (string) $options['custom_list'])));
                return \count(array_filter($emails, 'is_email'));

            default:
                return 0;
        }
    }


    /**
     * Get human-readable audience summary
     */
    private function get_audience_summary(int $post_id, $send_to)
    {
        if (empty($send_to)) {
            return __('No audience selected', 'dp-email-newsletter');
        }

        $audiences = \is_array($send_to) ? $send_to : [$send_to];
        $labels = [];

        foreach ($audiences as $audience_type) {
            $label = $this->get_audience_label($audience_type, $post_id);
            if ($label && $label !== '—') {
                $labels[] = $label;
            }
        }

        $summary = implode(', ', $labels);

        // If we end up with an empty summary, that means audience was selected but no valid recipients
        if ($summary === '' || $summary === '0') {
            return __('Audience selected but no recipients found', 'dp-email-newsletter');
        }

        return $summary;
    }

    /**
     * Handle saving design override settings via AJAX
     */
    public function handle_save_design_settings(): void
    {
        check_ajax_referer('dpemail_design_nonce', 'nonce');

        if (!current_user_can('edit_posts')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $post_id = \intval($_POST['post_id'] ?? 0);
        $settings = isset($_POST['settings']) && \is_array($_POST['settings'])
            ? map_deep(wp_unslash($_POST['settings']), 'sanitize_text_field')
            : [];

        if (!$post_id || get_post_type($post_id) !== self::POST_TYPE) {
            wp_send_json_error(__('Invalid newsletter', 'dp-email-newsletter'));
        }

        // Handle design override settings
        $design_fields = [
            // Color fields
            'body_background_color', 'newsletter_background_color', 'header_background_color',
            'footer_background_color', 'text_color', 'header_text_color', 'footer_text_color',
            'button_background_color', 'button_text_color',
            // Size and spacing fields
            'text_size', 'button_text_size', 'button_padding', 'header_text_size', 'footer_text_size',
            // Shadow field
            'container_shadow',
        ];

        $design_overrides = [];
        foreach ($design_fields as $field) {
            if (isset($settings[$field])) {
                if (str_contains($field, '_color')) {
                    // Handle color fields
                    $color_value = sanitize_hex_color($settings[$field]);
                    // Also support rgba/hsla colors
                    if (!$color_value && !empty($settings[$field])) {
                        $color_value = sanitize_text_field($settings[$field]);
                        // Basic validation for rgba/hsla format
                        if (!preg_match('/^(rgba?|hsla?)\([^)]+\)$/', $color_value)) {
                            $color_value = '';
                        }
                    }
                    $design_overrides[$field] = $color_value;
                } elseif (\in_array($field, ['text_size', 'button_text_size', 'button_padding', 'header_text_size', 'footer_text_size'], true)) {
                    // Handle numeric fields (sizes and padding)
                    $numeric_value = \intval($settings[$field]);
                    // Validate range (4-72px for text sizes, 0-50px for padding)
                    if ($field === 'button_padding') {
                        $design_overrides[$field] = max(0, min(50, $numeric_value));
                    } else {
                        $design_overrides[$field] = max(4, min(72, $numeric_value));
                    }
                } elseif ($field === 'container_shadow') {
                    // Handle shadow field
                    $shadow_value = sanitize_text_field($settings[$field]);
                    // Basic validation for box-shadow format
                    if (empty($shadow_value) || preg_match('/^(\d+px\s+){2,3}(\d+px\s+)?(rgba?\([^)]+\)|#[0-9a-fA-F]{3,6}|\w+)$/', $shadow_value)) {
                        $design_overrides[$field] = $shadow_value;
                    }
                }
            }
        }

        // Update post meta
        $result = update_post_meta($post_id, '_dpemail_design_overrides', $design_overrides);

        // Debug what was saved
        $this->logger->info('Design override settings saved', [
            'post_id' => $post_id,
            'design_overrides' => $design_overrides,
            'meta_update_result' => $result,
        ]);

        // Verify the data was actually saved by reading it back
        $verification = get_post_meta($post_id, '_dpemail_design_overrides', true);

        wp_send_json_success([
            'message' => __('Design settings saved', 'dp-email-newsletter'),
            'verification' => $verification,
        ]);
    }

    /**
     * Handle getting validation data for pre-publish panel
     */
    public function handle_get_validation_data(): void
    {
        check_ajax_referer('dpemail_validation_nonce', 'nonce');

        if (!current_user_can('edit_posts')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $post_id = \intval($_POST['post_id'] ?? 0);

        if (!$post_id || get_post_type($post_id) !== self::POST_TYPE) {
            wp_send_json_error(__('Invalid newsletter', 'dp-email-newsletter'));
        }

        // Get audience data
        $send_to = get_post_meta($post_id, '_dpemail_send_to', true);
        if (empty($send_to)) {
            $send_to = 'all_users';
        }

        // Debug log the audience data
        $this->logger->info('Validation: Getting audience data', [
            'post_id' => $post_id,
            'send_to_meta' => get_post_meta($post_id, '_dpemail_send_to', true),
            'send_to_final' => $send_to,
            'selected_tags' => get_post_meta($post_id, '_dpemail_selected_tags', true),
            'selected_segments' => get_post_meta($post_id, '_dpemail_selected_segments', true),
            'selected_subscribers' => get_post_meta($post_id, '_dpemail_selected_subscribers', true),
        ]);

        // Get audience summary and count
        $audience_summary = $this->get_audience_summary($post_id, $send_to);
        $recipient_count = $this->calculate_current_audience_count($send_to, [
            'custom_list' => get_post_meta($post_id, '_dpemail_custom_list', true),
            'selected_tags' => get_post_meta($post_id, '_dpemail_selected_tags', true) ?: [],
            'selected_segments' => get_post_meta($post_id, '_dpemail_selected_segments', true) ?: [],
            'selected_subscribers' => get_post_meta($post_id, '_dpemail_selected_subscribers', true) ?: [],
        ]);

        // Debug log the results
        $this->logger->info('Validation: Audience calculation results', [
            'post_id' => $post_id,
            'audience_summary' => $audience_summary,
            'recipient_count' => $recipient_count,
        ]);

        // Get validation errors
        $validation = $this->validate_newsletter_for_sending($post_id);

        wp_send_json_success([
            'audience' => [
                'summary' => $audience_summary,
                'recipient_count' => $recipient_count,
                'send_to' => $send_to,
            ],
            'validation_errors' => $validation['errors'] ?? [],
        ]);
    }

    /**
     * Add newsletter locking assets for sent newsletters
     */
    public function add_newsletter_locking_assets($hook): void
    {
        // Only load on newsletter edit screens
        if (!\in_array($hook, ['post.php', 'post-new.php'], true)) {
            return;
        }

        global $post;
        if (!$post || $post->post_type !== self::POST_TYPE) {
            return;
        }

        // Check if newsletter has been sent
        $is_sent = $this->is_newsletter_sent($post->ID);
        $completed_at = get_post_meta($post->ID, '_dpemail_completed_at', true);
        $sent_count = get_post_meta($post->ID, '_dpemail_sent_count', true);

        // Enqueue the locking script
        wp_enqueue_script(
            'dpemail-newsletter-locking',
            plugin_dir_url(__DIR__) . '../assets/js/newsletter-locking.js',
            ['wp-element', 'wp-data', 'wp-i18n', 'jquery'],
            '1.0.0',
            true,
        );

        // Localize script with newsletter status data
        wp_localize_script('dpemail-newsletter-locking', 'dpemailLocking', [
            'data' => [
                'postId' => $post->ID,
                'isNewsletterSent' => $is_sent,
                'completedAt' => $completed_at,
                'sentCount' => $sent_count ?: 0,
                'postStatus' => $post->post_status,
            ],
            'strings' => [
                'newsletterSent' => __('Newsletter Sent', 'dp-email-newsletter'),
                'readOnlyNotice' => __('This newsletter has been sent and is now read-only to prevent accidental changes.', 'dp-email-newsletter'),
                'sentOn' => __('Sent on', 'dp-email-newsletter'),
                'recipientsSent' => __('recipients', 'dp-email-newsletter'),
            ],
        ]);

        // Initialize the locking on page load
        wp_add_inline_script('dpemail-newsletter-locking', '
            document.addEventListener("DOMContentLoaded", function() {
                if (window.DpemailNewsletterLocking) {
                    window.DpemailNewsletterLocking.init();
                }
            });
        ');
    }

    /**
     * Check if a newsletter has been sent
     */
    private function is_newsletter_sent($post_id): bool
    {
        $post_status = get_post_status($post_id);
        $completed_at = get_post_meta($post_id, '_dpemail_completed_at', true);
        $sent_count = get_post_meta($post_id, '_dpemail_sent_count', true);

        // Newsletter is considered sent if:
        // 1. Post status is 'sent', OR
        // 2. Has completion timestamp and sent count > 0
        return $post_status === 'sent' ||
               (!empty($completed_at) && \intval($sent_count) > 0);
    }
}
