<?php

declare(strict_types=1);

namespace DpemailWP\Segmentation;

use DpemailWP\Database\TableResolver;
use DpemailWP\Subscriber\Manager;
use WC_Customer;

class ConditionEvaluator
{
    public function __construct(private Manager $subscriber_manager) {}

    /**
     * Evaluate conditions for a specific subscriber
     */
    public function evaluate_conditions($conditions, $subscriber)
    {
        $operator = $conditions['operator'] ?? 'AND';
        $rules = $conditions['rules'] ?? [];

        if (empty($rules)) {
            return true;
        }

        $results = [];

        foreach ($rules as $rule) {
            if (isset($rule['rules'])) {
                // Nested condition group
                $results[] = $this->evaluate_conditions($rule, $subscriber);
            } else {
                // Individual rule
                $results[] = $this->evaluate_single_condition($rule, $subscriber);
            }
        }

        // Apply operator logic
        if ($operator === 'OR') {
            return \in_array(true, $results, true);
        }
        return !\in_array(false, $results, true);
    }

    /**
     * Evaluate a single condition
     */
    private function evaluate_single_condition($rule, $subscriber)
    {
        $type = $rule['type'] ?? '';
        $operator = $rule['operator'] ?? 'equals';
        $value = $rule['value'] ?? '';

        return match ($type) {
            'email' => $this->evaluate_email_condition($subscriber->email, $operator, $value),
            'first_name' => $this->evaluate_text_condition($subscriber->first_name, $operator, $value),
            'last_name' => $this->evaluate_text_condition($subscriber->last_name, $operator, $value),
            'status' => $this->evaluate_status_condition($subscriber->status, $operator, $value),
            'source' => $this->evaluate_source_condition($subscriber->source, $operator, $value),
            'engagement_score' => $this->evaluate_numeric_condition($subscriber->engagement_score, $operator, $value),
            'subscriber_created' => $this->evaluate_date_condition($subscriber->created_at, $operator, $value),
            'last_activity' => $this->evaluate_date_condition($subscriber->last_activity, $operator, $value),
            'subscriber_tag' => $this->evaluate_tag_condition($subscriber->id, $operator, $value),
            'subscriber_meta' => $this->evaluate_meta_condition($subscriber->id, $rule),
            'email_engagement' => $this->evaluate_email_engagement_condition($subscriber->email, $rule),
            'woocommerce_total_spent' => $this->evaluate_wc_total_spent_condition($subscriber, $operator, $value),
            'woocommerce_order_count' => $this->evaluate_wc_order_count_condition($subscriber, $operator, $value),
            'woocommerce_last_order' => $this->evaluate_wc_last_order_condition($subscriber, $operator, $value),
            'woocommerce_product_purchased' => $this->evaluate_wc_product_condition($subscriber, $rule),
            'woocommerce_product_category' => $this->evaluate_wc_category_condition($subscriber, $rule),
            'geographic_location' => $this->evaluate_geographic_condition($subscriber, $rule),
            default => false,
        };
    }

    /**
     * Evaluate email condition
     */
    private function evaluate_email_condition($email, $operator, $value): bool|int
    {
        switch ($operator) {
            case 'equals':
                return $email === $value;

            case 'contains':
                return str_contains((string) $email, (string) $value);

            case 'starts_with':
                return str_starts_with((string) $email, (string) $value);

            case 'ends_with':
                return str_ends_with((string) $email, (string) $value);

            case 'domain_is':
                $domain = substr(strrchr((string) $email, '@'), 1);
                return $domain === $value;

            default:
                return false;
        }
    }

    /**
     * Evaluate text condition
     */
    private function evaluate_text_condition($text, $operator, $value)
    {
        return match ($operator) {
            'equals' => $text === $value,
            'not_equals' => $text !== $value,
            'contains' => str_contains((string) $text, (string) $value),
            'not_contains' => !str_contains((string) $text, (string) $value),
            'starts_with' => str_starts_with((string) $text, (string) $value),
            'ends_with' => str_ends_with((string) $text, (string) $value),
            'is_empty' => empty($text),
            'is_not_empty' => !empty($text),
            default => false,
        };
    }

