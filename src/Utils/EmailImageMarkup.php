<?php

declare(strict_types=1);

namespace DpemailWP\Utils;

/**
 * Turns Gutenberg image markup into table markup email clients honour.
 *
 * `core/image` puts the block's spacing and alignment on the wrapping `<figure>`, not on
 * the `<img>`. The email pipeline used to unwrap the figure and keep only its children,
 * which discarded every margin and alignment setting before the CSS inliner ran — so the
 * side-panel Dimensions and alignment controls appeared to do nothing in the inbox.
 *
 * Spacing is re-expressed as padding on a `<td>` rather than margin on the element,
 * because a table cell is the one spacing mechanism Outlook's Word renderer honours
 * reliably.
 *
 * Shared by PostType::process_images_for_email() and SendQueue::process_images_in_html(),
 * which were near-duplicate implementations — the reason this bug existed in two places.
 */
final class EmailImageMarkup
{
    /** Marks an <img> whose wrapping table has already been built, so it isn't wrapped twice. */
    public const WRAPPED_MARKER = 'data-dpemail-wrapped';

    /**
     * Keep an image inside whatever holds it. A fixed 600px matched the outer container
     * but not the content column inside it (600px less 30px padding each side), so a
     * 600px image spilled past the right edge of the email.
     */
    private const MAX_WIDTH = '100%';

    /**
     * Convert a `wp-block-image` figure into markup that preserves its presentation.
     *
     * Returns the inner content unchanged when the figure carries no spacing or
     * alignment, so straightforward images don't gain a pointless table.
     *
     * @param string $figureHtml   The full matched <figure>…</figure>
     * @param string $innerContent The figure's contents, caption already removed
     * @param string $caption      Pre-rendered caption markup, or ''
     */
    public static function figureToTable(string $figureHtml, string $innerContent, string $caption): string
    {
        $attrs = '';
        if (preg_match('/^<figure([^>]*)>/i', trim($figureHtml), $m) === 1) {
            $attrs = $m[1];
        }

        $classes = '';
        if (preg_match('/class=["\']([^"\']*)["\']/i', $attrs, $cm) === 1) {
            $classes = $cm[1];
        }

        $style = '';
        if (preg_match('/style=["\']([^"\']*)["\']/i', $attrs, $sm) === 1) {
            $style = $sm[1];
        }

        $align = self::alignment_from_classes($classes);
        $paddingTop = self::spacing_total($style, 'top');
        $paddingBottom = self::spacing_total($style, 'bottom');

        $inner = trim($innerContent);

        // The "Rounded" block style is expressed as a class on the figure, which this
        // pipeline removes — so a stylesheet rule would have nothing to match. Core
        // renders it as a fully rounded image; push that onto the img inline.
        // Outlook's renderer ignores border-radius and will still show square corners.
        if (str_contains(' ' . trim($classes) . ' ', ' is-style-rounded ')) {
            $inner = self::add_img_declarations($inner, 'border-radius:9999px');
        }

        // Nothing to preserve — keep the old, lighter output.
        if ($align === '' && $paddingTop === null && $paddingBottom === null) {
            return $inner . $caption;
        }

        $tdStyle = [];
        if ($paddingTop !== null) {
            $tdStyle[] = 'padding-top:' . $paddingTop . 'px';
        }
        if ($paddingBottom !== null) {
            $tdStyle[] = 'padding-bottom:' . $paddingBottom . 'px';
        }
        if ($align !== '') {
            $tdStyle[] = 'text-align:' . $align;
        }

        $inner = self::mark_wrapped($inner, $align);

        return '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0"'
            . ' style="width:100%;border-collapse:collapse;"><tr>'
            . '<td align="' . ($align !== '' ? $align : 'left') . '" style="' . implode(';', $tdStyle) . '">'
            . $inner . $caption
            . '</td></tr></table>';
    }

    /** True when this markup already carries our wrapping marker. */
    public static function isAlreadyWrapped(string $html): bool
    {
        return str_contains($html, self::WRAPPED_MARKER);
    }

