<?php

declare(strict_types=1);

namespace DpemailWP\Utils;

/**
 * Colour parsing and derivation for email-safe token resolution.
 *
 * Every entry point returns null rather than guessing when the input cannot be
 * resolved to an opaque RGB triple. Callers treat null as "unresolvable" and fall
 * through to the next precedence level, which is why non-opaque colours are rejected
 * outright: contrast and lightness are both undefined without knowing the backdrop,
 * and compositing against an assumed one is wrong wherever the assumption fails.
 */
final class ColorUtil
{
    /** The 16 CSS basic colours plus the `grey` spelling of `gray`. Anything else is unresolvable by design. */
    private const NAMED = [
        'black' => '#000000', 'silver' => '#c0c0c0', 'gray' => '#808080',
        'grey' => '#808080', 'white' => '#ffffff', 'maroon' => '#800000',
        'red' => '#ff0000', 'purple' => '#800080', 'fuchsia' => '#ff00ff',
        'green' => '#008000', 'lime' => '#00ff00', 'olive' => '#808000',
        'yellow' => '#ffff00', 'navy' => '#000080', 'blue' => '#0000ff',
        'teal' => '#008080', 'aqua' => '#00ffff',
    ];

    /** @return array{r:int,g:int,b:int}|null */
    public static function toRgb(string $color): ?array
    {
        $c = strtolower(trim($color));
        if ($c === '') {
            return null;
        }

        $c = self::NAMED[$c] ?? $c;

        if (preg_match('/^#([0-9a-f]{3})$/', $c, $m) === 1) {
            [$r, $g, $b] = str_split($m[1]);
            return [
                'r' => (int) hexdec($r . $r),
                'g' => (int) hexdec($g . $g),
                'b' => (int) hexdec($b . $b),
            ];
        }

        if (preg_match('/^#([0-9a-f]{6})$/', $c, $m) === 1) {
            return [
                'r' => (int) hexdec(substr($m[1], 0, 2)),
                'g' => (int) hexdec(substr($m[1], 2, 2)),
                'b' => (int) hexdec(substr($m[1], 4, 2)),
            ];
        }

        if (preg_match('/^rgba?\(([^)]*)\)$/', $c, $m) === 1) {
            $p = self::tokens($m[1]);
            if ($p === null) {
                return null;
            }

            return [
                'r' => self::channel($p[0]),
                'g' => self::channel($p[1]),
                'b' => self::channel($p[2]),
            ];
        }

        if (preg_match('/^hsla?\(([^)]*)\)$/', $c, $m) === 1) {
            $p = self::tokens($m[1]);
            if ($p === null) {
                return null;
            }

            // In hsl() saturation and lightness are already percentages on a 0-100
            // scale, which is what hslToRgb expects; hue is degrees.
            return self::hslToRgb(
                (float) $p[0],
                (float) rtrim($p[1], '%'),
                (float) rtrim($p[2], '%')
            );
        }

        // #rrggbbaa, gradients, currentColor, transparent, surviving var().
        return null;
    }

    public static function contrastRatio(string $a, string $b): ?float
    {
        $ra = self::toRgb($a);
        $rb = self::toRgb($b);
        if ($ra === null || $rb === null) {
            return null;
        }

        $la = self::luminance($ra);
        $lb = self::luminance($rb);
        $hi = max($la, $lb);
        $lo = min($la, $lb);

        return ($hi + 0.05) / ($lo + 0.05);
    }

    /**
     * The page surround behind the email container. Always derived rather than read:
     * if it equalled the content background the container would disappear.
     */
    public static function deriveSurround(string $background): ?string
    {
        $rgb = self::toRgb($background);
        if ($rgb === null) {
            return null;
        }

        [$h, $s, $l] = self::rgbToHsl($rgb);
        $l = $l >= 50.0 ? max(0.0, $l - 6.0) : min(100.0, $l + 6.0);

        return self::toHex(self::hslToRgb($h, $s, $l));
    }

    public static function readableTextOn(string $background): string
    {
        $white = self::contrastRatio('#ffffff', $background) ?? 0.0;
        $black = self::contrastRatio('#000000', $background) ?? 0.0;

        return $white >= $black ? '#ffffff' : '#000000';
    }

