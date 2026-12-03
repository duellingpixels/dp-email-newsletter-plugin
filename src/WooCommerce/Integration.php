<?php

declare(strict_types=1);

namespace DpemailWP\WooCommerce;

use DpemailWP\Services\EmailServiceFactory;
use DpemailWP\Utils\Logger;
use DpemailWP\Utils\MetaKeys;
use Exception;

class Integration
{
    private $api_client;
    private \DpemailWP\Utils\Logger $logger;

    public function __construct()
    {
        $this->api_client = EmailServiceFactory::create();
        $this->logger = new Logger();

        // Only initialize if WooCommerce is active
        if (!class_exists('WooCommerce')) {
            return;
        }

        // Email settings integration
        add_filter('woocommerce_email_settings', $this->add_email_settings(...));
        add_action('woocommerce_email_before_send', $this->handle_wc_email(...), 10, 4);

        // Customer data hooks
        add_action('woocommerce_created_customer', $this->handle_customer_registration(...));
        add_action('woocommerce_order_status_completed', $this->handle_order_completed(...));
        add_action('woocommerce_order_status_processing', $this->handle_order_processing(...));

        // Admin settings
        add_action('admin_init', $this->register_admin_settings(...));
        add_action('woocommerce_admin_field_dpemail_test_button', $this->render_test_button(...));

        // AJAX handlers
        add_action('wp_ajax_dpemail_test_wc_email', $this->handle_test_email(...));

        // Cart abandonment (if enabled)
        if ($this->is_cart_abandonment_enabled()) {
            add_action('woocommerce_cart_updated', $this->track_cart_update(...));
            add_action('dpemail_check_abandoned_carts', $this->check_abandoned_carts(...));
        }

        // Advanced behavioral tracking
        add_action('wp_head', $this->add_tracking_script(...));
        add_action('woocommerce_single_product_summary', $this->track_product_view(...), 5);
        add_action('woocommerce_add_to_cart', $this->track_add_to_cart(...), 10, 6);
        add_action('woocommerce_applied_coupon', $this->track_coupon_usage(...));
        add_action('wp_ajax_dpemail_track_behavior', $this->handle_behavior_tracking(...));
        add_action('wp_ajax_nopriv_dpemail_track_behavior', $this->handle_behavior_tracking(...));

        // Purchase pattern analysis
        add_action('woocommerce_order_status_completed', $this->analyze_purchase_patterns(...), 20);
        add_action('dpemail_calculate_customer_intelligence', $this->calculate_customer_intelligence(...));

        // Schedule customer intelligence updates
        if (!wp_next_scheduled('dpemail_calculate_customer_intelligence')) {
            wp_schedule_event(time(), 'daily', 'dpemail_calculate_customer_intelligence');
        }
    }

    /**
     * Add email service integration settings to WooCommerce email settings
     */
    public function add_email_settings($settings): array
    {
        // Get current provider info for dynamic display
        $selected_provider = EmailServiceFactory::get_selected_provider();
        $provider_options = EmailServiceFactory::get_provider_options();
        $provider_name = $provider_options[$selected_provider]['display_name'] ?? 'Email Service';

        $dpemail_settings = [
            [
                'title' => \sprintf(__('%s Integration', 'dp-email-newsletter'), $provider_name),
                'type' => 'title',
                'desc' => \sprintf(__('Configure how WooCommerce emails are sent through %s.', 'dp-email-newsletter'), $provider_name),
                'id' => 'dpemail_wc_options',
            ],
            [
                'title' => \sprintf(__('Enable %s for WooCommerce', 'dp-email-newsletter'), $provider_name),
                'desc' => \sprintf(__('Route WooCommerce emails through %s API for better deliverability and tracking', 'dp-email-newsletter'), $provider_name),
                'id' => 'dpemail_wc_enabled',
                'default' => 'yes',
                'type' => 'checkbox',
            ],
            [
                'title' => __('Track Email Opens', 'dp-email-newsletter'),
                'desc' => __('Track when customers open WooCommerce emails', 'dp-email-newsletter'),
                'id' => 'dpemail_wc_track_opens',
                'default' => 'yes',
                'type' => 'checkbox',
            ],
            [
                'title' => __('Track Email Clicks', 'dp-email-newsletter'),
                'desc' => __('Track when customers click links in WooCommerce emails', 'dp-email-newsletter'),
                'id' => 'dpemail_wc_track_clicks',
                'default' => 'yes',
                'type' => 'checkbox',
            ],
            [
                'title' => __('Cart Abandonment Emails', 'dp-email-newsletter'),
                'desc' => __('Send automated cart abandonment recovery emails', 'dp-email-newsletter'),
                'id' => 'dpemail_wc_cart_abandonment',
                'default' => 'no',
                'type' => 'checkbox',
            ],
            [
                'title' => __('Abandonment Delay (hours)', 'dp-email-newsletter'),
                'desc' => __('How many hours to wait before sending abandonment email', 'dp-email-newsletter'),
                'id' => 'dpemail_wc_abandonment_delay',
                'default' => '24',
                'type' => 'number',
                'custom_attributes' => [
                    'min' => '1',
                    'max' => '168',
                ],
            ],
            [
                'title' => __('Record Customer Activity', 'dp-email-newsletter'),
                'desc' => __('Record what logged-in customers do in the shop', 'dp-email-newsletter'),
                'desc_tip' => __('On by default. When ticked, the plugin records each logged-in customer\'s product views, add-to-cart actions, coupon use and time spent on a page (with their email address, IP address and browser details), works out buying patterns when an order is completed, and once a day calculates customer scores such as predicted lifetime value and the chance they stop buying. When unticked, none of this is recorded or calculated. Records already stored are kept. Visitors who are not logged in are never recorded.', 'dp-email-newsletter'),
                'id' => 'dpemail_wc_record_activity',
                'default' => 'yes',
                'type' => 'checkbox',
            ],
            [
                'title' => __('Test Email Integration', 'dp-email-newsletter'),
                'desc' => \sprintf(__('Send a test WooCommerce email to verify %s integration', 'dp-email-newsletter'), $provider_name),
                'id' => 'dpemail_wc_test',
                'type' => 'dpemail_test_button',
            ],
            [
                'type' => 'sectionend',
                'id' => 'dpemail_wc_options',
            ],
        ];

        return array_merge($settings, $dpemail_settings);
    }

