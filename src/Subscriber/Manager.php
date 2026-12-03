<?php

declare(strict_types=1);

namespace DpemailWP\Subscriber;

use DpemailWP\Database\TableResolver;
use DpemailWP\Subscriber\EngagementSettings;
use DpemailWP\Utils\Logger;
use WC_Customer;

class Manager
{
    private Logger $logger;

    private static ?self $instance = null;

    public function __construct()
    {
        $this->logger = new Logger();

        // Hook into WordPress and WooCommerce events
        $this->setup_hooks();
    }

    /**
     * Shared accessor for sibling plugins and internal boot code.
     *
     * The constructor registers WordPress/WooCommerce hooks, so consumers
     * should obtain the Manager through this memoised accessor rather than
     * constructing a fresh one (which would re-register those hooks). This is
     * the canonical entry point referenced by the public tagging API docs.
     */
    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Set up WordPress and WooCommerce hooks for real-time synchronization
     */
    private function setup_hooks(): void
    {
        // WordPress user events
        add_action('user_register', $this->sync_wordpress_user(...), 10, 1);
        add_action('profile_update', $this->sync_wordpress_user_update(...), 10, 2);
        add_action('delete_user', $this->handle_user_deletion(...), 10, 2);

        // WooCommerce customer events
        add_action('woocommerce_created_customer', $this->sync_woocommerce_customer(...), 10, 3);
        add_action('woocommerce_customer_save_address', $this->sync_customer_address_update(...), 10, 2);

        // WooCommerce order events
        add_action('woocommerce_checkout_order_processed', $this->track_order_creation(...), 10, 3);
        add_action('woocommerce_order_status_completed', $this->process_completed_order(...), 10, 2);
        add_action('woocommerce_order_status_cancelled', $this->handle_order_cancellation(...), 10, 2);
        add_action('woocommerce_order_status_refunded', $this->process_order_refund(...), 10, 2);

        // Cart and product interaction tracking
        add_action('woocommerce_add_to_cart', $this->track_cart_activity(...), 10, 6);
        add_action('woocommerce_cart_updated', $this->monitor_cart_changes(...), 10);

        // Email engagement tracking
        add_action('dpemail_email_opened', $this->track_email_engagement(...), 10, 2);
        add_action('dpemail_email_clicked', $this->track_email_engagement(...), 10, 2);
        add_action('dpemail_email_bounced', $this->handle_email_bounce(...), 10, 2);
        add_action('dpemail_email_unsubscribed', $this->handle_unsubscribe(...), 10, 2);
        add_action('dpemail_spam_complaint', $this->handle_spam_complaint(...), 10, 1);
    }

    /**
     * Create or update subscriber from email address
     */
    public function create_or_update_subscriber($email, $data = [])
    {
        global $wpdb;

        if (!is_email($email)) {
            $this->logger->error('Invalid email address provided', ['email' => $email]);
            return false;
        }

        $table_name = TableResolver::get('subscribers');

        // Check if subscriber already exists
        $existing = $this->get_subscriber_by_email($email);

        if ($existing) {
            return $this->update_subscriber($existing->id, $data);
        }

        // Prepare default data
        $default_data = [
            'email' => $email,
            'status' => 'active',
            'first_name' => '',
            'last_name' => '',
            'source' => 'manual',
            'opt_in_date' => current_time('mysql'),
            'engagement_score' => 0,
            'lifetime_value' => 0.00,
            'total_orders' => 0,
        ];

        // Merge with provided data
        $subscriber_data = array_merge($default_data, $data);

        // Link to WordPress user if exists
        $wp_user = get_user_by('email', $email);
        if ($wp_user) {
            $subscriber_data['user_id'] = $wp_user->ID;
            $subscriber_data['first_name'] = $wp_user->first_name ?: $subscriber_data['first_name'];
            $subscriber_data['last_name'] = $wp_user->last_name ?: $subscriber_data['last_name'];
        }

        // Calculate WooCommerce metrics if available
        if (class_exists('WooCommerce') && $wp_user) {
            $woo_metrics = $this->calculate_woocommerce_metrics($wp_user->ID);
            $subscriber_data = array_merge($subscriber_data, $woo_metrics);
        }

        $result = $wpdb->insert($table_name, $subscriber_data);

        if ($result === false) {
            $this->logger->error('Failed to create subscriber', [
                'email' => $email,
                'error' => $wpdb->last_error,
            ]);
            return false;
        }

        $subscriber_id = $wpdb->insert_id;

        $this->logger->info('Subscriber created successfully', [
            'subscriber_id' => $subscriber_id,
            'email' => $email,
            'source' => $subscriber_data['source'],
        ]);

        // Trigger action for other systems
        do_action('dpemail_subscriber_created', $subscriber_id, $subscriber_data);

        return $subscriber_id;
    }

