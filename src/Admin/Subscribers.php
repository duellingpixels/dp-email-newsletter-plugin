<?php

declare(strict_types=1);

namespace DpemailWP\Admin;

use DpemailWP\Subscriber\EngagementSettings;
use DpemailWP\Subscriber\Manager;
use DpemailWP\Utils\Logger;
use Exception;

class Subscribers
{
    /**
     * Allowed segment filter fields mapped to their actual column names.
     */
    private const SEGMENT_ALLOWED_FIELDS = [
        'email'            => 'email',
        'first_name'       => 'first_name',
        'last_name'        => 'last_name',
        'status'           => 'status',
        'source'           => 'source',
        'created_at'       => 'created_at',
        'updated_at'       => 'updated_at',
        'last_activity'    => 'last_activity',
        'opt_in_date'      => 'opt_in_date',
        'lifetime_value'   => 'lifetime_value',
        'total_orders'     => 'total_orders',
        'engagement_score' => 'engagement_score',
        'phone'            => 'phone',
    ];

    private const SEGMENT_ALLOWED_OPERATORS = [
        'equals', 'not_equals', 'greater_than', 'less_than', 'contains',
    ];

    private ?\DpemailWP\Subscriber\Manager $subscriber_manager;
    private ?\DpemailWP\Utils\Logger $logger;

    public function __construct()
    {
        try {
            $this->subscriber_manager = new Manager();
        } catch (Exception $e) {
            error_log('DpemailWP: Manager creation failed: ' . $e->getMessage());
            $this->subscriber_manager = null;
        }

        try {
            $this->logger = new Logger();
        } catch (Exception $e) {
            // If Logger fails, create a fallback logger
            error_log('DpemailWP: Logger creation failed: ' . $e->getMessage());
            $this->logger = null;
        }

        // AJAX handlers
        add_action('wp_ajax_dpemail_add_subscriber', $this->handle_add_subscriber(...));
        add_action('wp_ajax_dpemail_update_subscriber', $this->handle_update_subscriber(...));
        add_action('wp_ajax_dpemail_get_subscriber', $this->handle_get_subscriber(...));
        add_action('wp_ajax_dpemail_get_subscriber_details', $this->handle_get_subscriber_details(...));
        add_action('wp_ajax_dpemail_delete_subscriber', $this->handle_delete_subscriber(...));
        add_action('wp_ajax_dpemail_bulk_action_subscribers', $this->handle_bulk_action(...));
        add_action('wp_ajax_dpemail_add_tag', $this->handle_add_tag(...));
        add_action('wp_ajax_dpemail_edit_tag', $this->handle_edit_tag(...));
        add_action('wp_ajax_dpemail_delete_tag', $this->handle_remove_tag(...));
        add_action('wp_ajax_dpemail_remove_tag', $this->handle_remove_tag(...));
        add_action('wp_ajax_dpemail_create_segment', $this->handle_create_segment(...));
        add_action('wp_ajax_dpemail_get_segment', $this->handle_get_segment(...));
        add_action('wp_ajax_dpemail_update_segment', $this->handle_update_segment(...));
        add_action('wp_ajax_dpemail_delete_segment', $this->handle_delete_segment(...));
        add_action('wp_ajax_dpemail_get_segment_subscribers', $this->handle_get_segment_subscribers(...));
        add_action('wp_ajax_dpemail_recalculate_tag_counts', $this->handle_recalculate_tag_counts(...));
        add_action('wp_ajax_dpemail_verify_all_unverified', $this->handle_verify_all_unverified(...));

        // Cache invalidation hooks
        add_action('dpemail_subscriber_added', $this->invalidate_subscriber_caches(...));
        add_action('dpemail_subscriber_updated', $this->invalidate_subscriber_caches(...));
        add_action('dpemail_subscriber_deleted', $this->invalidate_subscriber_caches(...));
        add_action('dpemail_tag_updated', $this->invalidate_tag_caches(...));

        // Trigger tag count recalculation on admin init to fix existing data
        add_action('admin_init', $this->maybe_recalculate_tag_counts(...));
    }

    /**
     * Invalidate subscriber-related caches
     */
    public function invalidate_subscriber_caches(): void
    {
        wp_cache_delete('dpemail_subscribers_count', 'dpemail');
        wp_cache_delete('dpemail_all_tags_with_counts', 'dpemail');

        // Clear dashboard caches too
        $this->invalidate_dashboard_caches();
    }

    /**
     * Invalidate tag-related caches
     */
    public function invalidate_tag_caches(): void
    {
        wp_cache_delete('dpemail_all_tags_with_counts', 'dpemail');
    }

    /**
     * Invalidate dashboard caches
     */
    public function invalidate_dashboard_caches(): void
    {
        // Clear dashboard stats cache for current hour
        $cache_key = 'dpemail_dashboard_stats_' . date('Y-m-d-H');
        wp_cache_delete($cache_key, 'dpemail');

        // Clear recent activity cache
        $activity_cache_key = 'dpemail_dashboard_recent_activity_' . date('Y-m-d-H-i');
        wp_cache_delete($activity_cache_key, 'dpemail');
    }

    /**
     * Add subscribers menu
     */
    public function add_subscribers_menu(): void
    {
        add_submenu_page(
            'dp-email-newsletter',
            __('Subscribers', 'dp-email-newsletter'),
            __('Subscribers', 'dp-email-newsletter'),
            'manage_options',
            'dpemail-subscribers',
            $this->render_subscribers_page(...),
        );

        add_submenu_page(
            'dp-email-newsletter',
            __('Tags & Segments', 'dp-email-newsletter'),
            __('Tags & Segments', 'dp-email-newsletter'),
            'manage_options',
            'dpemail-tags-segments',
            $this->render_tags_segments_page(...),
        );
    }

    /**
     * Enqueue subscribers assets
     */
    public function enqueue_subscribers_assets($hook): void
    {
        if (!str_contains((string) $hook, 'dpemail-subscribers') &&
            !str_contains((string) $hook, 'dpemail-tags-segments')) {
            return;
        }

        wp_enqueue_script('jquery-ui-sortable');
        wp_enqueue_script('jquery-ui-datepicker');
        wp_enqueue_style('wp-jquery-ui-dialog');

        // Enqueue admin common framework CSS
        wp_enqueue_style(
            'dpemail-admin-common',
            plugin_dir_url(__FILE__) . '../../assets/css/admin-common.css',
            [],
            '1.0.0',
        );

        wp_enqueue_script(
            'dpemail-subscribers',
            plugin_dir_url(__FILE__) . '../../assets/js/subscribers.js',
            ['jquery', 'jquery-ui-sortable', 'jquery-ui-datepicker'],
            '1.0.1',
            true,
        );

        wp_enqueue_style(
            'dpemail-subscribers',
            plugin_dir_url(__FILE__) . '../../assets/css/subscribers.css',
            ['dpemail-admin-common'],
            '1.0.0',
        );

        $eng = EngagementSettings::get();
        wp_localize_script('dpemail-subscribers', 'dpemailSubscribers', [
            'ajaxUrl'           => admin_url('admin-ajax.php'),
            'nonce'             => wp_create_nonce('dpemail_subscribers'),
            'confirmDelete'     => __('Are you sure you want to delete this subscriber?', 'dp-email-newsletter'),
            'confirmBulkDelete' => __('Are you sure you want to delete the selected subscribers?', 'dp-email-newsletter'),
            'engagement'        => [
                'floor'      => $eng['bounds']['floor'],
                'cap'        => $eng['bounds']['cap'],
                'thresholds' => $eng['thresholds'],
            ],
        ]);
    }

