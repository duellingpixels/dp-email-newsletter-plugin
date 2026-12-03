<?php

declare(strict_types=1);

namespace DpemailWP\Performance;

use DpemailWP\Api\Client;
use DpemailWP\Api\WebhookHandler;
use DpemailWP\Automation\WorkflowEngine;
use DpemailWP\Database\TableResolver;
use DpemailWP\Newsletter\PostType;
use DpemailWP\Segmentation\SegmentEngine;
use DpemailWP\Subscriber\Manager;
use DpemailWP\Utils\Logger;
use Exception;

class BackgroundProcessor
{
    private Logger $logger;
    private int $max_execution_time = 30; // seconds
    private int $batch_size = 100;
    private string $memory_limit = '256M';

    public function __construct()
    {
        $this->logger = new Logger();

        // Register background processing actions
        add_action('dpemail_process_background_tasks', $this->process_background_tasks(...));
        add_action('dpemail_process_email_queue', $this->process_email_queue(...));
        add_action('dpemail_process_workflows', $this->process_workflows(...));
        add_action('dpemail_cleanup_data', $this->cleanup_old_data(...));

        // Schedule background processing
        $this->schedule_background_tasks();

        // AJAX handlers for manual processing
        add_action('wp_ajax_dpemail_process_queue', $this->ajax_process_queue(...));
        add_action('wp_ajax_dpemail_process_workflows', $this->ajax_process_workflows(...));
    }

    /**
     * Schedule background tasks
     */
    private function schedule_background_tasks(): void
    {
        // Email queue processing - every minute
        if (!wp_next_scheduled('dpemail_process_email_queue')) {
            wp_schedule_event(time(), 'dpemail_every_minute', 'dpemail_process_email_queue');
        }

        // Workflow processing - every minute
        if (!wp_next_scheduled('dpemail_process_workflows')) {
            wp_schedule_event(time(), 'dpemail_every_minute', 'dpemail_process_workflows');
        }

        // General background tasks - every 5 minutes
        if (!wp_next_scheduled('dpemail_process_background_tasks')) {
            wp_schedule_event(time(), 'dpemail_every_five_minutes', 'dpemail_process_background_tasks');
        }

        // Data cleanup - daily
        if (!wp_next_scheduled('dpemail_cleanup_data')) {
            wp_schedule_event(time(), 'daily', 'dpemail_cleanup_data');
        }
    }