    /**
     * Handle WooCommerce email sending
     */
    public function handle_wc_email($email_object, $sent, $from_address, $from_name): void
    {
        if (get_option('dpemail_wc_enabled') !== 'yes') {
            return;
        }

        // Skip if email is disabled or recipient is empty
        if (!$email_object->is_enabled() || empty($email_object->get_recipient())) {
            return;
        }

        // Allow specific email types to be excluded
        $excluded_emails = apply_filters('dpemail_wc_excluded_emails', []);
        if (\in_array($email_object->id, $excluded_emails, true)) {
            return;
        }

        try {
            // Extract WooCommerce email data
            $email_data = $this->prepare_wc_email_data($email_object, $from_address, $from_name);

            // Send via email service provider
            $result = $this->api_client->send_email($email_data);

            if (!is_wp_error($result)) {
                // Store email tracking
                $this->store_wc_email_tracking($result['email_id'] ?? null, $email_object);

                // Prevent WooCommerce from double-sending: Maileroo already delivered,
                // so short-circuit the pending wp_mail() call with success via pre_wp_mail.
                add_filter('pre_wp_mail', '__return_true', 999);

                $this->logger->info('WooCommerce email sent via email service', [
                    'email_type' => $email_object->id,
                    'recipient' => $email_object->get_recipient(),
                    'email_id' => $result['email_id'] ?? 'unknown',
                    'provider' => EmailServiceFactory::get_selected_provider(),
                ]);
            } else {
                $this->logger->error('Failed to send WooCommerce email via email service', [
                    'email_type' => $email_object->id,
                    'recipient' => $email_object->get_recipient(),
                    'error' => $result->get_error_message(),
                    'provider' => EmailServiceFactory::get_selected_provider(),
                ]);
            }
        } catch (Exception $e) {
            $this->logger->error('Exception in WooCommerce email handling', [
                'error' => $e->getMessage(),
                'email_type' => $email_object->id,
            ]);
        }
    }

    /**
     * Prepare WooCommerce email data for email service API
     */
    private function prepare_wc_email_data($email_object, $from_address, $from_name): array
    {
        // Get email content
        $content_html = $email_object->get_content_html();
        $content_plain = $email_object->get_content_plain();

        // Use HTML content if available, otherwise plain text
        $message = empty($content_html) ? nl2br((string) $content_plain) : $content_html;

        // Add WooCommerce specific tracking
        $message = $this->add_wc_tracking($message, $email_object);

        // Extract order information if available
        $order_data = $this->extract_order_data($email_object);

        $headers = [];

        // Add Reply-To if different from From
        if ($email_object->get_from_address() && $email_object->get_from_address() !== $from_address) {
            $headers[] = 'Reply-To: ' . $email_object->get_from_address();
        }

        $email_data = [
            'to' => $email_object->get_recipient(),
            'subject' => $email_object->get_subject(),
            'message' => $message,
            'from_email' => $from_address,
            'from_name' => $from_name,
            'headers' => $headers,
            'attachments' => $email_object->get_attachments(),
            'email_type' => 'woocommerce',
            'wc_email_id' => $email_object->id,
            'order_data' => $order_data,
        ];

        // Maileroo has one switch for opens and clicks together. It is turned off
        // for a WooCommerce email only when both "Track Email Opens" and "Track
        // Email Clicks" have been saved unticked; otherwise the general "Email
        // Tracking" setting decides.
        if (get_option('dpemail_wc_track_opens', get_option('emailit_wc_track_opens', 'yes')) === 'no'
            && get_option('dpemail_wc_track_clicks', 'yes') === 'no') {
            $email_data['tracking'] = false;
        }

        return $email_data;
    }

    /**
     * Extract order data from email object
     */
    private function extract_order_data($email_object): array
    {
        $order_data = [];

        // Try to get order from email object
        if (method_exists($email_object, 'get_object') && $email_object->get_object()) {
            $order = $email_object->get_object();

            if ($order instanceof \WC_Order) {
                $order_data = [
                    'order_id' => $order->get_id(),
                    'order_number' => $order->get_order_number(),
                    'order_status' => $order->get_status(),
                    'order_total' => $order->get_total(),
                    'currency' => $order->get_currency(),
                    'customer_id' => $order->get_customer_id(),
                    'billing_email' => $order->get_billing_email(),
                    'billing_first_name' => $order->get_billing_first_name(),
                    'billing_last_name' => $order->get_billing_last_name(),
                ];
            }
        }

        return $order_data;
    }

    /**
     * Whether shop activity of logged-in customers is recorded.
     *
     * Controlled by "Record Customer Activity" in the WooCommerce email
     * settings. On unless the owner has saved it unticked.
     */
    public static function records_activity(): bool
    {
        return get_option('dpemail_wc_record_activity', 'yes') !== 'no';
    }

    /**
     * Add WooCommerce specific tracking to email content
     */
    private function add_wc_tracking(string $content, $email_object): string
    {
        // "Track Email Opens" in the WooCommerce email settings (on unless saved unticked).
        if (get_option('dpemail_wc_track_opens', get_option('emailit_wc_track_opens', 'yes')) === 'no') {
            return $content;
        }

        // Add order tracking pixel if order exists
        $order = method_exists($email_object, 'get_object') ? $email_object->get_object() : null;

        if ($order instanceof \WC_Order) {
            $tracking_params = [
                'emailit_track' => 'wc_email',
                'email_type' => $email_object->id,
                'order_id' => $order->get_id(),
            ];

            $tracking_url = add_query_arg($tracking_params, home_url('/emailit-track/'));
            $tracking_pixel = '<img src="' . esc_url($tracking_url) . '" width="1" height="1" style="display:none;" />';

            $content .= $tracking_pixel;
        }

        return $content;
    }

