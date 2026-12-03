<?php

declare(strict_types=1);

namespace DpemailWP\Utils;

use InvalidArgumentException;

/**
 * Single source of truth for "what colour should the newsletter use for X".
 *
 * Replaces 129 scattered `$settings['default_x'] ?? '#hardcoded'` fallbacks whose
 * values disagreed with each other, so "unset" now has one meaning.
 *
 * Precedence, first hit wins:
 *   1. explicit block attribute  (already inline in the HTML; not resolved here)
 *   2. newsletter-specific override  (_dpemail_design_overrides)
 *   3. global admin override  (dpemail_wp_settings, when inheritance is off)
 *   4. resolved theme style  (wp_get_global_styles)
 *   5. token-specific palette probe
 *   6. canonical hardcoded fallback
 */
final class ThemeTokens
{
    /** @var array<int,string> */
    public const TOKENS = [
        'button_background',
        'button_text',
        'text',
        'content_background',
        'body_background',
        'link',
        'header_background',
        'header_text',
        'footer_background',
        'footer_text',
    ];

    /**
     * Canonical fallbacks. One value per token, resolving the disagreements between
     * the old inline fallbacks. These match what the settings pickers display, which
     * is what an untouched settings save persisted.
     *
     * @var array<string,string>
     */
    public const CANONICAL = [
        'button_background' => '#0073aa',
        'button_text' => '#ffffff',
        'text' => '#333333',
        'content_background' => '#ffffff',
        'body_background' => '#f4f4f4',
        'link' => '#0073aa',
        // header_background, header_text and footer_text inherit content_background /
        // text, so these three are a safety net rather than a live fallback. They are
        // set to what inheritance yields so they can never disagree with it. The
        // migration's baseline of legacy values lives in
        // ThemeInheritDecision::LEGACY_DEFAULTS, not here.
        'header_background' => '#ffffff',
        'header_text' => '#333333',
        'footer_background' => '#f8f9fa',
        'footer_text' => '#333333',
    ];

    /**
     * Token => key in the dpemail_wp_settings option. `link` has no setting field.
     *
     * @var array<string,string>
     */
    public const SETTING_KEY = [
        'button_background' => 'default_button_background_color',
        'button_text' => 'default_button_text_color',
        'text' => 'default_text_color',
        'content_background' => 'default_background_color',
        'body_background' => 'default_body_background_color',
        'header_background' => 'default_header_background_color',
        'header_text' => 'default_header_text_color',
        'footer_background' => 'default_footer_background_color',
        'footer_text' => 'default_footer_text_color',
    ];

    /**
     * _dpemail_design_overrides meta key => token. Mirrors the mapping block still
     * present in PostType::generate_newsletter_html(), which this will replace in a
     * later task. `container_shadow` is deliberately absent: it is not a colour token
     * and keeps its existing handling.
     *
     * @var array<string,string>
     */
    private const OVERRIDE_KEY = [
        'button_background_color' => 'button_background',
        'button_text_color' => 'button_text',
        'text_color' => 'text',
        'newsletter_background_color' => 'content_background',
        'body_background_color' => 'body_background',
        'header_background_color' => 'header_background',
        'header_text_color' => 'header_text',
        'footer_background_color' => 'footer_background',
        'footer_text_color' => 'footer_text',
    ];

    /**
     * theme.json `styles` paths, relative to `styles` itself — wp_get_global_styles()
     * returns the contents of `styles`, so paths must NOT be prefixed with 'styles'.
     *
     * @var array<string,array<int,string>>
     */
    private const STYLE_PATH = [
        'button_background' => ['elements', 'button', 'color', 'background'],
        'button_text' => ['elements', 'button', 'color', 'text'],
        'text' => ['color', 'text'],
        'content_background' => ['color', 'background'],
        'link' => ['elements', 'link', 'color', 'text'],
    ];

    /**
     * Per-token palette probes. A single shared order would resolve
     * button_background and text to the same first palette colour.
     *
     * @var array<string,array<int,string>>
     */
    private const PALETTE_PROBE = [
        'button_background' => ['primary', 'accent', 'accent-1', 'contrast'],
        'button_text' => ['base', 'background'],
        'text' => ['contrast', 'foreground'],
        'content_background' => ['base', 'background'],
        'link' => ['accent', 'accent-1', 'primary'],
    ];

    /**
     * Tokens with no theme source at all. theme.json has no header or footer styles —
     * those live in template parts, which are not part of `styles`. Probing the palette
     * for them would invent a value with no basis in the theme.
     *
     * @var array<string,string>
     */
    private const INHERITS = [
        'header_background' => 'content_background',
        'header_text' => 'text',
        'footer_text' => 'text',
    ];

