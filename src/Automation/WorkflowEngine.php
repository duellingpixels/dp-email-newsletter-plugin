<?php

declare(strict_types=1);

namespace DpemailWP\Automation;

use DpemailWP\Database\TableResolver;
use DpemailWP\Subscriber\Manager;
use DpemailWP\Utils\Logger;
use Exception;

class WorkflowEngine
{
    use ActionProcessors;
    use ConditionEvaluators;

    private array $active_workflows = [];
    private array $trigger_handlers = [];
    private array $condition_evaluators = [];
    private array $action_processors = [];
    private $logger;
    private $subscriber_manager;

    public function __construct()
    {
        $this->logger = new Logger();
        $this->subscriber_manager = new Manager();

        add_action('init', $this->initialize_workflow_system(...));
        add_action('dpemail_process_workflow_triggers', $this->process_pending_triggers(...));

        // Register core triggers
        $this->register_core_triggers();

        // Register core conditions
        $this->register_core_conditions();

        // Register core actions
        $this->register_core_actions();

        // Schedule workflow processing
        if (!wp_next_scheduled('dpemail_process_workflow_triggers')) {
            wp_schedule_event(time(), 'dpemail_every_minute', 'dpemail_process_workflow_triggers');
        }
    }

    /**
     * Initialize the workflow system
     */
    public function initialize_workflow_system(): void
    {
        // Load active workflows from database
        $this->load_active_workflows();

        // Hook into WordPress and WooCommerce events
        $this->setup_event_listeners();

        // Register custom cron interval
        add_filter('cron_schedules', $this->add_custom_cron_intervals(...));
    }

    /**
     * Add custom cron intervals for workflows
     */
    public function add_custom_cron_intervals(array $schedules): array
    {
        $schedules['dpemail_every_minute'] = [
            'interval' => 60,
            'display' => __('Every Minute', 'dp-email-newsletter'),
        ];

        $schedules['dpemail_every_five_minutes'] = [
            'interval' => 300,
            'display' => __('Every 5 Minutes', 'dp-email-newsletter'),
        ];

        return $schedules;
    }

    /**
     * Register core workflow triggers
     */
    private function register_core_triggers(): void
    {
        // Subscriber triggers
        $this->register_trigger('subscriber_added', [
            'name' => 'New Subscriber',
            'description' => 'Triggered when a new subscriber joins',
            'category' => 'subscriber',
            'data_schema' => [
                'subscriber_id' => 'integer',
                'email' => 'string',
                'source' => 'string',
            ],
        ]);

        $this->register_trigger('subscriber_updated', [
            'name' => 'Subscriber Updated',
            'description' => 'Triggered when subscriber data is modified',
            'category' => 'subscriber',
            'data_schema' => [
                'subscriber_id' => 'integer',
                'email' => 'string',
                'changes' => 'array',
            ],
        ]);

        $this->register_trigger('subscriber_tagged', [
            'name' => 'Subscriber Tagged',
            'description' => 'Triggered when a tag is added to a subscriber',
            'category' => 'subscriber',
            'data_schema' => [
                'subscriber_id' => 'integer',
                'tag_id' => 'integer',
                'tag_name' => 'string',
            ],
        ]);

        // Email engagement triggers
        $this->register_trigger('email_opened', [
            'name' => 'Email Opened',
            'description' => 'Triggered when a subscriber opens an email',
            'category' => 'engagement',
            'data_schema' => [
                'subscriber_id' => 'integer',
                'email_id' => 'string',
                'campaign_id' => 'integer',
            ],
        ]);

        $this->register_trigger('email_clicked', [
            'name' => 'Email Link Clicked',
            'description' => 'Triggered when a subscriber clicks a link in an email',
            'category' => 'engagement',
            'data_schema' => [
                'subscriber_id' => 'integer',
                'email_id' => 'string',
                'link_url' => 'string',
            ],
        ]);

        // WooCommerce triggers
        if (class_exists('WooCommerce')) {
            $this->register_trigger('order_completed', [
                'name' => 'Order Completed',
                'description' => 'Triggered when a WooCommerce order is completed',
                'category' => 'woocommerce',
                'data_schema' => [
                    'order_id' => 'integer',
                    'customer_email' => 'string',
                    'order_total' => 'float',
                    'products' => 'array',
                ],
            ]);

            $this->register_trigger('product_purchased', [
                'name' => 'Specific Product Purchased',
                'description' => 'Triggered when a specific product is purchased',
                'category' => 'woocommerce',
                'data_schema' => [
                    'product_id' => 'integer',
                    'customer_email' => 'string',
                    'quantity' => 'integer',
                ],
            ]);

            $this->register_trigger('cart_abandoned', [
                'name' => 'Cart Abandoned',
                'description' => 'Triggered when a cart is abandoned for specified time',
                'category' => 'woocommerce',
                'data_schema' => [
                    'customer_email' => 'string',
                    'cart_total' => 'float',
                    'abandoned_at' => 'datetime',
                ],
            ]);
        }

        // Time-based triggers
        $this->register_trigger('date_based', [
            'name' => 'Date/Time Based',
            'description' => 'Triggered at specific dates or intervals',
            'category' => 'time',
            'data_schema' => [
                'trigger_date' => 'datetime',
                'recurrence' => 'string',
            ],
        ]);

        $this->register_trigger('anniversary', [
            'name' => 'Anniversary Date',
            'description' => 'Triggered on subscriber anniversary dates',
            'category' => 'time',
            'data_schema' => [
                'subscriber_id' => 'integer',
                'anniversary_type' => 'string',
            ],
        ]);
    }

