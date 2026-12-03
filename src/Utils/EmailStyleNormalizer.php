<?php

declare(strict_types=1);

namespace DpemailWP\Utils;

/**
 * Normalises Gutenberg/theme.json styling output into markup email clients can render.
 *
 * The block editor expresses most of its side-panel settings in two forms that are
 * meaningless inside an email:
 *
 *  1. CSS custom properties — `margin-top: var(--wp--preset--spacing--70)`. These are
 *     genuine inline styles, so they survive the DOM pipeline intact, but no major email
 *     client supports custom properties and the theme.json declarations that define them
 *     never ship with the email. They resolve to nothing.
 *  2. Utility classes — `has-primary-color`, `aligncenter`, `wp-block-separator`. Their
 *     rules live in core's block-library stylesheet, which is likewise absent.
 *
 * On top of that, `core/spacer` and `core/separator` emit an empty `<div>` and an `<hr>`,
 * neither of which renders reliably (Outlook collapses zero-content divs and styles `<hr>`
 * unpredictably regardless of CSS).
 *
 * Everything here is deliberately regex-based rather than DOMDocument-based: a DOM
 * round-trip URL-encodes the braces in `{{UNSUBSCRIBE_URL}}` hrefs, which breaks token
 * replacement downstream (see the same workaround in PostType::inline_gutenberg_styles()).
 */
class EmailStyleNormalizer
{
    /** Root font size assumed for rem → px. Email documents never set their own. */
    private const ROOT_FONT_SIZE = 16.0;

    /** Fallback email column width when the setting is missing. */
    private const DEFAULT_EMAIL_WIDTH = 600;

    /** Core's default spacer height when the block carries no explicit height. */
    private const DEFAULT_SPACER_HEIGHT = '100px';

    /** Core renders the default (non-wide) separator as a short centred rule. */
    private const DEFAULT_SEPARATOR_WIDTH = '100';

    private const DEFAULT_SEPARATOR_COLOUR = '#cccccc';

    /**
     * Append a CSS declaration to an inline style string, guaranteeing a separator.
     *
     * Style fragments are built in several places by `implode('; ', ...)`, which leaves
     * the last declaration unterminated. Appending a further declaration with a bare
     * `.=` then collides the two — `margin-bottom: 10px` + `text-align: center` becomes
     * the invalid `margin-bottom: 10px text-align: center`, corrupting both. Routing
     * every append through here inserts exactly one `; ` and never doubles it.
     */
    public static function appendDeclaration(string $style, string $declaration): string
    {
        $style = rtrim($style, "; \t\n\r");
        $declaration = trim($declaration);

        if ($declaration === '') {
            return $style;
        }

        return $style === '' ? $declaration : $style . '; ' . $declaration;
    }

    /**
     * Replace `var(--wp--preset--*)` references with the literal values from theme.json.
     *
     * Also handles the serialised `var:preset|spacing|50` form that block attributes use.
     * An unresolvable preset is replaced by its declared fallback, or dropped entirely —
     * a surviving `var()` renders as nothing in email, so leaving it in place is strictly
     * worse than removing the declaration.
     */
    public static function resolvePresetVars(string $html): string
    {
        if ($html === '') {
            return $html;
        }

        $presets = self::get_preset_map();

        // Serialised attribute form: var:preset|spacing|50
        $html = preg_replace_callback(
            '/var:preset\|([a-z-]+)\|([A-Za-z0-9_-]+)/',
            static function (array $m) use ($presets): string {
                $key = self::preset_key($m[1], $m[2]);
                return $presets[$key] ?? '';
            },
            $html
        ) ?? $html;

        // Rendered CSS form: var(--wp--preset--spacing--50[, fallback])
        $html = preg_replace_callback(
            '/var\(\s*--wp--preset--([a-z-]+?)--([A-Za-z0-9_-]+)\s*(?:,\s*([^()]*?)\s*)?\)/',
            static function (array $m) use ($presets): string {
                $key = self::preset_key($m[1], $m[2]);
                if (isset($presets[$key])) {
                    return $presets[$key];
                }
                // Declared fallback, if any; otherwise drop it.
                return isset($m[3]) ? trim($m[3]) : '';
            },
            $html
        ) ?? $html;

        return self::tidy_empty_declarations($html);
    }

