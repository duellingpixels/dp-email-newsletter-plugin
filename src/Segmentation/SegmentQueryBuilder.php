<?php

declare(strict_types=1);

namespace DpemailWP\Segmentation;

use DpemailWP\Database\TableResolver;

class SegmentQueryBuilder
{
    public function __construct(private $wpdb) {}

    /**
     * Build SQL query for segment conditions
     */
    public function build_query($conditions, $subscribers_table)
    {
        $base_query = "SELECT DISTINCT s.* FROM $subscribers_table s";
        $joins = [];
        $where_conditions = [];
        $query_params = [];

        $this->process_conditions($conditions, $joins, $where_conditions, $query_params, 's');

        // Add joins
        if (!empty($joins)) {
            $base_query .= ' ' . implode(' ', array_unique($joins));
        }

        // Add where conditions
        if (!empty($where_conditions)) {
            $base_query .= ' WHERE ' . implode(' AND ', $where_conditions);
        }

        $base_query .= ' ORDER BY s.created_at DESC';

        if (!empty($query_params)) {
            return $this->wpdb->prepare($base_query, $query_params);
        }

        return $base_query;
    }

    /**
     * Build count query for segment conditions
     */
    public function build_count_query($conditions, $subscribers_table)
    {
        $base_query = "SELECT COUNT(DISTINCT s.id) FROM $subscribers_table s";
        $joins = [];
        $where_conditions = [];
        $query_params = [];

        $this->process_conditions($conditions, $joins, $where_conditions, $query_params, 's');

        // Add joins
        if (!empty($joins)) {
            $base_query .= ' ' . implode(' ', array_unique($joins));
        }

        // Add where conditions
        if (!empty($where_conditions)) {
            $base_query .= ' WHERE ' . implode(' AND ', $where_conditions);
        }

        if (!empty($query_params)) {
            return $this->wpdb->prepare($base_query, $query_params);
        }

        return $base_query;
    }

    /**
     * Process conditions recursively
     */
    private function process_conditions($conditions, &$joins, array &$where_conditions, &$query_params, $table_alias): void
    {
        $operator = $conditions['operator'] ?? 'AND';
        $rules = $conditions['rules'] ?? [];

        if (empty($rules)) {
            return;
        }

        $group_conditions = [];

        foreach ($rules as $rule) {
            if (isset($rule['rules'])) {
                // Nested condition group
                $nested_conditions = [];
                $this->process_conditions($rule, $joins, $nested_conditions, $query_params, $table_alias);
                if (!empty($nested_conditions)) {
                    $group_conditions[] = '(' . implode(' ' . ($rule['operator'] ?? 'AND') . ' ', $nested_conditions) . ')';
                }
            } else {
                // Individual rule
                $condition_sql = $this->build_condition_sql($rule, $joins, $query_params, $table_alias);
                if ($condition_sql) {
                    $group_conditions[] = $condition_sql;
                }
            }
        }

        if ($group_conditions !== []) {
            $where_conditions[] = '(' . implode(' ' . $operator . ' ', $group_conditions) . ')';
        }
    }

