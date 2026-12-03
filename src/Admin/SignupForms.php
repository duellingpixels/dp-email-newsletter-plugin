<?php

declare(strict_types=1);

namespace DpemailWP\Admin;

class SignupForms
{
    private \DpemailWP\Admin\SignupFormsHelper $helper;

    public function __construct()
    {
        $this->helper = new SignupFormsHelper();

        // Register AJAX handlers
        add_action('wp_ajax_dpemail_get_form_analytics', $this->handle_get_analytics(...));
        add_action('wp_ajax_dpemail_export_form_data', $this->handle_export_data(...));
        add_action('wp_ajax_dpemail_generate_shortcode', $this->handle_generate_shortcode(...));

        // Enqueue admin assets
        add_action('admin_enqueue_scripts', $this->enqueue_admin_assets(...));
    }

    /**
     * Add admin menu
     */
    public function add_admin_menu(): void
    {
        add_submenu_page(
            'dp-email-newsletter',
            __('Forms', 'dp-email-newsletter'),
            __('Forms', 'dp-email-newsletter'),
            'manage_options',
            'dpemail-wp-form-analytics',
            $this->render_analytics_page(...),
        );
    }

    /**
     * Enqueue admin assets
     */
    public function enqueue_admin_assets($hook): void
    {
        if (!str_contains((string) $hook, 'dpemail-wp-form-analytics')) {
            return;
        }

        // Enqueue admin common framework CSS first
        wp_enqueue_style(
            'dpemail-admin-common',
            plugin_dir_url(__FILE__) . '../../assets/css/admin-common.css',
            [],
            DPEMAIL_WP_VERSION,
        );

        wp_enqueue_style(
            'dpemail-signup-forms',
            plugin_dir_url(__FILE__) . '../../assets/css/admin-signup-forms.css',
            ['dpemail-admin-common'],
            DPEMAIL_WP_VERSION,
        );

        wp_enqueue_script(
            'dpemail-signup-forms',
            plugin_dir_url(__FILE__) . '../../assets/js/admin-signup-forms.js',
            ['jquery', 'wp-color-picker'],
            DPEMAIL_WP_VERSION,
            true,
        );

        wp_localize_script('dpemail-signup-forms', 'dpemailSignupForms', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('emailit_signup_forms'),
            'strings' => [
                'confirm_delete' => __('Are you sure you want to delete this form? This action cannot be undone.', 'dp-email-newsletter'),
                'form_saved' => __('Form saved successfully!', 'dp-email-newsletter'),
                'form_deleted' => __('Form deleted successfully!', 'dp-email-newsletter'),
                'form_duplicated' => __('Form duplicated successfully!', 'dp-email-newsletter'),
                'error_occurred' => __('An error occurred. Please try again.', 'dp-email-newsletter'),
                'required_field' => __('This field is required.', 'dp-email-newsletter'),
                'invalid_slug' => __('Form name can only contain letters, numbers, hyphens, and underscores.', 'dp-email-newsletter'),
            ],
        ]);