    /**
     * Render subscribers management page
     */
    public function render_subscribers_page(): void
    {
        $search            = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $status_filter     = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : '';
        $tag_filter        = isset($_GET['tag']) ? sanitize_text_field(wp_unslash($_GET['tag'])) : '';
        $engagement_filter = isset($_GET['engagement']) ? sanitize_key(wp_unslash($_GET['engagement'])) : '';
        $current_page      = max(1, isset($_GET['paged']) ? \intval(wp_unslash($_GET['paged'])) : 1);
        $per_page          = 50;
        $query_params      = map_deep(wp_unslash($_GET), 'sanitize_text_field');

        $subscribers = $this->get_subscribers_list($search, $status_filter, $tag_filter, $current_page, $per_page, $engagement_filter);
        $this->get_subscribers_count();
        $filtered_count = $this->get_filtered_subscribers_count($search, $status_filter, $tag_filter, $engagement_filter);
        $total_pages = ceil($filtered_count / $per_page);
        $subscriber_stats = $this->get_subscriber_stats();

        // Batch-fetch tags for all visible subscribers in ONE query (was N+1 per row).
        $subscriber_ids = array_map(static fn ($s): int => (int) $s->id, $subscribers);
        $tags_by_subscriber = $this->subscriber_manager->get_tags_for_subscribers($subscriber_ids);

        ?>
        <div class="wrap dpemail-container">
            <div class="dpemail-page-header">
                <h1 class="dpemail-page-title">
                    <?php _e('Subscribers', 'dp-email-newsletter'); ?>
                    <a href="#" class="page-title-action" id="add-subscriber-btn">
                        <?php _e('Add New', 'dp-email-newsletter'); ?>
                    </a>
                </h1>
            </div>

            <!-- Stats Cards -->
            <div class="dpemail-grid dpemail-grid-3">
                <div class="dpemail-stat-card">
                    <div class="dpemail-stat-value"><?php echo dpemail_num((int) ($subscriber_stats['total'] ?? 0)); ?></div>
                    <div class="dpemail-stat-label"><?php _e('Total Subscribers', 'dp-email-newsletter'); ?></div>
                </div>
                <div class="dpemail-stat-card">
                    <div class="dpemail-stat-value"><?php echo dpemail_num((int) ($subscriber_stats['active'] ?? 0)); ?></div>
                    <div class="dpemail-stat-label"><?php _e('Active', 'dp-email-newsletter'); ?></div>
                </div>
                <div class="dpemail-stat-card">
                    <div class="dpemail-stat-value"><?php echo dpemail_num((int) ($subscriber_stats['pending'] ?? 0)); ?></div>
                    <div class="dpemail-stat-label"><?php _e('Pending', 'dp-email-newsletter'); ?></div>
                </div>
                <div class="dpemail-stat-card">
                    <div class="dpemail-stat-value"><?php echo dpemail_num((int) ($subscriber_stats['lead'] ?? 0)); ?></div>
                    <div class="dpemail-stat-label"><?php _e('Lead', 'dp-email-newsletter'); ?></div>
                </div>
                <div class="dpemail-stat-card">
                    <div class="dpemail-stat-value"><?php echo dpemail_num((int) ($subscriber_stats['unsubscribed'] ?? 0)); ?></div>
                    <div class="dpemail-stat-label"><?php _e('Unsubscribed', 'dp-email-newsletter'); ?></div>
                </div>
                <div class="dpemail-stat-card">
                    <div class="dpemail-stat-value"><?php echo dpemail_num((int) ($subscriber_stats['bounced'] ?? 0)); ?></div>
                    <div class="dpemail-stat-label"><?php _e('Bounced', 'dp-email-newsletter'); ?></div>
                </div>
            </div>

            <!-- Filters and Search -->
            <div class="dpemail-filters">
                <form method="get" action="">
                    <?php foreach ($query_params as $key => $value): ?>
                        <?php if ($key !== 's' && $key !== 'status' && $key !== 'tag' && $key !== 'engagement'): ?>
                            <input type="hidden" name="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($value); ?>">
                        <?php endif; ?>
                    <?php endforeach; ?>

                    <div class="dpemail-filter-group">
                        <input type="search" name="s" value="<?php echo esc_attr($search); ?>"
                               placeholder="<?php _e('Search subscribers...', 'dp-email-newsletter'); ?>">

                        <select name="status">
                            <option value=""><?php _e('All Statuses', 'dp-email-newsletter'); ?></option>
                            <option value="active" <?php selected($status_filter, 'active'); ?>><?php _e('Active', 'dp-email-newsletter'); ?></option>
                            <option value="pending" <?php selected($status_filter, 'pending'); ?>><?php _e('Pending', 'dp-email-newsletter'); ?></option>
                            <option value="lead" <?php selected($status_filter, 'lead'); ?>><?php _e('Lead', 'dp-email-newsletter'); ?></option>
                            <option value="inactive" <?php selected($status_filter, 'inactive'); ?>><?php _e('Inactive', 'dp-email-newsletter'); ?></option>
                            <option value="unsubscribed" <?php selected($status_filter, 'unsubscribed'); ?>><?php _e('Unsubscribed', 'dp-email-newsletter'); ?></option>
                            <option value="bounced" <?php selected($status_filter, 'bounced'); ?>><?php _e('Bounced', 'dp-email-newsletter'); ?></option>
                        </select>

                        <select name="engagement">
                            <option value=""><?php _e('All Engagement', 'dp-email-newsletter'); ?></option>
                            <option value="highly-engaged" <?php selected($engagement_filter, 'highly-engaged'); ?>><?php _e('Highly Engaged (80+)', 'dp-email-newsletter'); ?></option>
                            <option value="moderately-engaged" <?php selected($engagement_filter, 'moderately-engaged'); ?>><?php _e('Moderately Engaged (50–79)', 'dp-email-newsletter'); ?></option>
                            <option value="low-engagement" <?php selected($engagement_filter, 'low-engagement'); ?>><?php _e('Low Engagement (20–49)', 'dp-email-newsletter'); ?></option>
                            <option value="inactive" <?php selected($engagement_filter, 'inactive'); ?>><?php _e('Inactive (< 20)', 'dp-email-newsletter'); ?></option>
                        </select>

                        <select name="tag">
                            <option value=""><?php _e('All Tags', 'dp-email-newsletter'); ?></option>
                            <?php foreach ($this->get_all_tags() as $tag): ?>
                                <option value="<?php echo esc_attr($tag->id); ?>" <?php selected($tag_filter, $tag->id); ?>>
                                    <?php echo esc_html($tag->name); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <input type="submit" class="button" value="<?php _e('Filter', 'dp-email-newsletter'); ?>">
                    </div>
                </form>
            </div>

            <!-- Bulk Actions -->
            <div class="dpemail-button-group">
                <select id="bulk-action-selector">
                    <option value=""><?php _e('Bulk Actions', 'dp-email-newsletter'); ?></option>
                    <option value="delete"><?php _e('Delete', 'dp-email-newsletter'); ?></option>
                    <option value="activate"><?php _e('Activate', 'dp-email-newsletter'); ?></option>
                    <option value="deactivate"><?php _e('Deactivate', 'dp-email-newsletter'); ?></option>
                    <option value="add-tag"><?php _e('Add Tag', 'dp-email-newsletter'); ?></option>
                    <option value="remove-tag"><?php _e('Remove Tag', 'dp-email-newsletter'); ?></option>
                </select>

                <!-- Tag selector for tag-related actions -->
                <select id="bulk-tag-selector" style="display: none; margin-left: 10px;">
                    <option value=""><?php _e('Select Tag', 'dp-email-newsletter'); ?></option>
                    <?php foreach ($this->get_all_tags() as $tag): ?>
                        <option value="<?php echo esc_attr($tag->id); ?>">
                            <?php echo esc_html($tag->name); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <button id="apply-bulk-action" class="button"><?php _e('Apply', 'dp-email-newsletter'); ?></button>

                <?php
                // Count unverified subscribers
                global $wpdb;
        $verifications_table = \DpemailWP\Database\TableResolver::get('email_verifications');
        $subscribers_table_name = \DpemailWP\Database\TableResolver::get('subscribers');
        $unverified_count = $wpdb->get_var(
            "SELECT COUNT(*) FROM $subscribers_table_name s
                     LEFT JOIN $verifications_table v ON v.email = s.email
                     WHERE v.email IS NULL AND s.status = 'active'",
        );
        ?>
                <button id="verify-all-unverified" class="button" style="margin-left: 15px;" title="<?php esc_attr_e('Verify all subscriber emails that have not been checked yet via Zeruh', 'dp-email-newsletter'); ?>">
                    <span class="dashicons dashicons-yes-alt" style="margin-right: 3px; vertical-align: middle;"></span>
                    <?php printf(__('Verify All Unverified (%s)', 'dp-email-newsletter'), dpemail_num($unverified_count)); ?>
                </button>
                <span id="verify-progress" style="display: none; margin-left: 10px; line-height: 30px;"></span>
            </div>

            <!-- Subscribers Table -->
            <div class="dpemail-table-container">
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <td class="manage-column column-cb check-column">
                                <input type="checkbox" id="select-all-subscribers">
                                <label for="select-all-subscribers" class="screen-reader-text">
                                    <?php _e('Select all subscribers', 'dp-email-newsletter'); ?>
                                </label>
                            </td>
                            <th class="manage-column"><?php _e('Email', 'dp-email-newsletter'); ?></th>
                            <th class="manage-column"><?php _e('Name', 'dp-email-newsletter'); ?></th>
                            <th class="manage-column"><?php _e('Status', 'dp-email-newsletter'); ?></th>
                            <th class="manage-column"><?php _e('Verification', 'dp-email-newsletter'); ?></th>
                            <th class="manage-column"><?php _e('Source', 'dp-email-newsletter'); ?></th>
                            <th class="manage-column"><?php _e('Tags', 'dp-email-newsletter'); ?></th>
                            <th class="manage-column"><?php _e('Engagement', 'dp-email-newsletter'); ?></th>
                            <th class="manage-column"><?php _e('Subscribed', 'dp-email-newsletter'); ?></th>
                            <th class="manage-column"><?php _e('Actions', 'dp-email-newsletter'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($subscribers)): ?>
                            <tr>
                                <td colspan="10" class="no-items">
                                    <?php _e('No subscribers found.', 'dp-email-newsletter'); ?>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($subscribers as $subscriber): ?>
                                <tr data-subscriber-id="<?php echo esc_attr($subscriber->id); ?>">
                                    <th class="check-column">
                                        <input type="checkbox"
                                               id="subscriber-<?php echo esc_attr($subscriber->id); ?>"
                                               name="subscriber[]"
                                               value="<?php echo esc_attr($subscriber->id); ?>">
                                        <label for="subscriber-<?php echo esc_attr($subscriber->id); ?>" class="screen-reader-text">
                                            <?php printf(__('Select subscriber %s', 'dp-email-newsletter'), esc_html($subscriber->email)); ?>
                                        </label>
                                    </th>
                                    <td class="email-column">
                                        <strong><?php echo esc_html($subscriber->email); ?></strong>
                                        <div class="row-actions">
                                            <span class="edit">
                                                <a href="#" class="edit-subscriber" data-id="<?php echo esc_attr($subscriber->id); ?>">
                                                    <?php _e('Edit', 'dp-email-newsletter'); ?>
                                                </a> |
                                            </span>
                                            <span class="view">
                                                <a href="#" class="view-subscriber" data-id="<?php echo esc_attr($subscriber->id); ?>">
                                                    <?php _e('View Details', 'dp-email-newsletter'); ?>
                                                </a> |
                                            </span>
                                            <span class="delete">
                                                <a href="#" class="delete-subscriber" data-id="<?php echo esc_attr($subscriber->id); ?>">
                                                    <?php _e('Delete', 'dp-email-newsletter'); ?>
                                                </a>
                                            </span>
                                        </div>
                                    </td>
                                    <td>
                                        <?php
                                $full_name = trim($subscriber->first_name . ' ' . $subscriber->last_name);
                                echo esc_html($full_name ?: '—');
                                ?>
                                    </td>
                                    <td>
                                        <span class="dpemail-status-badge dpemail-status-<?php echo esc_attr($subscriber->status); ?>">
                                            <?php echo esc_html(ucfirst($subscriber->status)); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if (!empty($subscriber->verification_status)): ?>
                                            <?php
                                    $verification_class = '';
                                            $verification_label = '';
                                            $verification_icon = '';

                                            switch ($subscriber->verification_status) {
                                                case 'deliverable':
                                                    $verification_class = 'dpemail-verification-deliverable';
                                                    $verification_label = __('Verified', 'dp-email-newsletter');
                                                    $verification_icon = '✓';
                                                    break;
                                                case 'risky':
                                                    $verification_class = 'dpemail-verification-risky';
                                                    $verification_label = __('Risky', 'dp-email-newsletter');
                                                    $verification_icon = '⚠';
                                                    break;
                                                case 'undeliverable':
                                                    $verification_class = 'dpemail-verification-undeliverable';
                                                    $verification_label = __('Invalid', 'dp-email-newsletter');
                                                    $verification_icon = '✗';
                                                    break;
                                                default:
                                                    $verification_class = 'dpemail-verification-unknown';
                                                    $verification_label = __('Unknown', 'dp-email-newsletter');
                                                    $verification_icon = '?';
                                            }

                                            $tooltip_parts = [];
                                            if ($subscriber->is_disposable) {
                                                $tooltip_parts[] = __('Disposable email', 'dp-email-newsletter');
                                            }
                                            if ($subscriber->is_role_account) {
                                                $tooltip_parts[] = __('Role account', 'dp-email-newsletter');
                                            }
                                            if (!empty($subscriber->risk_score)) {
                                                $tooltip_parts[] = \sprintf(__('Risk: %d%%', 'dp-email-newsletter'), $subscriber->risk_score);
                                            }
                                            if (!empty($subscriber->last_verified_at)) {
                                                $tooltip_parts[] = \sprintf(
                                                    __('Verified: %s', 'dp-email-newsletter'),
                                                    human_time_diff(strtotime($subscriber->last_verified_at)) . ' ago',
                                                );
                                            }

                                            $tooltip = $tooltip_parts === [] ? $verification_label : implode(' | ', $tooltip_parts);
                                            ?>
                                            <span class="dpemail-verification-badge <?php echo esc_attr($verification_class); ?>"
                                                  title="<?php echo esc_attr($tooltip); ?>">
                                                <span class="verification-icon"><?php echo $verification_icon; ?></span>
                                                <span class="verification-label"><?php echo esc_html($verification_label); ?></span>
                                            </span>
                                        <?php else: ?>
                                            <span class="dpemail-verification-badge dpemail-verification-not-checked"
                                                  title="<?php esc_attr_e('Not verified', 'dp-email-newsletter'); ?>">
                                                —
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo esc_html(ucfirst(str_replace('_', ' ', $subscriber->source))); ?></td>
                                    <td>
                                        <?php
                                        $tags = $tags_by_subscriber[(int) $subscriber->id] ?? [];
                                if ($tags):
                                    ?>
                                            <div class="subscriber-tags">
                                                <?php foreach ($tags as $tag): ?>
                                                    <span class="tag-badge"><?php echo esc_html($tag->name); ?></span>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php else: ?>
                                            —
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php
                                        $score      = \intval($subscriber->engagement_score);
                                        $eng_floor  = EngagementSettings::floor();
                                        $eng_cap    = EngagementSettings::cap();
                                        $t_high     = EngagementSettings::threshold('high');
                                        $t_medium   = EngagementSettings::threshold('medium');
                                        $t_low      = EngagementSettings::threshold('low');
                                        $range      = $eng_cap - $eng_floor;
                                        $pct        = $range > 0 ? round(($score - $eng_floor) / $range * 100, 1) : 0;
                                        $pct        = max(0, min(100, $pct));
                                        if ($score >= $t_high)        $tier = 'high';
                                        elseif ($score >= $t_medium)  $tier = 'medium';
                                        elseif ($score >= $t_low)     $tier = 'low';
                                        elseif ($score >= 0)          $tier = 'poor';
                                        else                          $tier = 'negative';
                                        ?>
                                        <div class="engagement-score">
                                            <span class="score engagement-tier-<?php echo $tier; ?>"><?php echo $score; ?></span>
                                            <div class="engagement-bar">
                                                <div class="engagement-fill engagement-tier-<?php echo $tier; ?>" style="width: <?php echo $pct; ?>%"></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <?php
                                    if ($subscriber->opt_in_date) {
                                        echo esc_html(wp_date(get_option('date_format'), strtotime($subscriber->opt_in_date)));
                                    } else {
                                        echo '—';
                                    }
                                ?>
                                    </td>
                                    <td>
                                        <div class="action-buttons">
                                            <button class="button button-small edit-subscriber" data-id="<?php echo esc_attr($subscriber->id); ?>">
                                                <?php _e('Edit', 'dp-email-newsletter'); ?>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Pagination -->
            <?php if ($total_pages > 1): ?>
                <div class="dpemail-pagination">
                    <div class="dpemail-pagination-info">
                        <?php
                        $start = (($current_page - 1) * $per_page) + 1;
                $end = min($current_page * $per_page, $filtered_count);
                printf(
                    __('Showing %s-%s of %s subscribers', 'dp-email-newsletter'),
                    dpemail_num($start),
                    dpemail_num($end),
                    dpemail_num($filtered_count),
                );
                ?>
                    </div>
                    <div class="dpemail-pagination-links">
                        <?php
                // Build base URL with existing parameters
                $base_url = add_query_arg(array_filter([
                    'page'       => 'dpemail-subscribers',
                    's'          => $search,
                    'status'     => $status_filter,
                    'tag'        => $tag_filter,
                    'engagement' => $engagement_filter,
                ]), admin_url('admin.php'));

                // Previous button
                if ($current_page > 1):
                    $prev_url = add_query_arg('paged', $current_page - 1, $base_url);
                    ?>
                            <a href="<?php echo esc_url($prev_url); ?>" class="dpemail-pagination-link">
                                &laquo; <?php _e('Previous', 'dp-email-newsletter'); ?>
                            </a>
                        <?php else: ?>
                            <span class="dpemail-pagination-link disabled">
                                &laquo; <?php _e('Previous', 'dp-email-newsletter'); ?>
                            </span>
                        <?php endif; ?>

                        <?php
                        // Page numbers
                        $range = 2; // Show 2 pages on each side of current page
        $start_page = max(1, $current_page - $range);
        $end_page = min($total_pages, $current_page + $range);

        // First page
        if ($start_page > 1):
            $page_url = add_query_arg('paged', 1, $base_url);
            ?>
                            <a href="<?php echo esc_url($page_url); ?>" class="dpemail-pagination-link">1</a>
                            <?php if ($start_page > 2): ?>
                                <span class="dpemail-pagination-ellipsis">...</span>
                            <?php endif; ?>
                        <?php endif; ?>

                        <?php for ($i = $start_page; $i <= $end_page; $i++): ?>
                            <?php if ($i == $current_page): ?>
                                <span class="dpemail-pagination-link active"><?php echo $i; ?></span>
                            <?php else: ?>
                                <?php $page_url = add_query_arg('paged', $i, $base_url); ?>
                                <a href="<?php echo esc_url($page_url); ?>" class="dpemail-pagination-link"><?php echo $i; ?></a>
                            <?php endif; ?>
                        <?php endfor; ?>

                        <?php
                        // Last page
                        if ($end_page < $total_pages):
                            if ($end_page < $total_pages - 1):
                                ?>
                                <span class="dpemail-pagination-ellipsis">...</span>
                            <?php endif; ?>
                            <?php $page_url = add_query_arg('paged', $total_pages, $base_url); ?>
                            <a href="<?php echo esc_url($page_url); ?>" class="dpemail-pagination-link"><?php echo $total_pages; ?></a>
                        <?php endif; ?>

                        <!-- Next button -->
                        <?php if ($current_page < $total_pages): ?>
                            <?php $next_url = add_query_arg('paged', $current_page + 1, $base_url); ?>
                            <a href="<?php echo esc_url($next_url); ?>" class="dpemail-pagination-link">
                                <?php _e('Next', 'dp-email-newsletter'); ?> &raquo;
                            </a>
                        <?php else: ?>
                            <span class="dpemail-pagination-link disabled">
                                <?php _e('Next', 'dp-email-newsletter'); ?> &raquo;
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- Add/Edit Subscriber Modal -->
        <div id="subscriber-modal" class="dpemail-modal" style="display: none;">
            <div class="dpemail-modal-content">
                <div class="dpemail-modal-header">
                    <h2 id="subscriber-modal-title" class="dpemail-modal-title"><?php _e('Add Subscriber', 'dp-email-newsletter'); ?></h2>
                    <button class="dpemail-modal-close">&times;</button>
                </div>
                <div class="dpemail-modal-body">
                    <form id="subscriber-form">
                        <input type="hidden" id="subscriber-id" name="subscriber_id">

                        <div class="dpemail-form-group">
                            <label for="subscriber-email"><?php _e('Email Address', 'dp-email-newsletter'); ?> *</label>
                            <input type="email" id="subscriber-email" name="email" required autocomplete="email">
                        </div>

                        <div class="dpemail-form-row">
                            <div class="dpemail-form-group">
                                <label for="subscriber-first-name"><?php _e('First Name', 'dp-email-newsletter'); ?></label>
                                <input type="text" id="subscriber-first-name" name="first_name" autocomplete="given-name">
                            </div>
                            <div class="dpemail-form-group">
                                <label for="subscriber-last-name"><?php _e('Last Name', 'dp-email-newsletter'); ?></label>
                                <input type="text" id="subscriber-last-name" name="last_name" autocomplete="family-name">
                            </div>
                        </div>

                        <div class="dpemail-form-group">
                            <label for="subscriber-status"><?php _e('Status', 'dp-email-newsletter'); ?></label>
                            <select id="subscriber-status" name="status" autocomplete="off">
                                <option value="active"><?php _e('Active', 'dp-email-newsletter'); ?></option>
                                <option value="pending"><?php _e('Pending', 'dp-email-newsletter'); ?></option>
                                <option value="lead"><?php _e('Lead', 'dp-email-newsletter'); ?></option>
                                <option value="inactive"><?php _e('Inactive', 'dp-email-newsletter'); ?></option>
                                <option value="unsubscribed"><?php _e('Unsubscribed', 'dp-email-newsletter'); ?></option>
                                <option value="bounced"><?php _e('Bounced', 'dp-email-newsletter'); ?></option>
                            </select>
                        </div>

                        <div class="dpemail-form-group">
                            <fieldset>
                                <legend><?php _e('Tags', 'dp-email-newsletter'); ?></legend>
                                <div class="tags-selector">
                                    <?php foreach ($this->get_all_tags() as $tag): ?>
                                        <label class="tag-checkbox">
                                            <input type="checkbox"
                                                   id="tag-<?php echo esc_attr($tag->id); ?>"
                                                   name="tags[]"
                                                   value="<?php echo esc_attr($tag->id); ?>">
                                            <span class="tag-name"><?php echo esc_html($tag->name); ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </fieldset>
                        </div>

                        <div class="dpemail-button-group dpemail-button-group-end">
                            <button type="submit" class="button button-primary">
                                <?php _e('Save Subscriber', 'dp-email-newsletter'); ?>
                            </button>
                            <button type="button" class="button dpemail-modal-close">
                                <?php _e('Cancel', 'dp-email-newsletter'); ?>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- Subscriber Detail Modal -->
        <div id="subscriber-detail-modal" class="dpemail-modal dpemail-modal-large" style="display: none;">
            <div class="dpemail-modal-content">
                <div class="dpemail-modal-header">
                    <h2 class="dpemail-modal-title"><?php _e('Subscriber Details', 'dp-email-newsletter'); ?></h2>
                    <button class="dpemail-modal-close">&times;</button>
                </div>
                <div class="dpemail-modal-body">
                    <div id="subscriber-detail-content" class="subscriber-detail-view">
                        <div class="loading-spinner"><?php _e('Loading...', 'dp-email-newsletter'); ?></div>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render tags and segments page
     */
    public function render_tags_segments_page(): void
    {
        $current_tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'tags';
        $tags = $this->get_all_tags();
        $segments = $this->get_all_segments();

        ?>
        <div class="wrap dpemail-container">
            <div class="dpemail-page-header">
                <h1 class="dpemail-page-title"><?php _e('Tags & Segments', 'dp-email-newsletter'); ?></h1>
            </div>

            <nav class="nav-tab-wrapper">
                <a href="?page=dpemail-tags-segments&tab=tags"
                   class="nav-tab <?php echo $current_tab === 'tags' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('Tags', 'dp-email-newsletter'); ?>
                </a>
                <a href="?page=dpemail-tags-segments&tab=segments"
                   class="nav-tab <?php echo $current_tab === 'segments' ? 'nav-tab-active' : ''; ?>">
                    <?php _e('Segments', 'dp-email-newsletter'); ?>
                </a>
            </nav>

            <div class="tab-content">
                <?php if ($current_tab === 'tags'): ?>
                    <?php $this->render_tags_tab($tags); ?>
                <?php else: ?>
                    <?php $this->render_segments_tab($segments); ?>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /**
     * Render tags tab
     */
    private function render_tags_tab($tags): void
    {
        ?>
        <div class="tags-management">
            <div class="dpemail-card">
                <div class="dpemail-card-header">
                    <h3 class="dpemail-card-title"><?php _e('Add New Tag', 'dp-email-newsletter'); ?></h3>
                </div>
                <div class="dpemail-card-body">
                    <form id="add-tag-form">
                        <div class="dpemail-button-group">
                            <input type="text" name="tag_name" placeholder="<?php _e('Tag Name', 'dp-email-newsletter'); ?>" required>
                            <input type="color" name="tag_color" value="#0073aa">
                            <button type="submit" class="button button-primary"><?php _e('Add Tag', 'dp-email-newsletter'); ?></button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="dpemail-card">
                <div class="dpemail-card-header">
                    <h3 class="dpemail-card-title"><?php _e('Existing Tags', 'dp-email-newsletter'); ?></h3>
                </div>
                <div class="dpemail-card-body">
                    <div class="dpemail-grid dpemail-grid-auto">
                        <?php foreach ($tags as $tag): ?>
                            <div class="tag-item" data-tag-id="<?php echo esc_attr($tag->id); ?>">
                                <div class="tag-info">
                                    <span class="tag-color" style="background-color: <?php echo esc_attr($tag->color ?? '#0073aa'); ?>"></span>
                                    <span class="tag-name"><?php echo esc_html($tag->name); ?></span>
                                    <span class="tag-count"><?php echo \intval($tag->subscriber_count ?? 0); ?> subscribers</span>
                                </div>
                                <div class="dpemail-button-group">
                                    <button type="button" class="button button-small edit-tag"><?php _e('Edit', 'dp-email-newsletter'); ?></button>
                                    <button type="button" class="button button-small delete-tag"><?php _e('Delete', 'dp-email-newsletter'); ?></button>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render segments tab
     */
    private function render_segments_tab($segments): void
    {
        ?>
        <div class="segments-management">
            <div class="dpemail-card">
                <div class="dpemail-card-header">
                    <h3 class="dpemail-card-title"><?php _e('Create New Segment', 'dp-email-newsletter'); ?></h3>
                </div>
                <div class="dpemail-card-body">
                    <p><?php _e('Create targeted subscriber segments based on behavior, engagement, and other criteria.', 'dp-email-newsletter'); ?></p>
                    <div class="dpemail-button-group">
                        <button class="button button-primary" id="create-segment-btn"><?php _e('Create Segment', 'dp-email-newsletter'); ?></button>
                    </div>
                </div>
            </div>

            <div class="dpemail-card">
                <div class="dpemail-card-header">
                    <h3 class="dpemail-card-title"><?php _e('Existing Segments', 'dp-email-newsletter'); ?></h3>
                </div>
                <div class="dpemail-card-body">
                    <?php if (empty($segments)): ?>
                        <p class="dpemail-text-muted"><?php _e('No segments created yet.', 'dp-email-newsletter'); ?></p>
                    <?php else: ?>
                        <div class="dpemail-grid dpemail-grid-auto">
                            <?php foreach ($segments as $segment): ?>
                                <div class="dpemail-card">
                                    <div class="dpemail-card-body">
                                        <h4><?php echo esc_html($segment->name); ?></h4>
                                        <p><?php echo esc_html($segment->description); ?></p>
                                        <div class="segment-stats dpemail-text-muted dpemail-text-sm">
                                            <div><?php echo \intval($segment->subscriber_count); ?> subscribers</div>
                                            <div>Last updated: <?php echo esc_html(human_time_diff(strtotime($segment->updated_at))); ?> ago</div>
                                        </div>
                                    </div>
                                    <div class="dpemail-card-footer">
                                        <div class="dpemail-button-group">
                                            <button class="button button-small edit-segment" data-segment-id="<?php echo esc_attr($segment->id); ?>"><?php _e('Edit', 'dp-email-newsletter'); ?></button>
                                            <button class="button button-small view-segment-subscribers" data-segment-id="<?php echo esc_attr($segment->id); ?>"><?php _e('View Subscribers', 'dp-email-newsletter'); ?></button>
                                            <button class="button button-small delete-segment" data-segment-id="<?php echo esc_attr($segment->id); ?>"><?php _e('Delete', 'dp-email-newsletter'); ?></button>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Get subscribers list with filters
     */
    private function get_subscribers_list($search = '', $status_filter = '', $tag_filter = '', $page = 1, int $per_page = 50, string $engagement_filter = '')
    {
        global $wpdb;

        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');
        $events_table = \DpemailWP\Database\TableResolver::get('events');
        $verifications_table = \DpemailWP\Database\TableResolver::get('email_verifications');
        $where_conditions = ['1=1'];
        $where_values = [];

        if (!empty($search)) {
            $where_conditions[] = '(s.email LIKE %s OR s.first_name LIKE %s OR s.last_name LIKE %s)';
            $search_term = '%' . $wpdb->esc_like($search) . '%';
            $where_values[] = $search_term;
            $where_values[] = $search_term;
            $where_values[] = $search_term;
        }

        if (!empty($status_filter)) {
            $where_conditions[] = 's.status = %s';
            $where_values[] = $status_filter;
        }

        if (!empty($tag_filter)) {
            $where_conditions[] = 's.id IN (
                SELECT subscriber_id FROM ' . \DpemailWP\Database\TableResolver::get('subscriber_tags') . '
                WHERE tag_id = %d
            )';
            $where_values[] = \intval($tag_filter);
        }

        if ($engagement_filter !== '') {
            $t_high   = EngagementSettings::threshold('high');
            $t_medium = EngagementSettings::threshold('medium');
            $t_low    = EngagementSettings::threshold('low');

            $where_conditions[] = "s.status = 'active'";
            switch ($engagement_filter) {
                case 'highly-engaged':
                    $where_conditions[] = "s.engagement_score >= {$t_high}";
                    break;
                case 'moderately-engaged':
                    $where_conditions[] = "s.engagement_score >= {$t_medium} AND s.engagement_score < {$t_high}";
                    break;
                case 'low-engagement':
                    $where_conditions[] = "s.engagement_score >= {$t_low} AND s.engagement_score < {$t_medium}";
                    break;
                case 'inactive':
                    $where_conditions[] = "s.engagement_score < {$t_low}";
                    break;
            }
        }

        $where_clause = implode(' AND ', $where_conditions);

        // Calculate offset for pagination
        $offset = ($page - 1) * $per_page;

        $w_open   = EngagementSettings::weight('human_open');
        $w_click  = EngagementSettings::weight('human_click');
        $w_bounce = EngagementSettings::weight('bounce');
        $score_floor = EngagementSettings::floor();
        $score_cap   = EngagementSettings::cap();

        $query = "
            SELECT
                s.*,
                GREATEST({$score_floor}, LEAST({$score_cap},
                    COALESCE((e.human_opens * {$w_open}) + (e.human_clicks * {$w_click}) + (e.bounces * {$w_bounce}), 0)
                )) AS engagement_score,
                e.last_event_at,
                v.verification_status,
                v.is_valid,
                v.is_disposable,
                v.is_role_account,
                v.smtp_valid,
                v.risk_score,
                v.last_verified_at
            FROM $subscribers_table s
            LEFT JOIN (
                SELECT
                    recipient AS email,
                    SUM(CASE WHEN event_type = 'opened'  AND is_bot = 0 THEN 1 ELSE 0 END) AS human_opens,
                    SUM(CASE WHEN event_type = 'clicked' AND is_bot = 0 THEN 1 ELSE 0 END) AS human_clicks,
                    SUM(CASE WHEN event_type = 'bounced'              THEN 1 ELSE 0 END) AS bounces,
                    MAX(created_at) AS last_event_at
                FROM $events_table
                GROUP BY recipient
            ) e ON e.email = s.email
            LEFT JOIN $verifications_table v ON v.email = s.email
            WHERE $where_clause
            ORDER BY s.created_at DESC
            LIMIT %d OFFSET %d
        ";

        // Add pagination parameters to query
        $where_values[] = $per_page;
        $where_values[] = $offset;

        $query = $wpdb->prepare($query, $where_values);

        $rows = $wpdb->get_results($query);

        // Ensure engagement_score is always numeric
        foreach ($rows as $row) {
            if (!isset($row->engagement_score) || $row->engagement_score === null) {
                $row->engagement_score = 0;
            }
        }

        return $rows;
    }

    /**
     * Get filtered subscriber count
     */
    private function get_filtered_subscribers_count($search = '', $status_filter = '', $tag_filter = '', string $engagement_filter = ''): int
    {
        global $wpdb;

        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');
        $where_conditions = ['1=1'];
        $where_values = [];

        if (!empty($search)) {
            $where_conditions[] = '(email LIKE %s OR first_name LIKE %s OR last_name LIKE %s)';
            $search_term = '%' . $wpdb->esc_like($search) . '%';
            $where_values[] = $search_term;
            $where_values[] = $search_term;
            $where_values[] = $search_term;
        }

        if (!empty($status_filter)) {
            $where_conditions[] = 'status = %s';
            $where_values[] = $status_filter;
        }

        if (!empty($tag_filter)) {
            $where_conditions[] = 'id IN (
                SELECT subscriber_id FROM ' . \DpemailWP\Database\TableResolver::get('subscriber_tags') . '
                WHERE tag_id = %d
            )';
            $where_values[] = \intval($tag_filter);
        }

        if ($engagement_filter !== '') {
            $where_conditions[] = "status = 'active'";
            switch ($engagement_filter) {
                case 'highly-engaged':
                    $where_conditions[] = 'engagement_score >= 80';
                    break;
                case 'moderately-engaged':
                    $where_conditions[] = 'engagement_score >= 50 AND engagement_score < 80';
                    break;
                case 'low-engagement':
                    $where_conditions[] = 'engagement_score >= 20 AND engagement_score < 50';
                    break;
                case 'inactive':
                    $where_conditions[] = 'engagement_score < 20';
                    break;
            }
        }

        $where_clause = implode(' AND ', $where_conditions);
        $query = "SELECT COUNT(*) FROM $subscribers_table WHERE $where_clause";

        if ($where_values !== []) {
            $query = $wpdb->prepare($query, $where_values);
        }

        return (int) $wpdb->get_var($query);
    }

    /**
     * Get subscriber statistics
     */
    private function get_subscriber_stats()
    {
        global $wpdb;

        $table_name = \DpemailWP\Database\TableResolver::get('subscribers');

        $stats = $wpdb->get_row(
            "SELECT
                COUNT(*) as total,
                SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status = 'lead' THEN 1 ELSE 0 END) as lead,
                SUM(CASE WHEN status = 'inactive' THEN 1 ELSE 0 END) as inactive,
                SUM(CASE WHEN status = 'unsubscribed' THEN 1 ELSE 0 END) as unsubscribed,
                SUM(CASE WHEN status = 'bounced' THEN 1 ELSE 0 END) as bounced
            FROM $table_name",
            ARRAY_A,
        );

        return $stats ?: [
            'total' => 0,
            'active' => 0,
            'pending' => 0,
            'lead' => 0,
            'inactive' => 0,
            'unsubscribed' => 0,
            'bounced' => 0,
        ];
    }

    /**
     * Get subscribers count (cached)
     */
    private function get_subscribers_count()
    {
        $cache_key = 'dpemail_subscribers_count';
        $count = wp_cache_get($cache_key, 'dpemail');

        if (false === $count) {
            global $wpdb;
            $table_name = \DpemailWP\Database\TableResolver::get('subscribers');
            $count = $wpdb->get_var("SELECT COUNT(*) FROM $table_name");

            // Cache for 30 minutes
            wp_cache_set($cache_key, $count, 'dpemail', 1800);
        }

        return $count;
    }

    /**
     * Get all tags (cached)
     */
    private function get_all_tags()
    {
        $cache_key = 'dpemail_all_tags_with_counts';
        $tags = wp_cache_get($cache_key, 'dpemail');

        if (false === $tags) {
            global $wpdb;
            $tags_table = \DpemailWP\Database\TableResolver::get('tags');
            $subscriber_tags_table = \DpemailWP\Database\TableResolver::get('subscriber_tags');

            $tags = $wpdb->get_results(
                "SELECT t.*,
                    COUNT(st.subscriber_id) as subscriber_count
                FROM $tags_table t
                LEFT JOIN $subscriber_tags_table st ON t.id = st.tag_id
                GROUP BY t.id
                ORDER BY t.name",
            );

            // Cache for 15 minutes
            wp_cache_set($cache_key, $tags, 'dpemail', 900);
        }

        return $tags;
    }

    /**
     * Get all segments
     */
    private function get_all_segments()
    {
        global $wpdb;

        $segments_table = \DpemailWP\Database\TableResolver::get('segments');

        if ($wpdb->get_var("SHOW TABLES LIKE '$segments_table'") !== $segments_table) {
            return [];
        }

        return $wpdb->get_results(
            "SELECT * FROM $segments_table ORDER BY name",
        );
    }

    /**
     * AJAX handler for adding subscriber
     */
    public function handle_add_subscriber(): void
    {
        check_ajax_referer('dpemail_subscribers', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        $first_name = sanitize_text_field(wp_unslash($_POST['first_name'] ?? ''));
        $last_name = sanitize_text_field(wp_unslash($_POST['last_name'] ?? ''));
        $status = sanitize_text_field(wp_unslash($_POST['status'] ?? 'active'));
        $tags = array_map('intval', $_POST['tags'] ?? []);

        if (!is_email($email)) {
            wp_send_json_error(__('Invalid email address', 'dp-email-newsletter'));
        }

        $subscriber_id = $this->subscriber_manager->create_or_update_subscriber($email, [
            'first_name' => $first_name,
            'last_name' => $last_name,
            'status' => $status,
            'source' => 'manual_admin',
        ]);

        if ($subscriber_id) {
            // Add tags if provided
            foreach ($tags as $tag_id) {
                $this->add_subscriber_tag($subscriber_id, $tag_id);
            }

            wp_send_json_success([
                'message' => __('Subscriber added successfully', 'dp-email-newsletter'),
                'subscriber_id' => $subscriber_id,
            ]);
        } else {
            wp_send_json_error(__('Failed to add subscriber', 'dp-email-newsletter'));
        }
    }

    /**
     * Add tag to subscriber
     */
    private function add_subscriber_tag($subscriber_id, $tag_id): bool
    {
        global $wpdb;

        $table_name = \DpemailWP\Database\TableResolver::get('subscriber_tags');

        // Check if this relationship already exists
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table_name WHERE subscriber_id = %d AND tag_id = %d",
            $subscriber_id,
            $tag_id,
        ));

        if ($exists) {
            return true; // Already exists
        }

        // Add the relationship
        $result = $wpdb->insert($table_name, [
            'subscriber_id' => $subscriber_id,
            'tag_id' => $tag_id,
            'created_at' => current_time('mysql'),
        ]);

        if ($result) {
            // Update tag count
            $wpdb->query($wpdb->prepare(
                'UPDATE ' . \DpemailWP\Database\TableResolver::get('tags') . ' SET subscriber_count = subscriber_count + 1 WHERE id = %d',
                $tag_id,
            ));

            // Fire action
            do_action('dpemail_subscriber_tag_added', $subscriber_id, $tag_id);

            return true;
        }

        return false;
    }