    /**
     * Register core workflow conditions
     */
    private function register_core_conditions(): void
    {
        // Subscriber conditions
        $this->register_condition('subscriber_has_tag', [
            'name' => 'Subscriber has tag',
            'description' => 'Check if subscriber has specific tag',
            'category' => 'subscriber',
            'parameters' => [
                'tag_ids' => 'array',
                'operator' => 'string', // 'any', 'all', 'none'
            ],
        ]);

        $this->register_condition('subscriber_engagement_score', [
            'name' => 'Engagement score',
            'description' => 'Check subscriber engagement score',
            'category' => 'subscriber',
            'parameters' => [
                'operator' => 'string', // 'greater_than', 'less_than', 'equals', 'between'
                'value' => 'integer',
                'value_max' => 'integer',
            ],
        ]);

        $this->register_condition('subscriber_source', [
            'name' => 'Subscriber source',
            'description' => 'Check how subscriber was added',
            'category' => 'subscriber',
            'parameters' => [
                'sources' => 'array',
            ],
        ]);

        // Email engagement conditions
        $this->register_condition('email_engagement', [
            'name' => 'Email engagement history',
            'description' => 'Check past email engagement behavior',
            'category' => 'engagement',
            'parameters' => [
                'engagement_type' => 'string', // 'opened', 'clicked', 'not_opened'
                'timeframe' => 'integer', // days
                'count' => 'integer',
            ],
        ]);

        // WooCommerce conditions
        if (class_exists('WooCommerce')) {
            $this->register_condition('total_spent', [
                'name' => 'Total amount spent',
                'description' => 'Check customer total spending',
                'category' => 'woocommerce',
                'parameters' => [
                    'operator' => 'string',
                    'amount' => 'float',
                    'timeframe' => 'integer',
                ],
            ]);

            $this->register_condition('order_count', [
                'name' => 'Number of orders',
                'description' => 'Check customer order count',
                'category' => 'woocommerce',
                'parameters' => [
                    'operator' => 'string',
                    'count' => 'integer',
                    'timeframe' => 'integer',
                ],
            ]);

            $this->register_condition('product_purchased', [
                'name' => 'Product purchased',
                'description' => 'Check if specific products were purchased',
                'category' => 'woocommerce',
                'parameters' => [
                    'product_ids' => 'array',
                    'operator' => 'string', // 'any', 'all', 'none'
                    'timeframe' => 'integer',
                ],
            ]);

            $this->register_condition('product_category', [
                'name' => 'Product category purchased',
                'description' => 'Check if products from categories were purchased',
                'category' => 'woocommerce',
                'parameters' => [
                    'category_ids' => 'array',
                    'operator' => 'string',
                    'timeframe' => 'integer',
                ],
            ]);
        }

        // Time-based conditions
        $this->register_condition('time_delay', [
            'name' => 'Time delay',
            'description' => 'Wait for specified time period',
            'category' => 'time',
            'parameters' => [
                'delay_value' => 'integer',
                'delay_unit' => 'string', // 'minutes', 'hours', 'days', 'weeks'
            ],
        ]);

        $this->register_condition('day_of_week', [
            'name' => 'Day of week',
            'description' => 'Check current day of the week',
            'category' => 'time',
            'parameters' => [
                'days' => 'array', // 0-6 (Sunday-Saturday)
            ],
        ]);

        $this->register_condition('time_of_day', [
            'name' => 'Time of day',
            'description' => 'Check current time of day',
            'category' => 'time',
            'parameters' => [
                'start_time' => 'string', // HH:MM format
                'end_time' => 'string',
            ],
        ]);
    }

