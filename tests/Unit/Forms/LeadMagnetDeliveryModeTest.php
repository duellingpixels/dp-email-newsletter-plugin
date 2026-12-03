<?php

use PHPUnit\Framework\TestCase;
use DpemailWP\Forms\LeadMagnetForm;

final class LeadMagnetDeliveryModeTest extends TestCase
{
    private function mode($existing, bool $doubleOptIn): array
    {
        // resolve_delivery is static + pure: no WP calls, safe to invoke directly.
        return LeadMagnetForm::resolve_delivery($existing, $doubleOptIn);
    }

    public function testActiveSubscriberAlwaysImmediateEvenWithDoubleOptIn(): void
    {
        $active = (object) ['id' => 1, 'status' => 'active'];
        $this->assertSame(['mode' => 'immediate', 'status' => 'active'], $this->mode($active, true));
        $this->assertSame(['mode' => 'immediate', 'status' => 'active'], $this->mode($active, false));
    }

    public function testNewEmailWithDoubleOptInIsGatedPending(): void
    {
        $this->assertSame(['mode' => 'gated', 'status' => 'pending'], $this->mode(null, true));
    }

    public function testNewEmailWithoutDoubleOptInIsImmediateActive(): void
    {
        $this->assertSame(['mode' => 'immediate', 'status' => 'active'], $this->mode(null, false));
    }

    public function testPendingSubscriberHonoursDoubleOptIn(): void
    {
        $pending = (object) ['id' => 2, 'status' => 'pending'];
        $this->assertSame(['mode' => 'gated', 'status' => 'pending'], $this->mode($pending, true));
        $this->assertSame(['mode' => 'immediate', 'status' => 'active'], $this->mode($pending, false));
    }
}