    /**
     * Process background tasks
     */
    public function process_background_tasks(): void
    {
        $this->set_execution_environment();

        $start_time = time();
        $tasks_processed = 0;

        $this->logger->info('Starting background task processing');

        // Process various background tasks
        $tasks = [
            'update_subscriber_metrics' => [$this, 'update_subscriber_metrics'],
            'recalculate_segments' => [$this, 'recalculate_segments'],
            'update_engagement_scores' => [$this, 'update_engagement_scores'],
            'sync_woocommerce_data' => [$this, 'sync_woocommerce_data'],
            'process_webhooks' => [$this, 'process_pending_webhooks'],
        ];

        foreach ($tasks as $task_name => $callback) {
            if ($this->should_stop_processing($start_time)) {
                break;
            }

            try {
                $task_start = microtime(true);
                $result = \call_user_func($callback);
                $task_duration = microtime(true) - $task_start;

                $tasks_processed++;

                $this->logger->debug('Background task completed', [
                    'task' => $task_name,
                    'duration' => round($task_duration, 3),
                    'result' => $result,
                ]);

            } catch (Exception $e) {
                $this->logger->error('Background task failed', [
                    'task' => $task_name,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $total_duration = time() - $start_time;

        $this->logger->info('Background task processing completed', [
            'tasks_processed' => $tasks_processed,
            'duration' => $total_duration,
        ]);
    }

    /**
     * Process email queue
     */
    public function process_email_queue(): void
    {
        $this->set_execution_environment();

        global $wpdb;

        $queue_table = TableResolver::get('queue');
        $start_time = time();
        $processed_count = 0;

        $this->logger->info('Starting email queue processing');

        // Get pending emails ready for sending
        $pending_emails = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM $queue_table
                WHERE status = 'pending'
                AND scheduled_at <= %s
                ORDER BY priority DESC, scheduled_at ASC
                LIMIT %d",
                current_time('mysql'),
                $this->batch_size,
            ),
        );

        if (empty($pending_emails)) {
            $this->logger->debug('No pending emails to process');
            return;
        }

        foreach ($pending_emails as $email) {
            if ($this->should_stop_processing($start_time)) {
                break;
            }

            $result = $this->process_queue_item($email);

            if ($result) {
                $processed_count++;
            }
        }

        $this->logger->info('Email queue processing completed', [
            'processed_count' => $processed_count,
            'total_pending' => \count($pending_emails),
            'duration' => time() - $start_time,
        ]);
    }

    /**
     * Process individual queue item
     */
    private function process_queue_item($queue_item): bool
    {
        global $wpdb;

        $queue_table = TableResolver::get('queue');

        try {
            // Mark as processing
            $wpdb->update(
                $queue_table,
                [
                    'status' => 'processing',
                    'last_attempt_at' => current_time('mysql'),
                    'attempts' => $queue_item->attempts + 1,
                ],
                ['id' => $queue_item->id],
            );

            // Get newsletter content
            $newsletter = get_post($queue_item->newsletter_id);
            if (!$newsletter) {
                throw new Exception('Newsletter not found');
            }

            // Prepare email data
            $email_data = $this->prepare_queue_email_data($queue_item, $newsletter);

            // Send email via API
            $api_client = new Client();
            $result = $api_client->send_email($email_data);

            if (is_wp_error($result)) {
                throw new Exception($result->get_error_message());
            }

            // Mark as sent
            $wpdb->update(
                $queue_table,
                [
                    'status' => 'sent',
                    'sent_at' => current_time('mysql'),
                    'error_message' => null,
                ],
                ['id' => $queue_item->id],
            );

            // Log successful send
            $this->log_email_event('sent', $queue_item, $result);

            $this->logger->debug('Queue item processed successfully', [
                'queue_id' => $queue_item->id,
                'recipient' => $queue_item->recipient_email,
                'email_id' => $result['email_id'] ?? null,
            ]);

            return true;

        } catch (Exception $e) {
            // Handle failure
            $max_attempts = 3;
            $new_status = ($queue_item->attempts + 1 >= $max_attempts) ? 'failed' : 'pending';

            $wpdb->update(
                $queue_table,
                [
                    'status' => $new_status,
                    'error_message' => $e->getMessage(),
                ],
                ['id' => $queue_item->id],
            );

            $this->logger->error('Queue item processing failed', [
                'queue_id' => $queue_item->id,
                'recipient' => $queue_item->recipient_email,
                'attempts' => $queue_item->attempts + 1,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Prepare email data for queue item
     */
    private function prepare_queue_email_data($queue_item, $newsletter): array
    {
        $newsletter_processor = new PostType();

        // Get processed newsletter content
        $content = $newsletter_processor->process_newsletter_content($newsletter->post_content, [
            'recipient_email' => $queue_item->recipient_email,
            'recipient_name' => $queue_item->recipient_name,
        ]);

        $plugin_settings = get_option('dpemail_wp_settings', []);

        return [
            'to' => $queue_item->recipient_email,
            'subject' => $newsletter->post_title,
            'message' => $content,
            // Elvis (not ??): an empty-string setting must also fall through to
            // the legacy flat options, or sends fail with invalid_from_email.
            'from_email' => ($plugin_settings['default_from_email'] ?? '') ?: get_option('emailit_wp_from_email'),
            'from_name' => ($plugin_settings['default_from_name'] ?? '') ?: get_option('emailit_wp_from_name'),
            'email_type' => 'newsletter_campaign',
            'campaign_id' => $queue_item->newsletter_id,
        ];
    }

    /**
     * Process workflows
     */
    public function process_workflows(): void
    {
        $this->set_execution_environment();

        $workflow_engine = new WorkflowEngine();
        $workflow_engine->process_pending_triggers();
    }

    /**
     * Update subscriber metrics
     */
    private function update_subscriber_metrics(): int
    {
        global $wpdb;

        $subscribers_table = TableResolver::get('subscribers');
        $batch_size = 50; // Smaller batch for intensive operations

        // Get subscribers that need metric updates (updated more than 1 hour ago)
        $subscribers = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, user_id, email FROM $subscribers_table
                WHERE user_id IS NOT NULL
                AND (updated_at < DATE_SUB(NOW(), INTERVAL 1 HOUR) OR updated_at IS NULL)
                ORDER BY updated_at ASC
                LIMIT %d",
                $batch_size,
            ),
        );

        $updated_count = 0;

        foreach ($subscribers as $subscriber) {
            if (class_exists('WooCommerce')) {
                // Calculate WooCommerce metrics
                $metrics = $this->calculate_woocommerce_metrics($subscriber->user_id);

                if (!empty($metrics)) {
                    $wpdb->update(
                        $subscribers_table,
                        array_merge($metrics, ['updated_at' => current_time('mysql')]),
                        ['id' => $subscriber->id],
                    );

                    $updated_count++;
                }
            }
        }

        return $updated_count;
    }

    /**
     * Calculate WooCommerce metrics for subscriber
     */
    private function calculate_woocommerce_metrics($user_id): array
    {
        if (!class_exists('WooCommerce')) {
            return [];
        }

        $orders = wc_get_orders([
            'customer_id' => $user_id,
            'status' => ['completed'],
            'limit' => -1,
        ]);

        $total_orders = \count($orders);
        $lifetime_value = 0;
        $last_order_date = null;

        foreach ($orders as $order) {
            $lifetime_value += $order->get_total();

            $order_date = $order->get_date_created();
            if (!$last_order_date || $order_date > $last_order_date) {
                $last_order_date = $order_date;
            }
        }

        return [
            'total_orders' => $total_orders,
            'lifetime_value' => $lifetime_value,
            'last_order_date' => $last_order_date ? $last_order_date->format('Y-m-d H:i:s') : null,
        ];
    }

    /**
     * Recalculate segment counts
     */
    private function recalculate_segments(): bool
    {
        $segment_engine = new SegmentEngine();
        $segment_engine->recalculate_all_segments();

        return true;
    }

    /**
     * Update engagement scores
     */
    private function update_engagement_scores(): int
    {
        global $wpdb;

        $subscribers_table = TableResolver::get('subscribers');
        $events_table = TableResolver::get('events');

        // Calculate engagement scores based on last 90 days
        $cutoff_date = date('Y-m-d H:i:s', strtotime('-90 days'));

        $score_updates = $wpdb->get_results(
            "SELECT
                s.id,
                COALESCE(SUM(
                    CASE
                        WHEN e.event_type = 'opened' THEN 1
                        WHEN e.event_type = 'clicked' THEN 3
                        WHEN e.event_type = 'bounced' THEN -2
                        WHEN e.event_type = 'unsubscribed' THEN -5
                        ELSE 0
                    END
                ), 0) as calculated_score
            FROM $subscribers_table s
            LEFT JOIN $events_table e ON s.email = e.recipient AND e.created_at >= '$cutoff_date'
            WHERE s.updated_at < DATE_SUB(NOW(), INTERVAL 2 HOUR)
            GROUP BY s.id
            LIMIT 100",
        );

        $updated_count = 0;

        foreach ($score_updates as $update) {
            $new_score = max(0, $update->calculated_score);

            $wpdb->update(
                $subscribers_table,
                [
                    'engagement_score' => $new_score,
                    'updated_at' => current_time('mysql'),
                ],
                ['id' => $update->id],
            );

            $updated_count++;
        }

        return $updated_count;
    }

    /**
     * Sync WooCommerce data
     */
    private function sync_woocommerce_data(): int
    {
        if (!class_exists('WooCommerce')) {
            return 0;
        }

        global $wpdb;

        // Sync recent orders (last 24 hours)
        $recent_orders = wc_get_orders([
            'status' => ['completed', 'processing'],
            'date_created' => '>=' . date('Y-m-d H:i:s', strtotime('-24 hours')),
            'limit' => 50,
        ]);

        $synced_count = 0;

        foreach ($recent_orders as $order) {
            $customer_email = $order->get_billing_email();

            if ($customer_email) {
                $subscriber_manager = new Manager();
                $subscriber = $subscriber_manager->get_subscriber_by_email($customer_email);

                if ($subscriber) {
                    // Update subscriber with latest order data
                    $metrics = $this->calculate_woocommerce_metrics($order->get_customer_id());

                    if (!empty($metrics)) {
                        $subscriber_manager->update_subscriber($subscriber->id, $metrics);
                        $synced_count++;
                    }
                }
            }
        }

        return $synced_count;
    }

    /**
     * Process pending webhooks
     */
    private function process_pending_webhooks(): int
    {
        // Process any queued webhook data
        $webhook_queue = get_option('dpemail_webhook_queue', get_option('emailit_webhook_queue', []));

        if (empty($webhook_queue)) {
            return 0;
        }

        $webhook_handler = new WebhookHandler();
        $processed_count = 0;

        foreach ($webhook_queue as $index => $webhook_data) {
            try {
                $webhook_handler->process_webhook_data($webhook_data);
                unset($webhook_queue[$index]);
                $processed_count++;

            } catch (Exception $e) {
                $this->logger->error('Webhook processing failed', [
                    'webhook_data' => $webhook_data,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Update queue
        update_option('dpemail_webhook_queue', array_values($webhook_queue), false);

        return $processed_count;
    }

    /**
     * Cleanup old data
     */
    public function cleanup_old_data(): array
    {
        $this->set_execution_environment();

        $start_time = time();
        $this->logger->info('Starting data cleanup');

        // Cleanup tasks
        $cleanup_results = [
            'events' => $this->cleanup_old_events(),
            'queue' => $this->cleanup_old_queue_items(),
            'logs' => $this->cleanup_old_logs(),
            'transients' => $this->cleanup_old_transients(),
        ];

        $total_duration = time() - $start_time;

        $this->logger->info('Data cleanup completed', [
            'duration' => $total_duration,
            'results' => $cleanup_results,
        ]);

        return $cleanup_results;
    }

    /**
     * Cleanup old events
     */
    private function cleanup_old_events()
    {
        global $wpdb;

        $events_table = TableResolver::get('events');
        $retention_days = apply_filters('dpemail_events_retention_days', 365);

        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$retention_days} days"));

        $deleted_count = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM $events_table WHERE created_at < %s",
                $cutoff_date,
            ),
        );

        return $deleted_count ?: 0;
    }

    /**
     * Cleanup old queue items
     */
    private function cleanup_old_queue_items(): float|int|array
    {
        global $wpdb;

        $queue_table = TableResolver::get('queue');

        // Delete sent items older than 30 days
        $deleted_count = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM $queue_table
                WHERE status = 'sent'
                AND sent_at < %s",
                date('Y-m-d H:i:s', strtotime('-30 days')),
            ),
        );

        // Delete failed items older than 7 days
        $deleted_failed = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM $queue_table
                WHERE status = 'failed'
                AND last_attempt_at < %s",
                date('Y-m-d H:i:s', strtotime('-7 days')),
            ),
        );

        return ($deleted_count ?: 0) + ($deleted_failed ?: 0);
    }

    /**
     * Cleanup old logs
     */
    private function cleanup_old_logs(): int
    {
        // Clean up any log files if stored in database
        // This would depend on the Logger implementation
        return 0;
    }

    /**
     * Cleanup old transients
     */
    private function cleanup_old_transients()
    {
        global $wpdb;

        // Clean expired DpemailWP transients
        $deleted_count = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options}
                WHERE option_name LIKE %s
                AND option_value < %d",
                '_transient_timeout_dpemail_%',
                time(),
            ),
        );

        return $deleted_count ?: 0;
    }

    /**
     * Set execution environment for background processing
     */
    private function set_execution_environment(): void
    {
        // Increase memory limit
        if (\function_exists('ini_set')) {
            ini_set('memory_limit', $this->memory_limit);
        }

        // Set time limit
        if (\function_exists('set_time_limit')) {
            set_time_limit($this->max_execution_time);
        }

        // Ignore user abort
        if (\function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }
    }

    /**
     * Check if processing should stop
     */
    private function should_stop_processing(int $start_time)
    {
        $elapsed_time = time() - $start_time;
        $memory_usage = memory_get_usage(true);
        $memory_limit_bytes = $this->convert_memory_limit_to_bytes($this->memory_limit);

        // Stop if time limit reached
        if ($elapsed_time >= ($this->max_execution_time - 5)) { // 5 second buffer
            return true;
        }
        // Stop if memory usage is too high
        // 90% of limit
        return $memory_usage >= ($memory_limit_bytes * 0.9);
    }

    /**
     * Convert memory limit string to bytes
     */
    private function convert_memory_limit_to_bytes($memory_limit): int
    {
        $unit = strtolower(substr((string) $memory_limit, -1));
        $value = (int) substr((string) $memory_limit, 0, -1);

        return match ($unit) {
            'g' => $value * 1024 * 1024 * 1024,
            'm' => $value * 1024 * 1024,
            'k' => $value * 1024,
            default => $value,
        };
    }

    /**
     * Log email event
     */
    private function log_email_event(string $event_type, $queue_item, $api_result): void
    {
        global $wpdb;

        $events_table = TableResolver::get('events');

        $event_data = [
            'queue_id' => $queue_item->id,
            'newsletter_id' => $queue_item->newsletter_id,
            'recipient_name' => $queue_item->recipient_name,
        ];

        if (isset($api_result['email_id'])) {
            $event_data['email_id'] = $api_result['email_id'];
        }

        $wpdb->insert($events_table, [
            'email_id' => $api_result['email_id'] ?? wp_generate_uuid4(),
            'event_type' => $event_type,
            'event_data' => wp_json_encode($event_data),
            'recipient' => $queue_item->recipient_email,
            'subject' => '', // Would be filled from newsletter
            'created_at' => current_time('mysql'),
        ]);
    }

    /**
     * AJAX handler for manual queue processing
     */
    public function ajax_process_queue(): void
    {
        check_ajax_referer('emailit_process_queue', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }

        $this->process_email_queue();

        wp_send_json_success(['message' => 'Queue processing completed']);
    }

    /**
     * AJAX handler for manual workflow processing
     */
    public function ajax_process_workflows(): void
    {
        check_ajax_referer('emailit_process_workflows', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }

        $this->process_workflows();

        wp_send_json_success(['message' => 'Workflow processing completed']);
    }

    /**
     * Get processing statistics
     */
    public function get_processing_statistics(): array
    {
        global $wpdb;

        $queue_table = TableResolver::get('queue');

        return [
            'queue' => [
                'pending' => $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'"),
                'processing' => $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'processing'"),
                'sent' => $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'sent' AND sent_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)"),
                'failed' => $wpdb->get_var("SELECT COUNT(*) FROM $queue_table WHERE status = 'failed'"),
            ],
            'workflows' => [
                'active' => $wpdb->get_var('SELECT COUNT(*) FROM ' . TableResolver::get('workflow_triggers') . " WHERE status = 'active'"),
                'completed_today' => $wpdb->get_var('SELECT COUNT(*) FROM ' . TableResolver::get('workflow_triggers') . " WHERE status = 'completed' AND completed_at >= CURDATE()"),
            ],
        ];
    }
}