    /** @var array<string,string> memoised for this request only */
    private array $resolved = [];

    /** @var array<string,mixed>|null */
    private ?array $settings = null;

    private static ?self $scoped = null;

    /** @var array<string,string> token => colour */
    private array $overrides = [];

    /** @param array<string,string> $overrides */
    private function __construct(array $overrides = [])
    {
        $this->overrides = $overrides;
    }

    /** @return array<string,mixed> */
    private function settings(): array
    {
        return $this->settings ??= (array) get_option('dpemail_wp_settings', []);
    }

    /**
     * Inheritance flags live under a subkey of dpemail_wp_settings, not a separate
     * option: one settings group means one request, not one transaction, and a
     * partial write would leave flags and colours disagreeing.
     */
    public function inherits(string $token): bool
    {
        $flags = $this->settings()['theme_inherit'] ?? [];

        return \is_array($flags) && ($flags[$token] ?? false) === true;
    }

    /**
     * `link` has no setting of its own, but links ARE styled today — from the button
     * background colour (Blocks.php:278 sets the menu block's linkColor default from
     * it, PostType.php:2132 emits `a { color: … }` from it). A site that customised
     * its button colour renders links in that colour, so with inheritance off `link`
     * must return that same saved value or upgrading would visibly change its links.
     *
     * @var array<string,string>
     */
    private const OVERRIDE_ALIAS = [
        'link' => 'default_button_background_color',
    ];

    private function fromAdminOverride(string $token): ?string
    {
        if ($this->inherits($token)) {
            return null;
        }

        $key = self::SETTING_KEY[$token] ?? self::OVERRIDE_ALIAS[$token] ?? null;
        if ($key === null) {
            return null;
        }

        $saved = $this->settings()[$key] ?? null;

        return \is_string($saved) ? self::normalise($saved) : null;
    }

    public static function global(): self
    {
        return new self();
    }

    public static function forNewsletter(int $post_id): self
    {
        $meta = get_post_meta($post_id, '_dpemail_design_overrides', true);
        $meta = \is_array($meta) ? $meta : [];

        $overrides = [];
        foreach (self::OVERRIDE_KEY as $metaKey => $token) {
            if (!empty($meta[$metaKey]) && \is_string($meta[$metaKey])) {
                $normalised = self::normalise($meta[$metaKey]);
                if ($normalised !== null) {
                    $overrides[$token] = $normalised;
                }
            }
        }

        return new self($overrides);
    }

    /**
     * The resolver in effect right now.
     *
     * Block render callbacks receive $attributes only — there is no post ID to pass —
     * and extract_and_process_newsletter_blocks() calls render_block() without one
     * either. The scope established by withNewsletter() is the only route by which a
     * render callback can see per-newsletter overrides.
     */
    public static function current(): self
    {
        return self::$scoped ?? self::global();
    }

    /**
     * @template T
     * @param  callable():T $callback
     * @return T
     */
    public static function withNewsletter(int $post_id, callable $callback)
    {
        $previous = self::$scoped;
        self::$scoped = self::forNewsletter($post_id);

        try {
            return $callback();
        } finally {
            // finally, not a trailing assignment: an exception mid-render must not
            // leak newsletter context into an unrelated render_block() call.
            self::$scoped = $previous;
        }
    }

    public static function flush(): void
    {
        self::$scoped = null;
    }

    public function get(string $token): string
    {
        if (!\in_array($token, self::TOKENS, true)) {
            throw new InvalidArgumentException("Unknown design token: {$token}");
        }

        return $this->resolved[$token] ??= $this->resolve($token);
    }

    /**
     * Tokens computed from another token rather than read from the theme or probed.
     *
     * @var array<int,string>
     */
    private const DERIVED = ['body_background', 'footer_background'];

    private function resolve(string $token): string
    {
        if (\in_array($token, self::DERIVED, true)) {
            return $this->derive($token);
        }

        // Levels 2 and 3 are consulted before INHERITS. Inheriting substitutes for the
        // theme (levels 4-5), which has no header or footer styles to offer — it must
        // never override an explicit choice, or an admin's saved header colour would be
        // silently discarded.
        $explicit = $this->overrides[$token] ?? $this->fromAdminOverride($token);
        if ($explicit !== null) {
            return $this->guardContrast($token, $explicit);
        }

        if (isset(self::INHERITS[$token])) {
            return $this->get(self::INHERITS[$token]);
        }

        $value = $this->fromThemeStyle($token)
            ?? $this->fromPalette($token)
            ?? self::CANONICAL[$token];

        return $this->guardContrast($token, $value);
    }

