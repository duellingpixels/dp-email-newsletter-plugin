<?php

declare(strict_types=1);

namespace DpemailWP\Contracts;

use SensitiveParameter;
use WP_Error;

/**
 * Email Service Interface
 *
 * Defines the contract for email service providers (Emailit, Maileroo, etc.)
 * This interface ensures we can swap between different email services while
 * maintaining the same functionality.
 *
 * @since 2.0.0
 */
interface EmailServiceInterface
{
    /**
     * Send an email via the service provider
     *
     * @param array $email_data {
     *     @type string $to Recipient email
     *     @type string $subject Email subject
     *     @type string $message Email body (HTML or plain text)
     *     @type string $from_email Sender email
     *     @type string $from_name Sender name
     *     @type array $headers Additional headers
     *     @type array $attachments File attachments
     *     @type string $reply_to Reply-to email
     *     @type string $text_message Plain text version
     * }
     * @return array|WP_Error API response or error
     */
    public function send_email($email_data);

    /**
     * Test API connection and authentication
     *
     * @return array {
     *     @type bool $success Whether connection was successful
     *     @type string $message Human-readable message
     *     @type array $account_info Optional account information
     *     @type array $debug_info Optional debug information
     * }
     */
    public function test_connection();

    /**
     * Get account information
     *
     * @return array|WP_Error Account data or error
     */
    public function get_account_info();

    /**
     * Get email events/statistics
     *
     * @param int $per_page Number of events per page
     * @param int $page Page number
     * @param string|null $type_filter Event type filter
     * @return array|WP_Error Events data or error
     */
    public function get_email_events($per_page = 25, $page = 1, $type_filter = null);

    /**
     * Get specific email event by ID
     *
     * @param string $event_id Event ID
     * @return array|WP_Error Event data or error
     */
    public function get_email_event($event_id);

    /**
     * Get list of audiences/lists
     *
     * @param int $per_page Number of audiences per page
     * @param int $page Page number
     * @param string|null $name_filter Name filter
     * @return array|WP_Error Audiences data or error
     */
    public function get_audiences($per_page = 25, $page = 1, $name_filter = null);

    /**
     * Get list of sending domains
     *
     * @param int $per_page Number of domains per page
     * @param int $page Page number
     * @param string|null $name_filter Name filter
     * @return array|WP_Error Domains data or error
     */
    public function get_sending_domains($per_page = 25, $page = 1, $name_filter = null);

    /**
     * Create a new sending domain
     *
     * @param string $domain_name Domain name
     * @return array|WP_Error Domain data or error
     */
    public function create_sending_domain($domain_name);

    /**
     * Get specific sending domain details
     *
     * @param string $domain_id Domain ID
     * @return array|WP_Error Domain data or error
     */
    public function get_sending_domain($domain_id);

    /**
     * Check DNS records for a sending domain
     *
     * @param string $domain_id Domain ID
     * @return array|WP_Error DNS check results or error
     */
    public function check_domain_dns($domain_id);

    /**
     * Delete a sending domain
     *
     * @param string $domain_id Domain ID
     * @return array|WP_Error Result or error
     */
    public function delete_sending_domain($domain_id);

    /**
     * Create or update a subscriber
     *
     * @param array $subscriber_data Subscriber information
     * @return array|WP_Error Subscriber data or error
     */
    public function create_or_update_subscriber($subscriber_data);

    /**
     * Get subscriber by email or ID
     *
     * @param string $identifier Email address or subscriber ID
     * @return array|WP_Error Subscriber data or error
     */
    public function get_subscriber($identifier);

    /**
     * Unsubscribe a subscriber
     *
     * @param string $identifier Email address or subscriber ID
     * @return array|WP_Error Result or error
     */
    public function unsubscribe_subscriber($identifier);

    /**
     * Create a campaign
     *
     * @param array $campaign_data Campaign information
     * @return array|WP_Error Campaign data or error
     */
    public function create_campaign($campaign_data);

    /**
     * Send a campaign
     *
     * @param string $campaign_id Campaign ID
     * @param array $send_options Send options
     * @return array|WP_Error Result or error
     */
    public function send_campaign($campaign_id, $send_options = []);

    /**
     * Get campaign statistics
     *
     * @param string $campaign_id Campaign ID
     * @return array|WP_Error Campaign stats or error
     */
    public function get_campaign_stats($campaign_id);

    /**
     * Get templates
     *
     * @param int $per_page Number of templates per page
     * @param int $page Page number
     * @return array|WP_Error Templates data or error
     */
    public function get_templates($per_page = 25, $page = 1);

    /**
     * Create a template
     *
     * @param array $template_data Template information
     * @return array|WP_Error Template data or error
     */
    public function create_template($template_data);

    /**
     * Get automation workflows
     *
     * @return array|WP_Error Workflows data or error
     */
    public function get_automations();

    /**
     * Create an automation workflow
     *
     * @param array $automation_data Automation information
     * @return array|WP_Error Automation data or error
     */
    public function create_automation($automation_data);

    /**
     * Verify webhook signature
     *
     * @param string $payload Raw webhook payload
     * @param string $signature Webhook signature
     * @param string $secret Webhook secret
     * @return bool Whether signature is valid
     */
    public function verify_webhook_signature(string $payload, string $signature, #[SensitiveParameter] string $secret): bool;

    /**
     * Get service provider name
     *
     * @return string Service provider name (e.g., 'emailit', 'maileroo')
     */
    public function get_provider_name();

    /**
     * Get service provider display name
     *
     * @return string Service provider display name (e.g., 'Emailit', 'Maileroo')
     */
    public function get_provider_display_name();

    /**
     * Get API base URL
     *
     * @return string API base URL
     */
    public function get_api_base_url();

    /**
     * Check if the service supports a specific feature
     *
     * @param string $feature Feature name
     * @return bool Whether feature is supported
     */
    public function supports_feature($feature);
}