    /**
     * Update existing subscriber
     */
    public function update_subscriber($subscriber_id, array $data): bool
    {
        global $wpdb;

        $table_name = TableResolver::get('subscribers');

        // Add updated_at timestamp
        $data['updated_at'] = current_time('mysql');

        $result = $wpdb->update(
            $table_name,
            $data,
            ['id' => $subscriber_id],
        );

        if ($result === false) {
            $this->logger->error('Failed to update subscriber', [
                'subscriber_id' => $subscriber_id,
                'error' => $wpdb->last_error,
            ]);
            return false;
        }

        $this->logger->info('Subscriber updated successfully', [
            'subscriber_id' => $subscriber_id,
            'updated_fields' => array_keys($data),
        ]);

        // Trigger action for other systems
        do_action('dpemail_subscriber_updated', $subscriber_id, $data);

        return true;
    }

    /**
     * Get subscriber by email
     */
    public function get_subscriber_by_email($email)
    {
        global $wpdb;

        $table_name = TableResolver::get('subscribers');

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM $table_name WHERE email = %s",
                $email,
            ),
        );
    }

    /**
     * Get subscriber by ID
     */
    public function get_subscriber($subscriber_id)
    {
        global $wpdb;

        $table_name = TableResolver::get('subscribers');

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM $table_name WHERE id = %d",
                $subscriber_id,
            ),
        );
    }

    /**
     * Get subscriber with all linked data (360-degree view)
     */
    public function get_subscriber_complete($subscriber_id)
    {
        $subscriber = $this->get_subscriber($subscriber_id);

        if (!$subscriber) {
            return false;
        }

        // Add WordPress user data
        if ($subscriber->user_id) {
            $subscriber->wordpress_user = get_userdata($subscriber->user_id);
        }

        // Add WooCommerce customer data
        if (class_exists('WooCommerce') && $subscriber->user_id) {
            $subscriber->woocommerce_data = $this->get_woocommerce_customer_data($subscriber->user_id);
        }

        // Add subscriber meta
        $subscriber->meta = $this->get_subscriber_meta($subscriber_id);

        // Add tags
        $subscriber->tags = $this->get_subscriber_tags($subscriber_id);

        // Add recent activity
        $subscriber->recent_activity = $this->get_subscriber_activity($subscriber_id, 10);

        return $subscriber;
    }

    /**
     * Calculate WooCommerce metrics for a user
     */
    private function calculate_woocommerce_metrics($user_id): array
    {
        if (!class_exists('WooCommerce')) {
            return [];
        }

        new WC_Customer($user_id);
        $orders = wc_get_orders([
            'customer_id' => $user_id,
            'status' => ['completed', 'processing'],
            'limit' => -1,
        ]);

        $total_orders = \count($orders);
        $lifetime_value = 0;
        $last_order_date = null;

        foreach ($orders as $order) {
            $lifetime_value += $order->get_total();
            if (!$last_order_date || $order->get_date_created() > $last_order_date) {
                $last_order_date = $order->get_date_created();
            }
        }

        return [
            'total_orders' => $total_orders,
            'lifetime_value' => $lifetime_value,
            'last_order_date' => $last_order_date ? $last_order_date->format('Y-m-d H:i:s') : null,
        ];
    }

    /**
     * Sync WordPress user to subscriber
     */
    public function sync_wordpress_user($user_id): void
    {
        $user = get_userdata($user_id);

        if (!$user) {
            return;
        }

        $subscriber_id = $this->create_or_update_subscriber($user->user_email, [
            'user_id' => $user_id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'source' => 'wordpress_registration',
            'consent_method' => 'wordpress_registration',
            'status' => 'active', // Will be changed to 'pending' by EmailVerification if enabled
        ]);

        // Fire action for email verification integration
        do_action('dpemail_wordpress_user_registered', $user_id, $user->user_email, $subscriber_id);
    }

    /**
     * Handle WordPress user profile updates
     */
    public function sync_wordpress_user_update($user_id, $old_user_data): void
    {
        $user = get_userdata($user_id);

        if (!$user) {
            return;
        }

        $subscriber = $this->get_subscriber_by_email($user->user_email);

        if ($subscriber) {
            $this->update_subscriber($subscriber->id, [
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
            ]);
        }
    }

    /**
     * Sync WooCommerce customer creation
     */
    public function sync_woocommerce_customer($customer_id, $new_customer_data, $password_generated): void
    {
        $customer = new WC_Customer($customer_id);

        $this->create_or_update_subscriber($customer->get_email(), [
            'user_id' => $customer_id,
            'first_name' => $customer->get_first_name(),
            'last_name' => $customer->get_last_name(),
            'source' => 'woocommerce_checkout',
        ]);
    }

    /**
     * Track order creation for subscriber metrics
     */
    public function track_order_creation($order_id, $posted_data, $order): void
    {
        $customer_email = $order->get_billing_email();

        if (!$customer_email) {
            return;
        }

        $subscriber = $this->get_subscriber_by_email($customer_email);

        if (!$subscriber) {
            // Create subscriber from order data
            $this->create_or_update_subscriber($customer_email, [
                'first_name' => $order->get_billing_first_name(),
                'last_name' => $order->get_billing_last_name(),
                'source' => 'woocommerce_checkout',
            ]);
        }

        // Track the order event
        $this->track_event('order_created', $customer_email, [
            'order_id' => $order_id,
            'order_total' => $order->get_total(),
            'order_status' => $order->get_status(),
        ]);
    }

    /**
     * Process completed order for metrics update
     */
    public function process_completed_order($order_id, $order): void
    {
        $customer_email = $order->get_billing_email();
        $subscriber = $this->get_subscriber_by_email($customer_email);

        if (!$subscriber) {
            return;
        }

        // Recalculate WooCommerce metrics
        if ($subscriber->user_id) {
            $metrics = $this->calculate_woocommerce_metrics($subscriber->user_id);
            $this->update_subscriber($subscriber->id, $metrics);
        }

        // Track completion event
        $this->track_event('order_completed', $customer_email, [
            'order_id' => $order_id,
            'order_total' => $order->get_total(),
        ]);

        // Update engagement score
        $this->update_engagement_score($subscriber->id, 10); // +10 for completed purchase
    }

    /**
     * Track email engagement events
     */
    public function track_email_engagement($email, array $event_data): void
    {
        $subscriber = $this->get_subscriber_by_email($email);

        if (!$subscriber) {
            return;
        }

        // Update last activity
        $this->update_subscriber($subscriber->id, [
            'last_activity' => current_time('mysql'),
        ]);

        $is_bot = !empty($event_data['is_bot']);
        $delta  = 0;

        switch ($event_data['event_type']) {
            case 'opened':
                if (!$is_bot) {
                    $delta = EngagementSettings::weight('human_open');
                }
                break;
            case 'clicked':
                if (!$is_bot) {
                    $delta = EngagementSettings::weight('human_click');
                }
                break;
        }

        if ($delta !== 0) {
            $this->update_engagement_score($subscriber->id, $delta);
        }
    }

    /**
     * Update subscriber engagement score
     */
    private function update_engagement_score($subscriber_id, int $delta): void
    {
        global $wpdb;

        $table_name = TableResolver::get('subscribers');
        $floor      = EngagementSettings::floor();
        $cap        = EngagementSettings::cap();

        $wpdb->query(
            $wpdb->prepare(
                "UPDATE $table_name
                SET engagement_score = GREATEST(%d, LEAST(%d, engagement_score + %d)),
                    updated_at = %s
                WHERE id = %d",
                $floor,
                $cap,
                $delta,
                current_time('mysql'),
                $subscriber_id,
            ),
        );
    }

    /**
     * Track events for subscribers
     */
    private function track_event(string $event_type, $email, $event_data = []): void
    {
        global $wpdb;

        $events_table = TableResolver::get('events');

        $wpdb->insert($events_table, [
            'email_id' => wp_generate_uuid4(),
            'event_type' => $event_type,
            'event_data' => json_encode($event_data),
            'recipient' => $email,
            'created_at' => current_time('mysql'),
        ]);
    }

    /**
     * Get subscriber metadata
     */
    public function get_subscriber_meta($subscriber_id, $meta_key = null)
    {
        global $wpdb;

        $table_name = TableResolver::get('subscriber_meta');

        if ($meta_key) {
            return $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT meta_value FROM $table_name WHERE subscriber_id = %d AND meta_key = %s",
                    $subscriber_id,
                    $meta_key,
                ),
            );
        }

        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT meta_key, meta_value FROM $table_name WHERE subscriber_id = %d",
                $subscriber_id,
            ),
        );

        $meta = [];
        foreach ($results as $row) {
            $meta[$row->meta_key] = $row->meta_value;
        }

        return $meta;
    }

    /**
     * Update subscriber metadata
     */
    public function update_subscriber_meta($subscriber_id, $meta_key, $meta_value)
    {
        global $wpdb;

        $table_name = TableResolver::get('subscriber_meta');

        $existing = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT meta_id FROM $table_name WHERE subscriber_id = %d AND meta_key = %s",
                $subscriber_id,
                $meta_key,
            ),
        );

        if ($existing) {
            return $wpdb->update(
                $table_name,
                [
                    'meta_value' => $meta_value,
                    'updated_at' => current_time('mysql'),
                ],
                [
                    'subscriber_id' => $subscriber_id,
                    'meta_key' => $meta_key,
                ],
            );
        }
        return $wpdb->insert(
            $table_name,
            [
                'subscriber_id' => $subscriber_id,
                'meta_key' => $meta_key,
                'meta_value' => $meta_value,
            ],
        );
    }

    /**
     * Get subscriber tags
     */
    public function get_subscriber_tags($subscriber_id)
    {
        global $wpdb;

        $tags_table = TableResolver::get('tags');
        $subscriber_tags_table = TableResolver::get('subscriber_tags');
        $tags_query = "
            SELECT t.*
            FROM $tags_table t
            INNER JOIN $subscriber_tags_table st ON t.id = st.tag_id
            WHERE st.subscriber_id = %d
            ORDER BY t.name
        ";

        return $wpdb->get_results(
            $wpdb->prepare($tags_query, $subscriber_id),
        );
    }

    /**
     * Batch-fetch tags for many subscribers in a single query.
     *
     * Use this instead of calling get_subscriber_tags() inside a loop — the
     * per-row call is a textbook N+1 that collapses to one query here.
     *
     * @param int[] $subscriber_ids
     * @return array<int, array<int, object>> Map of subscriber_id => array of tag rows (may be empty)
     */
    public function get_tags_for_subscribers(array $subscriber_ids): array
    {
        global $wpdb;

        // Normalize and validate — guarantees %d placeholders receive ints only.
        $subscriber_ids = array_values(array_unique(array_map('intval', $subscriber_ids)));
        $subscriber_ids = array_filter($subscriber_ids, static fn (int $id): bool => $id > 0);

        // Pre-seed the result so every requested id has at least an empty array.
        $result = array_fill_keys($subscriber_ids, []);
        if ($subscriber_ids === []) {
            return $result;
        }

        $tags_table = TableResolver::get('tags');
        $subscriber_tags_table = TableResolver::get('subscriber_tags');

        $placeholders = implode(',', array_fill(0, \count($subscriber_ids), '%d'));
        $query = "
            SELECT st.subscriber_id, t.*
            FROM $tags_table t
            INNER JOIN $subscriber_tags_table st ON t.id = st.tag_id
            WHERE st.subscriber_id IN ($placeholders)
            ORDER BY st.subscriber_id, t.name
        ";

        $rows = $wpdb->get_results(
            $wpdb->prepare($query, ...$subscriber_ids),
        );

        foreach ($rows as $row) {
            $result[(int) $row->subscriber_id][] = $row;
        }

        return $result;
    }

    /**
     * Create-or-get a tag by name. Returns the tag id, or 0 on invalid input.
     *
     * Resolves by slug against the tags.slug UNIQUE key. An existing tag is
     * returned untouched — color/description in $args apply only on first
     * creation. Safe under concurrency: if the insert loses a UNIQUE-slug race
     * it re-selects the winner; a still-empty re-select means a real DB error.
     *
     * Supported $args: 'color' (hex, defaults to schema default), 'description'.
     *
     * @param array<string, mixed> $args
     */
    public function ensure_tag(string $name, array $args = []): int
    {
        global $wpdb;

        $name = sanitize_text_field(trim($name));
        if ($name === '') {
            return 0;
        }

        $slug = sanitize_title($name);
        if ($slug === '') {
            return 0;
        }

        $tags_table = TableResolver::get('tags');

        $existing = $wpdb->get_var(
            $wpdb->prepare("SELECT id FROM $tags_table WHERE slug = %s", $slug),
        );
        if ($existing) {
            return (int) $existing;
        }

        $data = [
            'name' => $name,
            'slug' => $slug,
            'color' => isset($args['color']) ? $args['color'] : '#3498db',
            'subscriber_count' => 0,
        ];
        if (isset($args['description'])) {
            $data['description'] = $args['description'];
        }

        $result = $wpdb->insert($tags_table, $data);

        if ($result === false) {
            // Insert failed: re-select before deciding. A concurrent insert may
            // have won the UNIQUE-slug race; otherwise it was a genuine error.
            $again = $wpdb->get_var(
                $wpdb->prepare("SELECT id FROM $tags_table WHERE slug = %s", $slug),
            );
            return $again ? (int) $again : 0;
        }

        $tag_id = (int) $wpdb->insert_id;
        $this->invalidate_tag_cache();

        return $tag_id;
    }

    /**
     * Attach a tag to a subscriber. Returns true on success or if already
     * attached; false on unknown subscriber, unknown int tag id, an unresolvable
     * string tag, or a genuine insert error.
     *
     * A string $tag is create-or-get via ensure_tag(); an int $tag must already
     * exist (it is never silently created). Idempotent: an existing relationship
     * is a no-op. On a real insert it increments subscriber_count, fires the
     * 3-arg dpemail_subscriber_tagged (drives automation) then the 2-arg
     * dpemail_subscriber_tag_added (admin parity), and busts the tag cache.
     */
    public function add_subscriber_tag(int $subscriber_id, int|string $tag): bool
    {
        global $wpdb;

        if (!$this->get_subscriber($subscriber_id)) {
            return false;
        }

        if (\is_string($tag)) {
            $tag_id = $this->ensure_tag($tag);
            if ($tag_id === 0) {
                return false;
            }
        } else {
            $tag_id = $tag;
        }

        $tags_table = TableResolver::get('tags');

        // Fetch the canonical row — doubles as the int-tag existence check and
        // supplies the name for the automation hook.
        $tag_row = $wpdb->get_row(
            $wpdb->prepare("SELECT id, name FROM $tags_table WHERE id = %d", $tag_id),
        );
        if (!$tag_row) {
            return false;
        }

        $st_table = TableResolver::get('subscriber_tags');

        // Common idempotent case: already attached.
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $st_table WHERE subscriber_id = %d AND tag_id = %d",
            $subscriber_id,
            $tag_id,
        ));
        if ($exists) {
            return true;
        }

        $result = $wpdb->insert($st_table, [
            'subscriber_id' => $subscriber_id,
            'tag_id' => $tag_id,
            'created_at' => current_time('mysql'),
        ]);

        if ($result === false) {
            // Insert failed: re-select before deciding. A concurrent insert may
            // have won the UNIQUE (subscriber_id, tag_id) race (idempotent
            // success, no side effects); otherwise it was a genuine error.
            $again = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM $st_table WHERE subscriber_id = %d AND tag_id = %d",
                $subscriber_id,
                $tag_id,
            ));
            return (bool) $again;
        }

        // Genuinely new attach — apply side effects.
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $tags_table . ' SET subscriber_count = subscriber_count + 1 WHERE id = %d',
            $tag_id,
        ));

        do_action('dpemail_subscriber_tagged', $subscriber_id, (int) $tag_id, $tag_row->name);
        do_action('dpemail_subscriber_tag_added', $subscriber_id, (int) $tag_id);

        $this->invalidate_tag_cache();

        return true;
    }

    /**
     * Detach a tag from a subscriber. Returns true if the relationship was
     * removed OR was already absent (the un-tagged end state is idempotent);
     * false on unknown tag or a genuine delete error.
     *
     * A string $tag is resolved by slug and never created. The count is
     * decremented (floored at 0) only when a row was actually deleted —
     * intentionally diverging from the private admin remover, which returns
     * false for an already-absent relationship.
     */
    public function remove_subscriber_tag(int $subscriber_id, int|string $tag): bool
    {
        global $wpdb;

        $tags_table = TableResolver::get('tags');

        if (\is_string($tag)) {
            $slug = sanitize_title(sanitize_text_field(trim($tag)));
            if ($slug === '') {
                return false;
            }
            $tag_id = (int) $wpdb->get_var(
                $wpdb->prepare("SELECT id FROM $tags_table WHERE slug = %s", $slug),
            );
            if ($tag_id === 0) {
                return false;
            }
        } else {
            $tag_id = $tag;
            $exists = $wpdb->get_var(
                $wpdb->prepare("SELECT id FROM $tags_table WHERE id = %d", $tag_id),
            );
            if (!$exists) {
                return false;
            }
        }

        $st_table = TableResolver::get('subscriber_tags');

        $result = $wpdb->delete(
            $st_table,
            ['subscriber_id' => $subscriber_id, 'tag_id' => $tag_id],
            ['%d', '%d'],
        );

        if ($result === false) {
            return false;
        }
        if ((int) $result === 0) {
            // Nothing was attached — already in the desired state.
            return true;
        }

        // A row was genuinely removed — decrement and notify.
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $tags_table . ' SET subscriber_count = GREATEST(0, subscriber_count - 1) WHERE id = %d',
            $tag_id,
        ));

        do_action('dpemail_subscriber_tag_removed', $subscriber_id, (int) $tag_id);

        $this->invalidate_tag_cache();

        return true;
    }

    /**
     * Bust the admin "all tags with counts" cache after a real tag/relationship
     * change, mirroring Admin\Subscribers' own invalidation. No first-party
     * listener does this for the tag hooks, so the public API does it directly.
     */
    private function invalidate_tag_cache(): void
    {
        wp_cache_delete('dpemail_all_tags_with_counts', 'dpemail');
    }

    /**
     * Get WooCommerce customer data
     */
    private function get_woocommerce_customer_data($user_id): ?array
    {
        if (!class_exists('WooCommerce')) {
            return null;
        }

        $customer = new WC_Customer($user_id);
        $recent_orders = wc_get_orders([
            'customer_id' => $user_id,
            'limit' => 5,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);

        return [
            'customer' => $customer,
            'recent_orders' => $recent_orders,
            'total_spent' => $customer->get_total_spent(),
            'order_count' => $customer->get_order_count(),
        ];
    }

    /**
     * Monitor cart changes for abandoned cart tracking
     */
    public function monitor_cart_changes(): void
    {
        if (!class_exists('WooCommerce')) {
            return;
        }

        $current_user = wp_get_current_user();
        if (!$current_user->exists()) {
            return;
        }

        $cart = WC()->cart;
        if (!$cart || $cart->is_empty()) {
            return;
        }

        $cart_data = [
            'user_id' => $current_user->ID,
            'cart_total' => $cart->get_cart_contents_total(),
            'item_count' => $cart->get_cart_contents_count(),
            'last_updated' => current_time('mysql'),
        ];

        // Track cart abandonment data
        $this->track_event('cart_updated', $current_user->user_email, $cart_data);

        $this->logger->debug('Cart changes monitored', [
            'user_id' => $current_user->ID,
            'cart_total' => $cart_data['cart_total'],
            'item_count' => $cart_data['item_count'],
        ]);
    }

    /**
     * Track cart activity when items are added
     */
    public function track_cart_activity($cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data): void
    {
        $current_user = wp_get_current_user();

        if ($current_user->exists()) {
            $this->track_event('product_added_to_cart', $current_user->user_email, [
                'product_id' => $product_id,
                'quantity' => $quantity,
                'variation_id' => $variation_id,
            ]);
        }
    }

    /**
     * Handle user deletion
     */
    public function handle_user_deletion($user_id, $reassign): void
    {
        $user = get_userdata($user_id);
        if (!$user) {
            return;
        }

        $subscriber = $this->get_subscriber_by_email($user->user_email);
        if ($subscriber) {
            // Instead of deleting, mark as inactive to preserve historical data
            $this->update_subscriber($subscriber->id, [
                'status' => 'inactive',
                'user_id' => null,
            ]);

            $this->logger->info('Subscriber marked inactive due to user deletion', [
                'subscriber_id' => $subscriber->id,
                'email' => $user->user_email,
            ]);
        }
    }

    /**
     * Handle customer address updates
     */
    public function sync_customer_address_update($user_id, $load_address): void
    {
        $user = get_userdata($user_id);
        if (!$user) {
            return;
        }

        $subscriber = $this->get_subscriber_by_email($user->user_email);
        if (!$subscriber) {
            return;
        }

        $customer = new WC_Customer($user_id);
        $this->update_subscriber($subscriber->id, [
            'first_name' => $customer->get_first_name(),
            'last_name' => $customer->get_last_name(),
        ]);
    }

    /**
     * Handle order cancellation
     */
    public function handle_order_cancellation($order_id, $order): void
    {
        $customer_email = $order->get_billing_email();

        $this->track_event('order_cancelled', $customer_email, [
            'order_id' => $order_id,
            'order_total' => $order->get_total(),
        ]);
    }

    /**
     * Process order refund
     */
    public function process_order_refund($order_id, $order): void
    {
        $customer_email = $order->get_billing_email();

        $this->track_event('order_refunded', $customer_email, [
            'order_id' => $order_id,
            'order_total' => $order->get_total(),
        ]);
    }

    /**
     * Handle email bounce events
     */
    public function handle_email_bounce($email, $event_data): void
    {
        $subscriber = $this->get_subscriber_by_email($email);

        if ($subscriber) {
            $this->update_engagement_score($subscriber->id, EngagementSettings::weight('bounce'));

            $bounce_count = $this->get_subscriber_meta($subscriber->id, 'bounce_count') ?: 0;
            $new_count    = $bounce_count + 1;
            $this->update_subscriber_meta($subscriber->id, 'bounce_count', $new_count);

            if ($new_count >= 3) {
                $this->update_subscriber($subscriber->id, ['status' => 'bounced']);
            }
        }
    }

    /**
     * Handle spam complaint events — immediately suppresses the subscriber
     */
    public function handle_spam_complaint(array $data): void
    {
        $email = $data['recipient'] ?? '';
        if (!$email) {
            return;
        }

        $subscriber = $this->get_subscriber_by_email($email);

        if ($subscriber) {
            $this->update_engagement_score($subscriber->id, EngagementSettings::weight('spam_complaint'));
            $this->update_subscriber($subscriber->id, [
                'status'          => 'unsubscribed',
                'unsubscribed_at' => current_time('mysql'),
            ]);
            $this->track_event('spam_complaint', $email, $data);
        }
    }

    /**
     * Handle unsubscribe events
     */
    public function handle_unsubscribe($email, $event_data): void
    {
        $subscriber = $this->get_subscriber_by_email($email);

        if ($subscriber) {
            $this->update_subscriber($subscriber->id, [
                'status' => 'unsubscribed',
                'unsubscribed_at' => current_time('mysql'),
            ]);

            $this->track_event('unsubscribed', $email, $event_data);
        }
    }

    /**
     * Get subscriber activity
     */
    private function get_subscriber_activity($subscriber_id, int $limit = 10)
    {
        global $wpdb;

        $subscriber = $this->get_subscriber($subscriber_id);
        if (!$subscriber) {
            return [];
        }

        $events_table = TableResolver::get('events');

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM $events_table
                WHERE recipient = %s
                ORDER BY created_at DESC
                LIMIT %d",
                $subscriber->email,
                $limit,
            ),
        );
    }

    /**
     * Delete a subscriber
     */
    public function delete_subscriber($subscriber_id): bool
    {
        global $wpdb;

        if (!$subscriber_id) {
            $this->logger->error('Cannot delete subscriber: No ID provided');
            return false;
        }

        $table_name = TableResolver::get('subscribers');

        // Get subscriber info for logging
        $subscriber = $this->get_subscriber($subscriber_id);
        if (!$subscriber) {
            $this->logger->error('Cannot delete subscriber: Subscriber not found', ['id' => $subscriber_id]);
            return false;
        }

        // Delete subscriber tags first
        $tags_table = TableResolver::get('subscriber_tags');
        $wpdb->delete($tags_table, ['subscriber_id' => $subscriber_id], ['%d']);

        // Delete subscriber meta
        $meta_table = TableResolver::get('subscriber_meta');
        if ($wpdb->get_var("SHOW TABLES LIKE '$meta_table'") === $meta_table) {
            $wpdb->delete($meta_table, ['subscriber_id' => $subscriber_id], ['%d']);
        }

        // Delete subscriber
        $result = $wpdb->delete($table_name, ['id' => $subscriber_id], ['%d']);

        if ($result !== false) {
            $this->logger->info('Subscriber deleted successfully', [
                'subscriber_id' => $subscriber_id,
                'email' => $subscriber->email,
            ]);

            // Fire action
            do_action('dpemail_subscriber_deleted', $subscriber_id, $subscriber);

            return true;
        }
        $this->logger->error('Failed to delete subscriber', [
            'subscriber_id' => $subscriber_id,
            'email' => $subscriber->email,
        ]);
        return false;
    }
}