        // Color picker
        wp_enqueue_style('wp-color-picker');
        wp_enqueue_script('wp-color-picker');
    }

    /**
     * Render the form analytics page
     */
    public function render_analytics_page(): void
    {
        $current_view = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : 'overview';

        ?>
        <div class="wrap dpemail-form-analytics">
            <h1 class="wp-heading-inline"><?php _e('Form Analytics', 'dp-email-newsletter'); ?></h1>
            <a href="<?php echo admin_url('post-new.php?post_type=page'); ?>" class="page-title-action">
                <?php _e('Create New Form Page', 'dp-email-newsletter'); ?>
            </a>
            <hr class="wp-header-end">

            <div class="dpemail-analytics-nav">
                <nav class="nav-tab-wrapper">
                    <a href="<?php echo admin_url('admin.php?page=dpemail-wp-form-analytics&view=overview'); ?>"
                       class="nav-tab <?php echo $current_view === 'overview' ? 'nav-tab-active' : ''; ?>">
                        <?php _e('Overview', 'dp-email-newsletter'); ?>
                    </a>
                    <a href="<?php echo admin_url('admin.php?page=dpemail-wp-form-analytics&view=performance'); ?>"
                       class="nav-tab <?php echo $current_view === 'performance' ? 'nav-tab-active' : ''; ?>">
                        <?php _e('Performance', 'dp-email-newsletter'); ?>
                    </a>
                    <a href="<?php echo admin_url('admin.php?page=dpemail-wp-form-analytics&view=shortcodes'); ?>"
                       class="nav-tab <?php echo $current_view === 'shortcodes' ? 'nav-tab-active' : ''; ?>">
                        <?php _e('Shortcode Helper', 'dp-email-newsletter'); ?>
                    </a>
                    <a href="<?php echo admin_url('admin.php?page=dpemail-wp-form-analytics&view=templates'); ?>"
                       class="nav-tab <?php echo $current_view === 'templates' ? 'nav-tab-active' : ''; ?>">
                        <?php _e('Templates', 'dp-email-newsletter'); ?>
                    </a>
                </nav>
            </div>

            <div class="dpemail-analytics-content">
                <?php
                match ($current_view) {
                    'overview' => $this->render_overview_tab(),
                    'performance' => $this->render_performance_tab(),
                    'shortcodes' => $this->render_shortcodes_tab(),
                    'templates' => $this->render_templates_tab(),
                    default => $this->render_overview_tab(),
                };
        ?>
            </div>
        </div>
        <?php
    }

    /**
     * Render overview tab
     */
    private function render_overview_tab(): void
    {
        $stats = $this->helper->get_form_stats();
        ?>
        <div class="dpemail-overview-stats">
            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-number"><?php echo dpemail_num($stats['total_submissions']); ?></div>
                    <div class="stat-label"><?php _e('Total Submissions', 'dp-email-newsletter'); ?></div>
                    <div class="stat-change positive">
                        <span class="dashicons dashicons-arrow-up-alt"></span>
                        +<?php echo dpemail_num($stats['submissions_last_30_days']); ?> <?php _e('last 30 days', 'dp-email-newsletter'); ?>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-number"><?php echo dpemail_num($stats['active_subscribers']); ?></div>
                    <div class="stat-label"><?php _e('Active Subscribers', 'dp-email-newsletter'); ?></div>
                    <div class="stat-change positive">
                        <span class="dashicons dashicons-arrow-up-alt"></span>
                        +<?php echo dpemail_num($stats['new_subscribers_last_30_days']); ?> <?php _e('last 30 days', 'dp-email-newsletter'); ?>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-number"><?php echo dpemail_num($stats['average_conversion_rate'], 1); ?>%</div>
                    <div class="stat-label"><?php _e('Avg. Conversion Rate', 'dp-email-newsletter'); ?></div>
                    <div class="stat-change">
                        <span class="dashicons dashicons-minus"></span>
                        <?php _e('across all forms', 'dp-email-newsletter'); ?>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-number"><?php echo dpemail_num($stats['forms_with_blocks']); ?></div>
                    <div class="stat-label"><?php _e('Active Form Blocks', 'dp-email-newsletter'); ?></div>
                    <div class="stat-change">
                        <span class="dashicons dashicons-block-default"></span>
                        <?php _e('on your site', 'dp-email-newsletter'); ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="dpemail-recent-activity">
            <h2><?php _e('Recent Form Activity', 'dp-email-newsletter'); ?></h2>
            <?php $this->render_recent_submissions(); ?>
        </div>

        <div class="dpemail-quick-actions">
            <h2><?php _e('Quick Actions', 'dp-email-newsletter'); ?></h2>
            <div class="action-cards">
                <div class="action-card">
                    <div class="action-icon">
                        <span class="dashicons dashicons-plus-alt2"></span>
                    </div>
                    <h3><?php _e('Add Signup Form to Page', 'dp-email-newsletter'); ?></h3>
                    <p><?php _e('Use the Gutenberg block editor to add a signup form to any page or post.', 'dp-email-newsletter'); ?></p>
                    <a href="<?php echo admin_url('post-new.php?post_type=page'); ?>" class="button button-primary">
                        <?php _e('Create New Page', 'dp-email-newsletter'); ?>
                    </a>
                </div>

                <div class="action-card">
                    <div class="action-icon">
                        <span class="dashicons dashicons-shortcode"></span>
                    </div>
                    <h3><?php _e('Generate Shortcode', 'dp-email-newsletter'); ?></h3>
                    <p><?php _e('Create a shortcode with specific form settings for use anywhere on your site.', 'dp-email-newsletter'); ?></p>
                    <a href="<?php echo admin_url('admin.php?page=dpemail-wp-form-analytics&view=shortcodes'); ?>" class="button">
                        <?php _e('Shortcode Helper', 'dp-email-newsletter'); ?>
                    </a>
                </div>

                <div class="action-card">
                    <div class="action-icon">
                        <span class="dashicons dashicons-analytics"></span>
                    </div>
                    <h3><?php _e('View Performance', 'dp-email-newsletter'); ?></h3>
                    <p><?php _e('Analyze form performance and optimize your conversion rates.', 'dp-email-newsletter'); ?></p>
                    <a href="<?php echo admin_url('admin.php?page=dpemail-wp-form-analytics&view=performance'); ?>" class="button">
                        <?php _e('View Analytics', 'dp-email-newsletter'); ?>
                    </a>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render performance tab
     */
    private function render_performance_tab(): void
    {
        ?>
        <div class="dpemail-performance-analytics">
            <div class="performance-header">
                <h2><?php _e('Form Performance Analytics', 'dp-email-newsletter'); ?></h2>
                <div class="date-range-selector">
                    <select id="analytics-date-range">
                        <option value="7"><?php _e('Last 7 days', 'dp-email-newsletter'); ?></option>
                        <option value="30" selected><?php _e('Last 30 days', 'dp-email-newsletter'); ?></option>
                        <option value="90"><?php _e('Last 90 days', 'dp-email-newsletter'); ?></option>
                    </select>
                </div>
            </div>

            <div class="performance-charts">
                <div class="chart-container">
                    <h3><?php _e('Submissions Over Time', 'dp-email-newsletter'); ?></h3>
                    <canvas id="submissions-chart" width="400" height="200"></canvas>
                </div>

                <div class="chart-container">
                    <h3><?php _e('Conversion Rates by Page', 'dp-email-newsletter'); ?></h3>
                    <canvas id="conversion-chart" width="400" height="200"></canvas>
                </div>
            </div>

            <div class="performance-tables">
                <div class="table-container">
                    <h3><?php _e('Top Performing Pages', 'dp-email-newsletter'); ?></h3>
                    <?php $this->render_top_performing_pages(); ?>
                </div>

                <div class="table-container">
                    <h3><?php _e('Form Configuration Analysis', 'dp-email-newsletter'); ?></h3>
                    <?php $this->render_form_configuration_analysis(); ?>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render shortcodes tab
     */
    private function render_shortcodes_tab(): void
    {
        ?>
        <div class="dpemail-shortcode-helper">
            <div class="shortcode-intro">
                <h2><?php _e('Shortcode Generator', 'dp-email-newsletter'); ?></h2>
                <p><?php _e('Create custom shortcodes for your signup forms. These can be used in posts, pages, widgets, or anywhere shortcodes are supported.', 'dp-email-newsletter'); ?></p>
            </div>

            <div class="shortcode-builder">
                <h3><?php _e('Build Your Shortcode', 'dp-email-newsletter'); ?></h3>

                <form id="shortcode-generator-form">
                    <div class="form-row">
                        <div class="form-group">
                            <label for="shortcode-title"><?php _e('Form Title', 'dp-email-newsletter'); ?></label>
                            <input type="text" id="shortcode-title" value="<?php echo esc_attr(__('Newsletter Signup', 'dp-email-newsletter')); ?>">
                        </div>

                        <div class="form-group">
                            <label for="shortcode-button"><?php _e('Button Text', 'dp-email-newsletter'); ?></label>
                            <input type="text" id="shortcode-button" value="<?php echo esc_attr(__('Subscribe', 'dp-email-newsletter')); ?>">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="shortcode-layout"><?php _e('Layout', 'dp-email-newsletter'); ?></label>
                            <select id="shortcode-layout">
                                <option value="stacked"><?php _e('Stacked', 'dp-email-newsletter'); ?></option>
                                <option value="inline"><?php _e('Inline', 'dp-email-newsletter'); ?></option>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="shortcode-compliance"><?php _e('Compliance', 'dp-email-newsletter'); ?></label>
                            <select id="shortcode-compliance">
                                <option value="gdpr"><?php _e('GDPR (EU)', 'dp-email-newsletter'); ?></option>
                                <option value="can_spam"><?php _e('CAN-SPAM (US)', 'dp-email-newsletter'); ?></option>
                                <option value="casl"><?php _e('CASL (Canada)', 'dp-email-newsletter'); ?></option>
                                <option value="spam_act"><?php _e('Spam Act (Australia)', 'dp-email-newsletter'); ?></option>
                            </select>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group checkbox-group">
                            <h4><?php _e('Fields to Include', 'dp-email-newsletter'); ?></h4>
                            <label><input type="checkbox" id="field-first-name" checked> <?php _e('First Name', 'dp-email-newsletter'); ?></label>
                            <label><input type="checkbox" id="field-last-name" checked> <?php _e('Last Name', 'dp-email-newsletter'); ?></label>
                            <label><input type="checkbox" id="field-email" checked disabled> <?php _e('Email (required)', 'dp-email-newsletter'); ?></label>
                            <label><input type="checkbox" id="field-phone"> <?php _e('Phone Number', 'dp-email-newsletter'); ?></label>
                        </div>

                        <div class="form-group checkbox-group">
                            <h4><?php _e('Options', 'dp-email-newsletter'); ?></h4>
                            <label><input type="checkbox" id="option-double-optin" checked> <?php _e('Double Opt-in', 'dp-email-newsletter'); ?></label>
                        </div>
                    </div>
                </form>

                <div class="generated-shortcode">
                    <h3><?php _e('Generated Shortcode', 'dp-email-newsletter'); ?></h3>
                    <div class="shortcode-output">
                        <code id="generated-shortcode-text">[dpemail_signup_form title="Newsletter Signup" button_text="Subscribe" layout="stacked" compliance="gdpr" fields="first_name,last_name,email,privacy" double_opt_in="true"]</code>
                        <button type="button" class="button copy-shortcode-btn" data-shortcode="">
                            <span class="dashicons dashicons-admin-page"></span>
                            <?php _e('Copy', 'dp-email-newsletter'); ?>
                        </button>
                    </div>
                    <p class="shortcode-help"><?php _e('Copy this shortcode and paste it into any post, page, or widget where you want the signup form to appear.', 'dp-email-newsletter'); ?></p>
                </div>
            </div>

            <div class="shortcode-examples">
                <h3><?php _e('Common Examples', 'dp-email-newsletter'); ?></h3>
                <div class="example-grid">
                    <div class="example-card">
                        <h4><?php _e('Simple Newsletter Signup', 'dp-email-newsletter'); ?></h4>
                        <code>[dpemail_signup_form]</code>
                        <p><?php _e('Basic form with default settings', 'dp-email-newsletter'); ?></p>
                    </div>

                    <div class="example-card">
                        <h4><?php _e('Inline Contact Form', 'dp-email-newsletter'); ?></h4>
                        <code>[dpemail_signup_form layout="inline" fields="first_name,email,privacy"]</code>
                        <p><?php _e('Compact inline form with minimal fields', 'dp-email-newsletter'); ?></p>
                    </div>

                    <div class="example-card">
                        <h4><?php _e('US Compliance Form', 'dp-email-newsletter'); ?></h4>
                        <code>[dpemail_signup_form compliance="can_spam" double_opt_in="false"]</code>
                        <p><?php _e('CAN-SPAM compliant with single opt-in', 'dp-email-newsletter'); ?></p>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render templates tab
     */
    private function render_templates_tab(): void
    {
        $templates = $this->helper->get_form_templates();
        ?>
        <div class="dpemail-form-templates">
            <div class="templates-intro">
                <h2><?php _e('Form Templates', 'dp-email-newsletter'); ?></h2>
                <p><?php _e('Use these pre-designed templates to quickly create signup forms. Copy the shortcode or use the settings in your Gutenberg blocks.', 'dp-email-newsletter'); ?></p>
            </div>

            <div class="templates-grid">
                <?php foreach ($templates as $template): ?>
                    <div class="template-card" data-template-id="<?php echo esc_attr($template['id']); ?>">
                        <div class="template-preview">
                            <img src="<?php echo esc_url($template['preview_image']); ?>"
                                 alt="<?php echo esc_attr($template['name']); ?>"
                                 onerror="this.style.display='none'; this.nextElementSibling.style.display='block';">
                            <div class="template-placeholder" style="display: none;">
                                <span class="dashicons dashicons-forms"></span>
                            </div>
                        </div>

                        <div class="template-info">
                            <h3><?php echo esc_html($template['name']); ?></h3>
                            <p><?php echo esc_html($template['description']); ?></p>

                            <div class="template-settings">
                                <span class="setting-tag"><?php echo esc_html(ucfirst((string) $template['settings']['layout'])); ?></span>
                                <span class="setting-tag"><?php echo esc_html(strtoupper((string) $template['settings']['compliance'])); ?></span>
                                <?php if ($template['settings']['double_opt_in']): ?>
                                    <span class="setting-tag">Double Opt-in</span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="template-actions">
                            <button type="button" class="button button-primary use-template"
                                    data-template="<?php echo esc_attr(json_encode($template['settings'])); ?>">
                                <?php _e('Use Template', 'dp-email-newsletter'); ?>
                            </button>
                            <button type="button" class="button copy-template-shortcode"
                                    data-shortcode="<?php echo esc_attr($this->helper->generate_shortcode($template['settings'])); ?>">
                                <?php _e('Copy Shortcode', 'dp-email-newsletter'); ?>
                            </button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php
    }

    /**
     * Render recent submissions
     */
    private function render_recent_submissions(): void
    {
        $submissions = $this->helper->get_recent_submissions(10);
        ?>
        <div class="recent-submissions-table">
            <?php if (empty($submissions)): ?>
                <p><?php _e('No recent form submissions found.', 'dp-email-newsletter'); ?></p>
            <?php else: ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th><?php _e('Subscriber', 'dp-email-newsletter'); ?></th>
                            <th><?php _e('Email', 'dp-email-newsletter'); ?></th>
                            <th><?php _e('Status', 'dp-email-newsletter'); ?></th>
                            <th><?php _e('Date', 'dp-email-newsletter'); ?></th>
                            <th><?php _e('Source', 'dp-email-newsletter'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($submissions as $submission): ?>
                            <tr>
                                <td>
                                    <?php
                                    $name = trim($submission->first_name . ' ' . $submission->last_name);
                            echo $name ?: __('Anonymous', 'dp-email-newsletter');
                            ?>
                                </td>
                                <td><?php echo esc_html($submission->email); ?></td>
                                <td>
                                    <span class="status-badge status-<?php echo esc_attr($submission->status); ?>">
                                        <?php echo esc_html(ucfirst($submission->status)); ?>
                                    </span>
                                </td>
                                <td><?php echo esc_html(mysql2date('M j, Y g:i a', $submission->created_at)); ?></td>
                                <td><?php echo esc_html($submission->ip_address); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Render top performing pages
     */
    private function render_top_performing_pages(): void
    {
        $pages = $this->helper->get_top_performing_pages();
        ?>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th><?php _e('Page/Post', 'dp-email-newsletter'); ?></th>
                    <th><?php _e('Submissions', 'dp-email-newsletter'); ?></th>
                    <th><?php _e('Views', 'dp-email-newsletter'); ?></th>
                    <th><?php _e('Conversion', 'dp-email-newsletter'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($pages as $page): ?>
                    <tr>
                        <td>
                            <a href="<?php echo esc_url($page['url']); ?>" target="_blank">
                                <?php echo esc_html($page['title']); ?>
                            </a>
                            <div class="row-actions">
                                <span class="type"><?php echo esc_html(ucfirst((string) $page['type'])); ?></span>
                            </div>
                        </td>
                        <td><?php echo dpemail_num($page['submissions']); ?></td>
                        <td><?php echo dpemail_num($page['views']); ?></td>
                        <td><?php echo dpemail_num($page['conversion_rate'], 1); ?>%</td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    /**
     * Render form configuration analysis
     */
    private function render_form_configuration_analysis(): void
    {
        $analysis = $this->helper->get_form_configuration_analysis();
        ?>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th><?php _e('Configuration', 'dp-email-newsletter'); ?></th>
                    <th><?php _e('Usage', 'dp-email-newsletter'); ?></th>
                    <th><?php _e('Avg. Conversion', 'dp-email-newsletter'); ?></th>
                    <th><?php _e('Recommendation', 'dp-email-newsletter'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($analysis as $config): ?>
                    <tr>
                        <td><strong><?php echo esc_html($config['configuration']); ?></strong></td>
                        <td><?php echo dpemail_num($config['usage_count']); ?> forms</td>
                        <td><?php echo dpemail_num($config['avg_conversion'], 1); ?>%</td>
                        <td><?php echo esc_html($config['recommendation']); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    /**
     * AJAX: Get form analytics
     */
    public function handle_get_analytics(): void
    {
        check_ajax_referer('emailit_signup_forms', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }
        $analytics_data = $this->helper->get_form_stats();

        wp_send_json_success($analytics_data);
    }

    /**
     * AJAX: Export form data
     */
    public function handle_export_data(): void
    {
        check_ajax_referer('emailit_signup_forms', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        // In a real implementation, this would generate and return export data
        wp_send_json_success(['message' => __('Export functionality coming soon', 'dp-email-newsletter')]);
    }

    /**
     * AJAX: Generate shortcode
     */
    public function handle_generate_shortcode(): void
    {
        check_ajax_referer('emailit_signup_forms', 'nonce');

        $settings = [];
        if (isset($_POST['settings']) && \is_array($_POST['settings'])) {
            $settings = map_deep(wp_unslash($_POST['settings']), 'sanitize_text_field');
        }
        $shortcode = $this->helper->generate_shortcode($settings);

        wp_send_json_success(['shortcode' => $shortcode]);
    }
}
