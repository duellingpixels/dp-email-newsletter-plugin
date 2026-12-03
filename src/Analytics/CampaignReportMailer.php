<?php

declare(strict_types=1);

namespace DpemailWP\Analytics;

class CampaignReportMailer
{
    private const CRON_HOOK = 'dpemail_send_campaign_report';

    public function __construct()
    {
        add_action('dpemail_newsletter_completed', $this->schedule_report(...), 10, 2);
        add_action(self::CRON_HOOK, $this->send_report(...));
    }

    /**
     * Schedule a delayed report when a newsletter finishes sending.
     */
    public function schedule_report(int $newsletter_id, object $stats): void
    {
        $settings = get_option('dpemail_report_settings', []);
        if (empty($settings['campaign_report_enabled'])) {
            return;
        }
        $emails = trim($settings['campaign_report_emails'] ?? '');
        if ($emails === '') {
            return;
        }

        $delay_hours = (int) ($settings['campaign_report_delay_hours'] ?? 24);
        $send_at     = time() + ($delay_hours * HOUR_IN_SECONDS);

        // Avoid duplicate schedules for the same newsletter
        if (!wp_next_scheduled(self::CRON_HOOK, [$newsletter_id])) {
            wp_schedule_single_event($send_at, self::CRON_HOOK, [$newsletter_id]);
        }
    }

