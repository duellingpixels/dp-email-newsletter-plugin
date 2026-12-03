<?php

declare(strict_types=1);

/**
 * Fired when the plugin is uninstalled.
 */

// If uninstall not called from WordPress, then exit.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Delete plugin options — both legacy (emailit_*) and current (dpemail_*)
$option_keys = [
    // Legacy
    'emailit_wp_api_key',
    'emailit_wp_settings',
    'emailit_wp_version',
    'emailit_wp_webhook_secret',
    'emailit_wc_enabled',
    'emailit_wc_integration_enabled',
    'emailit_daily_performance_metrics',
    'emailit_performance_reports',
    'emailit_show_admin_performance',
    'emailit_show_frontend_performance',
    'emailit_segments_needs_recalc',
    'emailit_cache_statistics',
    'emailit_webhook_queue',
    'emailit_wc_abandonment_delay',
    'emailit_wc_track_opens',
    'emailit_wp_encryption_key',
    'emailit_wp_from_email',
    'emailit_wp_from_name',
    // Current
    'dpemail_wp_api_key',
    'dpemail_wp_settings',
    'dpemail_wp_version',
    'dpemail_wp_webhook_secret',
    'dpemail_wc_enabled',
    'dpemail_wc_integration_enabled',
    'dpemail_use_new_prefix',
    'dpemail_verification_settings',
    'dpemail_contact_form_settings',
    'dpemail_daily_performance_metrics',
    'dpemail_performance_reports',
    'dpemail_show_admin_performance',
    'dpemail_show_frontend_performance',
    'dpemail_segments_needs_recalc',
    'dpemail_cache_statistics',
    'dpemail_webhook_queue',
    'dpemail_wc_abandonment_delay',
    'dpemail_wc_track_opens',
    'dpemail_wp_encryption_key',
];

foreach ($option_keys as $key) {
    delete_option($key);
}

global $wpdb;

// Legacy options that are not in the list above
foreach (['emailit_wp_failure_counts', 'emailit_use_new_prefix'] as $key) {
    delete_option($key);
}

// Every other option the plugin writes starts with dpemail_. That covers the saved keys
// (dpemail_secret_*, dpemail_turnstile_*, dpemail_zeruh_*, dpemail_wp_encryption_key),
// dpemail_advanced_options, the settings groups, logs, caches and dated backups.
$dpemail_option_names = $wpdb->get_col(
    "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'dpemail\\_%'",
);
foreach ((array) $dpemail_option_names as $dpemail_option_name) {
    delete_option($dpemail_option_name);
}

// Transients the plugin sets: dpemail_* (rate limits, locks, caches) and the three
// newsletter_* notices. With an external object cache these are not in the options
// table and simply expire.
$dpemail_transient_rows = $wpdb->get_col(
    "SELECT option_name FROM {$wpdb->options}
     WHERE option_name LIKE '\\_transient\\_dpemail\\_%'
        OR option_name LIKE '\\_transient\\_newsletter\\_queued\\_%'
        OR option_name LIKE '\\_transient\\_newsletter\\_queue\\_error\\_%'
        OR option_name LIKE '\\_transient\\_newsletter\\_validation\\_error\\_%'",
);
foreach ((array) $dpemail_transient_rows as $dpemail_transient_row) {
    delete_transient(substr((string) $dpemail_transient_row, strlen('_transient_')));
}

// Drop custom tables — both prefixes

$table_keys = [
    'subscribers',
    'subscriber_meta',
    'tags',
    'subscriber_tags',
    'segments',
    'events',
    'queue',
    'workflows',
    'workflow_steps',
    'workflow_triggers',
    'signup_forms',
    'contact_submissions',
    'email_verifications',
    'reports',
];

foreach ($table_keys as $key) {
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}emailit_{$key}");
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}dpemail_{$key}");
}

// Clear scheduled hooks — every WP-Cron hook with either prefix
$dpemail_cron = function_exists('_get_cron_array') ? _get_cron_array() : [];
$dpemail_cron_hooks = [];
foreach ((array) $dpemail_cron as $dpemail_cron_events) {
    foreach (array_keys((array) $dpemail_cron_events) as $dpemail_cron_hook) {
        $dpemail_cron_hook = (string) $dpemail_cron_hook;
        if (str_starts_with($dpemail_cron_hook, 'dpemail_') || str_starts_with($dpemail_cron_hook, 'emailit_')) {
            $dpemail_cron_hooks[$dpemail_cron_hook] = true;
        }
    }
}
foreach (array_keys($dpemail_cron_hooks) as $dpemail_cron_hook) {
    wp_unschedule_hook($dpemail_cron_hook);
}

// Clear Action Scheduler actions, when another plugin still has Action Scheduler loaded
if (function_exists('as_unschedule_all_actions')) {
    foreach ([
        'dpemail_wp_process_newsletter_queue',
        'dpemail_wp_process_newsletter_queue_frequent',
        'dpemail_wp_fix_stuck_newsletters',
        'dpemail_process_webhook_async',
        'dpemail_weekly_contact_summary',
    ] as $dpemail_as_hook) {
        as_unschedule_all_actions($dpemail_as_hook, [], 'dpemail');
    }
}

// Delete plugin user meta — both prefixes (static keys + plugin-specific dynamic patterns)
foreach (['emailit_', 'dpemail_'] as $meta_prefix) {
    $static_meta_keys = implode(',', array_map(
        static fn(string $k): string => "'" . $meta_prefix . $k . "'",
        ['subscriber', 'unsubscribed', 'cart_abandoned', 'predicted_clv', 'churn_probability'],
    ));
    $wpdb->query(
        "DELETE FROM {$wpdb->usermeta}
         WHERE meta_key IN ({$static_meta_keys})
            OR meta_key LIKE '{$meta_prefix}intelligence\\_%'
            OR meta_key LIKE '{$meta_prefix}abandonment\\_sent\\_%'",
    );
}

// Delete newsletter posts and their meta — both post types
foreach (['emailit_newsletter', 'dpemail_newsletter'] as $post_type) {
    $newsletters = get_posts([
        'post_type' => $post_type,
        'post_status' => 'any',
        'numberposts' => -1,
        'fields' => 'ids',
    ]);

    foreach ($newsletters as $id) {
        wp_delete_post($id, true);
    }
}

// Delete user capabilities — both prefixes
$wp_roles = wp_roles();
$caps = [
    'manage_emailit_newsletters',
    'send_emailit_newsletters',
    'read_emailit_newsletters',
    'delete_emailit_newsletters',
    'manage_dpemail_newsletters',
    'send_dpemail_newsletters',
    'read_dpemail_newsletters',
    'delete_dpemail_newsletters',
    'manage_dpemail_contacts',
];

foreach ($wp_roles->get_names() as $role_name => $role_display) {
    $role = get_role($role_name);
    if ($role) {
        foreach ($caps as $cap) {
            $role->remove_cap($cap);
        }
    }
}