    /**
     * Evaluate status condition
     */
    private function evaluate_status_condition($status, $operator, $value)
    {
        if (\is_array($value)) {
            return $operator === 'not_in'
                ? !\in_array($status, $value, true)
                : \in_array($status, $value, true);
        }

        return $operator === 'not_equals'
            ? $status !== $value
            : $status === $value;
    }

    /**
     * Evaluate source condition
     */
    private function evaluate_source_condition($source, $operator, $value)
    {
        if (\is_array($value)) {
            return $operator === 'not_in'
                ? !\in_array($source, $value, true)
                : \in_array($source, $value, true);
        }

        return $source === $value;
    }

    /**
     * Evaluate numeric condition
     */
    private function evaluate_numeric_condition($number, $operator, $value)
    {
        $number = (float) $number;
        $value = (float) $value;

        switch ($operator) {
            case 'greater_than':
                return $number > $value;
            case 'less_than':
                return $number < $value;
            case 'equals':
                return $number === $value;
            case 'greater_than_or_equal':
                return $number >= $value;
            case 'less_than_or_equal':
                return $number <= $value;
            case 'between':
                $max_value = $rule['max_value'] ?? $value;
                return $number >= $value && $number <= $max_value;
            default:
                return false;
        }
    }

    /**
     * Evaluate date condition
     */
    private function evaluate_date_condition($date, $operator, $value)
    {
        if (empty($date)) {
            return $operator === 'is_empty';
        }

        $date_timestamp = strtotime((string) $date);
        $current_timestamp = time();

        switch ($operator) {
            case 'within_days':
                $cutoff_timestamp = $current_timestamp - ($value * DAY_IN_SECONDS);
                return $date_timestamp >= $cutoff_timestamp;

            case 'not_within_days':
                $cutoff_timestamp = $current_timestamp - ($value * DAY_IN_SECONDS);
                return $date_timestamp < $cutoff_timestamp;

            case 'before_date':
                $target_timestamp = strtotime((string) $value);
                return $date_timestamp < $target_timestamp;

            case 'after_date':
                $target_timestamp = strtotime((string) $value);
                return $date_timestamp > $target_timestamp;

            case 'date_range':
                $dates = explode(',', (string) $value);
                if (\count($dates) === 2) {
                    $start_timestamp = strtotime($dates[0]);
                    $end_timestamp = strtotime($dates[1]);
                    return $date_timestamp >= $start_timestamp && $date_timestamp <= $end_timestamp;
                }
                return false;

            case 'is_empty': // We already checked this above

            default:
                return false;
                // We already checked this above
            case 'is_not_empty':
                return true;
        }
    }

    /**
     * Evaluate tag condition
     */
    private function evaluate_tag_condition($subscriber_id, $operator, $value)
    {
        global $wpdb;

        $subscriber_tags_table = TableResolver::get('subscriber_tags');

        if (\is_array($value)) {
            $placeholders = implode(',', array_fill(0, \count($value), '%d'));
            $query_params = array_merge([$subscriber_id], $value);

            $tag_count = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM $subscriber_tags_table WHERE subscriber_id = %d AND tag_id IN ($placeholders)",
                    $query_params,
                ),
            );

