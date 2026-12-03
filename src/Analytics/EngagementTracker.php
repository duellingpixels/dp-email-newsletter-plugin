<?php

declare(strict_types=1);

namespace DpemailWP\Analytics;

use DpemailWP\Subscriber\Manager;
use DpemailWP\Utils\Logger;

class EngagementTracker
{
    private \DpemailWP\Utils\Logger $logger;
    private \DpemailWP\Subscriber\Manager $subscriber_manager;

    public function __construct()
    {
        $this->logger = new Logger();
        $this->subscriber_manager = new Manager();

        // Set up tracking hooks
        $this->setup_tracking_hooks();

        // Schedule analytics processing
        add_action('dpemail_process_analytics', $this->process_analytics(...));

        if (!wp_next_scheduled('dpemail_process_analytics')) {
            wp_schedule_event(time(), 'hourly', 'dpemail_process_analytics');
        }
    }

    /**
     * Set up tracking hooks
     */
    private function setup_tracking_hooks(): void
    {
        // Email tracking endpoints
        add_action('wp_ajax_dpemail_track_open', $this->track_email_open(...));
        add_action('wp_ajax_nopriv_dpemail_track_open', $this->track_email_open(...));

        add_action('wp_ajax_dpemail_track_click', $this->track_email_click(...));
        add_action('wp_ajax_nopriv_dpemail_track_click', $this->track_email_click(...));

        // Webhook handlers for email events
        add_action('dpemail_webhook_opened', $this->handle_email_opened(...));
        add_action('dpemail_webhook_clicked', $this->handle_email_clicked(...));
        add_action('dpemail_webhook_bounced', $this->handle_email_bounced(...));
        add_action('dpemail_webhook_unsubscribed', $this->handle_email_unsubscribed(...));

        // Website behavior tracking
        add_action('wp_footer', $this->add_tracking_pixel(...));
        add_action('wp_head', $this->add_analytics_script(...));
    }

    /**
     * Track email open
     */
    public function track_email_open(): void
    {
        $email_id = sanitize_text_field(wp_unslash($_GET['email_id'] ?? ''));
        $subscriber_email = sanitize_email(wp_unslash($_GET['email'] ?? ''));

        if (empty($email_id) || empty($subscriber_email)) {
            wp_die('Invalid tracking parameters');
        }

        $this->record_engagement_event('opened', [
            'email_id' => $email_id,
            'subscriber_email' => $subscriber_email,
            'user_agent' => $this->get_server_value('HTTP_USER_AGENT'),
            'ip_address' => $this->get_client_ip(),
            'timestamp' => current_time('mysql'),
        ]);

        // Return 1x1 transparent pixel
        header('Content-Type: image/png');
        echo base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
        exit;
    }

    /**
     * Build a signed click-tracking URL. All click links in outbound emails must
     * be generated through this method so the HMAC in track_email_click() validates.
     */
    public static function build_click_url(string $email_id, string $subscriber_email, string $url): string
    {
        $sig = wp_hash($email_id . '|' . $subscriber_email . '|' . $url);

        return add_query_arg([
            'action'   => 'dpemail_track_click',
            'email_id' => rawurlencode($email_id),
            'email'    => rawurlencode($subscriber_email),
            'url'      => rawurlencode($url),
            'sig'      => $sig,
        ], admin_url('admin-ajax.php'));
    }

    /**
     * Track email click
     */
    public function track_email_click(): void
    {
        $email_id         = sanitize_text_field(wp_unslash($_GET['email_id'] ?? ''));
        $subscriber_email = sanitize_email(wp_unslash($_GET['email'] ?? ''));
        $link_url         = esc_url_raw(wp_unslash($_GET['url'] ?? ''));
        $link_type        = sanitize_key(wp_unslash($_GET['type'] ?? ''));
        $provided_sig     = sanitize_text_field(wp_unslash($_GET['sig'] ?? ''));

        if (empty($email_id) || empty($subscriber_email)) {
            wp_die('Invalid tracking parameters', '', ['response' => 400]);
        }

        // Honeypot links are unsigned by design — they must never be clicked by humans
        // (bots won't have a valid sig either). Still require email_id for attribution.
        if ($link_type === 'honeypot') {
            $this->handle_honeypot_click($this->get_client_ip(), $email_id);
            header('Content-Type: image/gif');
            echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true);
            exit;
        }