    /**
     * Build SQL for individual condition
     */
    private function build_condition_sql($rule, &$joins, &$query_params, $table_alias)
    {
        $type = $rule['type'] ?? '';
        $operator = $rule['operator'] ?? 'equals';
        $value = $rule['value'] ?? '';

        return match ($type) {
            'email' => $this->build_email_condition($operator, $value, $query_params, $table_alias),
            'first_name', 'last_name' => $this->build_name_condition($type, $operator, $value, $query_params, $table_alias),
            'status' => $this->build_status_condition($operator, $value, $query_params, $table_alias),
            'source' => $this->build_source_condition($operator, $value, $query_params, $table_alias),
            'engagement_score' => $this->build_engagement_score_condition($operator, $value, $query_params, $table_alias),
            'subscriber_created' => $this->build_date_condition('created_at', $operator, $value, $query_params, $table_alias),
            'last_activity' => $this->build_date_condition('last_activity', $operator, $value, $query_params, $table_alias),
            'subscriber_tag' => $this->build_tag_condition($operator, $value, $joins, $query_params, $table_alias),
            'subscriber_meta' => $this->build_meta_condition($rule, $joins, $query_params, $table_alias),
            'email_engagement' => $this->build_email_engagement_condition($rule, $joins, $query_params, $table_alias),
            'woocommerce_total_spent' => $this->build_wc_total_spent_condition($operator, $value, $query_params, $table_alias),
            'woocommerce_order_count' => $this->build_wc_order_count_condition($operator, $value, $query_params, $table_alias),
            'woocommerce_last_order' => $this->build_wc_last_order_condition($operator, $value, $query_params, $table_alias),
            'woocommerce_product_purchased' => $this->build_wc_product_condition($rule, $query_params, $table_alias),
            'woocommerce_product_category' => $this->build_wc_category_condition($rule, $query_params, $table_alias),
            'geographic_location' => $this->build_geographic_condition($rule, $query_params, $table_alias),
            default => null,
        };
    }

    /**
     * Build email condition
     */
    private function build_email_condition($operator, string $value, &$query_params, $table_alias): ?string
    {
        switch ($operator) {
            case 'equals':
                $query_params[] = $value;
                return "$table_alias.email = %s";

            case 'contains':
                $query_params[] = '%' . $value . '%';
                return "$table_alias.email LIKE %s";

            case 'starts_with':
                $query_params[] = $value . '%';
                return "$table_alias.email LIKE %s";

            case 'ends_with':
                $query_params[] = '%' . $value;
                return "$table_alias.email LIKE %s";

            case 'domain_is':
                $query_params[] = '%@' . $value;
                return "$table_alias.email LIKE %s";

            default:
                return null;
        }
    }

    /**
     * Build name condition
     */
    private function build_name_condition($field, $operator, string $value, &$query_params, $table_alias): ?string
    {
        switch ($operator) {
            case 'equals':
                $query_params[] = $value;
                return "$table_alias.$field = %s";

            case 'contains':
                $query_params[] = '%' . $value . '%';
                return "$table_alias.$field LIKE %s";

            case 'is_empty':
                return "($table_alias.$field IS NULL OR $table_alias.$field = '')";

            case 'is_not_empty':
                return "($table_alias.$field IS NOT NULL AND $table_alias.$field != '')";

            default:
                return null;
        }
    }

    /**
     * Build status condition
     */
    private function build_status_condition($operator, $value, &$query_params, $table_alias): string
    {
        if (\is_array($value)) {
            $placeholders = implode(',', array_fill(0, \count($value), '%s'));
            $query_params = array_merge($query_params, $value);

            return $operator === 'not_in'
                ? "$table_alias.status NOT IN ($placeholders)"
                : "$table_alias.status IN ($placeholders)";
        }

        $query_params[] = $value;
        return $operator === 'not_equals'
            ? "$table_alias.status != %s"
            : "$table_alias.status = %s";
    }

    /**
     * Build source condition
     */
    private function build_source_condition($operator, $value, &$query_params, $table_alias): string
    {
        if (\is_array($value)) {
            $placeholders = implode(',', array_fill(0, \count($value), '%s'));
            $query_params = array_merge($query_params, $value);

            return $operator === 'not_in'
                ? "$table_alias.source NOT IN ($placeholders)"
                : "$table_alias.source IN ($placeholders)";
        }

        $query_params[] = $value;
        return "$table_alias.source = %s";
    }

    /**
     * Build engagement score condition
     */
    private function build_engagement_score_condition($operator, $value, &$query_params, $table_alias)
    {
        $query_params[] = $value;

        return match ($operator) {
            'greater_than' => "$table_alias.engagement_score > %d",
            'less_than' => "$table_alias.engagement_score < %d",
            'equals' => "$table_alias.engagement_score = %d",
            'greater_than_or_equal' => "$table_alias.engagement_score >= %d",
            'less_than_or_equal' => "$table_alias.engagement_score <= %d",
            default => null,
        };
    }