    /**
     * Store WooCommerce email tracking
     */
    private function store_wc_email_tracking($email_id, $email_object): void
    {
        if (!$email_id) {
            return;
        }

        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');
        $order_data = $this->extract_order_data($email_object);

        $event_data = [
            'email_type' => 'woocommerce',
            'wc_email_id' => $email_object->id,
            'wc_email_heading' => $email_object->get_heading(),
        ];

        if (!empty($order_data)) {
            $event_data['order_data'] = $order_data;
        }

        $wpdb->insert(
            $events_table,
            [
                'email_id' => $email_id,
                'event_type' => 'sent',
                'event_data' => wp_json_encode($event_data),
                'recipient' => $email_object->get_recipient(),
                'subject' => $email_object->get_subject(),
                'created_at' => current_time('mysql'),
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s'],
        );
    }

    /**
     * Handle customer registration
     */
    public function handle_customer_registration($customer_id): void
    {
        $customer = new \WC_Customer($customer_id);

        $this->logger->info('WooCommerce customer registered', [
            'customer_id' => $customer_id,
            'email' => $customer->get_email(),
        ]);
        // Check if verification is enabled
        get_option('dpemail_verification_settings', []);

        // Add to newsletter subscribers if auto-subscribe is enabled
        if (get_option('dpemail_wc_auto_subscribe') === 'yes') {
            update_user_meta($customer_id, MetaKeys::subscriber(), '1');

            // If verification is enabled, subscriber will be set to 'pending' by EmailVerification
            // Otherwise, subscriber will be 'active'
        }

        // Fire custom action - pass email as second parameter for EmailVerification
        do_action('dpemail_wc_customer_registered', $customer_id, $customer->get_email());
    }

    /**
     * Handle order completion
     */
    public function handle_order_completed($order_id): void
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        $this->logger->info('WooCommerce order completed', [
            'order_id' => $order_id,
            'customer_email' => $order->get_billing_email(),
            'total' => $order->get_total(),
        ]);

        // Remove from abandoned cart if exists
        $this->remove_abandoned_cart($order->get_billing_email());

        do_action('dpemail_wc_order_completed', $order_id, $order);
    }

    /**
     * Handle order processing
     */
    public function handle_order_processing($order_id): void
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        $this->logger->info('WooCommerce order processing', [
            'order_id' => $order_id,
            'customer_email' => $order->get_billing_email(),
        ]);