    /**
     * Rewrite units inside style attributes into something Outlook can render.
     *
     * Outlook's Word rendering engine ignores `clamp()` outright — the whole declaration
     * is dropped, so the element falls back to an inherited default rather than to the
     * clamp's max. It also handles `rem` poorly. Both are reduced to plain px here.
     *
     * `em` is deliberately left alone: it resolves against the element's own computed
     * font-size, so there is no single correct multiplier and a blanket conversion would
     * silently corrupt spacing.
     *
     * Only the contents of style attributes are touched — body copy that happens to
     * mention "3.38rem" must survive verbatim.
     */
    public static function normaliseUnits(string $html): string
    {
        if ($html === '') {
            return $html;
        }

        return preg_replace_callback(
            '/\bstyle="([^"]*)"/i',
            static fn (array $m): string => 'style="' . self::normalise_css_text($m[1]) . '"',
            $html
        ) ?? $html;
    }

    /**
     * Same normalisation for a stylesheet, where every character is already CSS.
     */
    public static function normaliseCssUnits(string $css): string
    {
        return $css === '' ? $css : self::normalise_css_text($css);
    }

    private static function normalise_css_text(string $css): string
    {
        $css = self::resolve_clamps($css);
        return self::convert_rem($css);
    }

    /**
     * Replace each clamp() with a single evaluated px value.
     *
     * The preferred term is evaluated with `1vw` bound to the configured email column
     * width — the width the message is actually read at, which beats guessing an
     * endpoint. If the preferred term can't be evaluated we fall back to the clamp's
     * min (too small degrades better than too large in a fixed-width column); if even
     * min is unparseable the clamp is left untouched rather than mangled.
     */
    private static function resolve_clamps(string $css): string
    {
        $offset = 0;

        while (($pos = stripos($css, 'clamp(', $offset)) !== false) {
            $open = $pos + 5; // index of '('
            $close = self::matching_paren($css, $open);
            if ($close === null) {
                break;
            }

            $inner = substr($css, $open + 1, $close - $open - 1);
            $args = self::split_top_level($inner);

            $replacement = null;
            if (\count($args) === 3) {
                $min = self::evaluate($args[0]);
                $preferred = self::evaluate($args[1]);
                $max = self::evaluate($args[2]);

                if ($preferred !== null && $min !== null && $max !== null) {
                    $replacement = max($min, min($preferred, $max));
                } elseif ($min !== null) {
                    // Preferred term unparseable — min is the safe direction.
                    $replacement = $min;
                }
            }

            if ($replacement === null) {
                $offset = $close + 1;
                continue;
            }

            $px = self::format_px($replacement);
            $css = substr($css, 0, $pos) . $px . substr($css, $close + 1);
            $offset = $pos + \strlen($px);
        }

        return $css;
    }

    /** Convert any remaining bare rem lengths to px. */
    private static function convert_rem(string $css): string
    {
        return preg_replace_callback(
            '/(-?\d*\.?\d+)rem\b/i',
            static fn (array $m): string => self::format_px((float) $m[1] * self::ROOT_FONT_SIZE),
            $css
        ) ?? $css;
    }