    /**
     * Register core workflow actions
     */
    private function register_core_actions(): void
    {
        // Email actions
        $this->register_action('send_email', [
            'name' => 'Send Email',
            'description' => 'Send an email to the subscriber',
            'category' => 'email',
            'parameters' => [
                'template_id' => 'integer',
                'subject' => 'string',
                'content' => 'string',
                'from_email' => 'string',
                'from_name' => 'string',
            ],
        ]);

        $this->register_action('send_newsletter', [
            'name' => 'Send Newsletter',
            'description' => 'Send a pre-created newsletter',
            'category' => 'email',
            'parameters' => [
                'newsletter_id' => 'integer',
            ],
        ]);

        // Subscriber management actions
        $this->register_action('add_tag', [
            'name' => 'Add Tag',
            'description' => 'Add tag to subscriber',
            'category' => 'subscriber',
            'parameters' => [
                'tag_ids' => 'array',
            ],
        ]);

        $this->register_action('remove_tag', [
            'name' => 'Remove Tag',
            'description' => 'Remove tag from subscriber',
            'category' => 'subscriber',
            'parameters' => [
                'tag_ids' => 'array',
            ],
        ]);

        $this->register_action('update_subscriber', [
            'name' => 'Update Subscriber',
            'description' => 'Update subscriber information',
            'category' => 'subscriber',
            'parameters' => [
                'fields' => 'array', // field => value pairs
            ],
        ]);

        $this->register_action('add_to_segment', [
            'name' => 'Add to Segment',
            'description' => 'Add subscriber to segment',
            'category' => 'subscriber',
            'parameters' => [
                'segment_id' => 'integer',
            ],
        ]);

        // Integration actions
        if (class_exists('WooCommerce')) {
            $this->register_action('create_coupon', [
                'name' => 'Create WooCommerce Coupon',
                'description' => 'Create personalized discount coupon',
                'category' => 'woocommerce',
                'parameters' => [
                    'coupon_amount' => 'float',
                    'discount_type' => 'string',
                    'expiry_days' => 'integer',
                    'usage_limit' => 'integer',
                ],
            ]);
        }

        // Workflow control actions
        $this->register_action('wait', [
            'name' => 'Wait',
            'description' => 'Pause workflow execution',
            'category' => 'control',
            'parameters' => [
                'delay_value' => 'integer',
                'delay_unit' => 'string',
            ],
        ]);

        $this->register_action('stop_workflow', [
            'name' => 'Stop Workflow',
            'description' => 'Stop workflow execution for this subscriber',
            'category' => 'control',
            'parameters' => [],
        ]);

        $this->register_action('trigger_webhook', [
            'name' => 'Trigger Webhook',
            'description' => 'Send HTTP request to external URL',
            'category' => 'integration',
            'parameters' => [
                'url' => 'string',
                'method' => 'string',
                'headers' => 'array',
                'data' => 'array',
            ],
        ]);
    }

    /**
     * Register a trigger
     */
    public function register_trigger($trigger_id, array $config): void
    {
        $this->trigger_handlers[$trigger_id] = array_merge([
            'id' => $trigger_id,
            'callback' => null,
        ], $config);

        $this->logger->debug('Registered workflow trigger', [
            'trigger_id' => $trigger_id,
            'name' => $config['name'],
        ]);
    }

    /**
     * Register a condition
     */
    public function register_condition(string $condition_id, $config): void
    {
        $this->condition_evaluators[$condition_id] = array_merge([
            'id' => $condition_id,
            'evaluator' => [$this, 'evaluate_' . $condition_id],
        ], $config);
    }

    /**
     * Register an action
     */
    public function register_action(string $action_id, $config): void
    {
        $this->action_processors[$action_id] = array_merge([
            'id' => $action_id,
            'processor' => [$this, 'process_' . $action_id],
        ], $config);
    }

    /**
     * Load active workflows from database
     */
    private function load_active_workflows(): void
    {
        global $wpdb;

        $workflows_table = TableResolver::get('workflows');

        $workflows = $wpdb->get_results(
            "SELECT * FROM $workflows_table WHERE status = 'active' ORDER BY priority DESC",
        );

        foreach ($workflows as $workflow) {
            $this->active_workflows[$workflow->id] = [
                'id' => $workflow->id,
                'name' => $workflow->name,
                'trigger_type' => $workflow->trigger_type,
                'trigger_data' => json_decode($workflow->trigger_data, true),
                'steps' => $this->load_workflow_steps($workflow->id),
                'priority' => $workflow->priority,
            ];
        }

        $this->logger->info('Loaded active workflows', [
            'count' => \count($this->active_workflows),
        ]);
    }