    /**
     * Remove tag from subscriber
     */
    private function remove_subscriber_tag($subscriber_id, int $tag_id): bool
    {
        global $wpdb;

        $table_name = \DpemailWP\Database\TableResolver::get('subscriber_tags');

        // Remove the relationship
        $result = $wpdb->delete($table_name, [
            'subscriber_id' => $subscriber_id,
            'tag_id' => $tag_id,
        ], ['%d', '%d']);

        if ($result) {
            // Update tag count
            $wpdb->query($wpdb->prepare(
                'UPDATE ' . \DpemailWP\Database\TableResolver::get('tags') . ' SET subscriber_count = GREATEST(0, subscriber_count - 1) WHERE id = %d',
                $tag_id,
            ));

            // Fire action
            do_action('dpemail_subscriber_tag_removed', $subscriber_id, $tag_id);

            return true;
        }

        return false;
    }

    /**
     * AJAX handler for other subscriber actions
     */
    public function handle_get_subscriber(): void
    {
        check_ajax_referer('dpemail_subscribers', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $subscriber_id = \intval($_POST['subscriber_id'] ?? 0);

        if ($subscriber_id === 0) {
            wp_send_json_error(__('Invalid subscriber ID', 'dp-email-newsletter'));
        }

        // Get subscriber data
        $subscriber = $this->subscriber_manager->get_subscriber_complete($subscriber_id);

        if (!$subscriber) {
            wp_send_json_error(__('Subscriber not found', 'dp-email-newsletter'));
        }

        // Get subscriber tags
        $tags = $this->subscriber_manager->get_subscriber_tags($subscriber_id);
        $subscriber->tags = array_map(fn($tag): array => ['id' => $tag->id, 'name' => $tag->name], $tags);

        wp_send_json_success($subscriber);
    }

    /**
     * Get complete subscriber details with engagement history
     */
    public function handle_get_subscriber_details(): void
    {
        check_ajax_referer('dpemail_subscribers', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $subscriber_id = \intval($_POST['subscriber_id'] ?? 0);

        if ($subscriber_id === 0) {
            wp_send_json_error(__('Invalid subscriber ID', 'dp-email-newsletter'));
        }

        // Get complete subscriber data
        $subscriber = $this->subscriber_manager->get_subscriber_complete($subscriber_id);

        if (!$subscriber) {
            wp_send_json_error(__('Subscriber not found', 'dp-email-newsletter'));
        }

        // Get engagement history (last 90 days)
        $engagement_tracker = new \DpemailWP\Analytics\EngagementTracker();
        $engagement_history = $engagement_tracker->get_subscriber_engagement_history($subscriber_id, 90);

        // Format events for display
        $events = [];
        if ($engagement_history && isset($engagement_history['events'])) {
            foreach ($engagement_history['events'] as $event) {
                $event_data = json_decode($event->event_data, true);
                $events[] = [
                    'type' => $event->event_type,
                    'created_at' => $event->created_at,
                    'subject' => $event_data['subject'] ?? '',
                    'url' => $event_data['url'] ?? $event_data['original_url'] ?? '',
                    'timestamp' => strtotime($event->created_at),
                ];
            }
        }

        // Get subscriber tags
        $tags = $this->subscriber_manager->get_subscriber_tags($subscriber_id);
        $subscriber->tags = array_map(fn($tag): array => ['id' => $tag->id, 'name' => $tag->name], $tags);

        // Prepare response
        $response = [
            'subscriber' => $subscriber,
            'events' => $events,
            'summary' => $engagement_history['summary'] ?? [],
        ];

        wp_send_json_success($response);
    }

    public function handle_update_subscriber(): void
    {
        check_ajax_referer('dpemail_subscribers', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $subscriber_id = \intval($_POST['subscriber_id'] ?? 0);
        $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        $first_name = sanitize_text_field(wp_unslash($_POST['first_name'] ?? ''));
        $last_name = sanitize_text_field(wp_unslash($_POST['last_name'] ?? ''));
        $status = sanitize_text_field(wp_unslash($_POST['status'] ?? 'active'));
        $tags = array_map('intval', $_POST['tags'] ?? []);

        if ($subscriber_id === 0) {
            wp_send_json_error(__('Invalid subscriber ID', 'dp-email-newsletter'));
        }

        if (!is_email($email)) {
            wp_send_json_error(__('Invalid email address', 'dp-email-newsletter'));
        }

        // Update subscriber data
        $result = $this->subscriber_manager->update_subscriber($subscriber_id, [
            'email' => $email,
            'first_name' => $first_name,
            'last_name' => $last_name,
            'status' => $status,
        ]);

        if ($result !== false) {
            // Update tags
            $this->update_subscriber_tags($subscriber_id, $tags);

            wp_send_json_success([
                'message' => __('Subscriber updated successfully', 'dp-email-newsletter'),
            ]);
        } else {
            wp_send_json_error(__('Failed to update subscriber', 'dp-email-newsletter'));
        }
    }

    public function handle_delete_subscriber(): void
    {
        try {
            // Log the incoming request for debugging
            if ($this->logger) {
                $this->logger->info('Delete subscriber request received', [
                    'user_id' => get_current_user_id(),
                ]);
            }

            // Check if nonce exists
            if (!isset($_POST['nonce'])) {
                if ($this->logger) {
                    $this->logger->error('Delete subscriber failed: No nonce provided', [
                        'user_id' => get_current_user_id(),
                    ]);
                }
                wp_send_json_error(__('Security check failed: No nonce provided', 'dp-email-newsletter'));
            }

            // Verify nonce
            $nonce = sanitize_text_field(wp_unslash($_POST['nonce']));
            if (!wp_verify_nonce($nonce, 'dpemail_subscribers')) {
                if ($this->logger) {
                    $this->logger->error('Delete subscriber failed: Invalid nonce', [
                        'nonce_present' => true,
                        'user_id' => get_current_user_id(),
                    ]);
                }
                wp_send_json_error(__('Security check failed: Invalid nonce', 'dp-email-newsletter'));
            }

            if (!current_user_can('manage_options')) {
                wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
            }

            $subscriber_id = \intval($_POST['subscriber_id'] ?? 0);

            if ($this->logger) {
                $this->logger->info('Processing delete subscriber', [
                    'subscriber_id' => $subscriber_id,
                    'user_id' => get_current_user_id(),
                ]);
            }

            if ($subscriber_id === 0) {
                wp_send_json_error(__('Invalid subscriber ID', 'dp-email-newsletter'));
            }

            global $wpdb;

            // Get tags for this subscriber to update counts
            $subscriber_tags_table = \DpemailWP\Database\TableResolver::get('subscriber_tags');
            $subscriber_tags = $wpdb->get_col($wpdb->prepare(
                "SELECT tag_id FROM $subscriber_tags_table WHERE subscriber_id = %d",
                $subscriber_id,
            ));

            // Delete subscriber tags and update counts
            if (!empty($subscriber_tags)) {
                $wpdb->delete(
                    $subscriber_tags_table,
                    ['subscriber_id' => $subscriber_id],
                    ['%d'],
                );

                // Decrement subscriber count for each tag
                foreach ($subscriber_tags as $tag_id) {
                    $wpdb->query($wpdb->prepare(
                        'UPDATE ' . \DpemailWP\Database\TableResolver::get('tags') . ' SET subscriber_count = GREATEST(0, subscriber_count - 1) WHERE id = %d',
                        $tag_id,
                    ));
                }
            }

            // Delete subscriber
            $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');
            $result = $wpdb->delete(
                $subscribers_table,
                ['id' => $subscriber_id],
                ['%d'],
            );

            if ($result !== false) {
                wp_send_json_success([
                    'message' => __('Subscriber deleted successfully', 'dp-email-newsletter'),
                ]);
            } else {
                wp_send_json_error(__('Failed to delete subscriber', 'dp-email-newsletter'));
            }

        } catch (Exception $e) {
            if ($this->logger) {
                $this->logger->error('Delete subscriber failed with exception', [
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                    'user_id' => get_current_user_id(),
                ]);
            }

            wp_send_json_error(__('Delete failed: ', 'dp-email-newsletter') . $e->getMessage());
        }
    }

    /**
     * Update subscriber tags
     */
    private function update_subscriber_tags(int $subscriber_id, array $tag_ids): void
    {
        global $wpdb;

        $tags_table = \DpemailWP\Database\TableResolver::get('subscriber_tags');

        // Get existing tags for this subscriber to update counts correctly
        $existing_tags = $wpdb->get_col($wpdb->prepare(
            "SELECT tag_id FROM $tags_table WHERE subscriber_id = %d",
            $subscriber_id,
        ));

        // Remove existing tags and decrement counts
        if (!empty($existing_tags)) {
            $wpdb->delete($tags_table, ['subscriber_id' => $subscriber_id], ['%d']);

            // Decrement subscriber count for each removed tag
            foreach ($existing_tags as $tag_id) {
                $wpdb->query($wpdb->prepare(
                    'UPDATE ' . \DpemailWP\Database\TableResolver::get('tags') . ' SET subscriber_count = GREATEST(0, subscriber_count - 1) WHERE id = %d',
                    $tag_id,
                ));
            }
        }

        // Add new tags (add_subscriber_tag already handles count increments)
        foreach ($tag_ids as $tag_id) {
            if ($tag_id > 0) {
                $this->add_subscriber_tag($subscriber_id, $tag_id);
            }
        }
    }

    public function handle_bulk_action(): void
    {
        try {
            check_ajax_referer('dpemail_subscribers', 'nonce');

            if (!current_user_can('manage_options')) {
                wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
            }

            $bulk_action = sanitize_text_field($_POST['bulk_action'] ?? '');
            $subscriber_ids = array_map('intval', $_POST['subscriber_ids'] ?? []);

            if ($this->logger) {
                $this->logger->info('Processing bulk action', [
                    'action' => $bulk_action,
                    'subscriber_ids' => $subscriber_ids,
                    'user_id' => get_current_user_id(),
                ]);
            }

            if ($subscriber_ids === []) {
                wp_send_json_error(__('No subscribers selected', 'dp-email-newsletter'));
            }

            $results = [
                'success' => 0,
                'failed' => 0,
                'errors' => [],
            ];

            switch ($bulk_action) {
                case 'delete':
                    foreach ($subscriber_ids as $subscriber_id) {
                        if ($this->subscriber_manager && $this->subscriber_manager->delete_subscriber($subscriber_id)) {
                            $results['success']++;
                        } else {
                            $results['failed']++;
                            $results['errors'][] = "Failed to delete subscriber ID: $subscriber_id";
                        }
                    }
                    break;

                case 'activate':
                    foreach ($subscriber_ids as $subscriber_id) {
                        if ($this->subscriber_manager && $this->subscriber_manager->update_subscriber($subscriber_id, ['status' => 'active'])) {
                            $results['success']++;
                        } else {
                            $results['failed']++;
                            $results['errors'][] = "Failed to activate subscriber ID: $subscriber_id";
                        }
                    }
                    break;

                case 'deactivate':
                    foreach ($subscriber_ids as $subscriber_id) {
                        if ($this->subscriber_manager && $this->subscriber_manager->update_subscriber($subscriber_id, ['status' => 'inactive'])) {
                            $results['success']++;
                        } else {
                            $results['failed']++;
                            $results['errors'][] = "Failed to deactivate subscriber ID: $subscriber_id";
                        }
                    }
                    break;

                case 'add-tag':
                    $tag_id = \intval($_POST['tag_id'] ?? 0);
                    if ($tag_id === 0) {
                        wp_send_json_error(__('Tag ID is required for add-tag action', 'dp-email-newsletter'));
                    }

                    foreach ($subscriber_ids as $subscriber_id) {
                        if ($this->add_subscriber_tag($subscriber_id, $tag_id)) {
                            $results['success']++;
                        } else {
                            $results['failed']++;
                            $results['errors'][] = "Failed to add tag to subscriber ID: $subscriber_id";
                        }
                    }
                    break;

                case 'remove-tag':
                    $tag_id = \intval($_POST['tag_id'] ?? 0);
                    if ($tag_id === 0) {
                        wp_send_json_error(__('Tag ID is required for remove-tag action', 'dp-email-newsletter'));
                    }

                    foreach ($subscriber_ids as $subscriber_id) {
                        if ($this->remove_subscriber_tag($subscriber_id, $tag_id)) {
                            $results['success']++;
                        } else {
                            $results['failed']++;
                            $results['errors'][] = "Failed to remove tag from subscriber ID: $subscriber_id";
                        }
                    }
                    break;

                default:
                    wp_send_json_error(__('Invalid bulk action', 'dp-email-newsletter'));
            }

            // Log the bulk action
            if ($this->logger) {
                $this->logger->info('Bulk action completed', [
                    'action' => $bulk_action,
                    'subscriber_count' => \count($subscriber_ids),
                    'results' => $results,
                    'user_id' => get_current_user_id(),
                ]);
            }

            wp_send_json_success($results);

        } catch (Exception $e) {
            if ($this->logger) {
                $this->logger->error('Bulk action failed', [
                    'action' => $bulk_action ?? 'unknown',
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                    'user_id' => get_current_user_id(),
                ]);
            }

            wp_send_json_error(__('Bulk action failed: ', 'dp-email-newsletter') . $e->getMessage());
        }
    }

    /**
     * AJAX handler for verifying all unverified subscriber emails
     *
     * Processes in batches to avoid timeouts. The JS calls this repeatedly
     * with an increasing offset until all emails are processed.
     */
    public function handle_verify_all_unverified(): void
    {
        check_ajax_referer('dpemail_subscribers', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $batch_size = 25;
        $offset = \intval($_POST['offset'] ?? 0);

        global $wpdb;
        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');
        $verifications_table = \DpemailWP\Database\TableResolver::get('email_verifications');

        // Get total unverified count
        $total_unverified = $wpdb->get_var(
            "SELECT COUNT(*) FROM $subscribers_table s
             LEFT JOIN $verifications_table v ON v.email = s.email
             WHERE v.email IS NULL AND s.status = 'active'",
        );

        // Get next batch of unverified emails
        $emails_to_verify = $wpdb->get_results($wpdb->prepare(
            "SELECT s.id, s.email FROM $subscribers_table s
             LEFT JOIN $verifications_table v ON v.email = s.email
             WHERE v.email IS NULL AND s.status = 'active'
             ORDER BY s.id ASC
             LIMIT %d",
            $batch_size,
        ));

        if (empty($emails_to_verify)) {
            wp_send_json_success([
                'done' => true,
                'total' => 0,
                'verified' => 0,
                'failed' => 0,
                'undeliverable' => 0,
                'message' => __('All subscriber emails have already been verified.', 'dp-email-newsletter'),
            ]);
        }

        $zeruh_client = new \DpemailWP\Api\ZeruhClient();

        $stats = [
            'verified' => 0,
            'failed' => 0,
            'undeliverable' => 0,
        ];

        foreach ($emails_to_verify as $subscriber) {
            $result = $zeruh_client->verify_email($subscriber->email);

            if (is_wp_error($result)) {
                if ($this->logger) {
                    $this->logger->error('Bulk verify failed for email', [
                        'email' => $subscriber->email,
                        'error' => $result->get_error_message(),
                    ]);
                }
                $stats['failed']++;
                continue;
            }

            $parsed = $zeruh_client->parse_verification_result($result);

            // Store verification result
            $verification_data = [
                'email' => $subscriber->email,
                'verification_status' => $parsed['verification_status'],
                'is_valid' => $parsed['is_valid'],
                'is_disposable' => $parsed['is_disposable'],
                'is_role_account' => $parsed['is_role_account'],
                'smtp_valid' => $parsed['smtp_valid'],
                'risk_score' => $parsed['risk_score'],
                'provider_response' => $parsed['provider_response'],
                'last_verified_at' => current_time('mysql'),
                'next_verification_at' => date('Y-m-d H:i:s', strtotime('+30 days')),
                'verification_count' => 1,
            ];

            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM $verifications_table WHERE email = %s",
                $subscriber->email,
            ));

            if ($existing) {
                $wpdb->update(
                    $verifications_table,
                    $verification_data,
                    ['email' => $subscriber->email],
                );
            } else {
                $wpdb->insert($verifications_table, $verification_data);
            }

            $stats['verified']++;

            if ($parsed['verification_status'] === 'undeliverable') {
                $stats['undeliverable']++;
            }

            // Respect API rate limits (~30 req/sec)
            usleep(35000);
        }

        $processed_so_far = $offset + \count($emails_to_verify);
        $remaining = $total_unverified - \count($emails_to_verify);

        if ($this->logger) {
            $this->logger->info('Bulk verify batch completed', [
                'batch_size' => \count($emails_to_verify),
                'offset' => $offset,
                'stats' => $stats,
                'remaining' => $remaining,
            ]);
        }

        wp_send_json_success([
            'done' => $remaining <= 0,
            'total' => $total_unverified,
            'batch_verified' => $stats['verified'],
            'batch_failed' => $stats['failed'],
            'batch_undeliverable' => $stats['undeliverable'],
            'processed' => $processed_so_far,
            'remaining' => max(0, $remaining),
            'next_offset' => $processed_so_far,
        ]);
    }

    public function handle_add_tag(): void
    {
        check_ajax_referer('dpemail_subscribers', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $tag_name = sanitize_text_field($_POST['tag_name'] ?? '');
        $tag_color = sanitize_hex_color($_POST['tag_color'] ?? '#0073aa');

        if (empty($tag_name)) {
            wp_send_json_error(__('Tag name is required', 'dp-email-newsletter'));
        }

        global $wpdb;
        $tags_table = \DpemailWP\Database\TableResolver::get('tags');

        // Create slug from name
        $slug = sanitize_title($tag_name);

        // Check if tag already exists
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $tags_table WHERE slug = %s",
            $slug,
        ));

        if ($existing) {
            wp_send_json_error(__('A tag with this name already exists', 'dp-email-newsletter'));
        }

        // Insert new tag
        $result = $wpdb->insert($tags_table, [
            'name' => $tag_name,
            'slug' => $slug,
            'color' => $tag_color,
            'subscriber_count' => 0,
        ]);

        if ($result === false) {
            wp_send_json_error(__('Failed to create tag', 'dp-email-newsletter'));
        }

        // Bust the 15-min tag list cache so the new tag shows immediately on reload.
        $this->invalidate_tag_caches();

        wp_send_json_success([
            'message' => __('Tag created successfully', 'dp-email-newsletter'),
            'tag_id' => $wpdb->insert_id,
        ]);
    }

    public function handle_edit_tag(): void
    {
        check_ajax_referer('dpemail_subscribers', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $tag_id = \intval($_POST['tag_id'] ?? 0);
        $tag_name = sanitize_text_field($_POST['tag_name'] ?? '');
        $tag_color = sanitize_hex_color($_POST['tag_color'] ?? '#0073aa');

        if ($tag_id === 0) {
            wp_send_json_error(__('Invalid tag ID', 'dp-email-newsletter'));
        }

        if (empty($tag_name)) {
            wp_send_json_error(__('Tag name is required', 'dp-email-newsletter'));
        }

        global $wpdb;
        $tags_table = \DpemailWP\Database\TableResolver::get('tags');

        $slug = sanitize_title($tag_name);

        // Check if another tag already uses this slug
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $tags_table WHERE slug = %s AND id != %d",
            $slug,
            $tag_id,
        ));

        if ($existing) {
            wp_send_json_error(__('A tag with this name already exists', 'dp-email-newsletter'));
        }

        $result = $wpdb->update(
            $tags_table,
            [
                'name' => $tag_name,
                'slug' => $slug,
                'color' => $tag_color,
            ],
            ['id' => $tag_id],
            ['%s', '%s', '%s'],
            ['%d'],
        );

        if ($result === false) {
            wp_send_json_error(__('Failed to update tag', 'dp-email-newsletter'));
        }

        $this->invalidate_tag_caches();

        wp_send_json_success([
            'message' => __('Tag updated successfully', 'dp-email-newsletter'),
        ]);
    }

