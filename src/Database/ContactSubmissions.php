<?php

declare(strict_types=1);

namespace DpemailWP\Database;

use DpemailWP\Utils\Logger;

/**
 * Contact Submissions Database Helper
 *
 * Handles all database operations for contact form submissions.
 *
 * @since 3.0.0
 */
class ContactSubmissions
{
    /**
     * Logger instance
     */
    private Logger $logger;

    /**
     * Table name
     */
    private string $table_name;

    /**
     * Constructor
     */
    public function __construct()
    {
        $this->logger = new Logger();
        $this->table_name = TableResolver::get('contact_submissions');
    }

    /**
     * Create a new contact submission
     *
     * @param array $data Submission data
     * @return int|false Submission ID on success, false on failure
     */
    public function create_submission($data, ?array $required_fields = null)
    {
        global $wpdb;

        // Validate required fields
        $required_fields = array_unique(array_merge(['email'], $required_fields ?? ['first_name', 'last_name', 'email', 'message']));
        foreach ($required_fields as $field) {
            if (empty($data[$field])) {
                $this->logger->error('Missing required field for contact submission', [
                    'field' => $field,
                ]);
                return false;
            }
        }

        // Prepare data for insertion
        $insert_data = [
            'subscriber_id' => $data['subscriber_id'] ?? null,
            'first_name' => sanitize_text_field($data['first_name']),
            'last_name' => sanitize_text_field($data['last_name']),
            'email' => sanitize_email($data['email']),
            'phone' => sanitize_text_field($data['phone'] ?? ''),
            'company' => sanitize_text_field($data['company'] ?? ''),
            'subject' => sanitize_text_field($data['subject'] ?? ''),
            'message' => wp_kses_post($data['message']),
            'subscribed_to_newsletter' => empty($data['subscribed_to_newsletter']) ? 0 : 1,
            'email_verified' => empty($data['email_verified']) ? 0 : 1,
            'email_verification_status' => sanitize_text_field($data['email_verification_status'] ?? 'pending'),
            'email_verification_result' => $data['email_verification_result'] ?? null,
            'ip_address' => sanitize_text_field($data['ip_address'] ?? ''),
            'user_agent' => sanitize_text_field($data['user_agent'] ?? ''),
            'source_url' => esc_url_raw($data['source_url'] ?? ''),
            'referrer' => esc_url_raw($data['referrer'] ?? ''),
            'status' => sanitize_text_field($data['status'] ?? 'unread'),
            'custom_fields' => isset($data['custom_fields']) ? wp_json_encode($data['custom_fields']) : null,
            'admin_notes' => wp_kses_post($data['admin_notes'] ?? ''),
            'created_at' => current_time('mysql'),
        ];

        $inserted = $wpdb->insert(
            $this->table_name,
            $insert_data,
            [
                '%d', // subscriber_id
                '%s', // first_name
                '%s', // last_name
                '%s', // email
                '%s', // phone
                '%s', // company
                '%s', // subject
                '%s', // message
                '%d', // subscribed_to_newsletter
                '%d', // email_verified
                '%s', // email_verification_status
                '%s', // email_verification_result
                '%s', // ip_address
                '%s', // user_agent
                '%s', // source_url
                '%s', // referrer
                '%s', // status
                '%s', // custom_fields
                '%s', // admin_notes
                '%s', // created_at
            ],
        );

        if ($inserted === false) {
            $this->logger->error('Failed to create contact submission', [
                'error' => $wpdb->last_error,
                'email' => $data['email'],
            ]);
            return false;
        }

        $submission_id = $wpdb->insert_id;

        $this->logger->info('Contact submission created', [
            'submission_id' => $submission_id,
            'email' => $data['email'],
            'subject' => $data['subject'] ?? '',
        ]);

        return $submission_id;
    }

