<?php

declare(strict_types=1);

namespace DpemailWP\Forms;

use DpemailWP\Database\ContactSubmissions;
use DpemailWP\Utils\EmailTemplate;
use DpemailWP\Utils\Logger;

/**
 * Weekly contact form submission summary email.
 *
 * Scheduled via Action Scheduler. Fires on the configured day and time,
 * sends a digest of the previous 7 days' submissions, then reschedules
 * itself for the following week.
 */
class WeeklySummary
{
    const HOOK  = 'dpemail_weekly_contact_summary';
    const GROUP = 'dpemail';

    private Logger $logger;

    public function __construct()
    {
        $this->logger = new Logger();
        add_action(self::HOOK, [$this, 'send_summary']);
        add_action('init', [$this, 'maybe_schedule']);
    }

    /**
     * Schedule the next occurrence if enabled and nothing is already pending.
     * Runs on init — harmless no-op if already scheduled or disabled.
     */
    public function maybe_schedule(): void
    {
        $settings = get_option('dpemail_contact_form_settings', []);
        if (empty($settings['weekly_summary_enabled'])) {
            return;
        }
        if (!\DpemailWP\Utils\Dependencies::scheduler_available()) {
            return;
        }
        if (\as_next_scheduled_action(self::HOOK, [], self::GROUP)) {
            return;
        }
        $this->schedule_next($settings);
    }

    /**
     * Cancel any pending action and schedule fresh from current settings.
     * Called from the admin save handler whenever settings change.
     */
    public static function reschedule(): void
    {
        if (!\DpemailWP\Utils\Dependencies::scheduler_available()) {
            return;
        }

        \as_unschedule_all_actions(self::HOOK, [], self::GROUP);

        $settings = get_option('dpemail_contact_form_settings', []);
        if (empty($settings['weekly_summary_enabled'])) {
            return;
        }

        $instance = new self();
        $instance->schedule_next($settings);
    }

    /**
     * Parse a raw recipient string into a clean, de-duped list of valid addresses.
     *
     * Validates the TRIMMED RAW value with is_email() before sanitizing, so
     * sanitize_email() cannot reshape malformed input into a different valid
     * address (mirrors ContactForm::parse_recipient_emails()). Dedupes
     * case-insensitively, first occurrence wins, original case preserved.
     *
     * @return string[] Zero or more valid, unique email addresses.
     */
    public static function parse_recipients(string $raw): array
    {
        $out  = [];
        $seen = [];
        foreach (explode(',', $raw) as $piece) {
            $email = trim($piece);
            if ($email === '' || !is_email($email)) {
                continue;
            }
            $email = sanitize_email($email);
            $key   = strtolower($email);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[]      = $email;
        }

        return $out;
    }

    /**
     * Normalise a raw recipient string to the stored form: a comma+space-joined
     * string of valid, de-duped addresses (or '' if none valid).
     */
    public static function normalize_recipients(string $raw): string
    {
        return implode(', ', self::parse_recipients($raw));
    }

    /**
     * Resolve the final recipient list for the weekly summary, applying the
     * fallback chain (weekly_summary_email → admin_notification_email →
     * admin_email) and parsing the chosen value. Empty result means the caller
     * must log and reschedule without sending.
     *
     * Note: a non-empty but invalid weekly_summary_email is intentionally
     * selected and yields an empty list (blocks fallback).
     *
     * @param array<string,mixed> $settings
     * @return string[]
     */
    public static function resolve_recipients(array $settings): array
    {
        $raw = !empty($settings['weekly_summary_email'])
            ? $settings['weekly_summary_email']
            : (!empty($settings['admin_notification_email'])
                ? $settings['admin_notification_email']
                : get_option('admin_email'));

        // is_string() guard not (string) cast — failOnWarning is on, and a
        // stored value could be an array from legacy/direct writes.
        return self::parse_recipients(\is_string($raw) ? $raw : '');
    }

    /**
     * Calculate the next occurrence timestamp and register the AS action.
     */
    private function schedule_next(array $settings): void
    {
        $day       = (int) ($settings['weekly_summary_day']  ?? 1);
        $time      = $settings['weekly_summary_time']         ?? '05:00';
        $timestamp = $this->get_next_occurrence($day, $time);
        if (!\DpemailWP\Utils\Dependencies::scheduler_available()) {
            return;
        }
        \as_schedule_single_action($timestamp, self::HOOK, [], self::GROUP);
    }