            return match ($operator) {
                'has_any' => $tag_count > 0,
                'has_all' => $tag_count == \count($value),
                'has_none' => $tag_count == 0,
                default => false,
            };
        }

        $has_tag = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM $subscriber_tags_table WHERE subscriber_id = %d AND tag_id = %d",
                $subscriber_id,
                $value,
            ),
        ) > 0;

        return $operator === 'not_has' ? !$has_tag : $has_tag;
    }

    /**
     * Evaluate meta condition
     */
    private function evaluate_meta_condition($subscriber_id, $rule)
    {
        $meta_key = $rule['meta_key'] ?? '';
        $operator = $rule['operator'] ?? 'equals';
        $value = $rule['value'] ?? '';

        if (empty($meta_key)) {
            return false;
        }

        $meta_value = $this->subscriber_manager->get_subscriber_meta($subscriber_id, $meta_key);

        return match ($operator) {
            'equals' => $meta_value == $value,
            'not_equals' => $meta_value != $value,
            'contains' => str_contains((string) $meta_value, (string) $value),
            'not_contains' => !str_contains((string) $meta_value, (string) $value),
            'starts_with' => str_starts_with((string) $meta_value, (string) $value),
            'ends_with' => str_ends_with((string) $meta_value, (string) $value),
            'is_empty' => empty($meta_value),
            'is_not_empty' => !empty($meta_value),
            'greater_than' => is_numeric($meta_value) && is_numeric($value) && (float) $meta_value > (float) $value,
            'less_than' => is_numeric($meta_value) && is_numeric($value) && (float) $meta_value < (float) $value,
            default => false,
        };
    }

    /**
     * Evaluate email engagement condition
     */
    private function evaluate_email_engagement_condition($email, $rule): bool
    {
        $engagement_type = $rule['engagement_type'] ?? 'opened';
        $operator = $rule['operator'] ?? 'within_days';
        $value = $rule['value'] ?? 30;
        $count = $rule['count'] ?? 1;

        global $wpdb;

        $events_table = TableResolver::get('events');

        $where_conditions = ['recipient = %s', 'event_type = %s'];
        $query_params = [$email, $engagement_type];

        switch ($operator) {
            case 'within_days':
                $where_conditions[] = 'created_at >= DATE_SUB(NOW(), INTERVAL %d DAY)';
                $query_params[] = $value;
                break;

            case 'not_within_days':
                $where_conditions[] = 'created_at < DATE_SUB(NOW(), INTERVAL %d DAY)';
                $query_params[] = $value;
                break;
        }

        $where_sql = implode(' AND ', $where_conditions);

        $engagement_count = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM $events_table WHERE $where_sql",
                $query_params,
            ),
        );

        return $engagement_count >= $count;
    }

    /**
     * Evaluate WooCommerce total spent condition
     */
    private function evaluate_wc_total_spent_condition($subscriber, $operator, $value)
    {
        if (!class_exists('WooCommerce') || !$subscriber->user_id) {
            return false;
        }

        $total_spent = (float) $subscriber->lifetime_value;
        $value = (float) $value;

        return $this->evaluate_numeric_condition($total_spent, $operator, $value);
    }

    /**
     * Evaluate WooCommerce order count condition
     */
    private function evaluate_wc_order_count_condition($subscriber, $operator, $value)
    {
        if (!class_exists('WooCommerce') || !$subscriber->user_id) {
            return false;
        }

        $order_count = (int) $subscriber->total_orders;
        $value = (int) $value;

        return $this->evaluate_numeric_condition($order_count, $operator, $value);
    }

    /**
     * Evaluate WooCommerce last order condition
     */
    private function evaluate_wc_last_order_condition($subscriber, $operator, $value)
    {
        if (!class_exists('WooCommerce') || !$subscriber->user_id) {
            return false;
        }

        return $this->evaluate_date_condition($subscriber->last_order_date, $operator, $value);
    }

    /**
     * Evaluate WooCommerce product condition
     */
    private function evaluate_wc_product_condition($subscriber, $rule)
    {
        if (!class_exists('WooCommerce') || !$subscriber->user_id) {
            return false;
        }

        $product_ids = $rule['product_ids'] ?? [];
        $operator = $rule['operator'] ?? 'purchased';
        $timeframe = $rule['timeframe'] ?? null;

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
            'purchased', 'has_any' => $matching_products !== [],
            'has_all' => \count($matching_products) === \count($product_ids),
            'not_purchased', 'has_none' => $matching_products === [],
            default => false,
        };
    }

    /**
     * Evaluate WooCommerce category condition
     */
    private function evaluate_wc_category_condition($subscriber, $rule)
    {
        if (!class_exists('WooCommerce') || !$subscriber->user_id) {
            return false;
        }

        $category_ids = $rule['category_ids'] ?? [];
        $operator = $rule['operator'] ?? 'purchased_from';
        $timeframe = $rule['timeframe'] ?? null;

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
            'purchased_from', 'has_any' => $matching_categories !== [],
            'has_all' => \count($matching_categories) === \count($category_ids),
            'not_purchased_from', 'has_none' => $matching_categories === [],
            default => false,
        };
    }

    /**
     * Evaluate geographic condition
     */
    private function evaluate_geographic_condition($subscriber, $rule): bool
    {
        if (!class_exists('WooCommerce') || !$subscriber->user_id) {
            return false;
        }

        $countries = $rule['countries'] ?? [];
        $states = $rule['states'] ?? [];
        $cities = $rule['cities'] ?? [];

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
}