    /**
     * Both the page surround and the footer band are offsets from the content
     * background. theme.json supplies one background, so if either equalled it the
     * boundary it marks would disappear — the container would vanish into the page,
     * or the footer into the content.
     */
    private function derive(string $token): string
    {
        $override = $this->overrides[$token] ?? $this->fromAdminOverride($token);
        if ($override !== null) {
            return $override;
        }

        return ColorUtil::deriveSurround($this->get('content_background'))
            ?? self::CANONICAL[$token];
    }

    /**
     * Three stages, because the canonical fallback is itself illegible on a dark
     * theme background — which is exactly where the guard is most needed.
     *
     * @var array<string,string> token => the token it is read against
     */
    private const CONTRAST_AGAINST = [
        'text' => 'content_background',
        'button_text' => 'button_background',
        // No footer_text entry: it inherits `text`, so resolve() returns before
        // guardContrast() runs. `text` is already guarded against content_background.
    ];

    private function guardContrast(string $token, string $value): string
    {
        if (!isset(self::CONTRAST_AGAINST[$token])) {
            return $value;
        }

        $background = $this->get(self::CONTRAST_AGAINST[$token]);

        if ((ColorUtil::contrastRatio($value, $background) ?? 0.0) >= 4.5) {
            return $value;
        }

        $canonical = self::CANONICAL[$token];
        if ((ColorUtil::contrastRatio($canonical, $background) ?? 0.0) >= 4.5) {
            $this->log("{$token} failed contrast against {$background}, using canonical fallback");
            return $canonical;
        }

        $computed = ColorUtil::readableTextOn($background);
        $this->log("{$token} and canonical both failed contrast against {$background}, computed {$computed}");

        return $computed;
    }

    /**
     * Logger exposes instance methods only, and debug() is a no-op unless WP_DEBUG is
     * on — so this is safe to call from unit tests without stubbing the log table.
     */
    private function log(string $message): void
    {
        if (class_exists(Logger::class)) {
            (new Logger())->debug('ThemeTokens: ' . $message);
        }
    }

    private function fromThemeStyle(string $token): ?string
    {
        if (!isset(self::STYLE_PATH[$token]) || !\function_exists('wp_get_global_styles')) {
            return null;
        }

        // The resolve-variables transform landed in WP 6.3; the plugin supports 6.0.
        // Older versions ignore the argument silently rather than erroring, so gate on
        // the version rather than sniffing.
        $context = version_compare((string) get_bloginfo('version'), '6.3', '>=')
            ? ['transforms' => ['resolve-variables']]
            : [];

        $value = wp_get_global_styles(self::STYLE_PATH[$token], $context);

        return \is_string($value) ? self::normalise($value) : null;
    }

    private function fromPalette(string $token): ?string
    {
        if (!isset(self::PALETTE_PROBE[$token])) {
            return null;
        }

        $palette = $this->palette();

        foreach (self::PALETTE_PROBE[$token] as $slug) {
            if (isset($palette[$slug])) {
                $normalised = self::normalise($palette[$slug]);
                if ($normalised !== null) {
                    return $normalised;
                }
            }
        }

        return null;
    }

    /** @return array<string,string> slug => colour */
    private function palette(): array
    {
        if (!\function_exists('wp_get_global_settings')) {
            return [];
        }

        $settings = wp_get_global_settings();
        $raw = $settings['color']['palette'] ?? [];

        // Presets arrive either as a flat list or keyed by origin (default/theme/custom),
        // with later origins winning. EmailStyleNormalizer::flatten_presets() handles the
        // same two shapes for the preset stylesheet.
        $entries = [];
        if (isset($raw[0])) {
            $entries = $raw;
        } else {
            foreach (['default', 'theme', 'custom'] as $origin) {
                foreach ($raw[$origin] ?? [] as $entry) {
                    $entries[] = $entry;
                }
            }
        }

        $map = [];
        foreach ($entries as $entry) {
            if (isset($entry['slug'], $entry['color'])) {
                $map[(string) $entry['slug']] = (string) $entry['color'];
            }
        }

        return $map;
    }

    /** Reject anything that is not an opaque, parseable colour. */
    private static function normalise(string $value): ?string
    {
        $rgb = ColorUtil::toRgb($value);
        if ($rgb === null) {
            return null;
        }

        return \sprintf('#%02x%02x%02x', $rgb['r'], $rgb['g'], $rgb['b']);
    }
}