    /**
     * Return the Unix timestamp of the next occurrence of $day at $time
     * in the site's configured timezone.
     *
     * @param int    $day  ISO day number: 1 = Monday … 7 = Sunday
     * @param string $time HH:MM (24-hour)
     */
    private function get_next_occurrence(int $day, string $time): int
    {
        $tz  = wp_timezone();
        $now = new \DateTimeImmutable('now', $tz);

        [$h, $m] = array_map('intval', explode(':', $time . ':00'));

        $today_day  = (int) $now->format('N');
        $days_until = ($day - $today_day + 7) % 7;

        $candidate = $now->setTime($h, $m, 0)->modify("+{$days_until} days");

        if ($candidate <= $now) {
            $candidate = $candidate->modify('+7 days');
        }

        return $candidate->getTimestamp();
    }

    /**
     * Action Scheduler callback — builds and sends the summary, then reschedules.
     */
    public function send_summary(): void
    {
        $settings = get_option('dpemail_contact_form_settings', []);

        $recipients = self::resolve_recipients($settings);

        if (empty($recipients)) {
            $this->logger->error('Weekly summary: no valid recipient address configured');
            $this->schedule_next($settings);
            return;
        }

        // Query the previous 7 days
        $tz          = wp_timezone();
        $period_end   = new \DateTimeImmutable('now', $tz);
        $period_start = $period_end->modify('-7 days');

        $db      = new ContactSubmissions();
        $results = $db->get_submissions([
            'date_from' => $period_start->format('Y-m-d H:i:s'),
            'date_to'   => $period_end->format('Y-m-d H:i:s'),
            'limit'     => 1000,
            'orderby'   => 'created_at',
            'order'     => 'ASC',
        ]);

        $count      = \count($results);
        $site_name  = get_bloginfo('name');
        $start_fmt  = $period_start->format('d M Y');
        $end_fmt    = $period_end->format('d M Y');

        $global_settings = get_option('dpemail_wp_settings', []);
        $from_email = !empty($global_settings['default_from_email'])
            ? $global_settings['default_from_email']
            : get_option('admin_email');
        $from_name  = !empty($settings['from_name']) ? $settings['from_name'] : $site_name;

        $subject = \sprintf(
            '[%s] Weekly Contact Form Summary: %d submission%s (%s – %s)',
            $site_name,
            $count,
            $count === 1 ? '' : 's',
            $start_fmt,
            $end_fmt,
        );

        $body    = $this->build_email($results, $site_name, $start_fmt, $end_fmt, $count);
        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            \sprintf('From: %s <%s>', $from_name, $from_email),
        ];

        wp_mail($recipients, $subject, $body, $headers);

        $this->logger->info('Weekly contact summary sent', [
            'recipient'   => implode(', ', $recipients),
            'submissions' => $count,
            'period'      => $start_fmt . ' – ' . $end_fmt,
        ]);

