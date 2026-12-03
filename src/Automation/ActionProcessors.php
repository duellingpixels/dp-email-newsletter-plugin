<?php

declare(strict_types=1);

namespace DpemailWP\Automation;

use DpemailWP\Database\TableResolver;
use DpemailWP\Newsletter\PostType;
use DpemailWP\Services\EmailServiceFactory;
use WC_Coupon;
use WC_Customer;

trait ActionProcessors
{
    /**
     * Process send_email action
     */
    public function process_send_email($action_data, $trigger_instance): bool
    {
        $subscriber = $this->subscriber_manager->get_subscriber($trigger_instance->subscriber_id);
        if (!$subscriber) {
            return false;
        }

        $api_client = EmailServiceFactory::create();

        // Prepare email data
        $email_data = [
            'to' => $subscriber->email,
            'subject' => $this->process_template_variables($action_data['subject'], $subscriber, $trigger_instance),
            'message' => $this->process_template_variables($action_data['content'], $subscriber, $trigger_instance),
            'from_email' => $action_data['from_email'] ?? get_option('dpemail_wp_from_email'),
            'from_name' => $action_data['from_name'] ?? get_option('dpemail_wp_from_name'),
            'email_type' => 'workflow_automation',
        ];

        $result = $api_client->send_email($email_data);

        if (is_wp_error($result)) {
            $this->logger->error('Workflow email send failed', [
                'subscriber_id' => $subscriber->id,
                'error' => $result->get_error_message(),
            ]);
            return false;
        }

        $this->logger->info('Workflow email sent successfully', [
            'subscriber_id' => $subscriber->id,
            'email_id' => $result['email_id'] ?? 'unknown',
        ]);

        return true;
    }

    /**
     * Process send_newsletter action
     */
    public function process_send_newsletter(array $action_data, $trigger_instance)
    {
        $subscriber = $this->subscriber_manager->get_subscriber($trigger_instance->subscriber_id);
        if (!$subscriber) {
            return false;
        }

        $newsletter_id = $action_data['newsletter_id'];
        $newsletter = get_post($newsletter_id);

        if (!$newsletter || $newsletter->post_type !== 'dpemail_newsletter') {
            $this->logger->error('Newsletter not found', ['newsletter_id' => $newsletter_id]);
            return false;
        }

        // Use the Newsletter PostType class to send
        $newsletter_post_type = new PostType();
        $result = $newsletter_post_type->send_to_subscriber($newsletter_id, $subscriber);

        return !is_wp_error($result);
    }

    /**
     * Process add_tag action
     */
    public function process_add_tag(array $action_data, $trigger_instance): bool
    {
        global $wpdb;

        $subscriber_id = $trigger_instance->subscriber_id;
        $tag_ids = $action_data['tag_ids'];

        if (!\is_array($tag_ids)) {
            $tag_ids = [$tag_ids];
        }

        $subscriber_tags_table = TableResolver::get('subscriber_tags');
        $success_count = 0;

        foreach ($tag_ids as $tag_id) {
            // Check if tag relationship already exists
            $exists = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT id FROM $subscriber_tags_table WHERE subscriber_id = %d AND tag_id = %d",
                    $subscriber_id,
                    $tag_id,
                ),
            );

