<?php

declare(strict_types=1);

namespace Rupirate\Negotiate\Core;

/**
 * Accept-header negotiation for agent responses: markdown iff Accept
 * includes text/markdown with q > 0, otherwise HTML.
 */
final class AcceptNegotiator
{
    private function __construct()
    {
    }

    public static function acceptsMarkdown(?string $accept): bool
    {
        if ($accept === null || $accept === '') {
            return false;
        }
        foreach (explode(',', $accept) as $part) {
            $bits = array_map(static fn (string $b): string => trim($b), explode(';', $part));
            if (strtolower($bits[0]) !== 'text/markdown') {
                continue;
            }
            $q = 1.0;
            foreach (array_slice($bits, 1) as $param) {
                if (str_starts_with(strtolower($param), 'q=')) {
                    $raw = substr($param, 2);
                    $q = is_numeric($raw) ? (float) $raw : 0.0;
                }
            }
            if ($q > 0) {
                return true;
            }
        }

        return false;
    }
}
