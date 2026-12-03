<?php

declare(strict_types=1);

namespace DpemailWP\Newsletter;

use DOMDocument;
use DpemailWP\Database\TableResolver;
use DpemailWP\Services\EmailServiceFactory;
use DpemailWP\Utils\CssInliner;
use DpemailWP\Utils\Dependencies;
use DpemailWP\Utils\EmailImageMarkup;
use DpemailWP\Utils\Logger;
use DpemailWP\Utils\MetaKeys;
use WP_Error;
use WP_REST_Response;

class SendQueue
{
    private const MAX_QUEUE_ATTEMPTS = 3;

    private $api_client;
    private Logger $logger;

    /**
     * Pick the first address that's plausibly monitored (not a noreply alias).
     * Used for the mailto: fallback in List-Unsubscribe. Returns '' if none qualify.
     */
    public static function pick_monitored_address(string ...$candidates): string
    {
        foreach ($candidates as $addr) {
            $addr = trim($addr);
            if ($addr === '' || !is_email($addr)) {
                continue;
            }
            $local = strtolower(strtok($addr, '@'));
            if (str_starts_with($local, 'noreply') || str_starts_with($local, 'no-reply') || str_starts_with($local, 'donotreply') || str_starts_with($local, 'do-not-reply')) {
                continue;
            }
            return $addr;
        }
        return '';
    }

    /**
     * Build a deterministic 24-char hex reference for a queue row's send.
     *
     * Derived from (newsletter_id, queue_row_id) so every send attempt for the
     * same row produces the same identifier. This doubles as a provider
     * correlation key and, where the provider enforces it, an idempotency key.
     * Format matches the random reference_id Maileroo already accepts (24 hex).
     *
     * Pure function (no WP/DB calls) — unit-testable in isolation.
     */
    public static function build_reference_id(int $newsletter_id, int $queue_id): string
    {
        return substr(hash('sha256', 'nl' . $newsletter_id . '-q' . $queue_id), 0, 24);
    }

    public function __construct()
    {
        $this->api_client = EmailServiceFactory::create();
        $this->logger = new Logger();

        // Hook into WordPress cron system
        add_action('dpemail_wp_process_newsletter_queue', $this->process_queue(...));
        add_action('dpemail_wp_process_newsletter_queue_frequent', $this->process_queue(...));
        add_action('dpemail_wp_fix_stuck_newsletters', $this->fix_stuck_newsletters(...));
        add_action('init', $this->setup_cron_schedules(...));
        add_action('init', $this->schedule_queue_processing(...));

        // Register REST API endpoint for system cron
        add_action('rest_api_init', $this->register_queue_rest_endpoints(...));

        // Add immediate processing trigger for admin (only if not in ajax)
        if (!wp_doing_ajax()) {
            add_action('admin_init', $this->maybe_process_queue_immediately(...));
        }
    }