            if (!$exists) {
                $result = $wpdb->insert(
                    $subscriber_tags_table,
                    [
                        'subscriber_id' => $subscriber_id,
                        'tag_id' => $tag_id,
                    ],
                );

                if ($result) {
                    $success_count++;

                    // Update tag subscriber count
                    $wpdb->query(
                        $wpdb->prepare(
                            'UPDATE ' . TableResolver::get('tags') . ' SET subscriber_count = subscriber_count + 1 WHERE id = %d',
                            $tag_id,
                        ),
                    );

                    // Trigger subscriber tagged event
                    $tag = $wpdb->get_row(
                        $wpdb->prepare(
                            'SELECT name FROM ' . TableResolver::get('tags') . ' WHERE id = %d',
                            $tag_id,
                        ),
                    );

                    if ($tag) {
                        do_action('dpemail_subscriber_tagged', $subscriber_id, $tag_id, $tag->name);
                    }
                }
            }
        }

        $this->logger->info('Added tags to subscriber', [
            'subscriber_id' => $subscriber_id,
            'tags_added' => $success_count,
            'total_tags' => \count($tag_ids),
        ]);

        return $success_count > 0;
    }

    /**
     * Process remove_tag action
     */
    public function process_remove_tag(array $action_data, $trigger_instance): bool
    {
        global $wpdb;

        $subscriber_id = $trigger_instance->subscriber_id;
        $tag_ids = $action_data['tag_ids'];

        if (!\is_array($tag_ids)) {
            $tag_ids = [$tag_ids];
        }

        $subscriber_tags_table = TableResolver::get('subscriber_tags');
        $removed_count = 0;

        foreach ($tag_ids as $tag_id) {
            $result = $wpdb->delete(
                $subscriber_tags_table,
                [
                    'subscriber_id' => $subscriber_id,
                    'tag_id' => $tag_id,
                ],
            );

            if ($result) {
                $removed_count++;

                // Update tag subscriber count
                $wpdb->query(
                    $wpdb->prepare(
                        'UPDATE ' . TableResolver::get('tags') . ' SET subscriber_count = GREATEST(0, subscriber_count - 1) WHERE id = %d',
                        $tag_id,
                    ),
                );
            }
        }

        $this->logger->info('Removed tags from subscriber', [
            'subscriber_id' => $subscriber_id,
            'tags_removed' => $removed_count,
            'total_tags' => \count($tag_ids),
        ]);

        return $removed_count > 0;
    }

    /**
     * Process update_subscriber action
     */
    public function process_update_subscriber(array $action_data, $trigger_instance)
    {
        $subscriber_id = $trigger_instance->subscriber_id;
        $fields = $action_data['fields'];

        if (empty($fields) || !\is_array($fields)) {
            return false;
        }

        // Process template variables in field values
        $subscriber = $this->subscriber_manager->get_subscriber($subscriber_id);
        foreach ($fields as $key => $value) {
            $fields[$key] = $this->process_template_variables($value, $subscriber, $trigger_instance);
        }

        $result = $this->subscriber_manager->update_subscriber($subscriber_id, $fields);

        if ($result) {
            $this->logger->info('Updated subscriber via workflow', [
                'subscriber_id' => $subscriber_id,
                'updated_fields' => array_keys($fields),
            ]);
        }

        return $result;
    }

    /**
     * Process add_to_segment action
     */
    public function process_add_to_segment(array $action_data, $trigger_instance)
    {
        // This would integrate with segment management
        // For now, we'll use tags as a simple implementation

        $segment_id = $action_data['segment_id'];

        // Convert segment to tag relationship
        $tag_action_data = ['tag_ids' => [$segment_id]];

        return $this->process_add_tag($tag_action_data, $trigger_instance);
    }

    /**
     * Process create_coupon action (WooCommerce)
     */
    public function process_create_coupon($action_data, $trigger_instance): bool
    {
        if (!class_exists('WooCommerce')) {
            return false;
        }

        $subscriber = $this->subscriber_manager->get_subscriber($trigger_instance->subscriber_id);
        if (!$subscriber) {
            return false;
        }

        // Generate unique coupon code
        $coupon_code = 'DPEMAIL_' . strtoupper(substr(md5($subscriber->email . time()), 0, 8));

        // Create WooCommerce coupon
        $coupon = new WC_Coupon();
        $coupon->set_code($coupon_code);
        $coupon->set_discount_type($action_data['discount_type'] ?? 'percent');
        $coupon->set_amount($action_data['coupon_amount'] ?? 10);
        $coupon->set_individual_use(true);
        $coupon->set_usage_limit($action_data['usage_limit'] ?? 1);
        $coupon->set_usage_limit_per_user(1);
        $coupon->set_email_restrictions([$subscriber->email]);

        // Set expiry date
        if (isset($action_data['expiry_days'])) {
            $expiry_date = date('Y-m-d', strtotime('+' . $action_data['expiry_days'] . ' days'));
            $coupon->set_date_expires($expiry_date);
        }

        $coupon_id = $coupon->save();

        if ($coupon_id) {
            // Store coupon info in subscriber meta
            $this->subscriber_manager->update_subscriber_meta(
                $subscriber->id,
                'workflow_coupon_' . $trigger_instance->id,
                [
                    'coupon_code' => $coupon_code,
                    'coupon_id' => $coupon_id,
                    'created_at' => current_time('mysql'),
                ],
            );

            $this->logger->info('Created WooCommerce coupon via workflow', [
                'subscriber_id' => $subscriber->id,
                'coupon_code' => $coupon_code,
                'coupon_id' => $coupon_id,
            ]);

            return true;
        }

        return false;
    }

    /**
     * Process wait action
     */
    public function process_wait($action_data, $trigger_instance): bool
    {
        // Wait action is handled by updating next_execution time
        // This is processed in the main workflow engine
        return true;
    }

    /**
     * Process stop_workflow action
     */
    public function process_stop_workflow($action_data, $trigger_instance): bool
    {
        global $wpdb;

        $wpdb->update(
            TableResolver::get('workflow_triggers'),
            [
                'status' => 'stopped',
                'completed_at' => current_time('mysql'),
            ],
            ['id' => $trigger_instance->id],
        );

        $this->logger->info('Workflow stopped via action', [
            'trigger_instance_id' => $trigger_instance->id,
            'subscriber_id' => $trigger_instance->subscriber_id,
        ]);

        return true;
    }

    /**
     * Process trigger_webhook action
     */
    public function process_trigger_webhook($action_data, $trigger_instance)
    {
        $url = $action_data['url'];
        $method = strtoupper($action_data['method'] ?? 'POST');
        $headers = $action_data['headers'] ?? [];
        $data = $action_data['data'] ?? [];

        $subscriber = $this->subscriber_manager->get_subscriber($trigger_instance->subscriber_id);

        // Process template variables in data
        if ($subscriber) {
            $data = $this->process_template_variables_array($data, $subscriber, $trigger_instance);
        }

        // Prepare request args
        $args = [
            'method' => $method,
            'headers' => array_merge([
                'Content-Type' => 'application/json',
                'User-Agent' => 'DpemailWP-Workflow/1.0',
            ], $headers),
            'timeout' => 15,
        ];

        if (!empty($data) && \in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            $args['body'] = wp_json_encode($data);
        }

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            $this->logger->error('Webhook request failed', [
                'url' => $url,
                'error' => $response->get_error_message(),
                'subscriber_id' => $trigger_instance->subscriber_id,
            ]);
            return false;
        }

        $response_code = wp_remote_retrieve_response_code($response);
        $success = $response_code >= 200 && $response_code < 300;

        $this->logger->info('Webhook triggered', [
            'url' => $url,
            'response_code' => $response_code,
            'success' => $success,
            'subscriber_id' => $trigger_instance->subscriber_id,
        ]);

        return $success;
    }

    /**
     * Process template variables in text
     */
    private function process_template_variables($text, $subscriber, $trigger_instance)
    {
        if (!\is_string($text)) {
            return $text;
        }

        $trigger_data = json_decode($trigger_instance->trigger_data, true) ?? [];

        // Subscriber variables
        $variables = [
            '{{subscriber.email}}' => $subscriber->email,
            '{{subscriber.first_name}}' => $subscriber->first_name,
            '{{subscriber.last_name}}' => $subscriber->last_name,
            '{{subscriber.full_name}}' => trim($subscriber->first_name . ' ' . $subscriber->last_name),
            '{{subscriber.id}}' => $subscriber->id,
            '{{subscriber.engagement_score}}' => $subscriber->engagement_score,
            '{{subscriber.created_at}}' => $subscriber->created_at,
        ];

        // Trigger data variables
        foreach ($trigger_data as $key => $value) {
            if (\is_scalar($value)) {
                $variables['{{trigger.' . $key . '}}'] = $value;
            }
        }

        // Site variables
        $variables['{{site.name}}'] = get_bloginfo('name');
        $variables['{{site.url}}'] = get_bloginfo('url');

        // Date variables
        $variables['{{date.today}}'] = current_time('Y-m-d');
        $variables['{{date.now}}'] = current_time('Y-m-d H:i:s');

        // WooCommerce variables (if available)
        if (class_exists('WooCommerce') && $subscriber->user_id) {
            $customer = new WC_Customer($subscriber->user_id);
            $variables['{{wc.total_spent}}'] = $customer->get_total_spent();
            $variables['{{wc.order_count}}'] = $customer->get_order_count();

            // Last order info
            $last_order = wc_get_orders([
                'customer_id' => $subscriber->user_id,
                'limit' => 1,
                'orderby' => 'date',
                'order' => 'DESC',
            ]);

            if (!empty($last_order)) {
                $order = $last_order[0];
                $variables['{{wc.last_order_total}}'] = $order->get_total();
                $variables['{{wc.last_order_date}}'] = $order->get_date_created()->format('Y-m-d');
            }
        }

        // Apply filters for custom variables
        $variables = apply_filters('dpemail_workflow_template_variables', $variables, $subscriber, $trigger_instance);

        return str_replace(array_keys($variables), array_values($variables), $text);
    }

    /**
     * Process template variables in array data
     */
    private function process_template_variables_array($data, $subscriber, $trigger_instance)
    {
        if (\is_array($data)) {
            foreach ($data as $key => $value) {
                if (\is_string($value)) {
                    $data[$key] = $this->process_template_variables($value, $subscriber, $trigger_instance);
                } elseif (\is_array($value)) {
                    $data[$key] = $this->process_template_variables_array($value, $subscriber, $trigger_instance);
                }
            }
        }

        return $data;
    }
}