    /**
     * Load workflow steps
     */
    private function load_workflow_steps($workflow_id)
    {
        global $wpdb;

        $steps_table = TableResolver::get('workflow_steps');

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM $steps_table WHERE workflow_id = %d ORDER BY step_order ASC",
                $workflow_id,
            ),
        );
    }

    /**
     * Set up event listeners for workflow triggers
     */
    private function setup_event_listeners(): void
    {
        // Subscriber events
        add_action('dpemail_subscriber_created', $this->handle_subscriber_added(...), 10, 2);
        add_action('dpemail_subscriber_updated', $this->handle_subscriber_updated(...), 10, 2);
        add_action('dpemail_subscriber_tagged', $this->handle_subscriber_tagged(...), 10, 3);

        // Email engagement events
        add_action('dpemail_email_opened', $this->handle_email_opened(...), 10, 2);
        add_action('dpemail_email_clicked', $this->handle_email_clicked(...), 10, 2);

        // WooCommerce events
        if (class_exists('WooCommerce')) {
            add_action('woocommerce_order_status_completed', $this->handle_order_completed(...), 10, 2);
            add_action('dpemail_cart_abandoned', [$this, 'handle_cart_abandoned'], 10, 2);
        }
    }

    /**
     * Trigger a workflow
     */
    public function trigger_workflow($trigger_type, $trigger_data): void
    {
        foreach ($this->active_workflows as $workflow) {
            if ($workflow['trigger_type'] !== $trigger_type) {
                continue;
            }
            // Check if trigger conditions match
            if (!$this->trigger_matches($workflow, $trigger_data)) {
                continue;
            }
            $this->start_workflow_instance($workflow['id'], $trigger_data);
        }
    }

    /**
     * Check if trigger matches workflow conditions
     */
    private function trigger_matches($workflow, $trigger_data)
    {
        $trigger_config = $workflow['trigger_data'] ?? [];

        // Basic matching - can be extended with more complex logic
        if (empty($trigger_config)) {
            return true; // No specific trigger conditions
        }

        // Example: Product-specific trigger
        if (isset($trigger_config['product_ids']) && isset($trigger_data['product_id'])) {
            return \in_array($trigger_data['product_id'], $trigger_config['product_ids'], true);
        }

        // Example: Tag-specific trigger
        if (isset($trigger_config['tag_ids']) && isset($trigger_data['tag_id'])) {
            return \in_array($trigger_data['tag_id'], $trigger_config['tag_ids'], true);
        }

        return true;
    }

    /**
     * Start a new workflow instance
     */
    private function start_workflow_instance($workflow_id, $trigger_data)
    {
        global $wpdb;

        // Get subscriber ID from trigger data
        $subscriber_id = $trigger_data['subscriber_id'] ?? null;
        if (!$subscriber_id && isset($trigger_data['email'])) {
            $subscriber = $this->subscriber_manager->get_subscriber_by_email($trigger_data['email']);
            $subscriber_id = $subscriber ? $subscriber->id : null;
        }

        if (!$subscriber_id) {
            $this->logger->warning('Cannot start workflow: no subscriber ID', [
                'workflow_id' => $workflow_id,
                'trigger_data' => $trigger_data,
            ]);
            return false;
        }

        $triggers_table = TableResolver::get('workflow_triggers');

        // Check if this subscriber is already in this workflow
        $existing = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM $triggers_table WHERE workflow_id = %d AND subscriber_id = %d AND status = 'active'",
                $workflow_id,
                $subscriber_id,
            ),
        );

        if ($existing) {
            $this->logger->debug('Subscriber already in workflow', [
                'workflow_id' => $workflow_id,
                'subscriber_id' => $subscriber_id,
            ]);
            return false;
        }

        // Create new workflow instance
        $result = $wpdb->insert(
            $triggers_table,
            [
                'workflow_id' => $workflow_id,
                'subscriber_id' => $subscriber_id,
                'current_step' => 1,
                'status' => 'active',
                'trigger_data' => wp_json_encode($trigger_data),
                'next_execution' => current_time('mysql'),
                'started_at' => current_time('mysql'),
            ],
        );

        if ($result) {
            $instance_id = $wpdb->insert_id;

            // Update workflow stats
            $wpdb->query(
                $wpdb->prepare(
                    'UPDATE ' . TableResolver::get('workflows') . ' SET total_triggered = total_triggered + 1 WHERE id = %d',
                    $workflow_id,
                ),
            );

            $this->logger->info('Started workflow instance', [
                'workflow_id' => $workflow_id,
                'subscriber_id' => $subscriber_id,
                'instance_id' => $instance_id,
            ]);

            return $instance_id;
        }

        return false;
    }

    /**
     * Process pending workflow triggers
     */
    public function process_pending_triggers(): void
    {
        global $wpdb;

        $triggers_table = TableResolver::get('workflow_triggers');

        // Get pending triggers that are ready to execute
        $pending_triggers = $wpdb->get_results(
            "SELECT * FROM $triggers_table
            WHERE status = 'active'
            AND next_execution <= NOW()
            ORDER BY next_execution ASC
            LIMIT 50",
        );

        foreach ($pending_triggers as $trigger) {
            $this->process_workflow_step($trigger);
        }

        if (!empty($pending_triggers)) {
            $this->logger->info('Processed workflow triggers', [
                'count' => \count($pending_triggers),
            ]);
        }
    }

    /**
     * Process a single workflow step
     */
    private function process_workflow_step($trigger_instance): void
    {
        $workflow = $this->active_workflows[$trigger_instance->workflow_id] ?? null;
        if (!$workflow) {
            $this->logger->warning('Workflow not found for trigger', [
                'trigger_id' => $trigger_instance->id,
                'workflow_id' => $trigger_instance->workflow_id,
            ]);
            return;
        }

        $current_step = $trigger_instance->current_step;
        $step = $workflow['steps'][$current_step - 1] ?? null;

        if (!$step) {
            // Workflow completed
            $this->complete_workflow_instance($trigger_instance->id, $trigger_instance->workflow_id);
            return;
        }

        $step_data = json_decode($step->step_data, true);
        $conditions = json_decode($step->conditions, true);

        // Evaluate step conditions
        if (!empty($conditions)) {
            $conditions_met = $this->evaluate_conditions($conditions, $trigger_instance);
            if (!$conditions_met) {
                // Move to next step if conditions not met
                $this->advance_to_next_step($trigger_instance->id, $current_step + 1);
                return;
            }
        }

        // Process step action
        $result = $this->process_step_action($step->step_type, $step_data, $trigger_instance);

        if ($result === false) {
            // Action failed - mark as failed
            $this->fail_workflow_instance($trigger_instance->id, 'Action failed: ' . $step->step_type);
            return;
        }

        // Calculate next execution time based on delay
        $next_execution = $this->calculate_next_execution($step->delay_value, $step->delay_unit);

        // Advance to next step
        $this->advance_to_next_step($trigger_instance->id, $current_step + 1, $next_execution);
    }

    /**
     * Evaluate step conditions
     */
    private function evaluate_conditions($conditions, $trigger_instance): bool
    {
        $subscriber = $this->subscriber_manager->get_subscriber($trigger_instance->subscriber_id);
        if (!$subscriber) {
            return false;
        }

        foreach ($conditions as $condition) {
            $condition_id = $condition['type'];
            $condition_params = $condition['parameters'] ?? [];

            if (!isset($this->condition_evaluators[$condition_id])) {
                $this->logger->warning('Unknown condition type', ['condition_id' => $condition_id]);
                continue;
            }

            $evaluator = $this->condition_evaluators[$condition_id]['evaluator'];
            $result = \call_user_func($evaluator, $condition_params, $subscriber, $trigger_instance);

            if (!$result) {
                return false; // All conditions must pass
            }
        }

        return true;
    }

    /**
     * Process step action
     */
    private function process_step_action($action_type, $action_data, $trigger_instance)
    {
        if (!isset($this->action_processors[$action_type])) {
            $this->logger->error('Unknown action type', ['action_type' => $action_type]);
            return false;
        }

        $processor = $this->action_processors[$action_type]['processor'];

        try {
            return \call_user_func($processor, $action_data, $trigger_instance);
        } catch (Exception $e) {
            $this->logger->error('Action processing failed', [
                'action_type' => $action_type,
                'error' => $e->getMessage(),
                'trigger_id' => $trigger_instance->id,
            ]);
            return false;
        }
    }

    /**
     * Calculate next execution time
     */
    private function calculate_next_execution($delay_value, $delay_unit)
    {
        if (!$delay_value || $delay_value <= 0) {
            return current_time('mysql');
        }
        $seconds = match ($delay_unit) {
            'minutes' => $delay_value * 60,
            'hours' => $delay_value * 3600,
            'days' => $delay_value * 86400,
            'weeks' => $delay_value * 604800,
            default => $delay_value * 60,
        };

        return gmdate('Y-m-d H:i:s', time() + $seconds);
    }

    /**
     * Advance workflow to next step
     */
    private function advance_to_next_step($trigger_instance_id, int|float $next_step, $next_execution = null): void
    {
        global $wpdb;

        if ($next_execution === null) {
            $next_execution = current_time('mysql');
        }

        $wpdb->update(
            TableResolver::get('workflow_triggers'),
            [
                'current_step' => $next_step,
                'next_execution' => $next_execution,
            ],
            ['id' => $trigger_instance_id],
        );
    }

    /**
     * Complete workflow instance
     */
    private function complete_workflow_instance($trigger_instance_id, $workflow_id): void
    {
        global $wpdb;

        $wpdb->update(
            TableResolver::get('workflow_triggers'),
            [
                'status' => 'completed',
                'completed_at' => current_time('mysql'),
            ],
            ['id' => $trigger_instance_id],
        );

        // Update workflow completion stats
        $wpdb->query(
            $wpdb->prepare(
                'UPDATE ' . TableResolver::get('workflows') . ' SET total_completed = total_completed + 1 WHERE id = %d',
                $workflow_id,
            ),
        );

        $this->logger->info('Workflow instance completed', [
            'trigger_instance_id' => $trigger_instance_id,
            'workflow_id' => $workflow_id,
        ]);
    }

    /**
     * Fail workflow instance
     */
    private function fail_workflow_instance($trigger_instance_id, string $error_message): void
    {
        global $wpdb;

        $wpdb->update(
            TableResolver::get('workflow_triggers'),
            [
                'status' => 'failed',
                'completed_at' => current_time('mysql'),
                'trigger_data' => wp_json_encode(['error' => $error_message]),
            ],
            ['id' => $trigger_instance_id],
        );

        $this->logger->error('Workflow instance failed', [
            'trigger_instance_id' => $trigger_instance_id,
            'error' => $error_message,
        ]);
    }

    // Event handlers for triggering workflows
    public function handle_subscriber_added($subscriber_id, $subscriber_data): void
    {
        $this->trigger_workflow('subscriber_added', array_merge($subscriber_data, [
            'subscriber_id' => $subscriber_id,
        ]));
    }

    public function handle_subscriber_updated($subscriber_id, $update_data): void
    {
        $this->trigger_workflow('subscriber_updated', [
            'subscriber_id' => $subscriber_id,
            'changes' => $update_data,
        ]);
    }

    public function handle_subscriber_tagged($subscriber_id, $tag_id, $tag_name): void
    {
        $this->trigger_workflow('subscriber_tagged', [
            'subscriber_id' => $subscriber_id,
            'tag_id' => $tag_id,
            'tag_name' => $tag_name,
        ]);
    }

    public function handle_email_opened($email_id, $subscriber_data): void
    {
        $this->trigger_workflow('email_opened', array_merge($subscriber_data, [
            'email_id' => $email_id,
        ]));
    }

    public function handle_email_clicked($email_id, $click_data): void
    {
        $this->trigger_workflow('email_clicked', array_merge($click_data, [
            'email_id' => $email_id,
        ]));
    }

    public function handle_order_completed($order_id, $order): void
    {
        $customer_email = $order->get_billing_email();
        $subscriber = $this->subscriber_manager->get_subscriber_by_email($customer_email);

        if ($subscriber) {
            $this->trigger_workflow('order_completed', [
                'subscriber_id' => $subscriber->id,
                'order_id' => $order_id,
                'customer_email' => $customer_email,
                'order_total' => $order->get_total(),
                'products' => $this->extract_order_products($order),
            ]);
        }
    }

    /**
     * Extract product data from order
     * @return array<mixed, array<'id'|'name'|'quantity'|'total', mixed>>
     */
    private function extract_order_products($order): array
    {
        $products = [];
        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            if ($product) {
                $products[] = [
                    'id' => $product->get_id(),
                    'name' => $product->get_name(),
                    'quantity' => $item->get_quantity(),
                    'total' => $item->get_total(),
                ];
            }
        }
        return $products;
    }
}
