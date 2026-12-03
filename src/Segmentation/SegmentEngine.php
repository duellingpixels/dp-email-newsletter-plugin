<?php

declare(strict_types=1);

namespace DpemailWP\Segmentation;

use DpemailWP\Database\TableResolver;
use DpemailWP\Subscriber\Manager;
use DpemailWP\Utils\Logger;

class SegmentEngine
{
    private Logger $logger;
    private Manager $subscriber_manager;

    public function __construct()
    {
        $this->logger = new Logger();
        $this->subscriber_manager = new Manager();

        // Schedule segment recalculation
        add_action('dpemail_recalculate_segments', $this->recalculate_all_segments(...));

        if (!wp_next_scheduled('dpemail_recalculate_segments')) {
            wp_schedule_event(time(), 'hourly', 'dpemail_recalculate_segments');
        }

        // Hook into subscriber changes for real-time updates
        add_action('dpemail_subscriber_created', $this->update_segments_for_subscriber(...), 10, 2);
        add_action('dpemail_subscriber_updated', $this->update_segments_for_subscriber(...), 10, 2);
        add_action('woocommerce_order_status_completed', $this->update_segments_for_order(...), 10, 2);
    }

    /**
     * Create a new segment
     */
    public function create_segment($name, $conditions, $options = [])
    {
        global $wpdb;

        $segments_table = TableResolver::get('segments');

        $segment_data = [
            'name' => sanitize_text_field($name),
            'slug' => sanitize_title($name),
            'description' => $options['description'] ?? '',
            'conditions' => wp_json_encode($conditions),
            'type' => $options['type'] ?? 'dynamic',
            'is_active' => 1,
        ];

        // Ensure unique slug
        $original_slug = $segment_data['slug'];
        $counter = 1;
        while ($this->slug_exists($segment_data['slug'])) {
            $segment_data['slug'] = $original_slug . '-' . $counter;
            $counter++;
        }

        $result = $wpdb->insert($segments_table, $segment_data);

        if ($result) {
            $segment_id = $wpdb->insert_id;

            // Calculate initial subscriber count
            $this->recalculate_segment($segment_id);

            $this->logger->info('Segment created', [
                'segment_id' => $segment_id,
                'name' => $name,
                'conditions_count' => \count($conditions),
            ]);

            return $segment_id;
        }

        return false;
    }

    /**
     * Update an existing segment
     */
    public function update_segment($segment_id, $data): bool
    {
        global $wpdb;

        $segments_table = TableResolver::get('segments');

        // Add updated timestamp
        $data['updated_at'] = current_time('mysql');

        $result = $wpdb->update(
            $segments_table,
            $data,
            ['id' => $segment_id],
        );

        if ($result !== false) {
            // Recalculate if conditions changed
            if (isset($data['conditions'])) {
                $this->recalculate_segment($segment_id);
            }

            $this->logger->info('Segment updated', [
                'segment_id' => $segment_id,
                'updated_fields' => array_keys($data),
            ]);

            return true;
        }

        return false;
    }