    /**
     * Email-safe declarations for an <img>.
     *
     * Deliberately no `width: 100% !important`: that overrode any width set in the editor,
     * stretching every image to the full column. `max-width` still prevents overflow.
     *
     * @return array<int,string>
     */
    public static function imageStyleDeclarations(): array
    {
        return [
            'max-width: ' . self::MAX_WIDTH,
            'height: auto',
            'display: block',
            'border: 0',
            'outline: none',
            'text-decoration: none',
        ];
    }

    /**
     * Merge an image's existing inline style with the email-safe declarations, keeping any
     * author-set width rather than stripping it.
     */
    public static function mergeImageStyle(string $existingStyle): string
    {
        $existing = trim($existingStyle, "; \t\n\r");

        // An existing max-width is meaningful — it's how the size classes express
        // "medium" (300px) and friends. Overwriting it with the column cap was
        // what stretched sized images back to full width. Keep theirs when present.
        $hasOwnMaxWidth = preg_match('/(?:^|;)\s*max-width\s*:/i', $existing) === 1;

        $declarations = self::imageStyleDeclarations();
        if ($hasOwnMaxWidth) {
            $declarations = array_values(array_filter(
                $declarations,
                static fn (string $d): bool => stripos($d, 'max-width') !== 0
            ));
        }

        $css = implode('; ', $declarations);

        return $existing === ''
            ? $css
            : $existing . '; ' . $css;
    }

    /**
     * Mark the first <img> as wrapped and give it the auto margins its alignment needs.
     *
     * The images carry `display: block`, so `text-align` on the cell does not move them —
     * a block element is positioned by its own margins. Without this, a centred image
     * would sit hard left inside a correctly centred cell.
     */
    private static function mark_wrapped(string $html, string $align): string
    {
        if (self::isAlreadyWrapped($html)) {
            return $html;
        }

        $margins = match ($align) {
            'center' => 'margin-left:auto;margin-right:auto',
            'right' => 'margin-left:auto;margin-right:0',
            'left' => 'margin-left:0;margin-right:auto',
            default => '',
        };

        $injected = '<img ' . self::WRAPPED_MARKER . '="1"';

        $html = preg_replace('/<img\b/i', $injected, $html, 1) ?? $html;

        return $margins === '' ? $html : self::add_img_declarations($html, $margins);
    }

    /**
     * Merge extra declarations into the first <img>'s inline style, creating the
     * attribute when it has none.
     */
    private static function add_img_declarations(string $html, string $declarations): string
    {
        if ($declarations === '') {
            return $html;
        }

        if (preg_match('/<img\b[^>]*\bstyle=["\']([^"\']*)["\']/i', $html, $m) === 1) {
            $existing = trim($m[1], "; \t\n\r");
            $merged = $existing === '' ? $declarations : $existing . ';' . $declarations;

            return preg_replace_callback(
                '/(<img\b[^>]*\bstyle=["\'])[^"\']*(["\'])/i',
                static fn (array $mm): string => $mm[1] . $merged . $mm[2],
                $html,
                1
            ) ?? $html;
        }

        return preg_replace(
            '/<img\b/i',
            '<img style="' . $declarations . '"',
            $html,
            1
        ) ?? $html;
    }

    /** 'center' | 'left' | 'right' | '' */
    private static function alignment_from_classes(string $classes): string
    {
        $padded = ' ' . trim($classes) . ' ';

        if (str_contains($padded, ' aligncenter ')) {
            return 'center';
        }
        if (str_contains($padded, ' alignright ')) {
            return 'right';
        }
        if (str_contains($padded, ' alignleft ')) {
            return 'left';
        }

        return '';
    }

    /**
     * Total vertical spacing for one edge, combining margin and padding.
     *
     * Returns null when the figure declares neither, so we can tell "no spacing" from
     * "explicitly zero". Only px values are usable — by this point in the pipeline
     * EmailStyleNormalizer has already reduced rem/clamp/preset vars to px.
     */
    private static function spacing_total(string $style, string $edge): ?int
    {
        $total = 0;
        $found = false;

        foreach (['margin', 'padding'] as $prop) {
            if (preg_match('/\b' . $prop . '-' . $edge . '\s*:\s*(-?\d*\.?\d+)px/i', $style, $m) === 1) {
                $total += (int) round((float) $m[1]);
                $found = true;
            }
        }

        return $found ? $total : null;
    }
}