    public function handle_remove_tag(): void
    {
        check_ajax_referer('dpemail_subscribers', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $tag_id = \intval($_POST['tag_id'] ?? 0);

        if ($tag_id === 0) {
            wp_send_json_error(__('Invalid tag ID', 'dp-email-newsletter'));
        }

        global $wpdb;
        $tags_table = \DpemailWP\Database\TableResolver::get('tags');
        $subscriber_tags_table = \DpemailWP\Database\TableResolver::get('subscriber_tags');

        // Delete tag relationships first
        $wpdb->delete($subscriber_tags_table, ['tag_id' => $tag_id]);

        // Delete the tag
        $result = $wpdb->delete($tags_table, ['id' => $tag_id]);

        if ($result === false) {
            wp_send_json_error(__('Failed to delete tag', 'dp-email-newsletter'));
        }

        $this->invalidate_tag_caches();

        wp_send_json_success(__('Tag deleted successfully', 'dp-email-newsletter'));
    }

    /**
     * Recalculate all tag subscriber counts to fix any inconsistencies
     */
    public function recalculate_tag_counts(): void
    {
        global $wpdb;

        // Get all tags
        $tags = $wpdb->get_results('SELECT id FROM ' . \DpemailWP\Database\TableResolver::get('tags'));

        foreach ($tags as $tag) {
            $subscriber_tags_table = \DpemailWP\Database\TableResolver::get('subscriber_tags');
            // Count actual subscribers for this tag
            $actual_count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $subscriber_tags_table WHERE tag_id = %d",
                $tag->id,
            ));

            // Update the cached count
            $tags_table = \DpemailWP\Database\TableResolver::get('tags');
            $wpdb->update(
                $tags_table,
                ['subscriber_count' => $actual_count],
                ['id' => $tag->id],
                ['%d'],
                ['%d'],
            );
        }

