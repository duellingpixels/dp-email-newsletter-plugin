<?php

use PHPUnit\Framework\TestCase;
use DpemailWP\Forms\LeadMagnetForm;

final class LeadMagnetMarketingStatusTest extends TestCase
{
    private function status($existing, bool $subscribed, bool $doubleOptIn): string
    {
        return LeadMagnetForm::resolve_marketing_status($existing, $subscribed, $doubleOptIn);
    }

    // --- New / lead rows ---------------------------------------------------

    public function testNewUntickedBecomesLead(): void
    {
        $this->assertSame('lead', $this->status(null, false, false));
        $this->assertSame('lead', $this->status(null, false, true));
    }

    public function testNewTickedNoDoubleOptInBecomesActive(): void
    {
        $this->assertSame('active', $this->status(null, true, false));
    }

    public function testNewTickedDoubleOptInBecomesPending(): void
    {
        $this->assertSame('pending', $this->status(null, true, true));
    }

    public function testExistingLeadUntickedStaysLead(): void
    {
        $lead = (object) ['id' => 1, 'status' => 'lead'];
        $this->assertSame('lead', $this->status($lead, false, false));
    }

    public function testExistingLeadTickedUpgrades(): void
    {
        $lead = (object) ['id' => 1, 'status' => 'lead'];
        $this->assertSame('active', $this->status($lead, true, false));
        $this->assertSame('pending', $this->status($lead, true, true));
    }

    // --- Never demote ------------------------------------------------------

    public function testActiveNeverDemoted(): void
    {
        $active = (object) ['id' => 2, 'status' => 'active'];
        $this->assertSame('active', $this->status($active, false, false));
        $this->assertSame('active', $this->status($active, false, true));
        $this->assertSame('active', $this->status($active, true, true));
    }

    public function testPendingUntickedStaysPending(): void
    {
        $pending = (object) ['id' => 3, 'status' => 'pending'];
        $this->assertSame('pending', $this->status($pending, false, false));
    }

    public function testPendingTickedNoDoubleOptInUpgradesToActive(): void
    {
        $pending = (object) ['id' => 3, 'status' => 'pending'];
        $this->assertSame('active', $this->status($pending, true, false));
    }

    // --- Suppressed statuses ----------------------------------------------

    public function testUnsubscribedUntickedNotResurrected(): void
    {
        $unsub = (object) ['id' => 4, 'status' => 'unsubscribed'];
        $this->assertSame('unsubscribed', $this->status($unsub, false, false));
    }

    public function testUnsubscribedTickedReSubscribes(): void
    {
        $unsub = (object) ['id' => 4, 'status' => 'unsubscribed'];
        $this->assertSame('active', $this->status($unsub, true, false));
        $this->assertSame('pending', $this->status($unsub, true, true));
    }

    public function testBouncedUntickedPreserved(): void
    {
        $bounced = (object) ['id' => 5, 'status' => 'bounced'];
        $this->assertSame('bounced', $this->status($bounced, false, false));
    }

    // --- Additional coverage -----------------------------------------------

    public function testActiveTickedNoDoubleOptInStaysActive(): void
    {
        $active = (object) ['id' => 2, 'status' => 'active'];
        $this->assertSame('active', $this->status($active, true, false));
    }

    public function testInactiveUntickedPreserved(): void
    {
        $inactive = (object) ['id' => 6, 'status' => 'inactive'];
        $this->assertSame('inactive', $this->status($inactive, false, false));
    }

    public function testUnknownStatusUntickedBecomesLead(): void
    {
        $weird = (object) ['id' => 7, 'status' => 'something_weird'];
        $this->assertSame('lead', $this->status($weird, false, false));
    }
}