        do_action('dpemail_wc_order_processing', $order_id, $order);
    }

    /**
     * Register admin settings
     */
    public function register_admin_settings(): void
    {
        // Add auto-subscribe setting
        register_setting('woocommerce_dpemail_settings', 'dpemail_wc_auto_subscribe');
    }

    /**
     * Render test button field
     */
    public function render_test_button(array $field): void
    {
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc">
                <label for="<?php echo esc_attr($field['id']); ?>"><?php echo esc_html($field['title']); ?></label>
            </th>
            <td class="forminp">
                <button type="button" id="emailit-test-wc-email" class="button button-secondary">
                    <?php _e('Send Test Email', 'dp-email-newsletter'); ?>
                </button>
                <input type="email" id="emailit-test-email" placeholder="<?php _e('Test email address', 'dp-email-newsletter'); ?>"
                       value="<?php echo esc_attr(wp_get_current_user()->user_email); ?>" />
                <div id="emailit-test-results" style="margin-top: 10px;"></div>

                <p class="description"><?php echo esc_html($field['desc']); ?></p>
            </td>
        </tr>

        <script>
        jQuery(document).ready(function($) {
            $('#emailit-test-wc-email').click(function() {
                var button = $(this);
                var email = $('#emailit-test-email').val();
                var results = $('#emailit-test-results');

                if (!email) {
                    alert('<?php _e('Please enter an email address', 'dp-email-newsletter'); ?>');
                    return;
                }

                button.prop('disabled', true).text('<?php _e('Sending...', 'dp-email-newsletter'); ?>');
                results.html('<div class="notice notice-info"><p><?php _e('Sending test email...', 'dp-email-newsletter'); ?></p></div>');

                $.post(ajaxurl, {
                    action: 'dpemail_test_wc_email',
                    email: email,
                    nonce: '<?php echo wp_create_nonce('dpemail_test_wc_email'); ?>'
                }, function(response) {
                    button.prop('disabled', false).text('<?php _e('Send Test Email', 'dp-email-newsletter'); ?>');

                    if (response.success) {
                        results.html('<div class="notice notice-success"><p>' + response.data.message + '</p></div>');
                    } else {
                        results.html('<div class="notice notice-error"><p>' + response.data + '</p></div>');
                    }
                });
            });
        });
        </script>
        <?php
    }

    /**
     * Handle test email AJAX request
     */
    public function handle_test_email(): void
    {
        $nonce = sanitize_text_field(wp_unslash($_POST['nonce'] ?? ''));
        if (!wp_verify_nonce($nonce, 'dpemail_test_wc_email') && !wp_verify_nonce($nonce, 'emailit_test_wc_email')) {
            wp_send_json_error(__('Security check failed', 'dp-email-newsletter'));
        }

        if (!current_user_can('manage_woocommerce')) {
            wp_die(__('Insufficient permissions', 'dp-email-newsletter'));
        }

        $test_email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        if (!is_email($test_email)) {
            wp_send_json_error(__('Invalid email address', 'dp-email-newsletter'));
        }

        // Get current provider info for test email
        $selected_provider = EmailServiceFactory::get_selected_provider();
        $provider_options = EmailServiceFactory::get_provider_options();
        $provider_name = $provider_options[$selected_provider]['display_name'] ?? 'Email Service';

        // Create a test email
        $email_data = [
            'to' => $test_email,
            'subject' => \sprintf(__('%s WooCommerce Test Email', 'dp-email-newsletter'), $provider_name),
            'message' => $this->get_test_email_content(),
            'from_email' => get_option('woocommerce_email_from_address'),
            'from_name' => get_option('woocommerce_email_from_name'),
            'headers' => [],
            'attachments' => [],
        ];

        $result = $this->api_client->send_email($email_data);

        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
        } else {
            wp_send_json_success([
                'message' => __('Test email sent successfully!', 'dp-email-newsletter'),
            ]);
        }
    }

    /**
     * Get test email content
     */
    private function get_test_email_content(): string|false
    {
        // Get current provider info for test email content
        $selected_provider = EmailServiceFactory::get_selected_provider();
        $provider_options = EmailServiceFactory::get_provider_options();
        $provider_name = $provider_options[$selected_provider]['display_name'] ?? 'Email Service';

        ob_start();
        ?>
        <h2><?php printf(__('%s WooCommerce Integration Test', 'dp-email-newsletter'), $provider_name); ?></h2>

        <p><?php printf(__('This is a test email to verify that your WooCommerce integration with %s is working correctly.', 'dp-email-newsletter'), $provider_name); ?></p>

        <div style="background: #f7f7f7; padding: 20px; border-radius: 4px; margin: 20px 0;">
            <h3><?php _e('Integration Details:', 'dp-email-newsletter'); ?></h3>
            <ul>
                <li><strong><?php _e('Site:', 'dp-email-newsletter'); ?></strong> <?php echo get_bloginfo('name'); ?></li>
                <li><strong><?php _e('WooCommerce Version:', 'dp-email-newsletter'); ?></strong> <?php echo WC()->version; ?></li>
                <li><strong><?php _e('Email Service Provider:', 'dp-email-newsletter'); ?></strong> <?php echo $provider_name; ?></li>
                <li><strong><?php _e('Plugin Version:', 'dp-email-newsletter'); ?></strong> <?php echo \defined('DPEMAIL_WP_VERSION') ? DPEMAIL_WP_VERSION : '1.0.0'; ?></li>
                <li><strong><?php _e('Test Time:', 'dp-email-newsletter'); ?></strong> <?php echo current_time('mysql'); ?></li>
            </ul>
        </div>

        <p><?php printf(__('If you received this email, your WooCommerce emails are being successfully routed through %s!', 'dp-email-newsletter'), $provider_name); ?></p>

        <p style="font-size: 12px; color: #666;">
            <?php _e('This email was sent from the WooCommerce email settings page as a test.', 'dp-email-newsletter'); ?>
        </p>
        <?php
        return ob_get_clean();
    }

    /**
     * Cart abandonment functionality
     */
    public function track_cart_update(): void
    {
        if (!$this->is_cart_abandonment_enabled()) {
            return;
        }

        $user = wp_get_current_user();
        if (!$user->exists()) {
            return;
        }

        $cart = WC()->cart;
        if ($cart->is_empty()) {
            // Remove tracking if cart is empty
            MetaKeys::delete_user_meta($user->ID, MetaKeys::cart_abandoned());
            return;
        }

        // Writing new cart state supersedes both generations — drop any stale
        // legacy row so the scanner doesn't re-process it forever.
        delete_user_meta($user->ID, MetaKeys::legacy(MetaKeys::cart_abandoned()));

        // Update cart tracking
        update_user_meta($user->ID, MetaKeys::cart_abandoned(), [
            'cart_contents' => $cart->get_cart_contents(),
            'cart_total' => $cart->get_cart_contents_total(),
            'last_updated' => time(),
            'email' => $user->user_email,
        ]);
    }

    /**
     * Check for abandoned carts
     */
    public function check_abandoned_carts(): void
    {
        if (!$this->is_cart_abandonment_enabled()) {
            return;
        }

        global $wpdb;

        $delay_hours = get_option('dpemail_wc_abandonment_delay', get_option('emailit_wc_abandonment_delay', 24));
        $cutoff_time = time() - ($delay_hours * HOUR_IN_SECONDS);

        // Both key generations: writes are dpemail_* as of 2.9.0, legacy emailit_*
        // rows may exist pre-migration. Duplicate rows for the same cart are
        // harmless — the abandonment_sent guard below dedupes by cart hash.
        // Find users with abandoned carts
        $abandoned_carts = $wpdb->get_results($wpdb->prepare(
            "SELECT user_id, meta_value
            FROM {$wpdb->usermeta}
            WHERE meta_key IN ('dpemail_cart_abandoned', 'emailit_cart_abandoned')
            AND meta_value LIKE %s",
            '%last_updated";i:' . $cutoff_time . '%',
        ));

        foreach ($abandoned_carts as $cart) {
            $cart_data = maybe_unserialize($cart->meta_value);
            if (!\is_array($cart_data)) {
                continue;
            }
            if (empty($cart_data['email'])) {
                continue;
            }

            // Check if we've already sent an abandonment email
            $sent_key = MetaKeys::abandonment_sent(md5((string) $cart_data['last_updated']));
            if (MetaKeys::get_user_meta((int) $cart->user_id, $sent_key)) {
                continue;
            }

            // Send abandonment email
            $this->send_abandonment_email($cart->user_id, $cart_data);

            // Mark as sent
            update_user_meta((int) $cart->user_id, $sent_key, time());
        }
    }

    /**
     * Send cart abandonment email
     */
    private function send_abandonment_email($user_id, array $cart_data): void
    {
        $user = get_user_by('ID', $user_id);
        if (!$user) {
            return;
        }

        $email_data = [
            'to' => $cart_data['email'],
            'subject' => __('You left something in your cart!', 'dp-email-newsletter'),
            'message' => $this->get_abandonment_email_content($cart_data),
            'from_email' => get_option('woocommerce_email_from_address'),
            'from_name' => get_option('woocommerce_email_from_name'),
            'headers' => [],
            'attachments' => [],
        ];

        $result = $this->api_client->send_email($email_data);

        if (!is_wp_error($result)) {
            $this->logger->info('Cart abandonment email sent', [
                'user_id' => $user_id,
                'email' => $cart_data['email'],
                'cart_total' => $cart_data['cart_total'],
            ]);
        }
    }

    /**
     * Get abandonment email content
     */
    private function get_abandonment_email_content(array $cart_data): string|false
    {
        ob_start();
        ?>
        <h2><?php _e('Complete Your Purchase', 'dp-email-newsletter'); ?></h2>

        <p><?php _e('You left some great items in your cart. Complete your purchase before they\'re gone!', 'dp-email-newsletter'); ?></p>

        <div style="background: #f7f7f7; padding: 20px; border-radius: 4px; margin: 20px 0;">
            <h3><?php _e('Your Cart:', 'dp-email-newsletter'); ?></h3>
            <?php foreach ($cart_data['cart_contents'] as $item): ?>
                <?php $product = wc_get_product($item['product_id']); ?>
                <?php if ($product): ?>
                    <div style="margin-bottom: 10px;">
                        <strong><?php echo $product->get_name(); ?></strong>
                        x <?php echo $item['quantity']; ?>
                        - <?php echo wc_price($item['line_total']); ?>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>

            <div style="border-top: 1px solid #ddd; padding-top: 10px; margin-top: 10px;">
                <strong><?php _e('Total:', 'dp-email-newsletter'); ?> <?php echo wc_price($cart_data['cart_total']); ?></strong>
            </div>
        </div>

        <div style="text-align: center; margin: 30px 0;">
            <a href="<?php echo wc_get_cart_url(); ?>" style="background: #0073aa; color: white; padding: 12px 24px; text-decoration: none; border-radius: 4px;">
                <?php _e('Complete Your Purchase', 'dp-email-newsletter'); ?>
            </a>
        </div>

        <p style="font-size: 12px; color: #666;">
            <?php _e('This email was sent because you have items in your cart.', 'dp-email-newsletter'); ?>
        </p>
        <?php
        return ob_get_clean();
    }

    /**
     * Remove abandoned cart tracking
     */
    private function remove_abandoned_cart($email): void
    {
        $user = get_user_by('email', $email);
        if ($user) {
            MetaKeys::delete_user_meta($user->ID, MetaKeys::cart_abandoned());
        }
    }

    /**
     * Check if cart abandonment is enabled
     */
    private function is_cart_abandonment_enabled(): bool
    {
        return get_option('dpemail_wc_cart_abandonment') === 'yes';
    }

    /**
     * Get WooCommerce email statistics
     */
    public function get_wc_email_stats($days = 30)
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');

        return $wpdb->get_results($wpdb->prepare(
            "SELECT
                JSON_UNQUOTE(JSON_EXTRACT(event_data, '$.wc_email_id')) as email_type,
                event_type,
                COUNT(*) as count
            FROM $events_table
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL %d DAY)
            AND JSON_EXTRACT(event_data, '$.email_type') = 'woocommerce'
            GROUP BY email_type, event_type
            ORDER BY email_type, event_type",
            $days,
        ));
    }

    /**
     * Get integration status
     */
    public function get_integration_status(): array
    {
        $track_opens = get_option('dpemail_wc_track_opens', get_option('emailit_wc_track_opens', 'yes'));

        return [
            'woocommerce_active' => class_exists('WooCommerce'),
            'emailit_enabled' => get_option('dpemail_wc_enabled') === 'yes',
            'tracking_enabled' => [
                'opens' => $track_opens === 'yes',
                'clicks' => get_option('dpemail_wc_track_clicks') === 'yes',
            ],
            'cart_abandonment' => get_option('dpemail_wc_cart_abandonment') === 'yes',
            'api_key_configured' => !empty(get_option('dpemail_wp_api_key')),
        ];
    }

    /**
     * Add behavioral tracking script to frontend
     */
    public function add_tracking_script(): void
    {
        if (!self::records_activity() || !is_user_logged_in() || is_admin()) {
            return;
        }

        $user = wp_get_current_user();
        ?>
        <script>
        (function() {
            var emailitTracker = {
                userId: <?php echo $user->ID; ?>,
                email: '<?php echo esc_js($user->user_email); ?>',
                ajaxUrl: '<?php echo admin_url('admin-ajax.php'); ?>',
                nonce: '<?php echo wp_create_nonce('dpemail_track_behavior'); ?>',

                track: function(event, data) {
                    fetch(this.ajaxUrl, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                        },
                        body: new URLSearchParams({
                            action: 'dpemail_track_behavior',
                            nonce: this.nonce,
                            event: event,
                            data: JSON.stringify(data)
                        })
                    }).catch(function(error) {
                        console.log('Emailit tracking error:', error);
                    });
                },

                trackTimeOnPage: function() {
                    var startTime = Date.now();
                    window.addEventListener('beforeunload', function() {
                        var timeSpent = Math.round((Date.now() - startTime) / 1000);
                        if (timeSpent > 10) { // Only track if spent more than 10 seconds
                            emailitTracker.track('time_on_page', {
                                url: window.location.href,
                                timeSpent: timeSpent,
                                pageType: emailitTracker.getPageType()
                            });
                        }
                    });
                },

                getPageType: function() {
                    if (document.body.classList.contains('woocommerce-page')) {
                        if (document.body.classList.contains('single-product')) return 'product';
                        if (document.body.classList.contains('woocommerce-shop')) return 'shop';
                        if (document.body.classList.contains('woocommerce-cart')) return 'cart';
                        if (document.body.classList.contains('woocommerce-checkout')) return 'checkout';
                        if (document.body.classList.contains('woocommerce-account')) return 'account';
                        return 'woocommerce';
                    }
                    return 'general';
                }
            };

            // Initialize tracking
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', function() {
                    emailitTracker.trackTimeOnPage();
                });
            } else {
                emailitTracker.trackTimeOnPage();
            }

            // Make tracker globally available
            window.emailitTracker = emailitTracker;
        })();
        </script>
        <?php
    }

    /**
     * Track product view
     */
    public function track_product_view(): void
    {
        if (!self::records_activity() || !is_user_logged_in()) {
            return;
        }

        global $product;
        if (!$product) {
            return;
        }

        $user = wp_get_current_user();
        $this->track_behavior_event('product_view', $user->user_email, [
            'product_id' => $product->get_id(),
            'product_name' => $product->get_name(),
            'product_price' => $product->get_price(),
            'product_categories' => wp_get_post_terms($product->get_id(), 'product_cat', ['fields' => 'names']),
            'product_tags' => wp_get_post_terms($product->get_id(), 'product_tag', ['fields' => 'names']),
        ]);
    }

    /**
     * Track add to cart behavior
     */
    public function track_add_to_cart($cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data): void
    {
        if (!self::records_activity() || !is_user_logged_in()) {
            return;
        }

        $user = wp_get_current_user();
        $product = wc_get_product($product_id);

        $this->track_behavior_event('add_to_cart', $user->user_email, [
            'product_id' => $product_id,
            'product_name' => $product->get_name(),
            'quantity' => $quantity,
            'variation_id' => $variation_id,
            'price' => $product->get_price(),
            'cart_total_items' => WC()->cart->get_cart_contents_count(),
            'cart_total_value' => WC()->cart->get_cart_contents_total(),
        ]);
    }

    /**
     * Track coupon usage
     */
    public function track_coupon_usage($coupon_code): void
    {
        if (!self::records_activity() || !is_user_logged_in()) {
            return;
        }

        $user = wp_get_current_user();
        $coupon = new \WC_Coupon($coupon_code);

        $this->track_behavior_event('coupon_applied', $user->user_email, [
            'coupon_code' => $coupon_code,
            'coupon_type' => $coupon->get_discount_type(),
            'coupon_amount' => $coupon->get_amount(),
            'cart_total_before' => WC()->cart->get_cart_contents_total(),
        ]);
    }

    /**
     * Handle AJAX behavior tracking
     */
    public function handle_behavior_tracking(): void
    {
        $nonce = sanitize_text_field(wp_unslash($_POST['nonce'] ?? ''));
        if (!wp_verify_nonce($nonce, 'dpemail_track_behavior') &&
            !wp_verify_nonce($nonce, 'emailit_track_behavior')) {
            wp_send_json_error('Security check failed');
        }

        $event = sanitize_text_field(wp_unslash($_POST['event'] ?? ''));
        $raw_data = isset($_POST['data']) ? sanitize_textarea_field(wp_unslash((string) $_POST['data'])) : '[]';
        $data = json_decode($raw_data, true);
        if (!\is_array($data)) {
            wp_send_json_error('Invalid payload');
        }

        if (self::records_activity() && is_user_logged_in()) {
            $user = wp_get_current_user();
            $this->track_behavior_event($event, $user->user_email, $data);
        }

        wp_die();
    }

    /**
     * Track behavior event
     */
    private function track_behavior_event($event_type, $email, $data = []): void
    {
        global $wpdb;

        $events_table = \DpemailWP\Database\TableResolver::get('events');

        $event_data = array_merge($data, [
            'user_agent' => $this->get_server_value('HTTP_USER_AGENT'),
            'ip_address' => $this->get_client_ip(),
            'session_id' => WC()->session ? WC()->session->get_customer_id() : '',
            'timestamp' => time(),
        ]);

        $wpdb->insert($events_table, [
            'email_id' => wp_generate_uuid4(),
            'event_type' => $event_type,
            'event_data' => wp_json_encode($event_data),
            'recipient' => $email,
            'created_at' => current_time('mysql'),
        ]);
    }

    /**
     * Analyze purchase patterns for completed orders
     */
    public function analyze_purchase_patterns($order_id): void
    {
        if (!self::records_activity()) {
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order || !$order->get_customer_id()) {
            return;
        }

        $customer_id = $order->get_customer_id();
        $customer_email = $order->get_billing_email();

        // Calculate purchase frequency
        $previous_orders = wc_get_orders([
            'customer_id' => $customer_id,
            'status' => ['completed'],
            'limit' => -1,
            'exclude' => [$order_id],
        ]);

        $patterns = $this->calculate_purchase_patterns($order, $previous_orders);

        // Store patterns in subscriber meta
        $subscriber_manager = new \DpemailWP\Subscriber\Manager();
        $subscriber = $subscriber_manager->get_subscriber_by_email($customer_email);

        if ($subscriber) {
            foreach ($patterns as $key => $value) {
                $subscriber_manager->update_subscriber_meta($subscriber->id, 'purchase_pattern_' . $key, $value);
            }

            // Update engagement score based on purchase patterns
            $this->update_engagement_based_on_patterns($subscriber->id, $patterns);
        }
    }

    /**
     * Calculate purchase patterns
     */
    private function calculate_purchase_patterns($current_order, $previous_orders): array
    {
        $patterns = [
            'frequency_score' => 0,
            'avg_order_value' => 0,
            'seasonal_pattern' => '',
            'category_affinity' => [],
            'price_sensitivity' => 'medium',
            'loyalty_score' => 0,
        ];

        $total_orders = \count($previous_orders) + 1;
        $total_spent = $current_order->get_total();
        $order_values = [$current_order->get_total()];
        $order_dates = [$current_order->get_date_created()];

        // Analyze previous orders
        foreach ($previous_orders as $order) {
            $total_spent += $order->get_total();
            $order_values[] = $order->get_total();
            $order_dates[] = $order->get_date_created();
        }

        // Calculate average order value
        $patterns['avg_order_value'] = $total_spent / $total_orders;

        // Calculate frequency score (orders per month)
        if (\count($order_dates) > 1) {
            $first_order = min($order_dates);
            $last_order = max($order_dates);
            $months_diff = $first_order->diff($last_order)->days / 30;
            $patterns['frequency_score'] = $months_diff > 0 ? $total_orders / $months_diff : $total_orders;
        }

        // Determine price sensitivity
        $avg_value = array_sum($order_values) / \count($order_values);
        $value_variance = $this->calculate_variance($order_values);

        if ($value_variance < ($avg_value * 0.2)) {
            $patterns['price_sensitivity'] = 'low';
        } elseif ($value_variance > ($avg_value * 0.5)) {
            $patterns['price_sensitivity'] = 'high';
        }

        // Calculate loyalty score
        $patterns['loyalty_score'] = min(100, ($total_orders * 10) + ($patterns['frequency_score'] * 5));

        // Analyze category affinity
        $patterns['category_affinity'] = $this->analyze_category_affinity($current_order, $previous_orders);

        // Detect seasonal patterns
        $patterns['seasonal_pattern'] = $this->detect_seasonal_pattern($order_dates);

        return $patterns;
    }

    /**
     * Analyze category affinity
     */
    private function analyze_category_affinity($current_order, $previous_orders): array
    {
        $category_counts = [];
        $all_orders = array_merge([$current_order], $previous_orders);

        foreach ($all_orders as $order) {
            foreach ($order->get_items() as $item) {
                $product = $item->get_product();
                if (!$product) {
                    continue;
                }

                $categories = wp_get_post_terms($product->get_id(), 'product_cat', ['fields' => 'names']);
                foreach ($categories as $category) {
                    $category_counts[$category] = ($category_counts[$category] ?? 0) + $item->get_quantity();
                }
            }
        }

        arsort($category_counts);
        return \array_slice($category_counts, 0, 5, true); // Top 5 categories
    }

    /**
     * Detect seasonal buying pattern
     */
    private function detect_seasonal_pattern($order_dates): string|int|false
    {
        if (\count($order_dates) < 3) {
            return 'insufficient_data';
        }

        $seasonal_counts = ['spring' => 0, 'summer' => 0, 'fall' => 0, 'winter' => 0];

        foreach ($order_dates as $date) {
            $month = (int) $date->format('n');
            if (\in_array($month, [3, 4, 5], true)) {
                $seasonal_counts['spring']++;
            } elseif (\in_array($month, [6, 7, 8], true)) {
                $seasonal_counts['summer']++;
            } elseif (\in_array($month, [9, 10, 11], true)) {
                $seasonal_counts['fall']++;
            } else {
                $seasonal_counts['winter']++;
            }
        }

        return array_search(max($seasonal_counts), $seasonal_counts, true);
    }

    /**
     * Calculate variance for price sensitivity analysis
     */
    private function calculate_variance($values): int|float
    {
        $mean = array_sum($values) / \count($values);
        $squared_diffs = array_map(fn($value): float|int => ($value - $mean) ** 2, $values);

        return array_sum($squared_diffs) / \count($squared_diffs);
    }

    /**
     * Update engagement score based on purchase patterns
     */
    private function update_engagement_based_on_patterns($subscriber_id, array $patterns): void
    {
        $score_adjustment = 0;

        // High frequency buyers get bonus points
        if ($patterns['frequency_score'] > 2) {
            $score_adjustment += 20;
        } elseif ($patterns['frequency_score'] > 1) {
            $score_adjustment += 10;
        }

        // High loyalty score gets bonus
        if ($patterns['loyalty_score'] > 75) {
            $score_adjustment += 15;
        } elseif ($patterns['loyalty_score'] > 50) {
            $score_adjustment += 8;
        }

        // High average order value gets bonus
        if ($patterns['avg_order_value'] > 200) {
            $score_adjustment += 10;
        } elseif ($patterns['avg_order_value'] > 100) {
            $score_adjustment += 5;
        }

        if ($score_adjustment > 0) {
            global $wpdb;
            $table_name = \DpemailWP\Database\TableResolver::get('subscribers');

            $wpdb->query(
                $wpdb->prepare(
                    "UPDATE $table_name
                    SET engagement_score = engagement_score + %d,
                        updated_at = %s
                    WHERE id = %d",
                    $score_adjustment,
                    current_time('mysql'),
                    $subscriber_id,
                ),
            );
        }
    }

    /**
     * Calculate customer intelligence for all subscribers
     */
    public function calculate_customer_intelligence(): void
    {
        if (!self::records_activity()) {
            return;
        }

        global $wpdb;

        $subscribers_table = \DpemailWP\Database\TableResolver::get('subscribers');

        // Get all subscribers with user_id (WooCommerce customers)
        $subscribers = $wpdb->get_results(
            "SELECT id, email, user_id FROM $subscribers_table WHERE user_id IS NOT NULL",
        );

        foreach ($subscribers as $subscriber) {
            $intelligence = $this->calculate_subscriber_intelligence($subscriber->user_id);

            // Update subscriber with intelligence data
            foreach ($intelligence as $key => $value) {
                update_user_meta($subscriber->user_id, MetaKeys::intelligence($key), $value);
            }

            // Calculate and update CLV prediction
            $clv_prediction = $this->predict_customer_lifetime_value($subscriber->user_id);
            update_user_meta($subscriber->user_id, MetaKeys::predicted_clv(), $clv_prediction);

            // Calculate churn probability
            $churn_probability = $this->calculate_churn_probability($subscriber->user_id);
            update_user_meta($subscriber->user_id, MetaKeys::churn_probability(), $churn_probability);
        }

        $this->logger->info('Customer intelligence calculated', [
            'subscribers_processed' => \count($subscribers),
        ]);
    }

    /**
     * Calculate comprehensive subscriber intelligence
     * @return mixed[]
     */
    private function calculate_subscriber_intelligence($user_id): array
    {
        $orders = wc_get_orders([
            'customer_id' => $user_id,
            'status' => ['completed'],
            'limit' => -1,
        ]);

        if (empty($orders)) {
            return [];
        }

        $intelligence = [
            'recency_score' => $this->calculate_recency_score($orders),
            'frequency_score' => $this->calculate_frequency_score($orders),
            'monetary_score' => $this->calculate_monetary_score($orders),
            'engagement_trend' => $this->calculate_engagement_trend($user_id),
            'product_diversity' => $this->calculate_product_diversity($orders),
            'brand_loyalty' => $this->calculate_brand_loyalty($orders),
            'discount_sensitivity' => $this->calculate_discount_sensitivity($orders),
        ];

        // Calculate RFM composite score
        $intelligence['rfm_score'] = ($intelligence['recency_score'] + $intelligence['frequency_score'] + $intelligence['monetary_score']) / 3;

        return $intelligence;
    }

    /**
     * Calculate recency score (how recently they purchased)
     */
    private function calculate_recency_score($orders): int
    {
        if (empty($orders)) {
            return 0;
        }

        $last_order = $orders[0];
        $days_since_last_order = (time() - $last_order->get_date_created()->getTimestamp()) / DAY_IN_SECONDS;

        if ($days_since_last_order <= 30) {
            return 5;
        }
        if ($days_since_last_order <= 90) {
            return 4;
        }
        if ($days_since_last_order <= 180) {
            return 3;
        }
        if ($days_since_last_order <= 365) {
            return 2;
        }
        return 1;
    }

    /**
     * Calculate frequency score (how often they purchase)
     */
    private function calculate_frequency_score($orders): int
    {
        $order_count = \count($orders);

        if ($order_count >= 10) {
            return 5;
        }
        if ($order_count >= 5) {
            return 4;
        }
        if ($order_count >= 3) {
            return 3;
        }
        if ($order_count >= 2) {
            return 2;
        }
        return 1;
    }

    /**
     * Calculate monetary score (how much they spend)
     */
    private function calculate_monetary_score($orders): int
    {
        $total_spent = array_sum(array_map(fn($order) => $order->get_total(), $orders));

        if ($total_spent >= 1000) {
            return 5;
        }
        if ($total_spent >= 500) {
            return 4;
        }
        if ($total_spent >= 250) {
            return 3;
        }
        if ($total_spent >= 100) {
            return 2;
        }
        return 1;
    }

    /**
     * Predict customer lifetime value
     */
    private function predict_customer_lifetime_value($user_id): int|float
    {
        $orders = wc_get_orders([
            'customer_id' => $user_id,
            'status' => ['completed'],
            'limit' => -1,
        ]);

        if (\count($orders) < 2) {
            return 0;
        }

        $total_spent = array_sum(array_map(fn($order) => $order->get_total(), $orders));
        $avg_order_value = $total_spent / \count($orders);

        // Simple prediction based on purchase frequency and average order value
        $first_order = end($orders);
        $last_order = reset($orders);
        $days_active = ($last_order->get_date_created()->getTimestamp() - $first_order->get_date_created()->getTimestamp()) / DAY_IN_SECONDS;

        if ($days_active <= 0) {
            return $total_spent;
        }

        $purchase_frequency = \count($orders) / ($days_active / 365); // orders per year
        $predicted_years = 3; // predict for next 3 years

        return $avg_order_value * $purchase_frequency * $predicted_years;
    }

    /**
     * Calculate engagement trend score based on email open/click history (1-5)
     */
    private function calculate_engagement_trend($user_id): int
    {
        global $wpdb;

        $user = get_userdata($user_id);
        if (!$user) {
            return 3;
        }

        $events_table = \DpemailWP\Database\TableResolver::get('events');
        $email = $user->user_email;

        $recent_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $events_table
            WHERE recipient = %s
            AND event_type IN ('open', 'click')
            AND is_bot = 0
            AND created_at >= DATE_SUB(NOW(), INTERVAL 90 DAY)",
            $email,
        ));

        $older_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $events_table
            WHERE recipient = %s
            AND event_type IN ('open', 'click')
            AND is_bot = 0
            AND created_at >= DATE_SUB(NOW(), INTERVAL 180 DAY)
            AND created_at < DATE_SUB(NOW(), INTERVAL 90 DAY)",
            $email,
        ));

        if ($recent_count === 0 && $older_count === 0) {
            return 1;
        }

        if ($older_count === 0) {
            return $recent_count >= 3 ? 5 : 4;
        }

        $trend_ratio = $recent_count / $older_count;

        if ($trend_ratio >= 1.5) {
            return 5;
        }
        if ($trend_ratio >= 1.0) {
            return 4;
        }
        if ($trend_ratio >= 0.5) {
            return 3;
        }
        if ($trend_ratio >= 0.25) {
            return 2;
        }
        return 1;
    }

    /**
     * Calculate product diversity score based on unique categories purchased (1-5)
     */
    private function calculate_product_diversity($orders): int
    {
        $categories = [];

        foreach ($orders as $order) {
            foreach ($order->get_items() as $item) {
                $product_id = $item->get_product_id();
                $product_categories = get_the_terms($product_id, 'product_cat');
                if ($product_categories && !is_wp_error($product_categories)) {
                    foreach ($product_categories as $category) {
                        $categories[$category->term_id] = true;
                    }
                }
            }
        }

        $unique_categories = \count($categories);

        if ($unique_categories >= 5) {
            return 5;
        }
        if ($unique_categories >= 4) {
            return 4;
        }
        if ($unique_categories >= 3) {
            return 3;
        }
        if ($unique_categories >= 2) {
            return 2;
        }
        return 1;
    }

    /**
     * Calculate brand loyalty score based on repeat product purchases (1-5)
     */
    private function calculate_brand_loyalty($orders): int
    {
        $product_counts = [];

        foreach ($orders as $order) {
            foreach ($order->get_items() as $item) {
                $product_id = $item->get_product_id();
                $product_counts[$product_id] = ($product_counts[$product_id] ?? 0) + 1;
            }
        }

        if (empty($product_counts)) {
            return 1;
        }

        $repeat_purchases = \count(array_filter($product_counts, fn($count) => $count > 1));
        $loyalty_ratio = $repeat_purchases / \count($product_counts);

        if ($loyalty_ratio >= 0.6) {
            return 5;
        }
        if ($loyalty_ratio >= 0.4) {
            return 4;
        }
        if ($loyalty_ratio >= 0.2) {
            return 3;
        }
        if ($loyalty_ratio > 0.0) {
            return 2;
        }
        return 1;
    }

    /**
     * Calculate discount sensitivity as proportion of orders using coupons (0.0-1.0)
     */
    private function calculate_discount_sensitivity($orders): float
    {
        if (empty($orders)) {
            return 0.0;
        }

        $orders_with_coupons = array_filter($orders, fn($order) => \count($order->get_coupon_codes()) > 0);

        return round(\count($orders_with_coupons) / \count($orders), 2);
    }

    /**
     * Calculate churn probability
     */
    private function calculate_churn_probability($user_id): float
    {
        $orders = wc_get_orders([
            'customer_id' => $user_id,
            'status' => ['completed'],
            'limit' => 5,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);

        if (\count($orders) < 2) {
            return 0.5; // neutral probability for new customers
        }

        // Calculate average time between orders
        $intervals = [];
        for ($i = 0; $i < \count($orders) - 1; $i++) {
            $interval = ($orders[$i]->get_date_created()->getTimestamp() - $orders[$i + 1]->get_date_created()->getTimestamp()) / DAY_IN_SECONDS;
            $intervals[] = $interval;
        }

        $avg_interval = array_sum($intervals) / \count($intervals);
        $last_order_date = $orders[0]->get_date_created()->getTimestamp();
        $days_since_last_order = (time() - $last_order_date) / DAY_IN_SECONDS;

        // Churn probability increases as time since last order exceeds average interval
        $churn_probability = min(0.95, $days_since_last_order / ($avg_interval * 2));

        return round($churn_probability, 2);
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
