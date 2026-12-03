<?php

declare(strict_types=1);

namespace DpemailWP\Automation;

use DpemailWP\Database\TableResolver;
use WC_Customer;

trait ConditionEvaluators
{
    /**
     * Evaluate subscriber_has_tag condition
     */
    public function evaluate_subscriber_has_tag($params, $subscriber, $trigger_instance)
    {
        $tag_ids = $params['tag_ids'] ?? [];
        $operator = $params['operator'] ?? 'any'; // 'any', 'all', 'none'

        if (empty($tag_ids)) {
            return false;
        }

        global $wpdb;

        $subscriber_tags_table = TableResolver::get('subscriber_tags');
        $placeholders = implode(',', array_fill(0, \count($tag_ids), '%d'));

        $query = "SELECT tag_id FROM $subscriber_tags_table WHERE subscriber_id = %d AND tag_id IN ($placeholders)";
        $query_params = array_merge([$subscriber->id], $tag_ids);

        $subscriber_tag_ids = $wpdb->get_col($wpdb->prepare($query, $query_params));

        return match ($operator) {
            'any' => !empty($subscriber_tag_ids),
            'all' => \count($subscriber_tag_ids) === \count($tag_ids),
            'none' => empty($subscriber_tag_ids),
            default => false,
        };
    }

    /**
     * Evaluate subscriber_engagement_score condition
     */
    public function evaluate_subscriber_engagement_score($params, $subscriber, $trigger_instance)
    {
        $operator = $params['operator'] ?? 'greater_than';
        $value = $params['value'] ?? 0;
        $value_max = $params['value_max'] ?? 0;

        $score = $subscriber->engagement_score ?? 0;

        return match ($operator) {
            'greater_than' => $score > $value,
            'less_than' => $score < $value,
            'equals' => $score == $value,
            'between' => $score >= $value && $score <= $value_max,
            'greater_than_or_equal' => $score >= $value,
            'less_than_or_equal' => $score <= $value,
            default => false,
        };
    }

    /**
     * Evaluate subscriber_source condition
     */
    public function evaluate_subscriber_source($params, $subscriber, $trigger_instance)
    {
        $sources = $params['sources'] ?? [];

        if (empty($sources)) {
            return false;
        }

        return \in_array($subscriber->source, $sources, true);
    }

    /**
     * Evaluate email_engagement condition
     */
    public function evaluate_email_engagement($params, $subscriber, $trigger_instance): bool
    {
        $engagement_type = $params['engagement_type'] ?? 'opened';
        $timeframe = $params['timeframe'] ?? 30; // days
        $count = $params['count'] ?? 1;

        global $wpdb;

        $events_table = TableResolver::get('events');
        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$timeframe} days"));

