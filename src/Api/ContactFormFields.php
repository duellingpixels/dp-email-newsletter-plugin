<?php

declare(strict_types=1);

namespace DpemailWP\Api;

class ContactFormFields
{
    public function __construct()
    {
        add_action('rest_api_init', $this->register_endpoint(...));
        add_action('save_post', $this->clear_cache(...));
    }

    public function register_endpoint(): void
    {
        register_rest_route('dpemail/v1', '/contact-form-field-names', [
            'methods'             => 'GET',
            'callback'            => $this->handle_request(...),
            'permission_callback' => fn() => current_user_can('edit_posts'),
        ]);
    }

    public function handle_request(\WP_REST_Request $request): \WP_REST_Response
    {
        $cached = get_transient('dpemail_cf_field_names');
        if ($cached !== false) {
            return new \WP_REST_Response($cached, 200);
        }

        $fields = $this->scan_all_field_names();
        set_transient('dpemail_cf_field_names', $fields, 60);

        return new \WP_REST_Response($fields, 200);
    }

    public function clear_cache(): void
    {
        delete_transient('dpemail_cf_field_names');
    }

    /**
     * Public for unit testing — receives a flat list of parsed block arrays.
     */
    public function extract_field_names_from_blocks(array $blocks): array
    {
        $seen   = [];
        $fields = [];

        foreach ($blocks as $block) {
            if (($block['blockName'] ?? '') !== 'dpemail/contact-form') {
                continue;
            }

            foreach ($block['attrs']['fields'] ?? [] as $field) {
                if (($field['kind'] ?? '') !== 'custom') {
                    continue;
                }

                $name = $field['name'] ?? '';
                if ($name === '' || isset($seen[$name])) {
                    continue;
                }

                $seen[$name] = true;
                $fields[] = [
                    'name'  => $name,
                    'label' => $field['label'] ?? $name,
                    'type'  => $field['type']  ?? 'text',
                ];
            }
        }

        return $fields;
    }

    private function scan_all_field_names(): array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT post_content FROM {$wpdb->posts}
                 WHERE post_status = 'publish'
                 AND post_content LIKE %s",
                '%wp:dpemail/contact-form%',
            ),
        );

        $all_blocks = [];
        foreach ($rows as $row) {
            foreach (parse_blocks($row->post_content) as $block) {
                $all_blocks[] = $block;
            }
        }

        return $this->extract_field_names_from_blocks($all_blocks);
    }
}
