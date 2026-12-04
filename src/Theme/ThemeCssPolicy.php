<?php

declare(strict_types=1);

namespace AdultCore\Theme;

use RuntimeException;

/** CSS-only theme boundary: presentation declarations, no remote/local fetches or legacy execution hooks. */
final class ThemeCssPolicy
{
    public static function validate(string $css): void
    {
        if ($css === '' || strlen($css) > 262144 || preg_match('//u', $css) !== 1
            || str_contains($css, "\0") || preg_match('/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/', $css)
            || preg_match('/(?:@import\b|url\s*\(|expression\s*\(|javascript\s*:|-moz-binding\b|behavior\s*:|<\/?style\b)/i', $css)) {
            throw new RuntimeException('Theme CSS contains remote, executable or invalid content.');
        }
    }
}
