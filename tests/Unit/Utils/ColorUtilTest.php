<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Utils;

use DpemailWP\Utils\ColorUtil;
use PHPUnit\Framework\TestCase;

final class ColorUtilTest extends TestCase
{
    public function test_parses_six_digit_hex(): void
    {
        self::assertSame(['r' => 200, 'g' => 16, 'b' => 46], ColorUtil::toRgb('#c8102e'));
    }

    public function test_parses_three_digit_hex(): void
    {
        self::assertSame(['r' => 255, 'g' => 255, 'b' => 255], ColorUtil::toRgb('#fff'));
    }

    public function test_parses_named_colour(): void
    {
        self::assertSame(['r' => 0, 'g' => 0, 'b' => 0], ColorUtil::toRgb('black'));
    }

    public function test_parses_rgb_function(): void
    {
        self::assertSame(['r' => 12, 'g' => 34, 'b' => 56], ColorUtil::toRgb('rgb(12, 34, 56)'));
    }

    public function test_parses_hsl_function(): void
    {
        self::assertSame(['r' => 255, 'g' => 0, 'b' => 0], ColorUtil::toRgb('hsl(0, 100%, 50%)'));
    }

    /** @dataProvider nonOpaqueAndUnparseable */
    public function test_rejects_unresolvable_colours(string $input): void
    {
        self::assertNull(ColorUtil::toRgb($input));
    }

    /** @return array<string,array{0:string}> */
    public static function nonOpaqueAndUnparseable(): array
    {
        return [
            'eight digit hex' => ['#c8102e80'],
            'rgba with alpha' => ['rgba(1, 2, 3, 0.5)'],
            'hsla with alpha' => ['hsla(0, 100%, 50%, 0.2)'],
            'gradient' => ['linear-gradient(#fff, #000)'],
            'currentColor' => ['currentColor'],
            'transparent' => ['transparent'],
            'unresolved var' => ['var(--wp--preset--color--primary)'],
            'empty' => [''],
        ];
    }

    public function test_contrast_ratio_of_black_on_white_is_21(): void
    {
        self::assertEqualsWithDelta(21.0, ColorUtil::contrastRatio('#000000', '#ffffff'), 0.01);
    }

    public function test_contrast_ratio_is_symmetric(): void
    {
        self::assertSame(
            ColorUtil::contrastRatio('#333333', '#ffffff'),
            ColorUtil::contrastRatio('#ffffff', '#333333')
        );
    }

    public function test_contrast_ratio_is_null_when_either_side_unresolvable(): void
    {
        self::assertNull(ColorUtil::contrastRatio('#ffffff', 'transparent'));
    }

    public function test_derive_surround_darkens_a_light_background(): void
    {
        $surround = ColorUtil::deriveSurround('#ffffff');
        self::assertNotNull($surround);
        self::assertNotSame('#ffffff', $surround);
        self::assertLessThan(
            ColorUtil::contrastRatio('#000000', '#ffffff'),
            ColorUtil::contrastRatio('#000000', $surround)
        );
    }

    public function test_derive_surround_lightens_a_dark_background(): void
    {
        $surround = ColorUtil::deriveSurround('#111111');
        self::assertNotNull($surround);
        self::assertGreaterThan(
            ColorUtil::contrastRatio('#000000', '#111111'),
            ColorUtil::contrastRatio('#000000', $surround)
        );
    }

    public function test_derive_surround_returns_null_for_unresolvable_input(): void
    {
        self::assertNull(ColorUtil::deriveSurround('transparent'));
    }

    public function test_readable_text_picks_white_on_dark(): void
    {
        self::assertSame('#ffffff', ColorUtil::readableTextOn('#111111'));
    }

    public function test_readable_text_picks_black_on_light(): void
    {
        self::assertSame('#000000', ColorUtil::readableTextOn('#f4f4f4'));
    }

    /** @dataProvider percentageAlpha */
    public function test_percentage_alpha_is_rejected_as_non_opaque(string $input): void
    {
        self::assertNull(ColorUtil::toRgb($input));
    }

    /** @return array<string,array{0:string}> */
    public static function percentageAlpha(): array
    {
        return [
            'legacy rgba' => ['rgba(1, 2, 3, 50%)'],
            'modern slash syntax' => ['rgb(0 0 0 / 50%)'],
            'hsla' => ['hsla(0, 100%, 50%, 50%)'],
        ];
    }

    public function test_fully_opaque_percentage_alpha_is_accepted(): void
    {
        self::assertSame(['r' => 1, 'g' => 2, 'b' => 3], ColorUtil::toRgb('rgba(1, 2, 3, 100%)'));
    }

    public function test_percentage_rgb_channels_scale_against_255(): void
    {
        // 50% of 255 is ~128 (mid-grey), not the literal value 50 (near-black).
        self::assertSame(['r' => 128, 'g' => 128, 'b' => 128], ColorUtil::toRgb('rgb(50%, 50%, 50%)'));
    }

    public function test_readable_text_on_an_unresolvable_background_still_returns_a_colour(): void
    {
        // The interface cannot return null, so it must pick something rather than error.
        self::assertContains(ColorUtil::readableTextOn('transparent'), ['#000000', '#ffffff']);
    }
}
