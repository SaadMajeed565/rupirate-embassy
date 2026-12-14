<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

/**
 * when:/unless: condition evaluation, shared by the agent and human
 * renderers.
 *
 * A condition is either a placeholder path (':customer.overdue') or a
 * literal (true/false/1/0/yes/no/on/off/null/~/empty). Anything else —
 * notably a bare path without the leading ':' — is an error, never a
 * silently-truthy string.
 */
final class Condition
{
    private function __construct() {}

    /** @param array<string, mixed> $data */
    public static function visible(Node $node, array $data, ?string $filename = null, bool $strict = true): bool
    {
        $when = $node->get('when');
        if ($when instanceof Node && $when->isLeaf()
            && ! self::truthy(self::resolve((string) $when->value, $data, $when->line, $filename, $strict))) {
            return false;
        }
        $unless = $node->get('unless');
        if ($unless instanceof Node && $unless->isLeaf()
            && self::truthy(self::resolve((string) $unless->value, $data, $unless->line, $filename, $strict))) {
            return false;
        }

        return true;
    }

    public static function truthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return ! ($value === null || $value === '' || $value === [] || $value === 0 || $value === '0' || $value === 0.0);
    }

    /** @param array<string, mixed> $data */
    public static function resolve(string $expr, array $data, ?int $line = null, ?string $filename = null, bool $strict = false): mixed
    {
        $expr = trim($expr);
        if (str_starts_with($expr, ':')) {
            $path = substr($expr, 1);
            if (! preg_match('/^[a-z_][a-z0-9_]*(?:\.(?:[a-z0-9_]+|[0-9]+))*$/', $path)) {
                throw new NymlError(
                    "invalid condition ':{$path}'; use a placeholder path like :customer.overdue",
                    $line,
                    $filename,
                );
            }

            return TextRenderer::resolve($path, [$data], $line, $strict, $filename);
        }

        return match (strtolower($expr)) {
            'true', '1', 'yes', 'on' => true,
            'false', '0', 'no', 'off', 'null', '~', '' => false,
            default => throw new NymlError(
                "invalid condition '{$expr}'; use a placeholder (':customer.overdue') "
                .'or a literal (true/false/yes/no)',
                $line,
                $filename,
            ),
        };
    }
}