    /**
     * Get a single submission by ID
     *
     * @param int $id Submission ID
     * @return object|null Submission object or null
     */
    public function get_submission($id)
    {
        global $wpdb;

        $submission = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->table_name} WHERE id = %d",
            $id,
        ));

        if (!$submission) {
            $this->logger->warning('Contact submission not found', ['id' => $id]);
        }

        return $submission;
    }

    /**
     * Get submissions with filtering and pagination
     *
     * @param array $args Query arguments
     * @return array Array of submission objects
     */
    public function get_submissions($args = [])
    {
        global $wpdb;

        $defaults = [
            'status' => null,
            'subject' => null,
            'email_verified' => null,
            'search' => '',
            'date_from' => null,
            'date_to' => null,
            'orderby' => 'created_at',
            'order' => 'DESC',
            'limit' => 50,
            'offset' => 0,
        ];

        $args = wp_parse_args($args, $defaults);

        $where_clauses = [];
        $where_values = [];

        // Status filter
        if ($args['status']) {
            $where_clauses[] = 'status = %s';
            $where_values[] = $args['status'];
        }

        // Subject filter
        if ($args['subject']) {
            $where_clauses[] = 'subject = %s';
            $where_values[] = $args['subject'];
        }

        // Email verified filter
        if ($args['email_verified'] !== null && $args['email_verified'] !== '') {
            $where_clauses[] = 'email_verified = %d';
            $where_values[] = (int) $args['email_verified'];
        }

        // Search filter
        if (!empty($args['search'])) {
            $where_clauses[] = '(first_name LIKE %s OR last_name LIKE %s OR email LIKE %s OR company LIKE %s OR message LIKE %s)';
            $search_term = '%' . $wpdb->esc_like($args['search']) . '%';
            $where_values = array_merge($where_values, [$search_term, $search_term, $search_term, $search_term, $search_term]);
        }

        // Date range filter
        if ($args['date_from']) {
            $where_clauses[] = 'created_at >= %s';
            $where_values[] = $args['date_from'];
        }

        if ($args['date_to']) {
            $where_clauses[] = 'created_at <= %s';
            $where_values[] = $args['date_to'];
        }

        // Build WHERE clause
        $where_sql = $where_clauses === [] ? '' : 'WHERE ' . implode(' AND ', $where_clauses);

        // Build ORDER BY clause
        $allowed_orderby = ['id', 'created_at', 'email', 'status', 'subject'];
        $orderby = \in_array($args['orderby'], $allowed_orderby, true) ? $args['orderby'] : 'created_at';
        $order = strtoupper((string) $args['order']) === 'ASC' ? 'ASC' : 'DESC';

        // Build query
        $query = "SELECT * FROM {$this->table_name} {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";
        $where_values[] = $args['limit'];
        $where_values[] = $args['offset'];

        $query = $wpdb->prepare($query, $where_values);

        $results = $wpdb->get_results($query);

        if ($wpdb->last_error) {
            $this->logger->error('Failed to get contact submissions', [
                'error' => $wpdb->last_error,
            ]);
            return [];
        }

        return $results;
    }

    /**
     * Get total count of submissions matching filter
     *
     * @param array $args Query arguments (same as get_submissions)
     * @return int Total count
     */
    public function get_submissions_count($args = []): int
    {
        global $wpdb;

        $defaults = [
            'status' => null,
            'subject' => null,
            'email_verified' => null,
            'search' => '',
            'date_from' => null,
            'date_to' => null,
        ];

        $args = wp_parse_args($args, $defaults);

        $where_clauses = [];
        $where_values = [];

        // Apply same filters as get_submissions
        if ($args['status']) {
            $where_clauses[] = 'status = %s';
            $where_values[] = $args['status'];
        }

        if ($args['subject']) {
            $where_clauses[] = 'subject = %s';
            $where_values[] = $args['subject'];
        }

        if ($args['email_verified'] !== null && $args['email_verified'] !== '') {
            $where_clauses[] = 'email_verified = %d';
            $where_values[] = (int) $args['email_verified'];
        }

        if (!empty($args['search'])) {
            $where_clauses[] = '(first_name LIKE %s OR last_name LIKE %s OR email LIKE %s OR company LIKE %s OR message LIKE %s)';
            $search_term = '%' . $wpdb->esc_like($args['search']) . '%';
            $where_values = array_merge($where_values, [$search_term, $search_term, $search_term, $search_term, $search_term]);
        }

        if ($args['date_from']) {
            $where_clauses[] = 'created_at >= %s';
            $where_values[] = $args['date_from'];
        }

        if ($args['date_to']) {
            $where_clauses[] = 'created_at <= %s';
            $where_values[] = $args['date_to'];
        }

        $where_sql = $where_clauses === [] ? '' : 'WHERE ' . implode(' AND ', $where_clauses);

        $query = "SELECT COUNT(*) FROM {$this->table_name} {$where_sql}";

        if ($where_values !== []) {
            $query = $wpdb->prepare($query, $where_values);
        }

        $count = $wpdb->get_var($query);

        return (int) $count;
    }

    /**
     * Update a submission
     *
     * @param int $id Submission ID
     * @param array $data Data to update
     * @return bool Success
     */
    public function update_submission($id, $data): bool
    {
        global $wpdb;

        // Sanitize update data
        $update_data = [];
        $update_format = [];

        if (isset($data['status'])) {
            $update_data['status'] = sanitize_text_field($data['status']);
            $update_format[] = '%s';
        }

        if (isset($data['admin_notes'])) {
            $update_data['admin_notes'] = wp_kses_post($data['admin_notes']);
            $update_format[] = '%s';
        }

        if (isset($data['responded_at'])) {
            $update_data['responded_at'] = $data['responded_at'];
            $update_format[] = '%s';
        }

        if (isset($data['email_verified'])) {
            $update_data['email_verified'] = (int) $data['email_verified'];
            $update_format[] = '%d';
        }

        if (isset($data['email_verification_status'])) {
            $update_data['email_verification_status'] = sanitize_text_field($data['email_verification_status']);
            $update_format[] = '%s';
        }

        if (isset($data['email_verification_result'])) {
            $update_data['email_verification_result'] = $data['email_verification_result'];
            $update_format[] = '%s';
        }

        if ($update_data === []) {
            return false;
        }

        $updated = $wpdb->update(
            $this->table_name,
            $update_data,
            ['id' => $id],
            $update_format,
            ['%d'],
        );

        if ($updated === false) {
            $this->logger->error('Failed to update contact submission', [
                'error' => $wpdb->last_error,
                'id' => $id,
            ]);
            return false;
        }

        $this->logger->info('Contact submission updated', [
            'id' => $id,
            'updated_fields' => array_keys($update_data),
        ]);

        return true;
    }

    /**
     * Delete a submission
     *
     * @param int $id Submission ID
     * @return bool Success
     */
    public function delete_submission($id): bool
    {
        global $wpdb;

        $deleted = $wpdb->delete(
            $this->table_name,
            ['id' => $id],
            ['%d'],
        );

        if ($deleted === false) {
            $this->logger->error('Failed to delete contact submission', [
                'error' => $wpdb->last_error,
                'id' => $id,
            ]);
            return false;
        }

        $this->logger->info('Contact submission deleted', ['id' => $id]);

        return true;
    }

    /**
     * Get statistics for dashboard
     *
     * @return array Statistics data
     */
    public function get_statistics(): array
    {
        global $wpdb;

        $stats = [];

        // Total submissions
        $stats['total'] = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$this->table_name}");

        // Unread submissions
        $stats['unread'] = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table_name} WHERE status = %s",
            'unread',
        ));

        // Submissions today
        $stats['today'] = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table_name} WHERE DATE(created_at) = %s",
            current_time('Y-m-d'),
        ));

        // Submissions this week
        $stats['this_week'] = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table_name} WHERE created_at >= %s",
            date('Y-m-d', strtotime('-7 days')),
        ));

        // Submissions this month
        $stats['this_month'] = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table_name} WHERE YEAR(created_at) = %d AND MONTH(created_at) = %d",
            (int) current_time('Y'),
            (int) current_time('m'),
        ));

        // Submissions by subject
        $stats['by_subject'] = $wpdb->get_results(
            "SELECT subject, COUNT(*) as count FROM {$this->table_name} WHERE subject != '' GROUP BY subject ORDER BY count DESC LIMIT 10",
            ARRAY_A,
        );

        // Email verification rate
        $verified_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$this->table_name} WHERE email_verified = 1");
        $stats['verification_rate'] = $stats['total'] > 0 ? round(($verified_count / $stats['total']) * 100, 2) : 0;

        return $stats;
    }

    /**
     * Get unique subjects for filter dropdown
     *
     * @return array Array of unique subjects
     */
    public function get_unique_subjects()
    {
        global $wpdb;

        $results = $wpdb->get_col(
            "SELECT DISTINCT subject FROM {$this->table_name} WHERE subject != '' ORDER BY subject ASC",
        );

        return $results ?: [];
    }
}
