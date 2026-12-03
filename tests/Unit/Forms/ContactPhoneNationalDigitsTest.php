<?php

use PHPUnit\Framework\TestCase;
use DpemailWP\Forms\ContactForm;

/**
 * A phone number typed the way it is dialled at home, with the leading 0, must be
 * accepted and stored without that 0. The form's own hint shows "0412 345 678".
 */
final class ContactPhoneNationalDigitsTest extends TestCase
{
    private const AU = '/^[2-9]\d{8}$/';
    private const IT = '/^\d\d{8,10}$/';

    public function testAustralianMobileWithLeadingZeroLosesTheZero(): void
    {
        $this->assertSame('412345678', ContactForm::national_phone_digits('0412345678', self::AU));
    }

    public function testAustralianMobileWithoutLeadingZeroIsUnchanged(): void
    {
        $this->assertSame('412345678', ContactForm::national_phone_digits('412345678', self::AU));
    }

    public function testAustralianLandlineWithAreaCodeZero(): void
    {
        $this->assertSame('398765432', ContactForm::national_phone_digits('0398765432', self::AU));
    }

    public function testResultMatchesThePattern(): void
    {
        $this->assertSame(1, preg_match(self::AU, ContactForm::national_phone_digits('0412345678', self::AU)));
    }

    public function testTooShortNumberIsLeftAloneAndStillFails(): void
    {
        $digits = ContactForm::national_phone_digits('04123', self::AU);
        $this->assertSame('04123', $digits);
        $this->assertSame(0, preg_match(self::AU, $digits));
    }

    public function testOnlyOneLeadingZeroIsRemoved(): void
    {
        $digits = ContactForm::national_phone_digits('00412345678', self::AU);
        $this->assertSame(0, preg_match(self::AU, $digits));
    }

    public function testItalianNumberKeepsItsLeadingZero(): void
    {
        // Italian numbers keep the 0 after the dial code (+39 06 ...), and the pattern allows it.
        $this->assertSame('0612345678', ContactForm::national_phone_digits('0612345678', self::IT));
    }
}