    /**
     * Split an rgb()/hsl() argument list into raw tokens, rejecting any non-opaque
     * alpha. Tokens stay strings because the `%` suffix changes their meaning and
     * both alpha and rgb channels need to see it.
     *
     * @return array<int,string>|null
     */
    private static function tokens(string $inner): ?array
    {
        $raw = preg_split('#[\s,/]+#', trim($inner), -1, PREG_SPLIT_NO_EMPTY);
        if ($raw === false || \count($raw) < 3) {
            return null;
        }

        if (\count($raw) >= 4 && self::alpha($raw[3]) < 1.0) {
            return null;
        }

        return $raw;
    }

    /**
     * Alpha normalised to 0-1. Both `0.5` and `50%` are valid CSS and mean the same
     * thing; comparing the raw number against 1.0 would read `50%` as fully opaque.
     */
    private static function alpha(string $token): float
    {
        return str_ends_with($token, '%')
            ? ((float) rtrim($token, '%')) / 100.0
            : (float) $token;
    }

    /** An rgb() channel. `50%` means 50 per cent of 255, not the literal value 50. */
    private static function channel(string $token): int
    {
        $value = str_ends_with($token, '%')
            ? ((float) rtrim($token, '%')) * 255.0 / 100.0
            : (float) $token;

        return self::clampByte($value);
    }

    private static function clampByte(float $v): int
    {
        return (int) round(max(0.0, min(255.0, $v)));
    }

    /** @param array{r:int,g:int,b:int} $rgb */
    private static function luminance(array $rgb): float
    {
        $channel = static function (int $v): float {
            $s = $v / 255;
            return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel($rgb['r'])
            + 0.7152 * $channel($rgb['g'])
            + 0.0722 * $channel($rgb['b']);
    }

    /**
     * @param  array{r:int,g:int,b:int} $rgb
     * @return array{0:float,1:float,2:float} hue 0-360, saturation and lightness 0-100
     */
    private static function rgbToHsl(array $rgb): array
    {
        // 255.0, not 255: PHP's `/` returns int when both operands are int and the
        // result is exact, so 255/255 is int(1). For any greyscale colour that makes
        // $d an int(0), `$d === 0.0` false, and the next line divides by zero.
        $r = $rgb['r'] / 255.0;
        $g = $rgb['g'] / 255.0;
        $b = $rgb['b'] / 255.0;

        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l = ($max + $min) / 2;
        $d = $max - $min;

        if ($d === 0.0) {
            return [0.0, 0.0, $l * 100];
        }

        $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);

        $h = match (true) {
            $max === $r => (($g - $b) / $d) + ($g < $b ? 6 : 0),
            $max === $g => (($b - $r) / $d) + 2,
            default => (($r - $g) / $d) + 4,
        };

        return [$h * 60, $s * 100, $l * 100];
    }

    /** @return array{r:int,g:int,b:int} */
    private static function hslToRgb(float $h, float $s, float $l): array
    {
        $h = fmod(fmod($h, 360) + 360, 360) / 360;
        $s = max(0.0, min(100.0, $s)) / 100;
        $l = max(0.0, min(100.0, $l)) / 100;

        if ($s === 0.0) {
            $v = self::clampByte($l * 255);
            return ['r' => $v, 'g' => $v, 'b' => $v];
        }

        $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - ($l * $s);
        $p = (2 * $l) - $q;

        return [
            'r' => self::clampByte(self::hueToChannel($p, $q, $h + 1 / 3) * 255),
            'g' => self::clampByte(self::hueToChannel($p, $q, $h) * 255),
            'b' => self::clampByte(self::hueToChannel($p, $q, $h - 1 / 3) * 255),
        ];
    }

    private static function hueToChannel(float $p, float $q, float $t): float
    {
        $t = fmod(fmod($t, 1) + 1, 1);

        if ($t < 1 / 6) {
            return $p + (($q - $p) * 6 * $t);
        }
        if ($t < 1 / 2) {
            return $q;
        }
        if ($t < 2 / 3) {
            return $p + (($q - $p) * ((2 / 3) - $t) * 6);
        }

        return $p;
    }

    /** @param array{r:int,g:int,b:int} $rgb */
    private static function toHex(array $rgb): string
    {
        return \sprintf('#%02x%02x%02x', $rgb['r'], $rgb['g'], $rgb['b']);
    }
}