        // Reschedule for next week
        $this->schedule_next($settings);
    }

    /**
     * Build the full HTML email body.
     *
     * @param object[] $rows  Submission objects from ContactSubmissions::get_submissions()
     */
    private function build_email(array $rows, string $site_name, string $period_start, string $period_end, int $count): string
    {
        $header  = EmailTemplate::transactional_header();
        $footer  = EmailTemplate::transactional_footer();
        $table   = $this->build_table($rows);
        $tz      = wp_timezone();
        $sent_at = (new \DateTimeImmutable('now', $tz))->format('d M Y, g:ia T');

        $dashboard_url = admin_url('admin.php?page=dpemail-contact-forms&tab=submissions');

        $count_label = $count === 1
            ? '1 submission'
            : \sprintf('%d submissions', $count);

        return <<<HTML
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Weekly Contact Form Summary</title>
</head>
<body style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;line-height:1.6;color:#333;margin:0;padding:0;background-color:#f4f4f4;">
<div style="max-width:700px;margin:40px auto;background-color:#ffffff;border-radius:8px;overflow:hidden;box-shadow:0 2px 4px rgba(0,0,0,0.1);">

{$header}

<div style="padding:32px 30px;">
    <h2 style="margin:0 0 4px;font-size:20px;color:#333;">Weekly Submission Summary</h2>
    <p style="margin:0 0 24px;font-size:14px;color:#666;">{$period_start} – {$period_end} &nbsp;&bull;&nbsp; {$count_label} &nbsp;&bull;&nbsp; Generated {$sent_at}</p>

    {$table}

    <p style="margin:24px 0 0;text-align:center;">
        <a href="{$dashboard_url}" style="display:inline-block;padding:10px 24px;background-color:#0073aa;color:#ffffff;text-decoration:none;border-radius:4px;font-size:14px;font-weight:600;">View All Submissions</a>
    </p>
</div>

{$footer}

</div>
</body>
</html>
HTML;
    }

    /**
     * Build the HTML submissions table, or a "no submissions" notice.
     *
     * @param object[] $rows
     */
    private function build_table(array $rows): string
    {
        if ($rows === []) {
            return '<p style="color:#666;font-style:italic;text-align:center;padding:20px 0;">No submissions were received during this period.</p>';
        }

        $tz   = wp_timezone();
        $head = '<table style="width:100%;border-collapse:collapse;font-size:13px;">
            <thead>
                <tr style="background-color:#f0f4f8;">
                    <th style="padding:10px 12px;text-align:left;border-bottom:2px solid #dee2e6;color:#495057;font-weight:600;white-space:nowrap;">Date</th>
                    <th style="padding:10px 12px;text-align:left;border-bottom:2px solid #dee2e6;color:#495057;font-weight:600;">Name</th>
                    <th style="padding:10px 12px;text-align:left;border-bottom:2px solid #dee2e6;color:#495057;font-weight:600;">Email</th>
                    <th style="padding:10px 12px;text-align:left;border-bottom:2px solid #dee2e6;color:#495057;font-weight:600;">Phone</th>
                    <th style="padding:10px 12px;text-align:left;border-bottom:2px solid #dee2e6;color:#495057;font-weight:600;">Message</th>
                </tr>
            </thead>
            <tbody>';

        $rows_html = '';
        foreach ($rows as $i => $row) {
            $bg = $i % 2 === 0 ? '#ffffff' : '#f8f9fa';

            $date = '';
            if (!empty($row->created_at)) {
                try {
                    $dt   = new \DateTimeImmutable($row->created_at, new \DateTimeZone('UTC'));
                    $dt   = $dt->setTimezone($tz);
                    $date = $dt->format('d M Y g:ia');
                } catch (\Exception $e) {
                    $date = esc_html($row->created_at);
                }
            }

            $name    = trim(esc_html(($row->first_name ?? '') . ' ' . ($row->last_name ?? '')));
            $email   = esc_html($row->email ?? '');
            $phone   = esc_html($row->phone ?? '—');
            $message = esc_html(mb_substr(wp_strip_all_tags($row->message ?? ''), 0, 100));
            if (mb_strlen(wp_strip_all_tags($row->message ?? '')) > 100) {
                $message .= '…';
            }

            $rows_html .= \sprintf(
                '<tr style="background-color:%s;">
                    <td style="padding:9px 12px;border-bottom:1px solid #dee2e6;vertical-align:top;white-space:nowrap;color:#333;">%s</td>
                    <td style="padding:9px 12px;border-bottom:1px solid #dee2e6;vertical-align:top;color:#333;">%s</td>
                    <td style="padding:9px 12px;border-bottom:1px solid #dee2e6;vertical-align:top;"><a href="mailto:%s" style="color:#0073aa;text-decoration:none;">%s</a></td>
                    <td style="padding:9px 12px;border-bottom:1px solid #dee2e6;vertical-align:top;white-space:nowrap;color:#333;">%s</td>
                    <td style="padding:9px 12px;border-bottom:1px solid #dee2e6;vertical-align:top;color:#555;">%s</td>
                </tr>',
                $bg, $date, $name, $email, $email, $phone, $message,
            );
        }

        return $head . $rows_html . '</tbody></table>';
    }
}