        if (empty($link_url)) {
            wp_die('Invalid tracking parameters', '', ['response' => 400]);
        }

        // Verify HMAC so the redirect target cannot be attacker-controlled
        $expected_sig = wp_hash($email_id . '|' . $subscriber_email . '|' . $link_url);
        if (!hash_equals($expected_sig, $provided_sig)) {
            wp_die('Invalid tracking link', '', ['response' => 403]);
        }

        $this->record_engagement_event('clicked', [
            'email_id'         => $email_id,
            'subscriber_email' => $subscriber_email,
            'link_url'         => $link_url,
            'user_agent'       => $this->get_server_value('HTTP_USER_AGENT'),
            'ip_address'       => $this->get_client_ip(),
            'timestamp'        => current_time('mysql'),
        ]);

        wp_redirect($link_url);
        exit;
    }

    /**
     * Flag all events from an IP that triggered the honeypot link as scanner bots.
     * No human clicks a display:none link — zero false positives.
     */
    private function handle_honeypot_click(string $ip, string $email_id): void
    {
        if ($ip === '') {
            return;
        }

        global $wpdb;
        $events_table = \DpemailWP\Database\TableResolver::get('events');

        $wpdb->query($wpdb->prepare(
            "UPDATE $events_table SET is_bot = 1
             WHERE ip_address = %s
               AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)",
            $ip,
        ));

        $this->logger->info('Honeypot triggered — IP flagged as scanner', [
            'ip'       => $ip,
            'email_id' => $email_id,
        ]);
    }

    /**
     * Handle email opened webhook
     */
    public function handle_email_opened($webhook_data): void
    {
        $this->record_engagement_event('opened', $webhook_data);

        // Update subscriber engagement
        $this->update_subscriber_engagement($webhook_data['email'] ?? '', 'opened');
    }

    /**
     * Handle email clicked webhook
     */
    public function handle_email_clicked($webhook_data): void
    {
        $this->record_engagement_event('clicked', $webhook_data);

        // Update subscriber engagement
        $this->update_subscriber_engagement($webhook_data['email'] ?? '', 'clicked');
    }

    /**
     * Handle email bounced webhook
     */
    public function handle_email_bounced($webhook_data): void
    {
        $this->record_engagement_event('bounced', $webhook_data);

        // Update subscriber status if hard bounce
        $bounce_type = $webhook_data['bounce_type'] ?? 'soft';
        if ($bounce_type === 'hard') {
            $this->handle_hard_bounce($webhook_data['email'] ?? '');
        }
    }

    /**
     * Handle email unsubscribed webhook
     */
    public function handle_email_unsubscribed($webhook_data): void
    {
        $this->record_engagement_event('unsubscribed', $webhook_data);

        // Update subscriber status
        $this->handle_unsubscribe($webhook_data['email'] ?? '');
    }

    /**
     * Record engagement event
     */
    private function record_engagement_event(string $event_type, $data): void
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');

        $ip = $data['ip_address'] ?? '';
        $is_bot = ($ip !== '' && $this->is_scanner_ip($ip)) ? 1 : 0;

        $event_data = [
            'email_id' => $data['email_id'] ?? wp_generate_uuid4(),
            'event_type' => $event_type,
            'event_data' => wp_json_encode($data),
            'recipient' => $data['subscriber_email'] ?? $data['email'] ?? $data['recipient'] ?? '',
            'subject' => $data['subject'] ?? '',
            'ip_address' => $ip,
            'is_bot' => $is_bot,
            'created_at' => $data['timestamp'] ?? current_time('mysql'),
        ];

        $result = $wpdb->insert($events_table, $event_data);

        if ($result) {
            $insert_id = $wpdb->insert_id;

            if ($event_type === 'clicked' && !$is_bot && $ip !== '') {
                $recipient = $event_data['recipient'];
                $email_id = $event_data['email_id'];
                $confidence = $this->assign_click_confidence($recipient, $ip, $email_id);
                $wpdb->update($events_table, ['click_confidence' => $confidence], ['id' => $insert_id]);
            }

            $this->logger->info('Engagement event recorded', [
                'event_type' => $event_type,
                'email_id' => $data['email_id'] ?? '',
                'recipient' => $data['subscriber_email'] ?? $data['email'] ?? $data['recipient'] ?? '',
            ]);

            // Trigger action for other systems
            do_action('dpemail_engagement_recorded', $event_type, $data);
        }
    }

    /**
     * Update subscriber engagement
     */
    private function update_subscriber_engagement($email, string $event_type): void
    {
        if (empty($email)) {
            return;
        }

        $subscriber = $this->subscriber_manager->get_subscriber_by_email($email);

        if (!$subscriber) {
            return;
        }

        // Update last activity
        $this->subscriber_manager->update_subscriber($subscriber->id, [
            'last_activity' => current_time('mysql'),
        ]);

        // Update engagement score
        $score_increase = 0;
        switch ($event_type) {
            case 'opened':
                $score_increase = 1;
                break;
            case 'clicked':
                $score_increase = 3;
                break;
            case 'bounced':
                $score_increase = -2;
                break;
            case 'unsubscribed':
                $score_increase = -5;
                break;
        }

        if ($score_increase !== 0) {
            $this->update_engagement_score($subscriber->id, $score_increase);
        }
    }

    /**
     * Update engagement score
     */
    private function update_engagement_score($subscriber_id, int $change): void
    {
        global $wpdb;

        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');

        $wpdb->query(
            $wpdb->prepare(
                "UPDATE $subscribers_table
                SET engagement_score = GREATEST(0, engagement_score + %d),
                    updated_at = %s
                WHERE id = %d",
                $change,
                current_time('mysql'),
                $subscriber_id,
            ),
        );
    }

    /**
     * Handle hard bounce
     */
    private function handle_hard_bounce($email): void
    {
        $subscriber = $this->subscriber_manager->get_subscriber_by_email($email);

        if ($subscriber && $subscriber->status !== 'bounced') {
            $this->subscriber_manager->update_subscriber($subscriber->id, [
                'status' => 'bounced',
            ]);

            $this->logger->warning('Subscriber marked as bounced', [
                'email' => $email,
                'subscriber_id' => $subscriber->id,
            ]);
        }
    }

    /**
     * Handle unsubscribe
     */
    private function handle_unsubscribe($email): void
    {
        $subscriber = $this->subscriber_manager->get_subscriber_by_email($email);

        if ($subscriber && $subscriber->status !== 'unsubscribed') {
            $this->subscriber_manager->update_subscriber($subscriber->id, [
                'status' => 'unsubscribed',
            ]);

            $this->logger->info('Subscriber unsubscribed', [
                'email' => $email,
                'subscriber_id' => $subscriber->id,
            ]);
        }
    }

    /**
     * Get engagement metrics for time period
     */
    public function get_engagement_metrics($days = 30, array $filters = []): array
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');
        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        $where_conditions = ['created_at >= %s'];
        $query_params = [$cutoff_date];

        // Apply filters
        if (isset($filters['email_type'])) {
            $where_conditions[] = "JSON_EXTRACT(event_data, '$.email_type') = %s";
            $query_params[] = $filters['email_type'];
        }

        if (isset($filters['campaign_id'])) {
            $where_conditions[] = "JSON_EXTRACT(event_data, '$.campaign_id') = %s";
            $query_params[] = $filters['campaign_id'];
        }

        $where_sql = implode(' AND ', $where_conditions);

        // Get event counts by type (exclude bot events from engagement metrics)
        $event_counts = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT event_type, COUNT(*) as count, COUNT(DISTINCT recipient) as unique_recipients
                FROM $events_table
                WHERE $where_sql AND is_bot = 0
                GROUP BY event_type
                ORDER BY count DESC",
                $query_params,
            ),
        );

        // Get total sent emails
        $sent_count = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM $events_table
                WHERE event_type = 'sent' AND $where_sql",
                $query_params,
            ),
        );

        // Calculate rates
        $metrics = [
            'sent' => (int) $sent_count,
            'events' => [],
            'rates' => [],
        ];

        foreach ($event_counts as $event) {
            $metrics['events'][$event->event_type] = [
                'count' => (int) $event->count,
                'unique_recipients' => (int) $event->unique_recipients,
            ];

            // Rate uses unique recipients (not raw event count) as numerator
            if ($sent_count > 0) {
                $metrics['rates'][$event->event_type] = round(($event->unique_recipients / $sent_count) * 100, 2);
            }
        }

        return $metrics;
    }

    /**
     * Get subscriber engagement history
     */
    public function get_subscriber_engagement_history($subscriber_id, $days = 90): false|array
    {
        global $wpdb;

        $subscriber = $this->subscriber_manager->get_subscriber($subscriber_id);

        if (!$subscriber) {
            return false;
        }

        $events_table = \DpemailWP\Database\TableResolver::get('events');
        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        $events = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT event_type, event_data, created_at
                FROM $events_table
                WHERE recipient = %s
                AND created_at >= %s
                ORDER BY created_at DESC",
                $subscriber->email,
                $cutoff_date,
            ),
        );

        return [
            'subscriber' => $subscriber,
            'events' => $events,
            'summary' => $this->calculate_engagement_summary($events),
        ];
    }

    /**
     * Calculate engagement summary
     */
    private function calculate_engagement_summary($events): array
    {
        $summary = [
            'total_events' => \count($events),
            'event_counts' => [],
            'last_engagement' => null,
            'engagement_score' => 0,
        ];

        foreach ($events as $event) {
            $event_type = $event->event_type;
            $summary['event_counts'][$event_type] = ($summary['event_counts'][$event_type] ?? 0) + 1;

            // Track last engagement (excluding sent events)
            if ($event_type !== 'sent' && !$summary['last_engagement']) {
                $summary['last_engagement'] = $event->created_at;
            }

            // Calculate engagement score
            switch ($event_type) {
                case 'opened':
                    $summary['engagement_score'] += 1;
                    break;
                case 'clicked':
                    $summary['engagement_score'] += 3;
                    break;
                case 'bounced':
                    $summary['engagement_score'] -= 2;
                    break;
                case 'unsubscribed':
                    $summary['engagement_score'] -= 5;
                    break;
            }
        }

        return $summary;
    }

    /**
     * Get campaign performance by newsletter post ID.
     *
     * Sent events store newsletter_id in event_data. All engagement events
     * (opened, clicked, bounced) share the same email_id as the sent event
     * for that recipient, so we link via email_id.
     */
    public function get_campaign_performance($campaign_id): array
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');

        $empty = [
            'campaign_id'    => $campaign_id,
            'metrics'        => ['sent' => 0, 'opened' => 0, 'clicked' => 0, 'bounced' => 0, 'unsubscribed' => 0],
            'unique_metrics' => ['sent' => 0, 'opened' => 0, 'clicked' => 0, 'bounced' => 0, 'unsubscribed' => 0],
            'rates'          => ['open_rate' => 0, 'click_rate' => 0, 'bounce_rate' => 0, 'unsubscribe_rate' => 0],
        ];

        // Collect all email_ids for this newsletter's sent events
        $email_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT email_id
            FROM $events_table
            WHERE event_type = 'sent'
              AND JSON_UNQUOTE(JSON_EXTRACT(event_data, '$.newsletter_id')) = %s",
            (string) $campaign_id,
        ));

        if (empty($email_ids)) {
            return $empty;
        }

        $placeholders = implode(',', array_fill(0, \count($email_ids), '%s'));

        // Single query: sent counts unfiltered; engagement counts exclude bots
        $performance = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    event_type,
                    COUNT(*) as count,
                    COUNT(DISTINCT recipient) as unique_recipients
                FROM $events_table
                WHERE email_id IN ($placeholders)
                  AND (event_type = 'sent' OR is_bot = 0)
                GROUP BY event_type",
                $email_ids,
            ),
        );

        $metrics        = ['sent' => 0, 'opened' => 0, 'clicked' => 0, 'bounced' => 0, 'unsubscribed' => 0];
        $unique_metrics = ['sent' => 0, 'opened' => 0, 'clicked' => 0, 'bounced' => 0, 'unsubscribed' => 0];

        foreach ($performance as $stat) {
            if (array_key_exists($stat->event_type, $metrics)) {
                $metrics[$stat->event_type]        = (int) $stat->count;
                $unique_metrics[$stat->event_type] = (int) $stat->unique_recipients;
            }
        }

        // Bounces and unsubscribes arrive via webhooks whose email_id may not match
        // the sent event (different API field names). Fall back to queue-recipient join,
        // which matches any event from a recipient who was in this newsletter's queue.
        $queue_table = \DpemailWP\Database\TableResolver::get('queue');

        foreach (['bounced', 'unsubscribed'] as $webhook_type) {
            if ($unique_metrics[$webhook_type] === 0) {
                $queue_count = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(DISTINCT e.recipient)
                    FROM $events_table e
                    INNER JOIN $queue_table q ON q.recipient_email = e.recipient
                    WHERE q.newsletter_id = %d
                      AND e.event_type = %s",
                    (int) $campaign_id,
                    $webhook_type,
                ));
                if ($queue_count > 0) {
                    $unique_metrics[$webhook_type] = $queue_count;
                    $metrics[$webhook_type]        = $queue_count;
                }
            }
        }

        $sent             = $unique_metrics['sent'];
        $open_rate        = $sent > 0 ? round(($unique_metrics['opened']      / $sent) * 100, 2) : 0;
        $click_rate       = $sent > 0 ? round(($unique_metrics['clicked']     / $sent) * 100, 2) : 0;
        $bounce_rate      = $sent > 0 ? round(($unique_metrics['bounced']     / $sent) * 100, 2) : 0;
        $unsubscribe_rate = $sent > 0 ? round(($unique_metrics['unsubscribed']/ $sent) * 100, 2) : 0;

        return [
            'campaign_id'    => $campaign_id,
            'metrics'        => $metrics,
            'unique_metrics' => $unique_metrics,
            'rates'          => [
                'open_rate'        => $open_rate,
                'click_rate'       => $click_rate,
                'bounce_rate'      => $bounce_rate,
                'unsubscribe_rate' => $unsubscribe_rate,
            ],
        ];
    }

    /**
     * Process analytics (scheduled task)
     */
    public function process_analytics(): void
    {
        // Update engagement scores based on recent activity
        $this->update_engagement_scores();

        // Flag IPs exhibiting scanner-like behaviour (3+ recipients in 24h)
        $this->flag_behavioral_scanners();

        // Clean up old tracking data
        $this->cleanup_old_events();

        // Generate analytics cache
        $this->generate_analytics_cache();

        $this->logger->info('Analytics processing completed');
    }

    /**
     * Update engagement scores for all subscribers
     */
    private function update_engagement_scores(): void
    {
        global $wpdb;

        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');
        $events_table = \DpemailWP\Database\TableResolver::get('events');

        // Calculate engagement scores based on last 90 days
        $cutoff_date = date('Y-m-d H:i:s', strtotime('-90 days'));

        $score_updates = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    s.id,
                    s.email,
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
                LEFT JOIN $events_table e ON s.email = e.recipient AND e.created_at >= %s AND e.is_bot = 0
                GROUP BY s.id, s.email",
                $cutoff_date,
            ),
        );

        foreach ($score_updates as $update) {
            $new_score = max(0, $update->calculated_score); // Ensure non-negative

            $wpdb->update(
                $subscribers_table,
                ['engagement_score' => $new_score],
                ['id' => $update->id],
            );
        }

        $this->logger->debug('Updated engagement scores', [
            'subscribers_processed' => \count($score_updates),
        ]);
    }

    /**
     * Clean up old events
     */
    private function cleanup_old_events(): void
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');
        $retention_days = apply_filters('dpemail_analytics_retention_days', 365);

        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$retention_days} days"));

        $deleted_count = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM $events_table WHERE created_at < %s",
                $cutoff_date,
            ),
        );

        if ($deleted_count > 0) {
            $this->logger->info('Cleaned up old analytics events', [
                'deleted_count' => $deleted_count,
                'retention_days' => $retention_days,
            ]);
        }
    }

    /**
     * Generate analytics cache
     */
    private function generate_analytics_cache(): void
    {
        // Cache frequently accessed metrics
        $cache_data = [
            'last_30_days' => $this->get_engagement_metrics(30),
            'last_7_days' => $this->get_engagement_metrics(7),
            'trending' => $this->get_trending_metrics(7),
        ];

        update_option('dpemail_analytics_cache', $cache_data, false);
        update_option('dpemail_analytics_cache_timestamp', time(), false);
    }

    /**
     * Get cached analytics data
     */
    public function get_cached_analytics()
    {
        $cache_timestamp = get_option('dpemail_analytics_cache_timestamp', 0);
        $cache_age = time() - $cache_timestamp;

        // Cache for 1 hour
        if ($cache_age < 3600) {
            return get_option('dpemail_analytics_cache', []);
        }

        return false;
    }

    /**
     * Get trending metrics for comparison
     */
    public function get_trending_metrics($days = 7): array
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');

        // Get current period metrics
        $current_period = $this->get_engagement_metrics($days);

        // Get previous period metrics for comparison
        $previous_start = date('Y-m-d H:i:s', strtotime('-' . ($days * 2) . ' days'));
        $previous_end = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        $previous_counts = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT event_type, COUNT(DISTINCT recipient) as count
                FROM $events_table
                WHERE created_at BETWEEN %s AND %s
                  AND is_bot = 0
                GROUP BY event_type",
                $previous_start,
                $previous_end,
            ),
            OBJECT_K,
        );

        $previous_period = [
            'sent'          => isset($previous_counts['sent']) ? $previous_counts['sent']->count : 0,
            'delivered'     => isset($previous_counts['delivered']) ? $previous_counts['delivered']->count : 0,
            'opened'        => isset($previous_counts['opened']) ? $previous_counts['opened']->count : 0,
            'clicked'       => isset($previous_counts['clicked']) ? $previous_counts['clicked']->count : 0,
            'bounced'       => isset($previous_counts['bounced']) ? $previous_counts['bounced']->count : 0,
            'unsubscribed'  => isset($previous_counts['unsubscribed']) ? $previous_counts['unsubscribed']->count : 0,
        ];

        // Rates use unique recipients (not raw counts) consistent with get_engagement_metrics()
        $current_sent = $current_period['sent'];
        $current_rates = [
            'open_rate'   => $current_sent > 0 ? ($current_period['events']['opened']['unique_recipients'] ?? 0) / $current_sent * 100 : 0,
            'click_rate'  => $current_sent > 0 ? ($current_period['events']['clicked']['unique_recipients'] ?? 0) / $current_sent * 100 : 0,
            'bounce_rate' => $current_sent > 0 ? ($current_period['events']['bounced']['unique_recipients'] ?? 0) / $current_sent * 100 : 0,
        ];

        $previous_rates = [
            'open_rate' => $previous_period['sent'] > 0 ? ($previous_period['opened'] / $previous_period['sent']) * 100 : 0,
            'click_rate' => $previous_period['sent'] > 0 ? ($previous_period['clicked'] / $previous_period['sent']) * 100 : 0,
            'bounce_rate' => $previous_period['sent'] > 0 ? ($previous_period['bounced'] / $previous_period['sent']) * 100 : 0,
        ];

        // Calculate trends (percentage change)
        $trends = [];
        foreach ($current_rates as $metric => $current_value) {
            $previous_value = $previous_rates[$metric];

            if ($previous_value > 0) {
                $trends[$metric] = (($current_value - $previous_value) / $previous_value) * 100;
            } else {
                $trends[$metric] = $current_value > 0 ? 100 : 0;
            }
        }

        return [
            'current_period' => $current_period,
            'previous_period' => $previous_period,
            'current_rates' => $current_rates,
            'previous_rates' => $previous_rates,
            'trends' => $trends,
        ];
    }

    /**
     * Add tracking pixel to website
     */
    public function add_tracking_pixel(): void
    {
        // Tracking pixel removed — no server-side handler exists for dpemail_track_page_view
        // and exposing user data in IMG src URLs is a privacy risk. Use the JS analytics
        // script (add_analytics_script) instead for page-view tracking.
    }

    /**
     * Add analytics tracking script
     */
    public function add_analytics_script(): void
    {
        if (!is_user_logged_in() || is_admin()) {
            return;
        }

        $user = wp_get_current_user();
        ?>
        <script>
        (function() {
            window.dpemailAnalytics = {
                userId: <?php echo (int) $user->ID; ?>,
                trackEvent: function(event, data) {
                    fetch('<?php echo admin_url('admin-ajax.php'); ?>', {
                        method: 'POST',
                        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                        body: new URLSearchParams({
                            action: 'dpemail_track_behavior',
                            nonce: '<?php echo wp_create_nonce('dpemail_track_behavior'); ?>',
                            event: event,
                            data: JSON.stringify(data)
                        })
                    });
                }
            };
        })();
        </script>
        <?php
    }

    /**
     * Detect known email security scanner IPs via published vendor subnet lists.
     * Vendors that deliberately withhold their IP ranges (Proofpoint, Mimecast, Barracuda)
     * are caught instead by the behavioural heuristic and honeypot layers.
     */
    private function is_scanner_ip(string $ip): bool
    {
        $scanner_subnets = [
            // Microsoft Defender for Office 365 / Exchange Online Protection (Safe Links)
            '4.192.0.0/10',
            '48.208.0.0/12',
            '68.218.0.0/15',
            '57.155.0.0/16',

            // Broadcom / Symantec Email Security.cloud (source: published Subnet_IP.pdf)
            '216.82.240.0/20',
            '67.219.240.0/20',
            '85.158.136.0/21',
            '95.131.104.0/21',
            '46.226.48.0/21',
            '117.120.16.0/21',
            '193.109.254.0/23',
            '194.106.220.0/23',
            '195.245.230.0/23',
            '103.9.96.0/22',

            // Fortinet FortiMail (confirmed via ARIN, ASN 33775)
            '154.52.0.0/16',
        ];
        foreach ($scanner_subnets as $subnet) {
            if ($this->ip_in_cidr($ip, $subnet)) {
                return true;
            }
        }
        return false;
    }

    private function ip_in_cidr(string $ip, string $cidr): bool
    {
        [$subnet, $prefix] = explode('/', $cidr);
        $ip_long     = ip2long($ip);
        $subnet_long = ip2long($subnet);
        if ($ip_long === false || $subnet_long === false) {
            return false;
        }
        $mask = ~((1 << (32 - (int) $prefix)) - 1);
        return ($ip_long & $mask) === ($subnet_long & $mask);
    }

    /**
     * Assign click confidence tier based on recipient behaviour and IP context
     */
    private function assign_click_confidence(string $recipient, string $ip, string $email_id): string
    {
        global $wpdb;
        $events_table = \DpemailWP\Database\TableResolver::get('events');

        // Count how many times this recipient has clicked in this email (including current insert)
        $own_clicks = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $events_table
             WHERE event_type = 'clicked' AND recipient = %s
               AND email_id = %s AND is_bot = 0",
            $recipient,
            $email_id,
        ));

        if ($own_clicks >= 2) {
            return 'high';
        }

        // How many other distinct recipients has this IP clicked for in the last 7 days?
        $other_recipients = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT recipient) FROM $events_table
             WHERE event_type = 'clicked' AND ip_address = %s AND recipient != %s
               AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)",
            $ip,
            $recipient,
        ));

        return $other_recipients >= 1 ? 'low' : 'medium';
    }

    /**
     * Retroactively flag IPs that clicked for 3+ distinct recipients in 24h (unlisted scanners)
     */
    private function flag_behavioral_scanners(): void
    {
        global $wpdb;
        $events_table = \DpemailWP\Database\TableResolver::get('events');

        $scanner_ips = $wpdb->get_col(
            "SELECT ip_address
            FROM $events_table
            WHERE event_type = 'clicked'
              AND ip_address IS NOT NULL AND ip_address != ''
              AND is_bot = 0
              AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
            GROUP BY ip_address
            HAVING COUNT(DISTINCT recipient) >= 3",
        );

        if (empty($scanner_ips)) {
            return;
        }

        foreach ($scanner_ips as $ip) {
            $wpdb->query($wpdb->prepare(
                "UPDATE $events_table SET is_bot = 1
                WHERE ip_address = %s
                  AND event_type IN ('clicked', 'opened')
                  AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)",
                $ip,
            ));
        }

        $this->logger->info('Flagged behavioral scanner IPs', ['ip_count' => \count($scanner_ips)]);
    }

    /**
     * Get click confidence breakdown for the given period
     */
    public function get_click_quality_breakdown(int $days = 30): array
    {
        global $wpdb;
        $events_table = \DpemailWP\Database\TableResolver::get('events');
        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        $results = $wpdb->get_results($wpdb->prepare(
            "SELECT click_confidence, COUNT(DISTINCT recipient) as count
            FROM $events_table
            WHERE event_type = 'clicked'
              AND is_bot = 0
              AND created_at >= %s
              AND click_confidence IS NOT NULL
            GROUP BY click_confidence",
            $cutoff_date,
        ));

        $breakdown = ['high' => 0, 'medium' => 0, 'low' => 0];
        foreach ($results as $row) {
            if (isset($breakdown[$row->click_confidence])) {
                $breakdown[$row->click_confidence] = (int) $row->count;
            }
        }
        return $breakdown;
    }

    /**
     * Get client IP address
     */
    private function get_client_ip()
    {
        $ip_keys = ['HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'];
        foreach ($ip_keys as $key) {
            $server_value = $this->get_server_value($key);
            if ($server_value !== '') {
                foreach (explode(',', $server_value) as $ip) {
                    $ip = trim($ip);
                    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                        return $ip;
                    }
                }
            }
        }

        return $this->get_server_value('REMOTE_ADDR');
    }

    private function get_server_value(string $key): string
    {
        if (!isset($_SERVER[$key])) {
            return '';
        }

        return sanitize_text_field(wp_unslash((string) $_SERVER[$key]));
    }
}