        $engagement_count = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM $events_table
                WHERE recipient = %s
                AND event_type = %s
                AND created_at >= %s",
                $subscriber->email,
                $engagement_type,
                $cutoff_date,
            ),
        );

        return $engagement_count >= $count;
    }

    /**
     * Evaluate total_spent condition (WooCommerce)
     */
    public function evaluate_total_spent($params, $subscriber, $trigger_instance)
    {
        if (!class_exists('WooCommerce') || !$subscriber->user_id) {
            return false;
        }

        $operator = $params['operator'] ?? 'greater_than';
        $amount = $params['amount'] ?? 0;
        $timeframe = $params['timeframe'] ?? null; // days, null for all time

        $args = [
            'customer_id' => $subscriber->user_id,
            'status' => ['completed'],
            'limit' => -1,
        ];

        if ($timeframe) {
            $args['date_created'] = '>=' . date('Y-m-d', strtotime("-{$timeframe} days"));
        }

        $orders = wc_get_orders($args);
        $total_spent = array_sum(array_map(fn($order) => $order->get_total(), $orders));

        return match ($operator) {
            'greater_than' => $total_spent > $amount,
            'less_than' => $total_spent < $amount,
            'equals' => $total_spent == $amount,
            'greater_than_or_equal' => $total_spent >= $amount,
            'less_than_or_equal' => $total_spent <= $amount,
            default => false,
        };
    }

    /**
     * Evaluate order_count condition (WooCommerce)
     */
    public function evaluate_order_count($params, $subscriber, $trigger_instance)
    {
        if (!class_exists('WooCommerce') || !$subscriber->user_id) {
            return false;
        }

        $operator = $params['operator'] ?? 'greater_than';
        $count = $params['count'] ?? 0;
        $timeframe = $params['timeframe'] ?? null; // days, null for all time

        $args = [
            'customer_id' => $subscriber->user_id,
            'status' => ['completed'],
            'limit' => -1,
            'return' => 'ids',
        ];

        if ($timeframe) {
            $args['date_created'] = '>=' . date('Y-m-d', strtotime("-{$timeframe} days"));
        }

        $order_ids = wc_get_orders($args);
        $order_count = \count($order_ids);

        return match ($operator) {
            'greater_than' => $order_count > $count,
            'less_than' => $order_count < $count,
            'equals' => $order_count == $count,
            'greater_than_or_equal' => $order_count >= $count,
            'less_than_or_equal' => $order_count <= $count,
            default => false,
        };
    }

    /**
     * Evaluate product_purchased condition (WooCommerce)
     */
    public function evaluate_product_purchased($params, $subscriber, $trigger_instance)
    {
        if (!class_exists('WooCommerce') || !$subscriber->user_id) {
            return false;
        }

        $product_ids = $params['product_ids'] ?? [];
        $operator = $params['operator'] ?? 'any';
        $timeframe = $params['timeframe'] ?? null;

        if (empty($product_ids)) {
            return false;
        }

        $args = [
            'customer_id' => $subscriber->user_id,
            'status' => ['completed'],
            'limit' => -1,
        ];

        if ($timeframe) {
            $args['date_created'] = '>=' . date('Y-m-d', strtotime("-{$timeframe} days"));
        }

        $orders = wc_get_orders($args);
        $purchased_product_ids = [];

        foreach ($orders as $order) {
            foreach ($order->get_items() as $item) {
                $product = $item->get_product();
                if ($product) {
                    $purchased_product_ids[] = $product->get_id();
                }
            }
        }

        $purchased_product_ids = array_unique($purchased_product_ids);
        $matching_products = array_intersect($product_ids, $purchased_product_ids);

        return match ($operator) {
            'any' => $matching_products !== [],
            'all' => \count($matching_products) === \count($product_ids),
            'none' => $matching_products === [],
            default => false,
        };
    }

    /**
     * Evaluate product_category condition (WooCommerce)
     */
    public function evaluate_product_category($params, $subscriber, $trigger_instance)
    {
        if (!class_exists('WooCommerce') || !$subscriber->user_id) {
            return false;
        }

        $category_ids = $params['category_ids'] ?? [];
        $operator = $params['operator'] ?? 'any';
        $timeframe = $params['timeframe'] ?? null;

        if (empty($category_ids)) {
            return false;
        }

        $args = [
            'customer_id' => $subscriber->user_id,
            'status' => ['completed'],
            'limit' => -1,
        ];

        if ($timeframe) {
            $args['date_created'] = '>=' . date('Y-m-d', strtotime("-{$timeframe} days"));
        }

        $orders = wc_get_orders($args);
        $purchased_categories = [];

        foreach ($orders as $order) {
            foreach ($order->get_items() as $item) {
                $product = $item->get_product();
                if ($product) {
                    $product_categories = wp_get_post_terms($product->get_id(), 'product_cat', ['fields' => 'ids']);
                    $purchased_categories = array_merge($purchased_categories, $product_categories);
                }
            }
        }

        $purchased_categories = array_unique($purchased_categories);
        $matching_categories = array_intersect($category_ids, $purchased_categories);

        return match ($operator) {
            'any' => $matching_categories !== [],
            'all' => \count($matching_categories) === \count($category_ids),
            'none' => $matching_categories === [],
            default => false,
        };
    }

    /**
     * Evaluate time_delay condition
     */
    public function evaluate_time_delay($params, $subscriber, $trigger_instance): bool
    {
        // Time delay is handled by the workflow engine scheduling
        // This condition always returns true as the timing is managed externally
        return true;
    }

    /**
     * Evaluate day_of_week condition
     */
    public function evaluate_day_of_week($params, $subscriber, $trigger_instance)
    {
        $allowed_days = $params['days'] ?? [];

        if (empty($allowed_days)) {
            return false;
        }

        $current_day = (int) current_time('w'); // 0 = Sunday, 6 = Saturday

        return \in_array($current_day, $allowed_days, true);
    }

    /**
     * Evaluate time_of_day condition
     */
    public function evaluate_time_of_day($params, $subscriber, $trigger_instance): bool
    {
        $start_time = $params['start_time'] ?? '09:00';
        $end_time = $params['end_time'] ?? '17:00';

        $current_time = current_time('H:i');

        // Handle overnight time ranges (e.g., 22:00 to 06:00)
        if ($start_time > $end_time) {
            return $current_time >= $start_time || $current_time <= $end_time;
        }

        return $current_time >= $start_time && $current_time <= $end_time;
    }

    /**
     * Evaluate custom field condition
     */
    public function evaluate_custom_field($params, $subscriber, $trigger_instance)
    {
        $field_key = $params['field_key'] ?? '';
        $operator = $params['operator'] ?? 'equals';
        $value = $params['value'] ?? '';

        if (empty($field_key)) {
            return false;
        }

        $field_value = $this->subscriber_manager->get_subscriber_meta($subscriber->id, $field_key);

        return match ($operator) {
            'equals' => $field_value == $value,
            'not_equals' => $field_value != $value,
            'contains' => str_contains((string) $field_value, (string) $value),
            'not_contains' => !str_contains((string) $field_value, (string) $value),
            'starts_with' => str_starts_with((string) $field_value, (string) $value),
            'ends_with' => str_ends_with((string) $field_value, (string) $value),
            'is_empty' => empty($field_value),
            'is_not_empty' => !empty($field_value),
            'greater_than' => is_numeric($field_value) && is_numeric($value) && $field_value > $value,
            'less_than' => is_numeric($field_value) && is_numeric($value) && $field_value < $value,
            default => false,
        };
    }

    /**
     * Evaluate subscriber_activity condition
     */
    public function evaluate_subscriber_activity($params, $subscriber, $trigger_instance)
    {
        $activity_type = $params['activity_type'] ?? 'any';
        $timeframe = $params['timeframe'] ?? 30; // days

        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$timeframe} days"));

        // Check last activity timestamp
        if ($subscriber->last_activity) {
            $last_activity = $subscriber->last_activity;

            return match ($activity_type) {
                'active' => $last_activity >= $cutoff_date,
                'inactive' => $last_activity < $cutoff_date,
                'new' => $subscriber->created_at >= $cutoff_date,
                default => true,
            };
        }

        // Fallback to creation date if no activity recorded
        return $activity_type === 'new' && $subscriber->created_at >= $cutoff_date;
    }

    /**
     * Evaluate geographic location condition
     */
    public function evaluate_geographic_location($params, $subscriber, $trigger_instance): bool
    {
        $countries = $params['countries'] ?? [];
        $states = $params['states'] ?? [];
        $cities = $params['cities'] ?? [];

        if (!class_exists('WooCommerce') || !$subscriber->user_id) {
            return false;
        }

        $customer = new WC_Customer($subscriber->user_id);

        // Check country
        if (!empty($countries)) {
            $customer_country = $customer->get_billing_country();
            if (!\in_array($customer_country, $countries, true)) {
                return false;
            }
        }

        // Check state
        if (!empty($states)) {
            $customer_state = $customer->get_billing_state();
            if (!\in_array($customer_state, $states, true)) {
                return false;
            }
        }

        // Check city
        if (!empty($cities)) {
            $customer_city = strtolower($customer->get_billing_city());
            $cities_lower = array_map('strtolower', $cities);
            if (!\in_array($customer_city, $cities_lower, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Evaluate website behavior condition
     */
    public function evaluate_website_behavior($params, $subscriber, $trigger_instance): bool
    {
        $behavior_type = $params['behavior_type'] ?? 'page_view';
        $page_url = $params['page_url'] ?? '';
        $timeframe = $params['timeframe'] ?? 30;
        $count_threshold = $params['count_threshold'] ?? 1;

        global $wpdb;

        $events_table = TableResolver::get('events');
        $cutoff_date = date('Y-m-d H:i:s', strtotime("-{$timeframe} days"));

        $query = "SELECT COUNT(*) FROM $events_table
                 WHERE recipient = %s
                 AND event_type = %s
                 AND created_at >= %s";

        $query_params = [$subscriber->email, $behavior_type, $cutoff_date];

        if (!empty($page_url)) {
            $query .= " AND JSON_EXTRACT(event_data, '$.url') LIKE %s";
            $query_params[] = '%' . $page_url . '%';
        }

        $behavior_count = $wpdb->get_var($wpdb->prepare($query, $query_params));

        return $behavior_count >= $count_threshold;
    }
}
