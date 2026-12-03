<?php

declare(strict_types=1);

namespace DpemailWP\Utils;

use Throwable;

class CssInliner
{
    /**
     * Inline CSS into HTML using Emogrifier when available.
     * Falls back to returning the original HTML if inlining is not possible.
     */
    public static function inlineEmailCss(string $html): string
    {
        if (trim($html) === '') {
            return $html;
        }

        // Normalise Gutenberg/theme.json output before inlining: resolve preset custom
        // properties to literals (no email client supports var()), and swap spacer/separator
        // markup for table equivalents. Both pipelines reach the inliner, so doing it here
        // keeps the two send paths in step.
        $html = EmailStyleNormalizer::resolvePresetVars($html);
        // Outlook ignores clamp() outright and handles rem poorly, so reduce both to px
        // before anything else consumes the values.
        $html = EmailStyleNormalizer::normaliseUnits($html);
        $html = EmailStyleNormalizer::convertSpacersAndSeparators($html);

        // Extract inline <style> tags
        $css = '';
        if (preg_match_all('#<style[^>]*>([\s\S]*?)</style>#i', $html, $matches)) {
            $css = implode("\n", $matches[1]);
        }

        // Prepend rules for the utility classes core emits (has-*-color, alignment, …),
        // which otherwise have no stylesheet to resolve against inside an email. Placed
        // first so the newsletter's own <style> block still wins on equal specificity.
        $presetCss = EmailStyleNormalizer::buildPresetStylesheet();
        if ($presetCss !== '') {
            $css = $css === '' ? $presetCss : $presetCss . "\n" . $css;
        }

        // If Emogrifier v6+ (CssInliner) is available
        if (class_exists(\Pelago\Emogrifier\CssInliner::class)) {
            try {
                $inliner = \Pelago\Emogrifier\CssInliner::fromHtml($html);
                if ($css !== '' && $css !== '0') {
                    $inliner = $inliner->inlineCss($css);
                }
                $result = $inliner->render();
                // Remove original style tags to avoid duplication
                return preg_replace('#<style[^>]*>[\s\S]*?</style>#i', '', $result) ?? $result;
            } catch (Throwable) {
                // fall through to other strategies
            }
        }

        // If legacy Emogrifier class is available
        if (class_exists('Pelago\\Emogrifier')) {
            try {
                if (method_exists('Pelago\\Emogrifier', 'fromHtml')) {
                    $em = \Pelago\Emogrifier::fromHtml($html);
                    if ($css !== '' && $css !== '0') {
                        $em = $em->inlineCss($css);
                    }
                    $result = $em->render();
                } else {
                    $em = new \Pelago\Emogrifier($html, $css);
                    $result = $em->emogrify();
                }
                return preg_replace('#<style[^>]*>[\s\S]*?</style>#i', '', $result) ?? $result;
            } catch (Throwable) {
                // ignore and return original
            }
        }

        // Basic fallback: leave HTML as-is
        return $html;
    }
}
