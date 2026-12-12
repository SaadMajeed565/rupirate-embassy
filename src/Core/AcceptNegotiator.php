<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

/**
 * Accept-header negotiation for agent/JSON responses.
 */
final class AcceptNegotiator
{
    private function __construct() {}

    public static function acceptsMarkdown(?string $accept): bool
    {
        return self::quality($accept, 'text/markdown') > 0;
    }

    public static function prefersMarkdown(?string $accept): bool
    {
        $md = self::quality($accept, 'text/markdown');
        if ($md <= 0) {
            return false;
        }
        $html = self::quality($accept, 'text/html');
        $json = max(self::quality($accept, 'application/json'), self::quality($accept, 'application/vnd.api+json'));

        // 'Accept: text/html, text/markdown;q=0.1' is a browser that
        // merely tolerates markdown, not an agent asking for it.
        return $md >= $html && $md >= $json;
    }

    public static function prefersJson(?string $accept): bool
    {
        $json = max(self::quality($accept, 'application/json'), self::quality($accept, 'application/vnd.api+json'));
        if ($json <= 0) {
            return false;
        }

        $html = self::quality($accept, 'text/html');
        $md = self::quality($accept, 'text/markdown');

        return $json > 0 && $json >= $html && $json >= $md;
    }

    private static function quality(?string $accept, string $needle): float
    {
        if ($accept === null || trim($accept) === '') {
            return 0.0;
        }

        $needle = strtolower($needle);
        $best = 0.0;
        foreach (explode(',', $accept) as $part) {
            $bits = array_map(static fn (string $b): string => trim($b), explode(';', trim($part)));
            $type = strtolower($bits[0] ?? '');
            if ($type === '') {
                continue;
            }

            $matches = $type === $needle
                || ($needle === 'text/html' && $type === '*/*')
                || ($needle === 'application/json' && $type === 'application/*');

            if (! $matches) {
                continue;
            }

            $q = 1.0;
            foreach (array_slice($bits, 1) as $param) {
                if (str_starts_with(strtolower($param), 'q=')) {
                    $raw = substr($param, 2);
                    $q = is_numeric($raw) ? (float) $raw : 0.0;
                }
            }
            if ($q > $best) {
                $best = $q;
            }
        }

        return $best;
    }
}