    /**
     * Build and send the campaign report email.
     */
    public function send_report(int $newsletter_id): void
    {
        $settings = get_option('dpemail_report_settings', []);
        $emails   = array_filter(array_map('trim', explode(',', $settings['campaign_report_emails'] ?? '')));

        if (empty($emails)) {
            return;
        }

        $newsletter = get_post($newsletter_id);
        if (!$newsletter) {
            return;
        }

        $tracker = new EngagementTracker();
        $perf    = $tracker->get_campaign_performance((string) $newsletter_id);
        $quality = $tracker->get_click_quality_breakdown(90);

        $rates   = $perf['rates'];
        $unique  = $perf['unique_metrics'];
        $sent    = $unique['sent'];

        $hq_clicks = $quality['high'] + $quality['medium'];
        $hq_ctr    = $sent > 0 ? round(($hq_clicks / $sent) * 100, 2) : 0;

        $title       = esc_html(get_the_title($newsletter_id));
        $completed   = get_post_meta($newsletter_id, '_dpemail_completed_at', true) ?: '';
        $sent_date   = $completed ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), strtotime($completed)) : '—';

        // Top engagers: recipients with high-confidence clicks
        $top_engagers = $this->get_top_engagers($newsletter_id);

        $subject = sprintf('[Campaign Report] %s', $title);
        $body    = $this->build_html($title, $sent_date, $sent, $rates, $unique, $hq_ctr, $hq_clicks, $quality, $top_engagers);

        wp_mail(
            implode(',', $emails),
            $subject,
            $body,
            ['Content-Type: text/html; charset=UTF-8'],
        );
    }

    /**
     * Get recipients whose click_confidence = 'high' for this newsletter.
     */
    private function get_top_engagers(int $newsletter_id): array
    {
        global $wpdb;
        $events_table = \DpemailWP\Database\TableResolver::get('events');
        $queue_table  = \DpemailWP\Database\TableResolver::get('queue');

        return $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT e.recipient
            FROM $events_table e
            INNER JOIN $queue_table q ON q.recipient_email = e.recipient AND q.newsletter_id = %d
            WHERE e.event_type = 'clicked'
              AND e.click_confidence = 'high'
              AND e.is_bot = 0
            ORDER BY e.recipient
            LIMIT 100",
            $newsletter_id,
        )) ?: [];
    }

    private function build_html(
        string $title,
        string $sent_date,
        int    $sent,
        array  $rates,
        array  $unique,
        float  $hq_ctr,
        int    $hq_clicks,
        array  $quality,
        array  $top_engagers,
    ): string {
        $site_name = get_bloginfo('name');

        $row = fn (string $label, string $value, string $sub = '') => sprintf(
            '<tr><td style="padding:10px 16px;border-bottom:1px solid #eee;color:#555;width:55%%;">%s</td>'
            . '<td style="padding:10px 16px;border-bottom:1px solid #eee;font-weight:600;color:#1a1a1a;">%s%s</td></tr>',
            esc_html($label),
            esc_html($value),
            $sub !== '' ? '<br><span style="font-weight:400;font-size:12px;color:#888;">' . esc_html($sub) . '</span>' : '',
        );

        $engager_list = '';
        if (!empty($top_engagers)) {
            $items = implode('', array_map(
                fn ($e) => '<li style="padding:2px 0;font-size:13px;color:#444;">' . esc_html($e) . '</li>',
                $top_engagers,
            ));
            $count        = \count($top_engagers);
            $engager_list = <<<HTML
                <h3 style="font-size:15px;color:#333;margin:28px 0 8px;">Highly Engaged Recipients ({$count})</h3>
                <p style="font-size:13px;color:#666;margin:0 0 10px;">These subscribers clicked multiple times — your most engaged audience.</p>
                <ul style="margin:0;padding-left:18px;">{$items}</ul>
            HTML;
        }

        $header    = \DpemailWP\Utils\EmailTemplate::transactional_header();
        $footer    = \DpemailWP\Utils\EmailTemplate::transactional_footer();
        $admin_url = esc_url(admin_url('admin.php?page=dpemail-campaign-reports'));

        return <<<HTML
            <!DOCTYPE html>
            <html>
            <head><meta charset="UTF-8"></head>
            <body style="margin:0;padding:0;font-family:Arial,sans-serif;background:#f5f5f5;">
              <div style="max-width:600px;margin:32px auto;background:#fff;border-radius:6px;overflow:hidden;box-shadow:0 1px 6px rgba(0,0,0,.1);">

                {$header}

                <div style="padding:24px 32px 8px;">
                  <p style="margin:0 0 4px;font-size:13px;color:#888;">{$title} &nbsp;·&nbsp; Sent: {$sent_date} &nbsp;·&nbsp; {$sent} recipients</p>

                  <h3 style="font-size:15px;color:#333;margin:20px 0 8px;">Performance Summary</h3>
                  <table style="width:100%;border-collapse:collapse;border:1px solid #eee;border-radius:4px;overflow:hidden;">
                    {$row('Unique Open Rate',    $rates['open_rate'] . '%',        $unique['opened'] . ' unique openers')}
                    {$row('Unique Click Rate',   $rates['click_rate'] . '%',       $unique['clicked'] . ' unique clickers')}
                    {$row('Bounce Rate',         $rates['bounce_rate'] . '%',      $unique['bounced'] . ' bounced')}
                    {$row('Unsubscribe Rate',    $rates['unsubscribe_rate'] . '%', $unique['unsubscribed'] . ' unsubscribed')}
                    {$row('High-Confidence CTR', $hq_ctr . '%',                   $hq_clicks . ' high + medium confidence clicks')}
                  </table>

                  <h3 style="font-size:15px;color:#333;margin:28px 0 8px;">Click Quality Breakdown</h3>
                  <table style="width:100%;border-collapse:collapse;border:1px solid #eee;border-radius:4px;overflow:hidden;">
                    {$row('High confidence',   (string)$quality['high'],   'Clicked multiple times — strongest signal')}
                    {$row('Medium confidence', (string)$quality['medium'], 'Single click, clean IP')}
                    {$row('Low confidence',    (string)$quality['low'],    'Single click, shared or borderline IP')}
                  </table>

                  {$engager_list}
                </div>

                <div style="padding:16px 32px 24px;font-size:12px;color:#aaa;">
                  Generated by {$site_name} · <a href="{$admin_url}" style="color:#0073aa;">View full report</a>
                </div>

                {$footer}

              </div>
            </body>
            </html>
        HTML;
    }
}
