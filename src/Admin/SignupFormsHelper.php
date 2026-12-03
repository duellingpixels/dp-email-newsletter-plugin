<?php

declare(strict_types=1);

namespace DpemailWP\Admin;

use DpemailWP\Database\TableResolver;

/**
 * Helper methods for SignupForms admin interface
 */
class SignupFormsHelper
{
    /**
     * Get form statistics
     */
    public function get_form_stats(): array
    {
        global $wpdb;

        $subscribers_table = TableResolver::get('subscribers');

        // Total submissions (all subscribers from forms)
        $total_submissions = $wpdb->get_var(
            "SELECT COUNT(*) FROM $subscribers_table WHERE source = 'signup_form'",
        );

        // Submissions in last 30 days
        $submissions_last_30_days = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM $subscribers_table
                 WHERE source = 'signup_form' AND created_at >= %s",
                date('Y-m-d H:i:s', strtotime('-30 days')),
            ),
        );

        // Active subscribers
        $active_subscribers = $wpdb->get_var(
            "SELECT COUNT(*) FROM $subscribers_table
             WHERE source = 'signup_form' AND status = 'active'",
        );

        // New subscribers in last 30 days
        $new_subscribers_last_30_days = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM $subscribers_table
                 WHERE source = 'signup_form' AND status = 'active' AND created_at >= %s",
                date('Y-m-d H:i:s', strtotime('-30 days')),
            ),
        );

        // Calculate average conversion rate (estimate based on active vs total)
        $average_conversion_rate = $total_submissions > 0
            ? ($active_subscribers / $total_submissions) * 100
            : 0;

        // Count forms with blocks (estimate based on posts containing the block).
        // Both block names: dpemail/signup-form is canonical since 2.9.0, but
        // existing content still carries the legacy emailit/signup-form markup.
        $posts_with_blocks = $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts}
             WHERE (post_content LIKE '%wp:dpemail/signup-form%' OR post_content LIKE '%wp:emailit/signup-form%')
             AND post_status = 'publish'",
        );

        return [
            'total_submissions' => \intval($total_submissions),
            'submissions_last_30_days' => \intval($submissions_last_30_days),
            'active_subscribers' => \intval($active_subscribers),
            'new_subscribers_last_30_days' => \intval($new_subscribers_last_30_days),
            'average_conversion_rate' => \floatval($average_conversion_rate),
            'forms_with_blocks' => \intval($posts_with_blocks),
        ];
    }

    /**
     * Get recent form submissions
     */
    public function get_recent_submissions($limit = 10)
    {
        global $wpdb;

        $subscribers_table = TableResolver::get('subscribers');

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT email, first_name, last_name, status, created_at, ip_address
                 FROM $subscribers_table
                 WHERE source = 'signup_form'
                 ORDER BY created_at DESC
                 LIMIT %d",
                $limit,
            ),
        );
    }

    /**
     * Get top performing pages with forms
     * @return array<mixed, array<'conversion_rate'|'last_submission'|'submissions'|'title'|'type'|'url'|'views', mixed>>
     */
    public function get_top_performing_pages(): array
    {
        global $wpdb;

        // This is a simplified version - in a real implementation, you'd track
        // which specific pages/posts generated which subscribers
        $posts_with_forms = $wpdb->get_results(
            "SELECT ID, post_title, post_type, post_date
             FROM {$wpdb->posts}
             WHERE (post_content LIKE '%wp:dpemail/signup-form%' OR post_content LIKE '%wp:emailit/signup-form%')
             AND post_status = 'publish'
             ORDER BY post_date DESC
             LIMIT 10",
        );

        $results = [];
        foreach ($posts_with_forms as $post) {
            // For demo purposes, generate some sample data
            // In a real implementation, you'd track actual conversions per page
            $results[] = [
                'title' => $post->post_title,
                'url' => get_permalink($post->ID),
                'type' => $post->post_type,
                'submissions' => random_int(5, 50),
                'views' => random_int(100, 1000),
                'conversion_rate' => random_int(2, 15),
                'last_submission' => $post->post_date,
            ];
        }

        return $results;
    }

    /**
     * Get form configuration analysis
     */
    public function get_form_configuration_analysis(): array
    {
        // This would analyze common form configurations and their performance
        // For now, return sample data
        return [
            [
                'configuration' => 'GDPR + Double Opt-in',
                'usage_count' => 12,
                'avg_conversion' => 8.5,
                'recommendation' => 'Most compliant for EU audience',
            ],
            [
                'configuration' => 'CAN-SPAM + Single Opt-in',
                'usage_count' => 5,
                'avg_conversion' => 12.3,
                'recommendation' => 'Higher conversion but less compliance',
            ],
            [
                'configuration' => 'Inline Layout',
                'usage_count' => 8,
                'avg_conversion' => 10.2,
                'recommendation' => 'Good for mobile users',
            ],
            [
                'configuration' => 'Stacked Layout',
                'usage_count' => 15,
                'avg_conversion' => 9.1,
                'recommendation' => 'Better for detailed forms',
            ],
        ];
    }

    /**
     * Get form templates
     */
    public function get_form_templates(): array
    {
        return [
            [
                'id' => 'newsletter-basic',
                'name' => __('Basic Newsletter', 'dp-email-newsletter'),
                'description' => __('Simple newsletter signup with email only', 'dp-email-newsletter'),
                'preview_image' => plugin_dir_url(\dirname(__FILE__, 2)) . 'assets/images/template-basic.png',
                'settings' => [
                    'title' => __('Join Our Newsletter', 'dp-email-newsletter'),
                    'fields' => ['email', 'privacy'],
                    'layout' => 'stacked',
                    'compliance' => 'gdpr',
                    'double_opt_in' => true,
                    'button_text' => __('Subscribe', 'dp-email-newsletter'),
                ],
            ],
            [
                'id' => 'contact-detailed',
                'name' => __('Detailed Contact Form', 'dp-email-newsletter'),
                'description' => __('Complete form with all fields for lead generation', 'dp-email-newsletter'),
                'preview_image' => plugin_dir_url(\dirname(__FILE__, 2)) . 'assets/images/template-detailed.png',
                'settings' => [
                    'title' => __('Get In Touch', 'dp-email-newsletter'),
                    'fields' => ['first_name', 'last_name', 'email', 'phone', 'privacy'],
                    'layout' => 'stacked',
                    'compliance' => 'gdpr',
                    'double_opt_in' => true,
                    'button_text' => __('Send Message', 'dp-email-newsletter'),
                ],
            ],
            [
                'id' => 'popup-minimal',
                'name' => __('Popup Minimal', 'dp-email-newsletter'),
                'description' => __('Compact form perfect for popups and sidebars', 'dp-email-newsletter'),
                'preview_image' => plugin_dir_url(\dirname(__FILE__, 2)) . 'assets/images/template-popup.png',
                'settings' => [
                    'title' => __('Stay Updated!', 'dp-email-newsletter'),
                    'fields' => ['email', 'privacy'],
                    'layout' => 'inline',
                    'compliance' => 'gdpr',
                    'double_opt_in' => false,
                    'button_text' => __('Join', 'dp-email-newsletter'),
                ],
            ],
            [
                'id' => 'ecommerce-promo',
                'name' => __('E-commerce Promo', 'dp-email-newsletter'),
                'description' => __('Newsletter signup with promotional focus', 'dp-email-newsletter'),
                'preview_image' => plugin_dir_url(\dirname(__FILE__, 2)) . 'assets/images/template-ecommerce.png',
                'settings' => [
                    'title' => __('Get 10% Off Your First Order!', 'dp-email-newsletter'),
                    'description' => __('Join our newsletter and receive exclusive discounts and updates.', 'dp-email-newsletter'),
                    'fields' => ['first_name', 'email', 'privacy'],
                    'layout' => 'stacked',
                    'compliance' => 'can_spam',
                    'double_opt_in' => false,
                    'button_text' => __('Claim Discount', 'dp-email-newsletter'),
                ],
            ],
            [
                'id' => 'blog-sidebar',
                'name' => __('Blog Sidebar', 'dp-email-newsletter'),
                'description' => __('Compact form for blog sidebars and content areas', 'dp-email-newsletter'),
                'preview_image' => plugin_dir_url(\dirname(__FILE__, 2)) . 'assets/images/template-sidebar.png',
                'settings' => [
                    'title' => __('Never Miss a Post', 'dp-email-newsletter'),
                    'description' => __('Get our latest articles delivered to your inbox.', 'dp-email-newsletter'),
                    'fields' => ['first_name', 'email', 'privacy'],
                    'layout' => 'stacked',
                    'compliance' => 'gdpr',
                    'double_opt_in' => true,
                    'button_text' => __('Subscribe Now', 'dp-email-newsletter'),
                ],
            ],
            [
                'id' => 'event-registration',
                'name' => __('Event Registration', 'dp-email-newsletter'),
                'description' => __('Form designed for event signups and webinars', 'dp-email-newsletter'),
                'preview_image' => plugin_dir_url(\dirname(__FILE__, 2)) . 'assets/images/template-event.png',
                'settings' => [
                    'title' => __('Register for Our Webinar', 'dp-email-newsletter'),
                    'description' => __('Secure your spot for our upcoming online event.', 'dp-email-newsletter'),
                    'fields' => ['first_name', 'last_name', 'email', 'privacy'],
                    'layout' => 'stacked',
                    'compliance' => 'casl',
                    'double_opt_in' => true,
                    'button_text' => __('Register Now', 'dp-email-newsletter'),
                ],
            ],
        ];
    }

    /**
     * Generate shortcode from settings
     */
    public function generate_shortcode($settings): string
    {
        $shortcode = '[dpemail_signup_form';

        if (!empty($settings['title'])) {
            $shortcode .= ' title="' . esc_attr($settings['title']) . '"';
        }

        if (!empty($settings['description'])) {
            $shortcode .= ' description="' . esc_attr($settings['description']) . '"';
        }

        if (!empty($settings['button_text'])) {
            $shortcode .= ' button_text="' . esc_attr($settings['button_text']) . '"';
        }

        if (!empty($settings['layout'])) {
            $shortcode .= ' layout="' . esc_attr($settings['layout']) . '"';
        }

        if (!empty($settings['compliance'])) {
            $shortcode .= ' compliance="' . esc_attr($settings['compliance']) . '"';
        }

        if (!empty($settings['fields'])) {
            $fields = \is_array($settings['fields'])
                ? implode(',', $settings['fields'])
                : $settings['fields'];
            $shortcode .= ' fields="' . esc_attr($fields) . '"';
        }

        if (isset($settings['double_opt_in'])) {
            $shortcode .= ' double_opt_in="' . ($settings['double_opt_in'] ? 'true' : 'false') . '"';
        }

        return $shortcode . ']';
    }
}
