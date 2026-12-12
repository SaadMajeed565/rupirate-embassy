<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

/**
 * Link-target scheme allowlist (reference safe_url):
 * http/https/mailto/tel and site-relative (/..., #..., ?...) pass through;
 * javascript:/data: and protocol-relative //evil.com become "#".
 */
final class SafeUrl
{
    private function __construct() {}

    public static function sanitize(mixed $url): string
    {
        $u = trim(Compat::pyStr($url));
        if ($u === '') {
            return '#';
        }
        // Reject backslashes and protocol-relative URLs; browsers can treat
        // backslashes as slashes (/\evil.com).
        if (str_starts_with($u, '//') || str_starts_with($u, '/\\') || str_contains($u, '\\')) {
            return '#';
        }
        if (str_starts_with($u, '/') || str_starts_with($u, '#') || str_starts_with($u, '?')) {
            return $u;
        }
        $scheme = str_contains($u, ':') ? strtolower(explode(':', $u, 2)[0]) : '';

        return in_array($scheme, ['http', 'https', 'mailto', 'tel'], true) ? $u : '#';
    }

    /** Alias matching the reference name. */
    public static function safeUrl(mixed $url): string
    {
        return self::sanitize($url);
    }
}