    /**
     * Queue a newsletter for sending
     */
    public function queue_newsletter($newsletter_id): bool
    {
        global $wpdb;

        $newsletter = get_post($newsletter_id);
        if (!$newsletter || $newsletter->post_type !== PostType::POST_TYPE) {
            $this->logger->error('Invalid newsletter for queuing', ['newsletter_id' => $newsletter_id]);
            return false;
        }

        // Prevent duplicate queuing. A newsletter that has any active or sent
        // queue rows must not be queued again; otherwise a stuck post_status can
        // fan out the same campaign repeatedly.
        $queue_table = TableResolver::get('queue');
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $queue_table WHERE newsletter_id = %d AND status IN ('pending', 'sending', 'sent')",
            $newsletter_id,
        ));

        if ($existing > 0) {
            $this->logger->warning('Newsletter already queued, skipping duplicate', [
                'newsletter_id' => $newsletter_id,
                'existing_items' => $existing,
            ]);
            return false;
        }

        // Get newsletter recipients
        $recipients = $this->get_newsletter_recipients($newsletter_id);

        // The one eligibility rule, applied to the final list so it holds for
        // every audience (and for anything a filter added): an address the
        // subscribers table holds with any status other than "active" is never
        // queued. See RecipientEligibility.
        $before_count = \count($recipients);
        $recipients = RecipientEligibility::filter($recipients, RecipientEligibility::blocked_addresses());
        if (\count($recipients) < $before_count) {
            $this->logger->info('Recipients removed by the eligibility rule', [
                'newsletter_id' => $newsletter_id,
                'removed' => $before_count - \count($recipients),
            ]);
        }

        if (empty($recipients)) {
            $this->logger->error('No recipients found for newsletter', ['newsletter_id' => $newsletter_id]);
            return false;
        }

        // Handle scheduled date with proper timezone conversion
        $scheduled_at = current_time('mysql');
        if (get_post_meta($newsletter_id, '_dpemail_schedule_send', true)) {
            $scheduled_date_raw = get_post_meta($newsletter_id, '_dpemail_scheduled_date', true);
            if ($scheduled_date_raw) {
                // Convert datetime-local string (2025-10-29T14:30) to WordPress timestamp
                // datetime-local gives us local time, so we need to treat it as local
                $timestamp = strtotime($scheduled_date_raw);
                if ($timestamp !== false) {
                    // Convert to MySQL format with WordPress timezone handling
                    $scheduled_at = date('Y-m-d H:i:s', $timestamp);
                }
            }
        }

        $queued_count = 0;

        foreach ($recipients as $recipient) {
            $already_queued = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $queue_table WHERE newsletter_id = %d AND recipient_email = %s AND status IN ('pending', 'sending', 'sent')",
                $newsletter_id,
                $recipient['email'],
            ));

            if ((int) $already_queued > 0) {
                $this->logger->warning('Skipping duplicate recipient queue row', [
                    'newsletter_id' => $newsletter_id,
                    'recipient' => $recipient['email'],
                ]);
                continue;
            }

            // Guarded by UNIQUE(newsletter_id, recipient_email): a collision
            // means this recipient already has a row for this newsletter. If
            // that row previously failed/cancelled we re-arm it to pending (so
            // "resend to failures" still works); otherwise the in-flight/sent
            // row is left untouched. Queueing is therefore idempotent at the
            // database level — a second queue_newsletter() can never create a
            // duplicate send.
            //
            // NOTE: ON DUPLICATE KEY UPDATE evaluates columns left to right and
            // later columns see already-updated values, so `status` is assigned
            // LAST — the IF() guards above it must read the ORIGINAL status.
            $priority = $this->get_send_priority($newsletter_id);
            $result = $wpdb->query($wpdb->prepare(
                "INSERT INTO $queue_table
                    (newsletter_id, recipient_email, recipient_name, status, scheduled_at, priority, created_at)
                 VALUES (%d, %s, %s, 'pending', %s, %d, %s)
                 ON DUPLICATE KEY UPDATE
                    attempts      = IF(status IN ('failed', 'cancelled'), 0, attempts),
                    error_message = IF(status IN ('failed', 'cancelled'), NULL, error_message),
                    scheduled_at  = IF(status IN ('failed', 'cancelled'), VALUES(scheduled_at), scheduled_at),
                    status        = IF(status IN ('failed', 'cancelled'), 'pending', status)",
                $newsletter_id,
                $recipient['email'],
                $recipient['name'],
                $scheduled_at,
                $priority,
                current_time('mysql'),
            ));

            // Rows affected: 1 = new insert, 2 = failed row re-armed,
            // 0 = existing in-flight/sent row left as-is, false = error.
            if ($result) {
                $queued_count++;
            }
        }

        if ($queued_count > 0) {
            // Update newsletter meta with queue info
            update_post_meta($newsletter_id, '_dpemail_queued_count', $queued_count);
            update_post_meta($newsletter_id, '_dpemail_queued_at', current_time('mysql'));

            $this->logger->info('Newsletter queued successfully', [
                'newsletter_id' => $newsletter_id,
                'recipients_queued' => $queued_count,
                'scheduled_at' => $scheduled_at,
            ]);

            return true;
        }

        return false;
    }

    /**
     * Add custom cron schedules
     */
    public function setup_cron_schedules(): void
    {
        add_filter('cron_schedules', function (array $schedules) {
            $schedules['dpemail_5min'] = [
                'interval' => 300,
                // 5 minutes
                'display'  => __('Every 5 Minutes'),
            ];
            $schedules['dpemail_2min'] = [
                'interval' => 120,
                // 2 minutes
                'display'  => __('Every 2 Minutes'),
            ];
            $schedules['dpemail_30min'] = [
                'interval' => 1800,
                // 30 minutes
                'display'  => __('Every 30 Minutes'),
            ];
            return $schedules;
        });
    }

    /**
     * Process queue immediately in admin if needed
     */
    public function maybe_process_queue_immediately(): void
    {
        // Only in admin and for users with proper permissions
        if (!is_admin() || !current_user_can('manage_dpemail_newsletters')) {
            return;
        }
        // Avoid overlapping immediate runs (debounce ~30s)
        if (get_transient('dpemail_queue_processing_lock')) {
            return;
        }

        // Check if there are pending queue items
        global $wpdb;
        $queue_table = TableResolver::get('queue');

        $pending_count = $wpdb->get_var(
            "SELECT COUNT(*) FROM $queue_table WHERE status = 'pending' AND scheduled_at <= NOW()",
        );

        if ($pending_count > 0) {
            $this->logger->info('Processing queue immediately due to pending items', [
                'pending_count' => $pending_count,
                'context' => 'admin_immediate_processing',
            ]);

            // Process a smaller batch immediately
            $this->process_queue(10);
        }
    }

    /**
     * Process the newsletter sending queue
     */
    public function process_queue($custom_batch_size = null): void
    {
        global $wpdb;

        $queue_table = TableResolver::get('queue');
        $settings = get_option('dpemail_wp_settings', []);
        $default_batch_size = isset($settings['queue_batch_size']) ? \intval($settings['queue_batch_size']) : 100;
        $batch_size = $custom_batch_size ?? apply_filters('dpemail_queue_batch_size', $default_batch_size);

        // Clamp batch size to reasonable limits
        $batch_size = max(25, min(500, \intval($batch_size)));

        // Check available memory before processing large batches
        $memory_limit = $this->get_memory_limit_bytes();
        $current_memory = memory_get_usage(true);
        $available_memory = $memory_limit - $current_memory;
        $estimated_memory_per_item = 512 * 1024; // ~512KB per email estimate

        if ($available_memory < ($estimated_memory_per_item * $batch_size)) {
            // Reduce batch size if memory is constrained
            $max_batch_by_memory = max(25, floor($available_memory / $estimated_memory_per_item));
            if ($max_batch_by_memory < $batch_size) {
                $this->logger->warning('Reducing batch size due to memory constraints', [
                    'original_batch_size' => $batch_size,
                    'adjusted_batch_size' => $max_batch_by_memory,
                    'available_memory_mb' => round($available_memory / 1024 / 1024, 2),
                ]);
                $batch_size = $max_batch_by_memory;
            }
        }

        // Concurrency lock to prevent overlapping runs
        if (get_transient('dpemail_queue_processing_lock')) {
            return;
        }
        set_transient('dpemail_queue_processing_lock', 1, 30);
        register_shutdown_function(function (): void {
            delete_transient('dpemail_queue_processing_lock');
        });

        // Get pending items that are ready to send
        // Limit memory impact by disabling Object Cache for this batch
        $old_suspend = null;
        if (\function_exists('wp_suspend_cache_addition')) {
            $old_suspend = wp_suspend_cache_addition(true);
        }

        // Use SELECT ... FOR UPDATE SKIP LOCKED to prevent race conditions (MySQL 8.0+)
        // Fallback to regular SELECT for older MySQL versions
        $for_update_suffix = '';
        if (version_compare($wpdb->db_version(), '8.0.0', '>=')) {
            $for_update_suffix = ' FOR UPDATE SKIP LOCKED';
        }

        $queue_items = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $queue_table
            WHERE status = 'pending'
            AND scheduled_at <= %s
            ORDER BY priority DESC, scheduled_at ASC
            LIMIT %d" . $for_update_suffix,
            current_time('mysql'),
            $batch_size,
        ));

        if (\function_exists('wp_suspend_cache_addition')) {
            // Restore previous setting
            wp_suspend_cache_addition((bool) $old_suspend);
        }

        if (empty($queue_items)) {
            // Even if no items to process, reconcile any newsletters stuck in 'sending'
            $this->check_newsletter_completion();
            delete_transient('dpemail_queue_processing_lock');
            return;
        }

        $start_time = microtime(true);
        $processed_count = 0;
        $failed_count = 0;

        $this->logger->info('Processing newsletter queue', [
            'batch_size' => \count($queue_items),
            'memory_usage_mb' => round(memory_get_usage(true) / 1024 / 1024, 2),
        ]);

        foreach ($queue_items as $item) {
            // Check memory before each item
            if (memory_get_usage(true) > ($memory_limit * 0.9)) {
                $this->logger->warning('Memory usage high, stopping batch early', [
                    'processed' => $processed_count,
                    'memory_usage_mb' => round(memory_get_usage(true) / 1024 / 1024, 2),
                ]);
                break;
            }

            $result = $this->process_queue_item($item);
            $processed_count++;

            if ($result === false) {
                $failed_count++;
            }

            // Rate limiting with progressive backoff on errors
            $rate_limit = $settings['send_rate_limit'] ?? 100;
            if ($rate_limit > 0) {
                $delay = 60000000 / $rate_limit; // Base delay

                // Progressive backoff if recent failures
                if ($failed_count > 0 && $processed_count > 0) {
                    $failure_rate = $failed_count / $processed_count;
                    if ($failure_rate > 0.1) { // More than 10% failures
                        $delay *= (1 + ($failure_rate * 2)); // Increase delay by up to 2x
                    }
                }

                usleep(\intval($delay));
            }
        }

        $duration = microtime(true) - $start_time;
        $rate_per_minute = $processed_count > 0 ? round(($processed_count / $duration) * 60, 1) : 0;

        $this->logger->info('Queue batch completed', [
            'processed' => $processed_count,
            'failed' => $failed_count,
            'duration_seconds' => round($duration, 2),
            'rate_per_minute' => $rate_per_minute,
        ]);

        // Check if any newsletters are now complete
        $this->check_newsletter_completion();

        // Schedule another immediate processing if there are still pending items
        $remaining_pending = $wpdb->get_var(
            "SELECT COUNT(*) FROM $queue_table WHERE status = 'pending' AND scheduled_at <= NOW()",
        );

        if ($remaining_pending > 0) {
            $this->logger->info('Scheduling additional queue processing for remaining items', [
                'remaining_pending' => $remaining_pending,
            ]);

            // Schedule next batch processing
            if (Dependencies::scheduler_available() && !as_next_scheduled_action('dpemail_wp_process_newsletter_queue_frequent', [], 'dpemail')) {
                as_schedule_single_action(time() + 5, 'dpemail_wp_process_newsletter_queue_frequent', [], 'dpemail');
            }
        }
        delete_transient('dpemail_queue_processing_lock');
    }

    /**
     * Process a single queue item
     */
    private function process_queue_item($item): bool
    {
        global $wpdb;

        $queue_table = TableResolver::get('queue');

        if ((int) $item->attempts >= self::MAX_QUEUE_ATTEMPTS) {
            $this->mark_queue_item_failed($item->id, 'Maximum send attempts reached before processing');
            return false;
        }

        if ((int) $item->attempts > 0 && trim((string) ($item->error_message ?? '')) === '') {
            $this->mark_queue_item_failed($item->id, 'Previous send attempt has no retryable error; refusing to resend');
            return false;
        }

        // Atomically claim the row before calling the provider. This prevents a
        // successful provider send followed by a failed DB update from being
        // picked up as "pending" and sent again by the next cron run.
        $claimed = $wpdb->update(
            $queue_table,
            [
                'status' => 'sending',
                'attempts' => $item->attempts + 1,
                'last_attempt_at' => current_time('mysql'),
                'error_message' => null,
            ],
            ['id' => $item->id, 'status' => 'pending'],
            ['%s', '%d', '%s', '%s'],
            ['%d', '%s'],
        );

        if ($claimed !== 1) {
            $this->logger->warning('Queue item could not be claimed for sending', [
                'queue_id' => $item->id,
                'newsletter_id' => $item->newsletter_id,
                'claimed_result' => $claimed,
            ]);
            return false;
        }

        $item->attempts = (int) $item->attempts + 1;
        $item->status = 'sending';

        // Get newsletter content
        $newsletter = get_post($item->newsletter_id);
        if (!$newsletter) {
            $this->mark_queue_item_failed($item->id, 'Newsletter not found');
            return false;
        }

        // Prepare email data
        $email_data = $this->prepare_newsletter_email($newsletter, $item);

        // Deterministic provider reference: retries of the same queue row reuse
        // one identifier (idempotent correlation + dedupe-able events) instead
        // of generating a fresh random id on every send attempt.
        $email_data['reference_id'] = self::build_reference_id(
            (int) $item->newsletter_id,
            (int) $item->id,
        );

        // Send via API
        $result = $this->api_client->send_email($email_data);

        if (is_wp_error($result)) {
            $error_message = $result->get_error_message();

            // Check if we should retry
            if ($item->attempts < self::MAX_QUEUE_ATTEMPTS && $this->should_retry_error($result)) {
                // Return to pending only for an explicit retryable provider error.
                $wpdb->update(
                    $queue_table,
                    [
                        'status' => 'pending',
                        'error_message' => $error_message,
                    ],
                    ['id' => $item->id],
                    ['%s', '%s'],
                    ['%d'],
                );

                $this->logger->warning('Newsletter email failed, will retry', [
                    'queue_id' => $item->id,
                    'newsletter_id' => $item->newsletter_id,
                    'recipient' => $item->recipient_email,
                    'attempt' => $item->attempts,
                    'error' => $error_message,
                ]);
                return false;
            }
            // Mark as failed
            $this->mark_queue_item_failed($item->id, $error_message);
            return false;
        }
        // Mark as sent, capturing the provider email_id for webhook reconciliation
        $sent_email_id = $result['email_id'] ?? null;
        $marked_sent = $wpdb->update(
            $queue_table,
            [
                'status' => 'sent',
                'sent_at' => current_time('mysql'),
                'email_id' => $sent_email_id,
                'error_message' => null,
            ],
            ['id' => $item->id],
            ['%s', '%s', '%s', '%s'],
            ['%d'],
        );

        if ($marked_sent === false) {
            $this->logger->error('Provider accepted email but queue row could not be marked sent', [
                'queue_id' => $item->id,
                'newsletter_id' => $item->newsletter_id,
                'recipient' => $item->recipient_email,
                'email_id' => $sent_email_id,
                'db_error' => $wpdb->last_error ?? '',
            ]);
        }

        // Store email tracking event
        $this->store_newsletter_email_event($result['email_id'] ?? null, $newsletter, $item);
        $this->logger->info('Newsletter email sent successfully', [
            'queue_id' => $item->id,
            'newsletter_id' => $item->newsletter_id,
            'recipient' => $item->recipient_email,
            'email_id' => $result['email_id'] ?? 'unknown',
        ]);
        return true;
    }

    /**
     * Mark a queue item as failed
     */
    private function mark_queue_item_failed($queue_id, $error_message): void
    {
        global $wpdb;

        $queue_table = TableResolver::get('queue');

        $wpdb->update(
            $queue_table,
            [
                'status' => 'failed',
                'error_message' => $error_message,
            ],
            ['id' => $queue_id],
            ['%s', '%s'],
            ['%d'],
        );

        $this->logger->error('Newsletter email marked as failed', [
            'queue_id' => $queue_id,
            'error' => $error_message,
        ]);
    }

    /**
     * Check if newsletters have completed sending
     */
    private function check_newsletter_completion(): void
    {
        global $wpdb;

        $queue_table = TableResolver::get('queue');

        // Look only at newsletters currently in 'sending' status
        $sending_newsletters = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s",
                'dpemail_newsletter',
                'sending',
            ),
        );

        if (empty($sending_newsletters)) {
            return;
        }

        foreach ($sending_newsletters as $newsletter_id) {
            $stats = $wpdb->get_row($wpdb->prepare(
                "SELECT
                    COUNT(*) as total_items,
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_items,
                    SUM(CASE WHEN status = 'sending' THEN 1 ELSE 0 END) as sending_items,
                    SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) as sent_items,
                    SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed_items
                 FROM $queue_table WHERE newsletter_id = %d",
                $newsletter_id,
            ));

            if (!$stats) {
                continue;
            }

            if ((int) $stats->pending_items === 0 && (int) $stats->sending_items === 0) {
                // Decide final status: publish if any sent succeeded, otherwise failed if any failed, else draft
                $final_status = 'draft';
                if ((int) $stats->sent_items > 0) {
                    $final_status = 'publish';
                } elseif ((int) $stats->failed_items > 0) {
                    $final_status = 'failed';
                }

                update_post_meta($newsletter_id, '_dpemail_completion_in_progress', true);
                wp_update_post([
                    'ID' => $newsletter_id,
                    'post_status' => $final_status,
                ]);
                delete_post_meta($newsletter_id, '_dpemail_completion_in_progress');

                update_post_meta($newsletter_id, '_dpemail_sent_count', (int) $stats->sent_items);
                update_post_meta($newsletter_id, '_dpemail_failed_count', (int) $stats->failed_items);
                update_post_meta($newsletter_id, '_dpemail_completed_at', current_time('mysql'));

                $this->logger->info('Newsletter status reconciled after queue processing', [
                    'newsletter_id' => $newsletter_id,
                    'final_status' => $final_status,
                    'total_items' => (int) $stats->total_items,
                    'sending_items' => (int) $stats->sending_items,
                    'sent_items' => (int) $stats->sent_items,
                    'failed_items' => (int) $stats->failed_items,
                ]);

                do_action('dpemail_newsletter_completed', $newsletter_id, $stats);
            }
        }
    }

    /**
     * Public helper to reconcile a single newsletter's status.
     * Used by webhook handler after receiving delivery/open/click events.
     */
    public function fix_stuck_newsletters_for_newsletter($newsletter_id): void
    {
        global $wpdb;
        $queue_table = TableResolver::get('queue');
        $stats = $wpdb->get_row($wpdb->prepare(
            "SELECT
                COUNT(*) as total_items,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_items,
                SUM(CASE WHEN status = 'sending' THEN 1 ELSE 0 END) as sending_items,
                SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) as sent_items,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed_items
             FROM $queue_table WHERE newsletter_id = %d",
            $newsletter_id,
        ));
        if (!$stats) {
            return;
        }
        if ((int) $stats->pending_items === 0 && (int) $stats->sending_items === 0) {
            $final_status = 'draft';
            if ((int) $stats->sent_items > 0) {
                $final_status = 'publish';
            } elseif ((int) $stats->failed_items > 0) {
                $final_status = 'failed';
            }
            wp_update_post([
                'ID' => $newsletter_id,
                'post_status' => $final_status,
            ]);
            update_post_meta($newsletter_id, '_dpemail_sent_count', (int) $stats->sent_items);
            update_post_meta($newsletter_id, '_dpemail_failed_count', (int) $stats->failed_items);
            update_post_meta($newsletter_id, '_dpemail_completed_at', current_time('mysql'));
            $this->logger->info('Webhook reconciliation completed for newsletter', [
                'newsletter_id' => $newsletter_id,
                'final_status' => $final_status,
                'sent_items' => (int) $stats->sent_items,
                'failed_items' => (int) $stats->failed_items,
            ]);
            do_action('dpemail_newsletter_completed', $newsletter_id, $stats);
        }
    }

    /**
     * Get recipients for a newsletter
     */
    private function get_newsletter_recipients($newsletter_id)
    {
        // No implicit "all users" fallback: an unset audience must resolve to zero
        // recipients, never the entire list. Send-time validation already requires
        // an explicit audience, so this is defence-in-depth against accidental
        // send-to-everyone if that gate is ever bypassed.
        $send_to = get_post_meta($newsletter_id, '_dpemail_send_to', true) ?: [];

        // Convert single value to array for backwards compatibility
        if (!\is_array($send_to)) {
            $send_to = [$send_to];
        }

        $all_recipients = [];

        // Process each audience type
        foreach ($send_to as $audience_type) {
            $audience_recipients = [];

            switch ($audience_type) {
                case 'all_users':
                    $audience_recipients = $this->get_all_users();
                    break;

                case 'subscribers':
                    $audience_recipients = $this->get_subscribers();
                    break;

                case 'active_subscribers':
                    $audience_recipients = $this->get_active_subscribers();
                    break;

                case 'customers':
                    if (class_exists('WooCommerce')) {
                        $audience_recipients = $this->get_woocommerce_customers();
                    }
                    break;

                case 'tags':
                    $audience_recipients = $this->get_tagged_subscribers($newsletter_id);
                    break;

                case 'segments':
                    $audience_recipients = $this->get_segment_subscribers($newsletter_id);
                    break;

                case 'individual_subscribers':
                    $audience_recipients = $this->get_individual_subscribers($newsletter_id);
                    break;
            }

            // Merge recipients, avoiding duplicates by email
            foreach ($audience_recipients as $recipient) {
                $email = $recipient['email'];
                if (!isset($all_recipients[$email])) {
                    $all_recipients[$email] = $recipient;
                }
            }
        }

        // Convert back to indexed array
        $recipients = array_values($all_recipients);

        // Filter out unsubscribed users
        $recipients = $this->filter_unsubscribed($recipients);

        // Allow filtering
        return apply_filters('dpemail_newsletter_recipients', $recipients, $newsletter_id, $send_to);
    }

    /**
     * Get all WordPress users
     * @return array<mixed, array<'email'|'name'|'user_id', mixed>>
     */
    private function get_all_users(): array
    {
        $users = get_users(['fields' => ['ID', 'user_email', 'display_name']]);
        $recipients = [];

        foreach ($users as $user) {
            $recipients[] = [
                'email' => $user->user_email,
                'name' => $user->display_name,
                'user_id' => $user->ID,
            ];
        }

        return $recipients;
    }

    /**
     * Get all subscribers. Only "active" ones: people who are pending have not
     * confirmed, so this audience is the same list as "active_subscribers".
     * @return array<mixed, array<'email'|'name'|'user_id', mixed>>
     */
    private function get_subscribers(): array
    {
        global $wpdb;

        $subscribers_table = TableResolver::get('subscribers');

        $results = $wpdb->get_results(
            "SELECT email, first_name, last_name, user_id, status
             FROM $subscribers_table
             WHERE status = 'active'",
        );

        $recipients = [];
        foreach ($results as $subscriber) {
            $name = trim($subscriber->first_name . ' ' . $subscriber->last_name);
            if ($name === '' || $name === '0') {
                $name = $subscriber->email;
            }

            $recipients[] = [
                'email' => $subscriber->email,
                'name' => $name,
                'user_id' => $subscriber->user_id,
            ];
        }

        return $recipients;
    }

    /**
     * Get WooCommerce customers
     * @return mixed[]
     */
    private function get_woocommerce_customers(): array
    {
        if (!class_exists('WooCommerce')) {
            return [];
        }

        global $wpdb;

        // Use WooCommerce lookup table and hydrate user data via WP APIs.
        $customer_ids = $wpdb->get_col(
            "SELECT DISTINCT user_id
            FROM {$wpdb->prefix}wc_customer_lookup
            WHERE user_id > 0",
        );

        $recipients = [];
        foreach ($customer_ids as $customer_id) {
            $user_id = (int) $customer_id;
            if ($user_id <= 0) {
                continue;
            }

            $user = get_userdata($user_id);
            if (!$user || empty($user->user_email)) {
                continue;
            }

            $first_name = (string) get_user_meta($user_id, 'billing_first_name', true);
            $last_name = (string) get_user_meta($user_id, 'billing_last_name', true);
            $name = trim($first_name . ' ' . $last_name);
            if ($name === '' || $name === '0') {
                $name = $user->display_name;
            }

            $recipients[] = [
                'email' => $user->user_email,
                'name' => $name,
                'user_id' => $user_id,
            ];
        }

        return $recipients;
    }

    /**
     * Filter out unsubscribed recipients
     */
    private function filter_unsubscribed(array $recipients): array
    {
        return array_filter($recipients, function (array $recipient): bool {
            // Check global unsubscribe list
            if ($recipient['user_id']) {
                $unsubscribed = MetaKeys::get_user_meta((int) $recipient['user_id'], MetaKeys::unsubscribed());
                if ($unsubscribed === '1') {
                    return false;
                }
            }

            // The check by email address (unsubscribed, bounced, complained,
            // pending, lead) is done in queue_newsletter() by RecipientEligibility.
            return true;
        });
    }

    /**
     * Prepare email data for a newsletter
     */
    private function prepare_newsletter_email($newsletter, $queue_item): array
    {
        $subject = get_post_meta($newsletter->ID, '_dpemail_subject', true);
        if ($subject === '' || $subject === false) {
            // Match the pre-publish checklist, which falls back to the post title when
            // no explicit subject is set. Without this the send rejects with
            // "Email subject is required" even though the checklist passed it.
            $subject = $newsletter->post_title;
        }
        $preheader = get_post_meta($newsletter->ID, '_dpemail_preheader', true);
        $use_plain_text = get_post_meta($newsletter->ID, '_dpemail_use_plain_text', true);

        // Get global email settings
        $settings = get_option('dpemail_wp_settings', []);
        $from_name = $settings['default_from_name'] ?? get_bloginfo('name');
        $from_email = $settings['default_from_email'] ?? get_option('admin_email');
        $reply_to = $settings['default_reply_to'] ?? $from_email;

        // Resolve first/last name from the subscribers table so merge tags work
        global $wpdb;
        $subscribers_table = TableResolver::get('subscribers');
        $subscriber_row = $wpdb->get_row($wpdb->prepare(
            "SELECT first_name, last_name FROM $subscribers_table WHERE email = %s LIMIT 1",
            $queue_item->recipient_email,
        ));
        $queue_item->first_name = $subscriber_row->first_name ?? '';
        $queue_item->last_name = $subscriber_row->last_name ?? '';

        // Per-recipient unsubscribe URL (same token scheme as inject_unsubscribe_token)
        $unsubscribe_url = add_query_arg([
            'dpemail_action' => 'unsubscribe',
            'email' => base64_encode($queue_item->recipient_email),
            'token' => wp_hash($queue_item->recipient_email . 'unsubscribe'),
        ], home_url());

        // RFC 2369 + RFC 8058: required by Gmail/Yahoo bulk-sender rules.
        // The https URL is what Gmail actually uses; the mailto is a fallback for
        // older clients, so only include it when we have a monitored inbox.
        $list_unsub_value = '<' . $unsubscribe_url . '>';
        $mailto = self::pick_monitored_address($reply_to, (string) get_option('admin_email'));
        if ($mailto !== '') {
            $list_unsub_value .= ', <mailto:' . $mailto . '?subject=unsubscribe>';
        }

        $headers = [
            'Reply-To: ' . $reply_to,
            'List-Unsubscribe: ' . $list_unsub_value,
            'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
        ];

        $email_data = [
            'to' => $queue_item->recipient_email,
            'subject' => $this->personalize_text($subject, $queue_item),
            'from_email' => $from_email,
            'from_name' => $from_name,
            'headers' => $headers,
            'attachments' => [],
        ];

        if ($use_plain_text) {
            // Generate plain text content using PostType method
            $posttype = new PostType();
            $plain_content = $posttype->generate_newsletter_plain_text($newsletter->ID);

            // Personalize plain text content
            $plain_content = $this->personalize_text($plain_content, $queue_item);

            // Add unsubscribe link for plain text
            $plain_content = $this->add_unsubscribe_link_plain_text($plain_content, $queue_item);

            $email_data['text_message'] = $plain_content;
            // Provide an HTML version with standard email-safe font and left-aligned footer
            $email_data['message'] = $posttype->generate_plain_text_html_wrapper($plain_content, (int) $newsletter->ID);
        } else {
            // Generate full HTML email template using PostType method
            $posttype = new PostType();
            $html_content = $posttype->generate_newsletter_html($newsletter->ID);

            // Apply personalization and tracking to the full HTML template
            $html_content = $this->personalize_text($html_content, $queue_item);
            // Replace token inside footer block if present; otherwise append unsubscribe footer
            $after_token_html = $this->inject_unsubscribe_token($html_content, $queue_item);
            if ($after_token_html === $html_content) {
                $after_token_html = $this->add_unsubscribe_to_html($after_token_html, $queue_item);
            }
            $html_content = $this->convert_relative_urls($after_token_html);

            // Apply image processing to the full HTML (in case images weren't processed in generate_newsletter_html)
            // Process images in the final HTML to ensure they're constrained
            $html_content = $this->process_images_in_html($html_content);

            // Inline CSS for maximum email-client compatibility
            if (!class_exists(CssInliner::class)) {
                require_once DPEMAIL_WP_PATH . 'src/Utils/CssInliner.php';
            }
            $html_content = CssInliner::inlineEmailCss($html_content);

            $email_data['message'] = $html_content;

            // Provide a plain-text alternative so Maileroo builds a proper
            // multipart/alternative email — improves deliverability and gives
            // text-only clients something readable. Reuses the same generator
            // the plain-text-mode newsletters use for output consistency.
            $plain_alt = $posttype->generate_newsletter_plain_text($newsletter->ID);
            $plain_alt = $this->personalize_text($plain_alt, $queue_item);
            $plain_alt = $this->add_unsubscribe_link_plain_text($plain_alt, $queue_item);
            $email_data['text_message'] = $plain_alt;
        }

        return $email_data;
    }

    /**
     * Process images in complete HTML email template
     * This processes images that might have been missed in content processing
     */
    private function process_images_in_html($html): array|string|null
    {
        // First, handle figure tags that wrap images (Gutenberg creates these)
        // Replace figure tags with just the image content, preserving any caption
        $html = preg_replace_callback(
            '/<figure[^>]*class=["\'][^"\']*wp-block-image[^"\']*["\'][^>]*>([\s\S]*?)<\/figure>/i',
            function ($matches): string {
                $figure_content = $matches[1];
                // Extract caption if present
                $caption = '';
                if (preg_match('/<figcaption[^>]*>([\s\S]*?)<\/figcaption>/i', $figure_content, $cap_match)) {
                    $caption = '<p style="font-size: 12px; color: #666; text-align: center; margin: 5px 0 0 0; font-style: italic;">' . strip_tags($cap_match[1]) . '</p>';
                    $figure_content = preg_replace('/<figcaption[^>]*>[\s\S]*?<\/figcaption>/i', '', $figure_content);
                }

                // Preserve the figure's spacing and alignment rather than discarding the
                // wrapper — see EmailImageMarkup.
                return EmailImageMarkup::figureToTable(
                    $matches[0],
                    (string) $figure_content,
                    $caption
                );
            },
            (string) $html,
        );

        // Process all images in the HTML
        // Skip images that are already inside presentation tables
        $html = preg_replace_callback(
            '/<img([^>]*?)>/i',
            function ($matches): string {
                $img_attributes = $matches[1];
                $full_match = $matches[0];

                // Skip logo images — they use max-height sizing, not full width
                if (str_contains($img_attributes, 'data-dpemail-logo')) {
                    return $full_match;
                }

                // Skip if already has proper constraints and likely already wrapped
                if (preg_match('/style=["\'][^"\']*max-width:\s*600px.*?width:\s*100%/i', $full_match) &&
                    preg_match('/width=["\']600["\']/', $full_match)) {
                    // Likely already processed - return as-is (wrapping handled elsewhere)
                    return $full_match;
                }

                // Extract existing style attribute if present
                $existing_style = '';
                if (preg_match('/style=["\']([^"\']*)["\']/i', $img_attributes, $style_matches)) {
                    $existing_style = $style_matches[1];
                }

                // Email-safe styles that keep any width set in the editor.
                $combined_style = EmailImageMarkup::mergeImageStyle($existing_style);

                // Use DOMDocument to properly parse and preserve all attributes
                // This avoids regex issues with URLs containing special characters
                $dom = new DOMDocument();
                libxml_use_internal_errors(true);
                $dom->loadHTML('<?xml encoding="UTF-8"?>' . $full_match, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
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

                    $processed_img = '<img' . $new_attributes . '>';
                } else {
                    // Fallback if DOMDocument fails - extract src, alt, class manually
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

                    $processed_img = '<img' . $new_attributes . '>';
                }

                // Images the figure pass already wrapped carry their own spacing and
                // alignment on the surrounding td. Wrapping them again in this hardcoded
                // centred table would override the alignment, so return the styled image
                // and leave the existing wrapper in place.
                if (EmailImageMarkup::isAlreadyWrapped($processed_img)) {
                    return $processed_img;
                }

                // Wrap in table - but check if already inside a presentation table
                // Simple check: look backwards in the HTML string for recent table tags
                // For now, always wrap to ensure containment - the wrapping check in process_images_for_email should prevent double-wrapping
                return \sprintf(
                    '<table role="presentation" width="100%%" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="max-width: 100%%; width: 100%%; margin: 0 auto; background-color: #ffffff; border-collapse: collapse;"><tr><td align="center" bgcolor="#ffffff" style="padding: 0; width: 100%%; max-width: 100%%; background-color: #ffffff;"><div style="max-width: 100%%; width: 100%%; overflow: hidden; background-color: #ffffff;">%s</div></td></tr></table>',
                    $processed_img,
                );
            },
            $html,
        );

        // Clean up any double-wrapped tables (shouldn't happen often, but just in case)
        $html = preg_replace(
            '/<table[^>]*role=["\']presentation["\'][^>]*><tr><td[^>]*><div[^>]*><table[^>]*role=["\']presentation["\'][^>]*><tr><td[^>]*><div[^>]*>(.*?)<\/div><\/td><\/tr><\/table><\/div><\/td><\/tr><\/table>/i',
            '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="max-width: 100%; width: 100%; margin: 0 auto; background-color: #ffffff; border-collapse: collapse;"><tr><td align="center" bgcolor="#ffffff" style="padding: 0; width: 100%; max-width: 100%; background-color: #ffffff;"><div style="max-width: 100%; width: 100%; overflow: hidden; background-color: #ffffff;">$1</div></td></tr></table>',
            $html,
        );

        return $html;
    }

    /**
     * Personalize text with recipient data
     */
    private function personalize_text($text, $queue_item): array|string
    {
        $first_name = $queue_item->first_name ?? '';
        $last_name = $queue_item->last_name ?? '';

        $replacements = [
            '{{recipient_email}}' => $queue_item->recipient_email,
            '{{recipient_name}}' => $queue_item->recipient_name ?: $queue_item->recipient_email,
            '{{first_name}}' => $first_name,
            '{{last_name}}' => $last_name,
            '{{site_name}}' => get_bloginfo('name'),
            '{{site_url}}' => home_url(),
        ];

        return str_replace(array_keys($replacements), array_values($replacements), $text);
    }

    /**
     * Add unsubscribe link to full HTML template
     */
    private function add_unsubscribe_to_html($html_content, $queue_item): array|string
    {
        $unsubscribe_url = add_query_arg([
            'dpemail_action' => 'unsubscribe',
            'email' => base64_encode($queue_item->recipient_email),
            'token' => wp_hash($queue_item->recipient_email . 'unsubscribe'),
        ], home_url());

        $unsubscribe_html = '<div style="text-align: center; font-size: 12px; color: #666; margin-top: 20px; padding-top: 20px; border-top: 1px solid #eee;">';
        $unsubscribe_html .= \sprintf(
            __('You received this email because you are subscribed to our newsletter. <a href="%s" style="color: #666;">Unsubscribe</a>', 'dp-email-newsletter'),
            esc_url($unsubscribe_url),
        );
        $unsubscribe_html .= '</div>';

        // Insert unsubscribe link before the closing </body> tag
        $html_content = str_replace('</body>', $unsubscribe_html . '</body>', $html_content);

        return $html_content;
    }

    /**
     * Add unsubscribe link to plain text content
     */
    private function add_unsubscribe_link_plain_text(string $content, $queue_item): string
    {
        $unsubscribe_url = add_query_arg([
            'dpemail_action' => 'unsubscribe',
            'email' => base64_encode($queue_item->recipient_email),
            'token' => wp_hash($queue_item->recipient_email . 'unsubscribe'),
        ], home_url());

        $unsubscribe_text = "\n" . \sprintf(
            __('To unsubscribe, visit: %s', 'dp-email-newsletter'),
            $unsubscribe_url,
        );

        return $content . $unsubscribe_text;
    }

    /**
     * Inject unsubscribe token into HTML/content
     *
     * Replaces occurrences of {{UNSUBSCRIBE_URL}} (and common variants)
     * with a per-recipient unsubscribe URL.
     *
     * @param string $content
     * @param object $queue_item
     * @return string
     */
    private function inject_unsubscribe_token($content, $queue_item): array|string|null
    {
        // Build unsubscribe URL (keeps legacy query var for compatibility)
        $unsubscribe_url = add_query_arg([
            'dpemail_action' => 'unsubscribe',
            'email' => base64_encode($queue_item->recipient_email),
            'token' => wp_hash($queue_item->recipient_email . 'unsubscribe'),
        ], home_url());

        // Replace common tokens
        $replacements = [
            '{{UNSUBSCRIBE_URL}}' => $unsubscribe_url,
            '%%UNSUBSCRIBE_URL%%' => $unsubscribe_url,
            '[[UNSUBSCRIBE_URL]]' => $unsubscribe_url,
        ];

        $updated = str_replace(array_keys($replacements), array_values($replacements), $content);

        // Also handle anchors with placeholder href (href="#UNSUBSCRIBE#" etc.)
        $updated = preg_replace(
            '/href=["\'](?:#|\/)UNSUBSCRIBE(?:#|\/)?["\']/i',
            'href="' . esc_url($unsubscribe_url) . '"',
            $updated,
        );

        return $updated;
    }

    /**
     * Convert relative URLs to absolute
     */
    private function convert_relative_urls($content): array|string|null
    {
        $site_url = home_url();

        // Convert relative image URLs
        $content = preg_replace('/src="\/([^"]*)"/', 'src="' . $site_url . '/$1"', (string) $content);

        // Convert relative link URLs
        $content = preg_replace('/href="\/([^"]*)"/', 'href="' . $site_url . '/$1"', $content);

        return $content;
    }

    /**
     * Store email tracking event
     */
    private function store_newsletter_email_event($email_id, $newsletter, $queue_item): void
    {
        if (!$email_id) {
            return;
        }

        global $wpdb;

        $events_table = TableResolver::get('events');

        $wpdb->insert(
            $events_table,
            [
                'email_id' => $email_id,
                'event_type' => 'sent',
                'event_data' => wp_json_encode([
                    'newsletter_id' => $newsletter->ID,
                    'newsletter_title' => $newsletter->post_title,
                    'queue_id' => $queue_item->id,
                ]),
                'recipient' => $queue_item->recipient_email,
                'subject' => get_post_meta($newsletter->ID, '_dpemail_subject', true) ?: $newsletter->post_title,
                'created_at' => current_time('mysql'),
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s'],
        );
    }

    /**
     * Get send priority for newsletter
     */
    private function get_send_priority($newsletter_id): int
    {
        // Higher priority for immediate sends
        $schedule_send = get_post_meta($newsletter_id, '_dpemail_schedule_send', true);
        return $schedule_send ? 5 : 10;
    }

    /**
     * Check if an error should trigger a retry
     */
    private function should_retry_error($error): bool
    {
        $error_code = $error->get_error_code();

        // Don't retry permanent errors
        $permanent_errors = ['unauthorized', 'forbidden', 'invalid_email'];

        return !\in_array($error_code, $permanent_errors, true);
    }

    /**
     * Clear queue items
     *
     * Deletes items from the email queue. By default removes only non-sent items
     * (pending, sending, failed). When $include_sent is true, deletes all items.
     *
     * @param bool $include_sent Whether to also delete sent items
     * @return int|false Number of rows deleted or false on error
     */
    public function clear_queue($include_sent = false)
    {
        global $wpdb;
        $queue_table = TableResolver::get('queue');

        $where = $include_sent ? '' : "WHERE status IN ('pending','sending','failed')";
        $sql = "DELETE FROM $queue_table $where";

        $result = $wpdb->query($sql);

        $this->logger->info('Queue cleared', [
            'include_sent' => $include_sent,
            'deleted' => $result,
        ]);

        return $result;
    }

    /**
     * Schedule queue processing with multiple frequencies
     */
    public function schedule_queue_processing(): void
    {
        // Action Scheduler missing (incomplete download): skip scheduling instead
        // of crashing the site. Dependencies::render_missing_notice() tells the admin.
        if (!Dependencies::scheduler_available()) {
            return;
        }

        // Schedule regular hourly processing (for maintenance)
        if (!as_next_scheduled_action('dpemail_wp_process_newsletter_queue', [], 'dpemail')) {
            as_schedule_recurring_action(time(), \HOUR_IN_SECONDS, 'dpemail_wp_process_newsletter_queue', [], 'dpemail');
        }

        // Schedule more frequent processing (every 5 minutes)
        if (!as_next_scheduled_action('dpemail_wp_process_newsletter_queue_frequent', [], 'dpemail')) {
            as_schedule_recurring_action(time(), 5 * \MINUTE_IN_SECONDS, 'dpemail_wp_process_newsletter_queue_frequent', [], 'dpemail');
        }

        // Schedule stuck newsletter checking (every 30 minutes)
        if (!as_next_scheduled_action('dpemail_wp_fix_stuck_newsletters', [], 'dpemail')) {
            as_schedule_recurring_action(time(), 30 * \MINUTE_IN_SECONDS, 'dpemail_wp_fix_stuck_newsletters', [], 'dpemail');
        }
    }

    /**
     * Register REST API endpoints for queue processing
     */
    public function register_queue_rest_endpoints(): void
    {
        register_rest_route('dpemail/v1', '/process-queue', [
            'methods' => 'POST',
            'callback' => $this->rest_process_queue(...),
            'permission_callback' => $this->rest_permission_check(...),
            'args' => [
                'batch_size' => [
                    'type' => 'integer',
                    'default' => null,
                    'sanitize_callback' => 'absint',
                ],
            ],
        ]);
    }

    /**
     * Permission callback for REST API queue endpoint
     */
    public function rest_permission_check($request): true|WP_Error
    {
        // Check for API key authentication (recommended for system cron)
        $api_key = $request->get_header('X-DPEmail-API-Key');
        $stored_encrypted = get_option('dpemail_secret_queue_api_key', '');
        $stored_key = \is_string($stored_encrypted) && $stored_encrypted !== ''
            ? \DpemailWP\Utils\Encryption::decrypt($stored_encrypted)
            : '';

        if (!empty($api_key) && !empty($stored_key) && hash_equals($stored_key, $api_key)) {
            return true;
        }

        // Fallback to WordPress user authentication (for admin manual triggers)
        if (is_user_logged_in() && current_user_can('manage_dpemail_newsletters')) {
            return true;
        }

        return new WP_Error('forbidden', 'You do not have permission to process the queue.', ['status' => 403]);
    }

    /**
     * REST API handler for queue processing
     */
    public function rest_process_queue($request)
    {
        $batch_size = $request->get_param('batch_size');

        $this->logger->info('Queue processing triggered via REST API', [
            'batch_size' => $batch_size,
            'source' => 'rest_api',
        ]);

        $stats_before = $this->get_queue_stats();

        if ($batch_size) {
            $this->process_queue($batch_size);
        } else {
            $this->process_queue();
        }

        $stats_after = $this->get_queue_stats();

        return new WP_REST_Response([
            'success' => true,
            'message' => 'Queue processed successfully',
            'stats' => [
                'before' => $stats_before,
                'after' => $stats_after,
                'processed' => $stats_before['pending'] - $stats_after['pending'],
            ],
        ], 200);
    }

    /**
     * Get system cron command/URL for documentation
     */
    public function get_system_cron_command(): array
    {
        $stored_encrypted = get_option('dpemail_secret_queue_api_key', '');
        $api_key = \is_string($stored_encrypted) && $stored_encrypted !== ''
            ? \DpemailWP\Utils\Encryption::decrypt($stored_encrypted)
            : '';

        // Generate API key if not set
        if (empty($api_key)) {
            $api_key = wp_generate_password(32, false);
            update_option(
                'dpemail_secret_queue_api_key',
                \DpemailWP\Utils\Encryption::encrypt($api_key),
                false,
            );
        }

        $rest_url = rest_url('dpemail/v1/process-queue');
        $wp_cron_url = site_url('wp-cron.php');

        return [
            'rest_url' => $rest_url,
            'rest_command' => \sprintf(
                'curl -X POST "%s" -H "X-DPEmail-API-Key: %s"',
                $rest_url,
                $api_key,
            ),
            'wp_cron_command' => \sprintf(
                'curl -X POST "%s"',
                $wp_cron_url,
            ),
            'wp_cli_command' => 'wp cron event run --due-now',
            'api_key' => $api_key,
        ];
    }

    /**
     * Get memory limit in bytes
     */
    private function get_memory_limit_bytes()
    {
        $memory_limit = \ini_get('memory_limit');
        if ($memory_limit == -1) {
            return PHP_INT_MAX;
        }
        return wp_convert_hr_to_bytes($memory_limit);
    }

    /**
     * Get queue statistics
     */
    public function get_queue_stats()
    {
        global $wpdb;

        $queue_table = TableResolver::get('queue');

        $stats = $wpdb->get_row(
            "SELECT
                COUNT(*) as total_items,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) as sent,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed
            FROM $queue_table",
            ARRAY_A,
        );

        return $stats ?: [
            'total_items' => 0,
            'pending' => 0,
            'sent' => 0,
            'failed' => 0,
        ];
    }

    /**
     * Clear completed queue items
     */
    public function cleanup_queue($days = 30)
    {
        global $wpdb;

        $queue_table = TableResolver::get('queue');

        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM $queue_table
            WHERE status = 'sent'
            AND sent_at < DATE_SUB(NOW(), INTERVAL %d DAY)",
            $days,
        ));

        $this->logger->info('Queue cleanup completed', [
            'deleted_items' => $deleted,
            'cutoff_days' => $days,
        ]);

        return $deleted;
    }

    /**
     * Get active subscribers only
     * @return array<mixed, array<'email'|'name'|'user_id', mixed>>
     */
    private function get_active_subscribers(): array
    {
        global $wpdb;

        $subscribers_table = TableResolver::get('subscribers');

        $results = $wpdb->get_results(
            "SELECT email, first_name, last_name, user_id
             FROM $subscribers_table
             WHERE status = 'active'",
        );

        $recipients = [];
        foreach ($results as $subscriber) {
            $name = trim($subscriber->first_name . ' ' . $subscriber->last_name);
            if ($name === '' || $name === '0') {
                $name = $subscriber->email;
            }

            $recipients[] = [
                'email' => $subscriber->email,
                'name' => $name,
                'user_id' => $subscriber->user_id,
            ];
        }

        return $recipients;
    }

    /**
     * Get subscribers by selected tags
     * @return mixed[]
     */
    private function get_tagged_subscribers($newsletter_id): array
    {
        global $wpdb;

        $selected_tags = get_post_meta($newsletter_id, '_dpemail_selected_tags', true);
        if (empty($selected_tags) || !\is_array($selected_tags)) {
            return [];
        }

        $tag_ids = implode(',', array_map('intval', $selected_tags));
        $subscribers_table = TableResolver::get('subscribers');
        $subscriber_tags_table = TableResolver::get('subscriber_tags');

        $results = $wpdb->get_results(
            "SELECT DISTINCT s.email, s.first_name, s.last_name, s.user_id
             FROM $subscribers_table s
             INNER JOIN $subscriber_tags_table st ON s.id = st.subscriber_id
             WHERE st.tag_id IN ($tag_ids)
             AND s.status = 'active'",
        );

        $recipients = [];
        foreach ($results as $subscriber) {
            $name = trim($subscriber->first_name . ' ' . $subscriber->last_name);
            if ($name === '' || $name === '0') {
                $name = $subscriber->email;
            }

            $recipients[] = [
                'email' => $subscriber->email,
                'name' => $name,
                'user_id' => $subscriber->user_id,
            ];
        }

        return $recipients;
    }

    /**
     * Get subscribers by selected segments
     * @return mixed[]
     */
    private function get_segment_subscribers($newsletter_id): array
    {
        global $wpdb;

        $selected_segments = get_post_meta($newsletter_id, '_dpemail_selected_segments', true);
        if (empty($selected_segments) || !\is_array($selected_segments)) {
            return [];
        }

        $recipients = [];
        $segments_table = TableResolver::get('segments');
        $subscribers_table = TableResolver::get('subscribers');

        foreach ($selected_segments as $segment_id) {
            // Get segment conditions
            $segment = $wpdb->get_row($wpdb->prepare(
                "SELECT conditions FROM $segments_table WHERE id = %d AND is_active = 1",
                $segment_id,
            ));

            if (!$segment) {
                continue;
            }

            $conditions = json_decode($segment->conditions, true);
            if (empty($conditions)) {
                continue;
            }

            // Build query based on segment conditions
            $where_conditions = ['s.status = "active"'];
            $where_values = [];

            foreach ($conditions as $condition) {
                $field = $condition['field'];
                $operator = $condition['operator'];
                $value = $condition['value'];

                // Enhanced validation to prevent database errors
                // Skip empty conditions
                if (empty($value) && $value !== '0' && $value !== 0) {
                    continue;
                }

                // Additional validation for empty strings
                if ($value === null) {
                    continue;
                }

                // Special validation for datetime fields
                if (\in_array($field, ['created_at', 'updated_at', 'last_activity', 'opt_in_date'], true) &&
                    (!\is_string($value) || trim($value) === '')) {
                    continue;
                }

                // Special validation for numeric fields
                if (\in_array($field, ['lifetime_value', 'total_orders', 'engagement_score'], true) &&
                    (!is_numeric($value) && $value !== '0' && $value !== 0)) {
                    continue;
                }

                switch ($operator) {
                    case 'equals':
                        $where_conditions[] = "s.$field = %s";
                        $where_values[] = $value;
                        break;
                    case 'not_equals':
                        $where_conditions[] = "s.$field != %s";
                        $where_values[] = $value;
                        break;
                    case 'greater_than':
                        $where_conditions[] = "s.$field > %s";
                        $where_values[] = $value;
                        break;
                    case 'less_than':
                        $where_conditions[] = "s.$field < %s";
                        $where_values[] = $value;
                        break;
                    case 'contains':
                        $where_conditions[] = "s.$field LIKE %s";
                        $where_values[] = '%' . $wpdb->esc_like($value) . '%';
                        break;
                }
            }

            $where_sql = implode(' AND ', $where_conditions);
            $query = "SELECT s.email, s.first_name, s.last_name, s.user_id FROM $subscribers_table s WHERE $where_sql";

            if ($where_values !== []) {
                $query = $wpdb->prepare($query, $where_values);
            }

            $results = $wpdb->get_results($query);

            foreach ($results as $subscriber) {
                $name = trim($subscriber->first_name . ' ' . $subscriber->last_name);
                if ($name === '' || $name === '0') {
                    $name = $subscriber->email;
                }

                $email = $subscriber->email;
                // Avoid duplicates
                if (!isset($recipients[$email])) {
                    $recipients[$email] = [
                        'email' => $email,
                        'name' => $name,
                        'user_id' => $subscriber->user_id,
                    ];
                }
            }
        }

        return array_values($recipients);
    }

    /**
     * Get individually selected subscribers
     * @return mixed[]
     */
    private function get_individual_subscribers($newsletter_id): array
    {
        global $wpdb;

        $selected_subscribers = get_post_meta($newsletter_id, '_dpemail_selected_subscribers', true);
        if (empty($selected_subscribers) || !\is_array($selected_subscribers)) {
            return [];
        }

        $subscriber_ids = implode(',', array_map('intval', $selected_subscribers));
        $subscribers_table = TableResolver::get('subscribers');

        $results = $wpdb->get_results(
            "SELECT email, first_name, last_name, user_id
             FROM $subscribers_table
             WHERE id IN ($subscriber_ids)
             AND status = 'active'",
        );

        $recipients = [];
        foreach ($results as $subscriber) {
            $name = trim($subscriber->first_name . ' ' . $subscriber->last_name);
            if ($name === '' || $name === '0') {
                $name = $subscriber->email;
            }

            $recipients[] = [
                'email' => $subscriber->email,
                'name' => $name,
                'user_id' => $subscriber->user_id,
            ];
        }

        return $recipients;
    }

    /**
     * Check for and fix stuck newsletters
     */
    public function fix_stuck_newsletters(): int
    {
        global $wpdb;

        // Find newsletters that have been in 'sending' status for more than 2 hours
        $stuck_newsletters = $wpdb->get_results(
            "SELECT p.ID, p.post_title, p.post_modified
             FROM {$wpdb->posts} p
             WHERE p.post_type = 'dpemail_newsletter'
             AND p.post_status = 'sending'
             AND p.post_modified < DATE_SUB(NOW(), INTERVAL 2 HOUR)",
        );

        foreach ($stuck_newsletters as $newsletter) {
            $this->logger->warning('Found stuck newsletter', [
                'newsletter_id' => $newsletter->ID,
                'title' => $newsletter->post_title,
                'stuck_since' => $newsletter->post_modified,
            ]);

            $queue_table = TableResolver::get('queue');

            $ambiguous_pending = $wpdb->query($wpdb->prepare(
                "UPDATE $queue_table
                 SET status = 'failed',
                     error_message = 'Previous send attempt has no retryable error; refusing to resend'
                 WHERE newsletter_id = %d
                   AND status = 'pending'
                   AND attempts > 0
                   AND (error_message IS NULL OR error_message = '')",
                $newsletter->ID,
            ));

            if ((int) $ambiguous_pending > 0) {
                $this->logger->error('Failed ambiguous pending queue rows to prevent duplicate sends', [
                    'newsletter_id' => $newsletter->ID,
                    'rows_failed' => (int) $ambiguous_pending,
                ]);
            }

            // Check if there are pending queue items for this newsletter
            $pending_count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $queue_table WHERE newsletter_id = %d AND status = 'pending'",
                $newsletter->ID,
            ));

            $sending_count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $queue_table WHERE newsletter_id = %d AND status = 'sending'",
                $newsletter->ID,
            ));

            $failed_count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $queue_table WHERE newsletter_id = %d AND status = 'failed'",
                $newsletter->ID,
            ));

            $sent_count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $queue_table WHERE newsletter_id = %d AND status = 'sent'",
                $newsletter->ID,
            ));

            if ($pending_count > 0) {
                // There are still pending items, try to process them
                $this->logger->info('Attempting to process stuck newsletter queue items', [
                    'newsletter_id' => $newsletter->ID,
                    'pending_count' => $pending_count,
                ]);

                // Force immediate processing for this newsletter
                if (Dependencies::scheduler_available() && !as_next_scheduled_action('dpemail_wp_process_newsletter_queue_frequent', [], 'dpemail')) {
                    as_schedule_single_action(time() + 5, 'dpemail_wp_process_newsletter_queue_frequent', [], 'dpemail');
                }

            } elseif ($sending_count > 0) {
                $events_table = TableResolver::get('events');
                $sent_events = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM $events_table e
                     LEFT JOIN $queue_table q ON q.email_id = e.email_id
                     WHERE (q.newsletter_id = %d OR (JSON_VALID(e.event_data) AND JSON_UNQUOTE(JSON_EXTRACT(e.event_data, '$.newsletter_id')) = %s))
                       AND e.event_type IN ('sent','accepted','delivered','opened','clicked')",
                    $newsletter->ID,
                    (string) $newsletter->ID,
                ));

                if ($sent_events > 0) {
                    $wpdb->query($wpdb->prepare(
                        "UPDATE $queue_table q
                         SET q.status = 'sent'
                         WHERE q.newsletter_id = %d AND q.status = 'sending'",
                        $newsletter->ID,
                    ));

                    wp_update_post([
                        'ID' => $newsletter->ID,
                        'post_status' => 'publish',
                    ]);

                    $this->logger->info('Recovered stuck sending newsletter from sent events', [
                        'newsletter_id' => $newsletter->ID,
                        'sent_events' => $sent_events,
                        'sending_rows_recovered' => $sending_count,
                    ]);
                } else {
                    $wpdb->query($wpdb->prepare(
                        "UPDATE $queue_table
                         SET status = 'failed',
                             error_message = 'Queue item was stuck in sending status for over 2 hours'
                         WHERE newsletter_id = %d AND status = 'sending'",
                        $newsletter->ID,
                    ));

                    wp_update_post([
                        'ID' => $newsletter->ID,
                        'post_status' => 'failed',
                    ]);

                    $this->logger->error('Failed stuck sending newsletter with no sent events', [
                        'newsletter_id' => $newsletter->ID,
                        'sending_count' => $sending_count,
                    ]);
                }

            } elseif ($sent_count > 0 || $failed_count > 0) {
                // Newsletter has been processed (either sent or failed), mark as complete
                $final_status = ($failed_count > $sent_count) ? 'failed' : 'publish';

                wp_update_post([
                    'ID' => $newsletter->ID,
                    'post_status' => $final_status,
                ]);

                $this->logger->info('Updated stuck newsletter status', [
                    'newsletter_id' => $newsletter->ID,
                    'new_status' => $final_status,
                    'sent_count' => $sent_count,
                    'failed_count' => $failed_count,
                ]);

            } else {
                // Reconcile using events table as a source of truth
                $events_table = TableResolver::get('events');
                $delivered = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM $events_table e
                     LEFT JOIN $queue_table q ON q.email_id = e.email_id
                     WHERE (q.newsletter_id = %d OR (JSON_VALID(e.event_data) AND JSON_UNQUOTE(JSON_EXTRACT(e.event_data, '$.newsletter_id')) = %s))
                       AND e.event_type IN ('sent','accepted','delivered','opened','clicked')",
                    $newsletter->ID,
                    (string) $newsletter->ID,
                ));
                $bounced = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM $events_table e
                     LEFT JOIN $queue_table q ON q.email_id = e.email_id
                     WHERE (q.newsletter_id = %d OR (JSON_VALID(e.event_data) AND JSON_UNQUOTE(JSON_EXTRACT(e.event_data, '$.newsletter_id')) = %s))
                       AND e.event_type IN ('bounced','failed','rejected')",
                    $newsletter->ID,
                    (string) $newsletter->ID,
                ));

                if ($delivered > 0 || $bounced > 0) {
                    $final_status = ($bounced > $delivered) ? 'failed' : 'publish';
                    wp_update_post([
                        'ID' => $newsletter->ID,
                        'post_status' => $final_status,
                    ]);
                    $this->logger->info('Reconciled newsletter status from events', [
                        'newsletter_id' => $newsletter->ID,
                        'final_status' => $final_status,
                        'delivered_events' => $delivered,
                        'bounce_events' => $bounced,
                    ]);

                    // Mark queue rows as sent where delivery events exist
                    if ($delivered > 0) {
                        $wpdb->query($wpdb->prepare(
                            "UPDATE $queue_table q
                             JOIN $events_table e ON e.email_id = q.email_id
                             SET q.status = 'sent'
                             WHERE q.newsletter_id = %d AND q.status IN ('pending','sending') AND e.event_type IN ('sent','accepted','delivered','opened','clicked')",
                            $newsletter->ID,
                        ));
                    }
                } else {
                    // No queue and no events; revert to draft for manual retry
                    wp_update_post([
                        'ID' => $newsletter->ID,
                        'post_status' => 'draft',
                    ]);
                    $this->logger->error('Newsletter stuck with no queue items and no events, reverting to draft', [
                        'newsletter_id' => $newsletter->ID,
                    ]);
                }
            }
        }

        return \count($stuck_newsletters);
    }

    // ─── Public helpers for test email flow (used by PostType::handle_send_test_newsletter) ───

    /**
     * Personalize merge tags for test emails.
     */
    public function personalize_for_test($text, $queue_item)
    {
        return $this->personalize_text($text, $queue_item);
    }

    /**
     * Inject unsubscribe token for test emails (falls back to appending footer).
     */
    public function inject_unsubscribe_for_test($html, $queue_item)
    {
        $after = $this->inject_unsubscribe_token($html, $queue_item);
        if ($after === $html) {
            return $this->add_unsubscribe_to_html($after, $queue_item);
        }
        return $after;
    }

    /**
     * Process images for test emails.
     */
    public function process_images_for_test($html)
    {
        return $this->process_images_in_html($html);
    }
}