    /** Index of the ')' matching the '(' at $open, or null if unbalanced. */
    private static function matching_paren(string $s, int $open): ?int
    {
        $depth = 0;
        $len = \strlen($s);
        for ($i = $open; $i < $len; $i++) {
            if ($s[$i] === '(') {
                $depth++;
            } elseif ($s[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return null;
    }

    /**
     * Split on commas that sit outside any parentheses.
     *
     * @return array<int,string>
     */
    private static function split_top_level(string $s): array
    {
        $parts = [];
        $depth = 0;
        $buf = '';
        $len = \strlen($s);

        for ($i = 0; $i < $len; $i++) {
            $ch = $s[$i];
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            }

            if ($ch === ',' && $depth === 0) {
                $parts[] = trim($buf);
                $buf = '';
                continue;
            }
            $buf .= $ch;
        }
        $parts[] = trim($buf);

        return $parts;
    }

    /**
     * Evaluate a length expression to px, or null if it isn't safely evaluable.
     *
     * Handles the arithmetic WordPress's fluid typography emits — numbers in px/rem/vw
     * combined with + - * / and parentheses. Anything containing another function call
     * or an unsupported unit is rejected rather than guessed at.
     */
    private static function evaluate(string $expr): ?float
    {
        $expr = trim($expr);
        if ($expr === '') {
            return null;
        }

        // Strip a wrapping calc(), which WP sometimes emits.
        if (preg_match('/^calc\((.*)\)$/is', $expr, $m) === 1) {
            $expr = $m[1];
        }

        // Reject anything with a remaining function call — we won't guess at it.
        if (preg_match('/[a-z-]+\s*\(/i', $expr) === 1) {
            return null;
        }

        $vw = self::email_width() / 100.0;

        // Convert every length token to a bare px number.
        $converted = preg_replace_callback(
            '/(-?\d*\.?\d+)(px|rem|vw|em|%)?/i',
            static function (array $m) use ($vw): string {
                $n = (float) $m[1];
                $unit = strtolower($m[2] ?? '');
                return match ($unit) {
                    'px', '' => (string) $n,
                    'rem' => (string) ($n * self::ROOT_FONT_SIZE),
                    'vw' => (string) ($n * $vw),
                    default => "\0", // em/% are not resolvable here — poison the expression
                };
            },
            $expr
        );

        if ($converted === null || str_contains($converted, "\0")) {
            return null;
        }

        // Only digits, operators, parens, dots and whitespace may remain.
        if (preg_match('/^[0-9+\-*\/(). \t]+$/', $converted) !== 1) {
            return null;
        }

        return self::evaluate_arithmetic($converted);
    }

    /**
     * Recursive-descent evaluation of a sanitised arithmetic string.
     *
     * Grammar: expression := term (('+'|'-') term)* ; term := unary (('*'|'/') unary)* ;
     * unary := '-'? primary ; primary := NUMBER | '(' expression ')'
     */
    private static function evaluate_arithmetic(string $expr): ?float
    {
        if (preg_match_all('/\d*\.?\d+|[+\-*\/()]/', $expr, $m) === false) {
            return null;
        }

        $tokens = $m[0];
        $pos = 0;

        $result = self::parse_expression($tokens, $pos);

        // Trailing tokens mean we failed to consume the whole expression.
        if ($result === null || $pos !== \count($tokens)) {
            return null;
        }

        return $result;
    }

    /**
     * @param array<int,string> $tokens
     */
    private static function parse_expression(array $tokens, int &$pos): ?float
    {
        $left = self::parse_term($tokens, $pos);
        if ($left === null) {
            return null;
        }

        while (isset($tokens[$pos]) && ($tokens[$pos] === '+' || $tokens[$pos] === '-')) {
            $op = $tokens[$pos];
            $pos++;
            $right = self::parse_term($tokens, $pos);
            if ($right === null) {
                return null;
            }
            $left = $op === '+' ? $left + $right : $left - $right;
        }

        return $left;
    }

    /**
     * @param array<int,string> $tokens
     */
    private static function parse_term(array $tokens, int &$pos): ?float
    {
        $left = self::parse_unary($tokens, $pos);
        if ($left === null) {
            return null;
        }

        while (isset($tokens[$pos]) && ($tokens[$pos] === '*' || $tokens[$pos] === '/')) {
            $op = $tokens[$pos];
            $pos++;
            $right = self::parse_unary($tokens, $pos);
            if ($right === null) {
                return null;
            }
            if ($op === '*') {
                $left *= $right;
            } else {
                if ($right === 0.0) {
                    return null;
                }
                $left /= $right;
            }
        }

        return $left;
    }

    /**
     * @param array<int,string> $tokens
     */
    private static function parse_unary(array $tokens, int &$pos): ?float
    {
        if (($tokens[$pos] ?? null) === '-') {
            $pos++;
            $val = self::parse_unary($tokens, $pos);
            return $val === null ? null : -$val;
        }

        if (($tokens[$pos] ?? null) === '+') {
            $pos++;
            return self::parse_unary($tokens, $pos);
        }

        return self::parse_primary($tokens, $pos);
    }

    /**
     * @param array<int,string> $tokens
     */
    private static function parse_primary(array $tokens, int &$pos): ?float
    {
        $tok = $tokens[$pos] ?? null;
        if ($tok === null) {
            return null;
        }

        if ($tok === '(') {
            $pos++;
            $val = self::parse_expression($tokens, $pos);
            if ($val === null || ($tokens[$pos] ?? null) !== ')') {
                return null;
            }
            $pos++;
            return $val;
        }

        if (is_numeric($tok)) {
            $pos++;
            return (float) $tok;
        }

        return null;
    }

    private static function format_px(float $value): string
    {
        return ((string) (int) round($value)) . 'px';
    }

    private static function email_width(): int
    {
        if (!\function_exists('get_option')) {
            return self::DEFAULT_EMAIL_WIDTH;
        }

        $settings = get_option('dpemail_wp_settings', []);
        if (\is_array($settings) && !empty($settings['default_email_width'])) {
            $width = (int) $settings['default_email_width'];
            if ($width > 0) {
                return $width;
            }
        }

        return self::DEFAULT_EMAIL_WIDTH;
    }

    /**
     * Build a stylesheet covering the class-based output core emits, so the CSS inliner
     * has something to resolve those classes against.
     */
    public static function buildPresetStylesheet(): string
    {
        $rules = [];

        foreach (self::flatten_presets(self::global_settings('color', 'palette')) as $preset) {
            $slug = $preset['slug'] ?? null;
            $value = $preset['color'] ?? null;
            if (!$slug || !$value) {
                continue;
            }
            $rules[] = '.has-' . $slug . '-color{color:' . $value . '}';
            $rules[] = '.has-' . $slug . '-background-color{background-color:' . $value . '}';
        }

        foreach (self::flatten_presets(self::global_settings('typography', 'fontSizes')) as $preset) {
            $slug = $preset['slug'] ?? null;
            $value = $preset['size'] ?? null;
            if (!$slug || !$value) {
                continue;
            }
            $rules[] = '.has-' . $slug . '-font-size{font-size:' . $value . '}';
        }

        // Alignment and image sizing classes, which core also expresses as CSS only.
        $rules[] = '.aligncenter{display:block;margin-left:auto;margin-right:auto;text-align:center}';
        $rules[] = '.alignleft{text-align:left}';
        $rules[] = '.alignright{text-align:right}';
        $rules[] = '.has-text-align-center{text-align:center}';
        $rules[] = '.has-text-align-left{text-align:left}';
        $rules[] = '.has-text-align-right{text-align:right}';
        $rules[] = '.wp-block-image img{max-width:100%;height:auto}';

        // Preset values come straight from theme.json, so they carry the same rem/clamp
        // units as inline styles do and need the same treatment.
        return self::normaliseCssUnits(implode("\n", $rules));
    }

    /**
     * Replace `core/spacer` and `core/separator` markup with table-based equivalents.
     *
     * Run this *after* resolvePresetVars() so a preset-driven spacer height has already
     * been reduced to a literal value.
     */
    public static function convertSpacersAndSeparators(string $html): string
    {
        if ($html === '') {
            return $html;
        }

        $html = self::convert_spacers($html);
        return self::convert_separators($html);
    }

    private static function convert_spacers(string $html): string
    {
        if (stripos($html, 'wp-block-spacer') === false) {
            return $html;
        }

        return preg_replace_callback(
            '#<div\b(?=[^>]*\bclass="[^"]*\bwp-block-spacer\b)([^>]*)>\s*</div>#i',
            static function (array $m): string {
                $height = self::DEFAULT_SPACER_HEIGHT;
                if (preg_match('/style="[^"]*height\s*:\s*([^;"]+)/i', $m[1], $sm)) {
                    $candidate = trim($sm[1]);
                    if ($candidate !== '') {
                        $height = $candidate;
                    }
                }

                return '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0"'
                    . ' style="width:100%;border-collapse:collapse;"><tr>'
                    . '<td style="height:' . $height . ';line-height:' . $height . ';font-size:1px;">&nbsp;</td>'
                    . '</tr></table>';
            },
            $html
        ) ?? $html;
    }

    private static function convert_separators(string $html): string
    {
        if (stripos($html, 'wp-block-separator') === false) {
            return $html;
        }

        return preg_replace_callback(
            '#<hr\b(?=[^>]*\bclass="[^"]*\bwp-block-separator\b)([^>]*?)/?>#i',
            static function (array $m): string {
                $attrs = $m[1];

                $classes = '';
                if (preg_match('/class="([^"]*)"/i', $attrs, $cm)) {
                    $classes = $cm[1];
                }

                $isWide = str_contains($classes, 'is-style-wide')
                    || str_contains($classes, 'alignwide')
                    || str_contains($classes, 'alignfull');

                $colour = self::separator_colour($attrs, $classes);

                if ($isWide) {
                    $width = '100%';
                    $tableStyle = 'width:100%;border-collapse:collapse;';
                } else {
                    $width = self::DEFAULT_SEPARATOR_WIDTH;
                    $tableStyle = 'width:' . self::DEFAULT_SEPARATOR_WIDTH . 'px;border-collapse:collapse;margin:0 auto;';
                }

                return '<table role="presentation" width="' . $width . '" border="0" cellpadding="0" cellspacing="0"'
                    . ' style="' . $tableStyle . '"><tr>'
                    . '<td style="border-top:1px solid ' . $colour . ';font-size:1px;line-height:1px;">&nbsp;</td>'
                    . '</tr></table>';
            },
            $html
        ) ?? $html;
    }

    /**
     * Resolve a separator's rule colour from its inline style, then its preset class,
     * then core's default.
     */
    private static function separator_colour(string $attrs, string $classes): string
    {
        if (preg_match('/style="[^"]*(?:background-color|border-color|color)\s*:\s*([^;"]+)/i', $attrs, $sm)) {
            $candidate = trim($sm[1]);
            if ($candidate !== '' && !str_contains($candidate, 'var(')) {
                return $candidate;
            }
        }

        if (preg_match('/\bhas-([a-z0-9-]+)-color\b/i', $classes, $cm)) {
            $palette = self::colour_map();
            if (isset($palette[$cm[1]])) {
                return $palette[$cm[1]];
            }
        }

        return self::DEFAULT_SEPARATOR_COLOUR;
    }

    /** @return array<string,string> slug => colour value */
    private static function colour_map(): array
    {
        $map = [];
        foreach (self::flatten_presets(self::global_settings('color', 'palette')) as $preset) {
            if (isset($preset['slug'], $preset['color'])) {
                $map[$preset['slug']] = $preset['color'];
            }
        }
        return $map;
    }

    /**
     * Flat map of every preset custom property to its literal value.
     *
     * @return array<string,string>
     */
    private static function get_preset_map(): array
    {
        $map = [];

        foreach (self::flatten_presets(self::global_settings('color', 'palette')) as $preset) {
            if (isset($preset['slug'], $preset['color'])) {
                $map[self::preset_key('color', $preset['slug'])] = $preset['color'];
            }
        }

        foreach (self::flatten_presets(self::global_settings('spacing', 'spacingSizes')) as $preset) {
            if (isset($preset['slug'], $preset['size'])) {
                $map[self::preset_key('spacing', $preset['slug'])] = $preset['size'];
            }
        }

        foreach (self::flatten_presets(self::global_settings('typography', 'fontSizes')) as $preset) {
            if (isset($preset['slug'], $preset['size'])) {
                $map[self::preset_key('font-size', $preset['slug'])] = $preset['size'];
            }
        }

        return $map;
    }

    private static function preset_key(string $group, string $slug): string
    {
        // `var:preset|font-size|large` and `--wp--preset--font-size--large` share a group name.
        return strtolower($group) . '|' . strtolower($slug);
    }

    /**
     * wp_get_global_settings() returns presets either as a flat list or keyed by origin
     * (default / theme / custom). Flatten both shapes, with later origins winning.
     *
     * @param  mixed $node
     * @return array<int,array<string,mixed>>
     */
    private static function flatten_presets($node): array
    {
        if (!\is_array($node) || $node === []) {
            return [];
        }

        // Flat list already: [ ['slug'=>..,'color'=>..], ... ]
        if (isset($node[0])) {
            return array_values(array_filter($node, '\is_array'));
        }

        $out = [];
        foreach (['default', 'theme', 'custom'] as $origin) {
            if (isset($node[$origin]) && \is_array($node[$origin])) {
                foreach ($node[$origin] as $preset) {
                    if (\is_array($preset) && isset($preset['slug'])) {
                        // Later origins override earlier ones for the same slug.
                        $out[$preset['slug']] = $preset;
                    }
                }
            }
        }

        return array_values($out);
    }

    /**
     * @return mixed
     */
    private static function global_settings(string $group, string $key)
    {
        if (!\function_exists('wp_get_global_settings')) {
            return [];
        }

        $settings = wp_get_global_settings();
        if (!\is_array($settings)) {
            return [];
        }

        return $settings[$group][$key] ?? [];
    }

    /**
     * Clean up declarations left empty by an unresolvable preset, so we emit
     * `style="color:#333"` rather than `style="margin-top:;color:#333"`.
     */
    private static function tidy_empty_declarations(string $html): string
    {
        // Drop `prop:;` and `prop: ;` pairs inside style attributes.
        $html = preg_replace('/(?<=["\';])\s*[a-z-]+\s*:\s*(?=[;"])/i', '', $html) ?? $html;
        // Collapse duplicate semicolons and tidy the edges of style attributes.
        $html = preg_replace('/;{2,}/', ';', $html) ?? $html;
        $html = preg_replace('/style="\s*;+\s*/i', 'style="', $html) ?? $html;
        return preg_replace('/\s*;\s*"/', '"', $html) ?? $html;
    }
}