    /**
     * Get segment by ID
     */
    public function get_segment($segment_id)
    {
        global $wpdb;

        $segments_table = TableResolver::get('segments');

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM $segments_table WHERE id = %d",
                $segment_id,
            ),
        );
    }

    /**
     * Get all segments
     */
    public function get_segments($filters = [])
    {
        global $wpdb;

        $segments_table = TableResolver::get('segments');

        $where_clauses = ['1=1'];
        $query_params = [];

        if (isset($filters['type'])) {
            $where_clauses[] = 'type = %s';
            $query_params[] = $filters['type'];
        }

        if (isset($filters['is_active'])) {
            $where_clauses[] = 'is_active = %d';
            $query_params[] = $filters['is_active'];
        }

        $where_sql = implode(' AND ', $where_clauses);
        $order_by = $filters['order_by'] ?? 'name';
        $order_direction = $filters['order_direction'] ?? 'ASC';

        $query = "SELECT * FROM $segments_table WHERE $where_sql ORDER BY $order_by $order_direction";

        if ($query_params !== []) {
            return $wpdb->get_results($wpdb->prepare($query, $query_params));
        }

        return $wpdb->get_results($query);
    }

    /**
     * Get subscribers for a segment
     */
    public function get_segment_subscribers($segment_id, $limit = null, $offset = 0)
    {
        $segment = $this->get_segment($segment_id);

        if (!$segment) {
            return [];
        }

        $conditions = json_decode($segment->conditions, true);

        if (empty($conditions)) {
            return [];
        }

        return $this->query_subscribers_by_conditions($conditions, $limit, $offset);
    }

    /**
     * Check if a subscriber matches segment conditions
     */
    public function subscriber_matches_segment($subscriber_id, $segment_id)
    {
        $segment = $this->get_segment($segment_id);

        if (!$segment) {
            return false;
        }

        $subscriber = $this->subscriber_manager->get_subscriber($subscriber_id);

        if (!$subscriber) {
            return false;
        }

        $conditions = json_decode($segment->conditions, true);

        return $this->evaluate_conditions_for_subscriber($conditions, $subscriber);
    }

    /**
     * Recalculate subscriber count for a segment
     */
    public function recalculate_segment($segment_id)
    {
        $segment = $this->get_segment($segment_id);

        if (!$segment || $segment->type !== 'dynamic') {
            return false;
        }

        $conditions = json_decode($segment->conditions, true);

        if (empty($conditions)) {
            return false;
        }

        $subscriber_count = $this->count_subscribers_by_conditions($conditions);

        global $wpdb;
        $segments_table = TableResolver::get('segments');

        $result = $wpdb->update(
            $segments_table,
            [
                'subscriber_count' => $subscriber_count,
                'last_calculated' => current_time('mysql'),
            ],
            ['id' => $segment_id],
        );

        $this->logger->debug('Recalculated segment', [
            'segment_id' => $segment_id,
            'subscriber_count' => $subscriber_count,
        ]);

        return $result !== false;
    }

    /**
     * Recalculate all active segments
     */
    public function recalculate_all_segments(): void
    {
        $segments = $this->get_segments(['is_active' => 1, 'type' => 'dynamic']);

        foreach ($segments as $segment) {
            $this->recalculate_segment($segment->id);
        }

        $this->logger->info('Recalculated all segments', [
            'segments_processed' => \count($segments),
        ]);
    }

    /**
     * Update segments when subscriber changes
     */
    public function update_segments_for_subscriber($subscriber_id, $subscriber_data): void
    {
        // This is handled by the scheduled recalculation for performance
        // In high-traffic scenarios, individual updates could be expensive

        // Mark segments for recalculation if needed
        update_option('dpemail_segments_needs_recalc', time(), false);
    }

    /**
     * Update segments when order is completed
     */
    public function update_segments_for_order($order_id, $order): void
    {
        $customer_email = $order->get_billing_email();
        $subscriber = $this->subscriber_manager->get_subscriber_by_email($customer_email);

        if ($subscriber) {
            $this->update_segments_for_subscriber($subscriber->id, []);
        }
    }

    /**
     * Query subscribers by conditions
     */
    private function query_subscribers_by_conditions($conditions, $limit = null, $offset = 0)
    {
        global $wpdb;

        $subscribers_table = TableResolver::get('subscribers');
        $query_builder = new SegmentQueryBuilder($wpdb);

        $sql = $query_builder->build_query($conditions, $subscribers_table);

        if ($limit) {
            $sql .= $wpdb->prepare(' LIMIT %d OFFSET %d', $limit, $offset);
        }

        return $wpdb->get_results($sql);
    }

    /**
     * Count subscribers by conditions
     */
    private function count_subscribers_by_conditions($conditions): int
    {
        global $wpdb;

        $subscribers_table = TableResolver::get('subscribers');
        $query_builder = new SegmentQueryBuilder($wpdb);

        $sql = $query_builder->build_count_query($conditions, $subscribers_table);

        return (int) $wpdb->get_var($sql);
    }

    /**
     * Evaluate conditions for a specific subscriber
     */
    private function evaluate_conditions_for_subscriber($conditions, $subscriber)
    {
        $condition_evaluator = new ConditionEvaluator($this->subscriber_manager);

        return $condition_evaluator->evaluate_conditions($conditions, $subscriber);
    }

    /**
     * Check if segment slug exists
     */
    private function slug_exists($slug): bool
    {
        global $wpdb;

        $segments_table = TableResolver::get('segments');

        return $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM $segments_table WHERE slug = %s",
                $slug,
            ),
        ) !== null;
    }

    /**
     * Delete segment
     */
    public function delete_segment($segment_id): bool
    {
        global $wpdb;

        $segments_table = TableResolver::get('segments');

        $result = $wpdb->delete($segments_table, ['id' => $segment_id]);

        if ($result) {
            $this->logger->info('Segment deleted', ['segment_id' => $segment_id]);
            return true;
        }

        return false;
    }

    /**
     * Get pre-built segment templates
     */
    public function get_segment_templates()
    {
        $templates = [
            'high_value_customers' => [
                'name' => 'High Value Customers',
                'description' => 'Customers who have spent more than $500',
                'conditions' => [
                    'operator' => 'AND',
                    'rules' => [
                        [
                            'type' => 'woocommerce_total_spent',
                            'operator' => 'greater_than',
                            'value' => 500,
                        ],
                    ],
                ],
            ],
            'frequent_buyers' => [
                'name' => 'Frequent Buyers',
                'description' => 'Customers with 5 or more orders',
                'conditions' => [
                    'operator' => 'AND',
                    'rules' => [
                        [
                            'type' => 'woocommerce_order_count',
                            'operator' => 'greater_than_or_equal',
                            'value' => 5,
                        ],
                    ],
                ],
            ],
            'recent_customers' => [
                'name' => 'Recent Customers',
                'description' => 'Customers who made a purchase in the last 30 days',
                'conditions' => [
                    'operator' => 'AND',
                    'rules' => [
                        [
                            'type' => 'woocommerce_last_order',
                            'operator' => 'within_days',
                            'value' => 30,
                        ],
                    ],
                ],
            ],
            'cart_abandoners' => [
                'name' => 'Cart Abandoners',
                'description' => 'Users who abandoned cart in last 7 days',
                'conditions' => [
                    'operator' => 'AND',
                    'rules' => [
                        [
                            'type' => 'woocommerce_cart_abandoned',
                            'operator' => 'within_days',
                            'value' => 7,
                        ],
                    ],
                ],
            ],
            'highly_engaged' => [
                'name' => 'Highly Engaged',
                'description' => 'Subscribers with engagement score above 75',
                'conditions' => [
                    'operator' => 'AND',
                    'rules' => [
                        [
                            'type' => 'engagement_score',
                            'operator' => 'greater_than',
                            'value' => 75,
                        ],
                    ],
                ],
            ],
            'inactive_subscribers' => [
                'name' => 'Inactive Subscribers',
                'description' => 'No email engagement in the last 90 days',
                'conditions' => [
                    'operator' => 'AND',
                    'rules' => [
                        [
                            'type' => 'email_engagement',
                            'operator' => 'not_within_days',
                            'value' => 90,
                            'engagement_type' => 'any',
                        ],
                    ],
                ],
            ],
            'vip_customers' => [
                'name' => 'VIP Customers',
                'description' => 'High value + frequent buyers',
                'conditions' => [
                    'operator' => 'AND',
                    'rules' => [
                        [
                            'type' => 'woocommerce_total_spent',
                            'operator' => 'greater_than',
                            'value' => 1000,
                        ],
                        [
                            'type' => 'woocommerce_order_count',
                            'operator' => 'greater_than_or_equal',
                            'value' => 10,
                        ],
                    ],
                ],
            ],
            'new_subscribers' => [
                'name' => 'New Subscribers',
                'description' => 'Subscribers added in the last 30 days',
                'conditions' => [
                    'operator' => 'AND',
                    'rules' => [
                        [
                            'type' => 'subscriber_created',
                            'operator' => 'within_days',
                            'value' => 30,
                        ],
                    ],
                ],
            ],
            'product_category_buyers' => [
                'name' => 'Electronics Buyers',
                'description' => 'Customers who bought electronics products',
                'conditions' => [
                    'operator' => 'AND',
                    'rules' => [
                        [
                            'type' => 'woocommerce_product_category',
                            'operator' => 'contains',
                            'value' => 'electronics', // This would be configurable
                        ],
                    ],
                ],
            ],
            'seasonal_buyers' => [
                'name' => 'Holiday Shoppers',
                'description' => 'Customers who shop during holiday seasons',
                'conditions' => [
                    'operator' => 'OR',
                    'rules' => [
                        [
                            'type' => 'woocommerce_order_date',
                            'operator' => 'date_range',
                            'value' => '11-01,12-31', // November-December
                        ],
                        [
                            'type' => 'woocommerce_order_date',
                            'operator' => 'date_range',
                            'value' => '01-01,02-14', // January-Valentine's
                        ],
                    ],
                ],
            ],
        ];

        return apply_filters('dpemail_segment_templates', $templates);
    }

    /**
     * Create segment from template
     */
    public function create_segment_from_template($template_key, $options = [])
    {
        $templates = $this->get_segment_templates();

        if (!isset($templates[$template_key])) {
            return false;
        }

        $template = $templates[$template_key];
        $name = $options['name'] ?? $template['name'];
        $conditions = $template['conditions'];

        // Allow customization of template conditions
        if (isset($options['conditions'])) {
            $conditions = array_merge_recursive($conditions, $options['conditions']);
        }

        return $this->create_segment($name, $conditions, [
            'description' => $template['description'],
            'type' => 'dynamic',
        ]);
    }

    /**
     * Get segment analytics
     */
    public function get_segment_analytics($segment_id, $days = 30): false|array
    {
        $segment = $this->get_segment($segment_id);

        if (!$segment) {
            return false;
        }

        global $wpdb;

        // Get subscriber count history (if we track it)
        $events_table = TableResolver::get('events');

        // Email engagement for this segment
        $segment_subscribers = $this->get_segment_subscribers($segment_id);
        $subscriber_emails = array_column($segment_subscribers, 'email');

        if ($subscriber_emails === []) {
            return [
                'subscriber_count' => 0,
                'engagement_stats' => [],
                'conversion_stats' => [],
            ];
        }

        $email_placeholders = implode(',', array_fill(0, \count($subscriber_emails), '%s'));
        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        // Email engagement stats
        $engagement_stats = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT event_type, COUNT(*) as count
                FROM $events_table
                WHERE recipient IN ($email_placeholders)
                AND created_at >= %s
                AND event_type IN ('opened', 'clicked', 'bounced', 'unsubscribed')
                GROUP BY event_type",
                array_merge($subscriber_emails, [$cutoff_date]),
            ),
        );

        // WooCommerce conversion stats
        $conversion_stats = [];
        if (class_exists('WooCommerce')) {
            foreach ($segment_subscribers as $subscriber) {
                if ($subscriber->user_id) {
                    $orders = wc_get_orders([
                        'customer_id' => $subscriber->user_id,
                        'status' => ['completed'],
                        'date_created' => '>=' . date('Y-m-d', strtotime("-{$days} days")),
                        'return' => 'ids',
                    ]);

                    if (!empty($orders)) {
                        $conversion_stats['customers_with_orders'] = ($conversion_stats['customers_with_orders'] ?? 0) + 1;
                        $conversion_stats['total_orders'] = ($conversion_stats['total_orders'] ?? 0) + \count($orders);
                    }
                }
            }
        }

        return [
            'subscriber_count' => \count($subscriber_subscribers),
            'engagement_stats' => $engagement_stats,
            'conversion_stats' => $conversion_stats,
            'segment_growth' => $this->calculate_segment_growth($segment_id),
        ];
    }

    /**
     * Calculate segment growth over time
     */
    private function calculate_segment_growth($segment_id): array
    {
        // This would require historical tracking of segment sizes
        // For now, return basic growth indication

        $segment = $this->get_segment($segment_id);
        $current_count = $segment->subscriber_count;

        // Estimate previous count (simplified)
        $growth_estimate = 0;

        return [
            'current_count' => $current_count,
            'estimated_growth' => $growth_estimate,
            'growth_percentage' => 0,
        ];
    }

    /**
     * Export segment subscribers
     */
    public function export_segment_subscribers($segment_id, $format = 'csv')
    {
        $subscribers = $this->get_segment_subscribers($segment_id);

        if (empty($subscribers)) {
            return false;
        }

        return match ($format) {
            'csv' => $this->export_to_csv($subscribers),
            'json' => wp_json_encode($subscribers),
            default => false,
        };
    }

    /**
     * Export subscribers to CSV format
     */
    private function export_to_csv($subscribers): string|false
    {
        // CSV headers
        $headers = ['ID', 'Email', 'First Name', 'Last Name', 'Status', 'Source', 'Created At', 'Engagement Score'];
        $csv_content = $this->to_csv_line($headers);

        // CSV data
        foreach ($subscribers as $subscriber) {
            $row = [
                $subscriber->id,
                $subscriber->email,
                $subscriber->first_name,
                $subscriber->last_name,
                $subscriber->status,
                $subscriber->source,
                $subscriber->created_at,
                $subscriber->engagement_score,
            ];
            $csv_content .= $this->to_csv_line($row);
        }

        return $csv_content;
    }

    /**
     * Convert a CSV field list into one RFC4180-compatible line.
     *
     * @param array<int, scalar|null> $fields
     */
    private function to_csv_line(array $fields): string
    {
        $escaped = array_map(
            static function ($value): string {
                $string_value = (string) ($value ?? '');
                $string_value = str_replace('"', '""', $string_value);
                return '"' . $string_value . '"';
            },
            $fields,
        );

        return implode(',', $escaped) . "\r\n";
    }
}
