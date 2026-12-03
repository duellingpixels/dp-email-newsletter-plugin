<?php

/**
 * Integration tests for the Lead Magnet form (requires WP test suite: set WP_TESTS_DIR).
 */
class LeadMagnetAjaxTest extends WP_UnitTestCase
{
    public function testSubmissionWithoutNonceFails(): void
    {
        $_POST = ['action' => 'dpemail_lead_magnet_form', 'email' => 'a@example.net'];

        ob_start();
        try {
            do_action('wp_ajax_nopriv_dpemail_lead_magnet_form');
        } catch (Throwable $t) {
            // wp_send_json_error throws wp_die in the test harness; ignore
        }
        $output = ob_get_clean();

        $this->assertStringContainsString('Security check', $output);
    }

    public function testActiveSubscriberSubmissionDoesNotDemoteToPending(): void
    {
        $result = \DpemailWP\Forms\LeadMagnetForm::resolve_delivery(
            (object) ['id' => 1, 'status' => 'active'],
            true, // double opt-in ON
        );
        $this->assertSame('immediate', $result['mode']);
        $this->assertSame('active', $result['status']);
    }
}
