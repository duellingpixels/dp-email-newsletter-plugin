<?php

declare(strict_types=1);

use DpemailWP\Services\EmailServiceFactory;
use PHPUnit\Framework\TestCase;

if (!function_exists('get_option')) {
    function get_option($name, $default = [])
    {
        return [];
    }
}

final class EmailServiceFactoryTest extends TestCase
{
    public function testGetAvailableProvidersContainsMaileroo(): void
    {
        // Post-rename: the 'emailit' provider key was removed; only 'maileroo' remains.
        $providers = EmailServiceFactory::get_available_providers();
        $this->assertContains('maileroo', $providers);
        $this->assertNotContains('emailit', $providers);
    }
}