        // Counts changed — drop the cached tag list so fresh counts are shown.
        $this->invalidate_tag_caches();
    }

    /**
     * AJAX handler for recalculating tag counts
     */
    public function handle_recalculate_tag_counts(): void
    {
        check_ajax_referer('dpemail_subscribers', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $this->recalculate_tag_counts();

        wp_send_json_success(__('Tag counts recalculated successfully', 'dp-email-newsletter'));
    }

    /**
     * Maybe recalculate tag counts once after plugin updates
     */
    public function maybe_recalculate_tag_counts(): void
    {
        $last_recalculation = get_option('dpemail_last_tag_count_recalc', 0);
        $current_time = time();

        // Recalculate once per day maximum, or if never done
        if (!$last_recalculation || ($current_time - $last_recalculation) > DAY_IN_SECONDS) {
            $this->recalculate_tag_counts();
            update_option('dpemail_last_tag_count_recalc', $current_time);
        }
    }

    public function handle_create_segment(): void
    {
        check_ajax_referer('dpemail_subscribers', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $segment_name = isset($_POST['segment_name']) ? sanitize_text_field(wp_unslash($_POST['segment_name'])) : '';
        $segment_description = isset($_POST['segment_description']) ? sanitize_textarea_field(wp_unslash($_POST['segment_description'])) : '';
        $condition_fields = isset($_POST['condition_field']) && \is_array($_POST['condition_field']) ? map_deep(wp_unslash($_POST['condition_field']), 'sanitize_text_field') : [];
        $condition_operators = isset($_POST['condition_operator']) && \is_array($_POST['condition_operator']) ? map_deep(wp_unslash($_POST['condition_operator']), 'sanitize_text_field') : [];
        $condition_values = isset($_POST['condition_value']) && \is_array($_POST['condition_value']) ? map_deep(wp_unslash($_POST['condition_value']), 'sanitize_text_field') : [];

        if (empty($segment_name)) {
            wp_send_json_error(__('Segment name is required', 'dp-email-newsletter'));
        }

        // Build conditions array
        $conditions = [];
        $counter = \count($condition_fields);
        for ($i = 0; $i < $counter; $i++) {
            if (!empty($condition_fields[$i]) && !empty($condition_operators[$i])) {
                $conditions[] = [
                    'field' => sanitize_text_field($condition_fields[$i]),
                    'operator' => sanitize_text_field($condition_operators[$i]),
                    'value' => sanitize_text_field($condition_values[$i] ?? ''),
                ];
            }
        }

        if ($conditions === []) {
            wp_send_json_error(__('At least one condition is required', 'dp-email-newsletter'));
        }

        global $wpdb;
        $segments_table = \DpemailWP\Database\TableResolver::get('segments');

        // Create slug from name
        $slug = sanitize_title($segment_name);

        // Check if segment already exists
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $segments_table WHERE slug = %s",
            $slug,
        ));

        if ($existing) {
            wp_send_json_error(__('A segment with this name already exists', 'dp-email-newsletter'));
        }

        // Insert new segment
        $result = $wpdb->insert($segments_table, [
            'name' => $segment_name,
            'slug' => $slug,
            'description' => $segment_description,
            'conditions' => wp_json_encode($conditions),
            'type' => 'dynamic',
            'subscriber_count' => 0,
            'is_active' => 1,
        ]);

        if ($result === false) {
            wp_send_json_error(__('Failed to create segment', 'dp-email-newsletter'));
        }

        $segment_id = $wpdb->insert_id;

        // Calculate initial subscriber count
        $subscriber_count = $this->calculate_segment_subscribers($conditions);

        // Update subscriber count
        $wpdb->update($segments_table, [
            'subscriber_count' => $subscriber_count,
            'last_calculated' => current_time('mysql'),
        ], ['id' => $segment_id]);

        wp_send_json_success([
            'message' => __('Segment created successfully', 'dp-email-newsletter'),
            'segment_id' => $segment_id,
            'subscriber_count' => $subscriber_count,
        ]);
    }

    /**
     * Calculate how many subscribers match segment conditions
     */
    private function calculate_segment_subscribers(array $conditions): int
    {
        global $wpdb;

        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');
        $where_conditions = ['1=1'];
        $where_values = [];

        foreach ($conditions as $condition) {
            $field = $condition['field'] ?? '';
            $operator = $condition['operator'] ?? '';
            $value = $condition['value'] ?? '';

            // Whitelist field and operator
            if (!isset(self::SEGMENT_ALLOWED_FIELDS[$field])) {
                continue;
            }
            if (!\in_array($operator, self::SEGMENT_ALLOWED_OPERATORS, true)) {
                continue;
            }

            $column = self::SEGMENT_ALLOWED_FIELDS[$field];
            // Skip empty conditions
            if ($value === '') {
                continue;
            }
            if ($value === null) {
                continue;
            }

            // Type validation for numeric fields
            if (\in_array($column, ['lifetime_value', 'total_orders', 'engagement_score'], true) &&
                !is_numeric($value)) {
                continue;
            }

            // Type validation for datetime fields
            if (\in_array($column, ['created_at', 'updated_at', 'last_activity', 'opt_in_date'], true) &&
                (!\is_string($value) || trim($value) === '')) {
                continue;
            }

            switch ($operator) {
                case 'equals':
                    $where_conditions[] = "`$column` = %s";
                    $where_values[] = $value;
                    break;
                case 'not_equals':
                    $where_conditions[] = "`$column` != %s";
                    $where_values[] = $value;
                    break;
                case 'greater_than':
                    $where_conditions[] = "`$column` > %s";
                    $where_values[] = $value;
                    break;
                case 'less_than':
                    $where_conditions[] = "`$column` < %s";
                    $where_values[] = $value;
                    break;
                case 'contains':
                    $where_conditions[] = "`$column` LIKE %s";
                    $where_values[] = '%' . $wpdb->esc_like($value) . '%';
                    break;
            }
        }

        $where_sql = implode(' AND ', $where_conditions);
        $query = "SELECT COUNT(*) FROM $subscribers_table WHERE $where_sql";

        if ($where_values !== []) {
            $query = $wpdb->prepare($query, $where_values);
        }

        return (int) $wpdb->get_var($query);
    }

    /**
     * Get segment data for editing
     */
    public function handle_get_segment(): void
    {
        check_ajax_referer('dpemail_subscribers', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $segment_id = \intval($_POST['segment_id'] ?? 0);

        if ($segment_id === 0) {
            wp_send_json_error(__('Invalid segment ID', 'dp-email-newsletter'));
        }

        global $wpdb;
        $segments_table = \DpemailWP\Database\TableResolver::get('segments');

        $segment = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $segments_table WHERE id = %d",
            $segment_id,
        ));

        if (!$segment) {
            wp_send_json_error(__('Segment not found', 'dp-email-newsletter'));
        }

        // Decode conditions
        $segment->conditions = json_decode($segment->conditions, true) ?: [];

        wp_send_json_success($segment);
    }

    /**
     * Update segment
     */
    public function handle_update_segment(): void
    {
        check_ajax_referer('dpemail_subscribers', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $segment_id = \intval($_POST['segment_id'] ?? 0);
        $segment_name = isset($_POST['segment_name']) ? sanitize_text_field(wp_unslash($_POST['segment_name'])) : '';
        $segment_description = isset($_POST['segment_description']) ? sanitize_textarea_field(wp_unslash($_POST['segment_description'])) : '';
        $condition_fields = isset($_POST['condition_field']) && \is_array($_POST['condition_field']) ? map_deep(wp_unslash($_POST['condition_field']), 'sanitize_text_field') : [];
        $condition_operators = isset($_POST['condition_operator']) && \is_array($_POST['condition_operator']) ? map_deep(wp_unslash($_POST['condition_operator']), 'sanitize_text_field') : [];
        $condition_values = isset($_POST['condition_value']) && \is_array($_POST['condition_value']) ? map_deep(wp_unslash($_POST['condition_value']), 'sanitize_text_field') : [];

        if ($segment_id === 0) {
            wp_send_json_error(__('Invalid segment ID', 'dp-email-newsletter'));
        }

        if (empty($segment_name)) {
            wp_send_json_error(__('Segment name is required', 'dp-email-newsletter'));
        }

        // Build conditions array
        $conditions = [];
        $counter = \count($condition_fields);
        for ($i = 0; $i < $counter; $i++) {
            if (!empty($condition_fields[$i]) && !empty($condition_operators[$i])) {
                $conditions[] = [
                    'field' => sanitize_text_field($condition_fields[$i]),
                    'operator' => sanitize_text_field($condition_operators[$i]),
                    'value' => sanitize_text_field($condition_values[$i] ?? ''),
                ];
            }
        }

        if ($conditions === []) {
            wp_send_json_error(__('At least one condition is required', 'dp-email-newsletter'));
        }

        global $wpdb;
        $segments_table = \DpemailWP\Database\TableResolver::get('segments');

        // Create slug from name
        $slug = sanitize_title($segment_name);

        // Check if segment exists and slug conflict
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $segments_table WHERE slug = %s AND id != %d",
            $slug,
            $segment_id,
        ));

        if ($existing) {
            wp_send_json_error(__('A segment with this name already exists', 'dp-email-newsletter'));
        }

        // Update segment
        $result = $wpdb->update($segments_table, [
            'name' => $segment_name,
            'slug' => $slug,
            'description' => $segment_description,
            'conditions' => wp_json_encode($conditions),
            'updated_at' => current_time('mysql'),
        ], ['id' => $segment_id]);

        if ($result === false) {
            wp_send_json_error(__('Failed to update segment', 'dp-email-newsletter'));
        }

        // Recalculate subscriber count
        $subscriber_count = $this->calculate_segment_subscribers($conditions);

        // Update subscriber count
        $wpdb->update($segments_table, [
            'subscriber_count' => $subscriber_count,
            'last_calculated' => current_time('mysql'),
        ], ['id' => $segment_id]);

        wp_send_json_success([
            'message' => __('Segment updated successfully', 'dp-email-newsletter'),
            'subscriber_count' => $subscriber_count,
        ]);
    }

    /**
     * Delete segment
     */
    public function handle_delete_segment(): void
    {
        check_ajax_referer('dpemail_subscribers', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $segment_id = \intval($_POST['segment_id'] ?? 0);

        if ($segment_id === 0) {
            wp_send_json_error(__('Invalid segment ID', 'dp-email-newsletter'));
        }

        global $wpdb;
        $segments_table = \DpemailWP\Database\TableResolver::get('segments');

        // Delete the segment
        $result = $wpdb->delete($segments_table, ['id' => $segment_id]);

        if ($result === false) {
            wp_send_json_error(__('Failed to delete segment', 'dp-email-newsletter'));
        }

        wp_send_json_success(__('Segment deleted successfully', 'dp-email-newsletter'));
    }

    /**
     * Get subscribers for a segment
     */
    public function handle_get_segment_subscribers(): void
    {
        check_ajax_referer('dpemail_subscribers', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $segment_id = \intval($_POST['segment_id'] ?? 0);

        if ($segment_id === 0) {
            wp_send_json_error(__('Invalid segment ID', 'dp-email-newsletter'));
        }

        global $wpdb;
        $segments_table = \DpemailWP\Database\TableResolver::get('segments');
        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');

        // Get segment
        $segment = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $segments_table WHERE id = %d",
            $segment_id,
        ));

        if (!$segment) {
            wp_send_json_error(__('Segment not found', 'dp-email-newsletter'));
        }

        // Get segment conditions
        $conditions = json_decode($segment->conditions, true) ?: [];

        // Build query to get matching subscribers
        $where_conditions = ['1=1'];
        $where_values = [];

        foreach ($conditions as $condition) {
            $field = $condition['field'] ?? '';
            $operator = $condition['operator'] ?? '';
            $value = $condition['value'] ?? '';

            // Whitelist field and operator
            if (!isset(self::SEGMENT_ALLOWED_FIELDS[$field])) {
                continue;
            }
            if (!\in_array($operator, self::SEGMENT_ALLOWED_OPERATORS, true)) {
                continue;
            }

            $column = self::SEGMENT_ALLOWED_FIELDS[$field];
            // Skip empty conditions
            if ($value === '') {
                continue;
            }
            if ($value === null) {
                continue;
            }

            // Type validation for numeric fields
            if (\in_array($column, ['lifetime_value', 'total_orders', 'engagement_score'], true) &&
                !is_numeric($value)) {
                continue;
            }

            // Type validation for datetime fields
            if (\in_array($column, ['created_at', 'updated_at', 'last_activity', 'opt_in_date'], true) &&
                (!\is_string($value) || trim($value) === '')) {
                continue;
            }

            switch ($operator) {
                case 'equals':
                    $where_conditions[] = "`$column` = %s";
                    $where_values[] = $value;
                    break;
                case 'not_equals':
                    $where_conditions[] = "`$column` != %s";
                    $where_values[] = $value;
                    break;
                case 'greater_than':
                    $where_conditions[] = "`$column` > %s";
                    $where_values[] = $value;
                    break;
                case 'less_than':
                    $where_conditions[] = "`$column` < %s";
                    $where_values[] = $value;
                    break;
                case 'contains':
                    $where_conditions[] = "`$column` LIKE %s";
                    $where_values[] = '%' . $wpdb->esc_like($value) . '%';
                    break;
            }
        }

        $where_sql = implode(' AND ', $where_conditions);
        $query = "SELECT * FROM $subscribers_table WHERE $where_sql ORDER BY created_at DESC LIMIT 100";

        if ($where_values !== []) {
            $query = $wpdb->prepare($query, $where_values);
        }

        $subscribers = $wpdb->get_results($query);

        wp_send_json_success([
            'segment' => $segment,
            'subscribers' => $subscribers,
        ]);
    }
}