    /**
     * Build date condition
     */
    private function build_date_condition(string $field, $operator, $value, &$query_params, $table_alias): ?string
    {
        switch ($operator) {
            case 'within_days':
                $query_params[] = $value;
                return "$table_alias.$field >= DATE_SUB(NOW(), INTERVAL %d DAY)";

            case 'not_within_days':
                $query_params[] = $value;
                return "$table_alias.$field < DATE_SUB(NOW(), INTERVAL %d DAY)";

            case 'before_date':
                $query_params[] = $value;
                return "$table_alias.$field < %s";

            case 'after_date':
                $query_params[] = $value;
                return "$table_alias.$field > %s";

            case 'date_range':
                $dates = explode(',', (string) $value);
                if (\count($dates) === 2) {
                    $query_params[] = $dates[0];
                    $query_params[] = $dates[1];
                    return "$table_alias.$field BETWEEN %s AND %s";
                }
                return null;

            default:
                return null;
        }
    }

    /**
     * Build tag condition
     */
    private function build_tag_condition($operator, $value, &$joins, &$query_params, $table_alias): ?string
    {
        $tag_alias = 'st_' . \count($joins);
        $joins[] = 'LEFT JOIN ' . TableResolver::get('subscriber_tags') . " $tag_alias ON $table_alias.id = $tag_alias.subscriber_id";

        if (\is_array($value)) {
            $placeholders = implode(',', array_fill(0, \count($value), '%d'));
            $query_params = array_merge($query_params, $value);

            return match ($operator) {
                'has_any' => "$tag_alias.tag_id IN ($placeholders)",
                'has_all' => "$table_alias.id IN (
                        SELECT subscriber_id
                        FROM " . TableResolver::get('subscriber_tags') . "
                        WHERE tag_id IN ($placeholders)
                        GROUP BY subscriber_id
                        HAVING COUNT(DISTINCT tag_id) = " . \count($value) . '
                    )',
                'has_none' => "$tag_alias.tag_id NOT IN ($placeholders) OR $tag_alias.tag_id IS NULL",
                default => null,
            };
        }

        $query_params[] = $value;
        return $operator === 'not_has'
            ? "($tag_alias.tag_id != %d OR $tag_alias.tag_id IS NULL)"
            : "$tag_alias.tag_id = %d";
    }

    /**
     * Build meta condition
     */
    private function build_meta_condition($rule, &$joins, &$query_params, $table_alias): ?string
    {
        $meta_key = $rule['meta_key'] ?? '';
        $operator = $rule['operator'] ?? 'equals';
        $value = $rule['value'] ?? '';

        if (empty($meta_key)) {
            return null;
        }

        $meta_alias = 'sm_' . \count($joins);
        $joins[] = 'LEFT JOIN ' . TableResolver::get('subscriber_meta') . " $meta_alias ON $table_alias.id = $meta_alias.subscriber_id AND $meta_alias.meta_key = %s";
        $query_params[] = $meta_key;

        switch ($operator) {
            case 'equals':
                $query_params[] = $value;
                return "$meta_alias.meta_value = %s";

            case 'not_equals':
                $query_params[] = $value;
                return "$meta_alias.meta_value != %s";

            case 'contains':
                $query_params[] = '%' . $value . '%';
                return "$meta_alias.meta_value LIKE %s";

            case 'is_empty':
                return "($meta_alias.meta_value IS NULL OR $meta_alias.meta_value = '')";

            case 'is_not_empty':
                return "($meta_alias.meta_value IS NOT NULL AND $meta_alias.meta_value != '')";

            case 'greater_than':
                $query_params[] = $value;
                return "CAST($meta_alias.meta_value AS DECIMAL) > %f";

            case 'less_than':
                $query_params[] = $value;
                return "CAST($meta_alias.meta_value AS DECIMAL) < %f";

            default:
                return null;
        }
    }

    /**
     * Build email engagement condition
     */
    private function build_email_engagement_condition($rule, &$joins, &$query_params, $table_alias): string
    {
        $engagement_type = $rule['engagement_type'] ?? 'opened';
        $operator = $rule['operator'] ?? 'within_days';
        $value = $rule['value'] ?? 30;
        $count = $rule['count'] ?? 1;

        $events_alias = 'ee_' . \count($joins);
        $joins[] = 'LEFT JOIN ' . TableResolver::get('events') . " $events_alias ON $table_alias.email = $events_alias.recipient";

        $engagement_condition = "$events_alias.event_type = %s";
        $query_params[] = $engagement_type;

        switch ($operator) {
            case 'within_days':
                $query_params[] = $value;
                $date_condition = "$events_alias.created_at >= DATE_SUB(NOW(), INTERVAL %d DAY)";
                break;

            case 'not_within_days':
                $query_params[] = $value;
                $date_condition = "$events_alias.created_at < DATE_SUB(NOW(), INTERVAL %d DAY)";
                break;

            default:
                $date_condition = '1=1';
        }

        if ($count > 1) {
            $subscribers_table = TableResolver::get('subscribers');
            $events_table = TableResolver::get('events');
            return "$table_alias.id IN (
                SELECT DISTINCT recipient_subscriber.id
                FROM $subscribers_table recipient_subscriber
                JOIN $events_table event_count ON recipient_subscriber.email = event_count.recipient
                WHERE $engagement_condition AND $date_condition
                GROUP BY recipient_subscriber.id
                HAVING COUNT(event_count.id) >= $count
            )";
        }

        return "($engagement_condition AND $date_condition)";
    }

    /**
     * Build WooCommerce total spent condition
     */
    private function build_wc_total_spent_condition($operator, $value, &$query_params, $table_alias)
    {
        if (!class_exists('WooCommerce')) {
            return null;
        }

        $query_params[] = $value;

        return match ($operator) {
            'greater_than' => "$table_alias.lifetime_value > %f",
            'less_than' => "$table_alias.lifetime_value < %f",
            'equals' => "$table_alias.lifetime_value = %f",
            'greater_than_or_equal' => "$table_alias.lifetime_value >= %f",
            'less_than_or_equal' => "$table_alias.lifetime_value <= %f",
            default => null,
        };
    }

    /**
     * Build WooCommerce order count condition
     */
    private function build_wc_order_count_condition($operator, $value, &$query_params, $table_alias)
    {
        if (!class_exists('WooCommerce')) {
            return null;
        }

        $query_params[] = $value;

        return match ($operator) {
            'greater_than' => "$table_alias.total_orders > %d",
            'less_than' => "$table_alias.total_orders < %d",
            'equals' => "$table_alias.total_orders = %d",
            'greater_than_or_equal' => "$table_alias.total_orders >= %d",
            'less_than_or_equal' => "$table_alias.total_orders <= %d",
            default => null,
        };
    }

    /**
     * Build WooCommerce last order condition
     */
    private function build_wc_last_order_condition($operator, $value, &$query_params, $table_alias): ?string
    {
        if (!class_exists('WooCommerce')) {
            return null;
        }

        switch ($operator) {
            case 'within_days':
                $query_params[] = $value;
                return "$table_alias.last_order_date >= DATE_SUB(NOW(), INTERVAL %d DAY)";

            case 'not_within_days':
                $query_params[] = $value;
                return "($table_alias.last_order_date < DATE_SUB(NOW(), INTERVAL %d DAY) OR $table_alias.last_order_date IS NULL)";

            case 'before_date':
                $query_params[] = $value;
                return "$table_alias.last_order_date < %s";

            case 'after_date':
                $query_params[] = $value;
                return "$table_alias.last_order_date > %s";

            default:
                return null;
        }
    }

    /**
     * Build WooCommerce product condition
     */
    private function build_wc_product_condition($rule, &$query_params, $table_alias)
    {
        if (!class_exists('WooCommerce')) {
            return null;
        }

        $product_ids = $rule['product_ids'] ?? [];
        $operator = $rule['operator'] ?? 'purchased';
        $timeframe = $rule['timeframe'] ?? null;

        if (empty($product_ids)) {
            return null;
        }

        $placeholders = implode(',', array_fill(0, \count($product_ids), '%d'));
        $query_params = array_merge($query_params, $product_ids);

        $date_condition = '';
        if ($timeframe) {
            $query_params[] = $timeframe;
            $date_condition = 'AND o.post_date >= DATE_SUB(NOW(), INTERVAL %d DAY)';
        }

        $subquery = "
            SELECT DISTINCT o.post_id
            FROM {$this->wpdb->prefix}woocommerce_order_items oi
            JOIN {$this->wpdb->prefix}woocommerce_order_itemmeta oim ON oi.order_item_id = oim.order_item_id
            JOIN {$this->wpdb->posts} o ON oi.order_id = o.ID
            WHERE oim.meta_key = '_product_id'
            AND oim.meta_value IN ($placeholders)
            AND o.post_status = 'wc-completed'
            $date_condition
        ";

        return match ($operator) {
            'purchased' => "$table_alias.user_id IN ($subquery)",
            'not_purchased' => "$table_alias.user_id NOT IN ($subquery)",
            default => null,
        };
    }

    /**
     * Build WooCommerce category condition
     */
    private function build_wc_category_condition($rule, &$query_params, $table_alias): ?string
    {
        if (!class_exists('WooCommerce')) {
            return null;
        }

        $category_ids = $rule['category_ids'] ?? [];
        $operator = $rule['operator'] ?? 'purchased_from';

        if (empty($category_ids)) {
            return null;
        }

        $placeholders = implode(',', array_fill(0, \count($category_ids), '%d'));
        $query_params = array_merge($query_params, $category_ids);

        $subquery = "
            SELECT DISTINCT o.post_id
            FROM {$this->wpdb->prefix}woocommerce_order_items oi
            JOIN {$this->wpdb->prefix}woocommerce_order_itemmeta oim ON oi.order_item_id = oim.order_item_id
            JOIN {$this->wpdb->posts} o ON oi.order_id = o.ID
            JOIN {$this->wpdb->term_relationships} tr ON oim.meta_value = tr.object_id
            WHERE oim.meta_key = '_product_id'
            AND tr.term_taxonomy_id IN ($placeholders)
            AND o.post_status = 'wc-completed'
        ";

        return $operator === 'not_purchased_from'
            ? "$table_alias.user_id NOT IN ($subquery)"
            : "$table_alias.user_id IN ($subquery)";
    }

    /**
     * Build geographic condition
     */
    private function build_geographic_condition($rule, &$query_params, $table_alias)
    {
        if (!class_exists('WooCommerce')) {
            return null;
        }

        $countries = $rule['countries'] ?? [];
        $states = $rule['states'] ?? [];
        $cities = $rule['cities'] ?? [];

        $conditions = [];

        if (!empty($countries)) {
            $country_placeholders = implode(',', array_fill(0, \count($countries), '%s'));
            $query_params = array_merge($query_params, $countries);

            $conditions[] = "$table_alias.user_id IN (
                SELECT user_id FROM {$this->wpdb->usermeta}
                WHERE meta_key = 'billing_country'
                AND meta_value IN ($country_placeholders)
            )";
        }

        if (!empty($states)) {
            $state_placeholders = implode(',', array_fill(0, \count($states), '%s'));
            $query_params = array_merge($query_params, $states);

            $conditions[] = "$table_alias.user_id IN (
                SELECT user_id FROM {$this->wpdb->usermeta}
                WHERE meta_key = 'billing_state'
                AND meta_value IN ($state_placeholders)
            )";
        }

        if (!empty($cities)) {
            $city_placeholders = implode(',', array_fill(0, \count($cities), '%s'));
            $query_params = array_merge($query_params, $cities);

            $conditions[] = "$table_alias.user_id IN (
                SELECT user_id FROM {$this->wpdb->usermeta}
                WHERE meta_key = 'billing_city'
                AND meta_value IN ($city_placeholders)
            )";
        }

        return $conditions === [] ? null : '(' . implode(' AND ', $conditions) . ')';
    }
}
