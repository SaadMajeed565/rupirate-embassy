<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

/**
 * when:/unless: condition evaluation, shared by the agent and human
 * renderers.
 *
 * A condition is a placeholder path (':customer.overdue'), an equality
 * test against a literal (':type = heading', ':status != draft'), or a
 * literal (true/false/1/0/yes/no/on/off/null/~/empty). Anything else —
 * notably a bare path without the leading ':' — is an error, never a
 * silently-truthy string. Inside an each: template the item scope is
 * checked first, so ':type' reads the current item's field.
 */
final class Condition
{
    private function __construct() {}

    /** @param array<string, mixed> $data */
    public static function visible(
        Node $node,
        array $data,
        ?string $filename = null,
        bool $strict = true,
        mixed $item = null,
    ): bool {
        $when = $node->get('when');
        if ($when instanceof Node && $when->isLeaf()
            && ! self::truthy(self::resolve((string) $when->value, $data, $when->line, $filename, $strict, $item))) {
            return false;
        }
        $unless = $node->get('unless');
        if ($unless instanceof Node && $unless->isLeaf()
            && self::truthy(self::resolve((string) $unless->value, $data, $unless->line, $filename, $strict, $item))) {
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
    public static function resolve(
        string $expr,
        array $data,
        ?int $line = null,
        ?string $filename = null,
        bool $strict = false,
        mixed $item = null,
    ): mixed {
        $expr = trim($expr);
        if (str_starts_with($expr, ':')) {
            // Equality: ':type = heading' / ':status != draft'. The
            // literal may be bare, single/double quoted, numeric, or a
            // boolean/null literal.
            if (preg_match('/^:([a-z_][a-z0-9_]*(?:\.(?:[a-z0-9_]+|[0-9]+))*)\s*(!=|==|=)\s*(.+)$/', $expr, $m)) {
                $scopes = $item !== null ? [$item, $data] : [$data];
                $value = TextRenderer::resolve($m[1], $scopes, $line, $strict, $filename);
                $equal = self::equals($value, self::literal(trim($m[3])));

                return $m[2] === '!=' ? ! $equal : $equal;
            }
            $path = substr($expr, 1);
            if (! preg_match('/^[a-z_][a-z0-9_]*(?:\.(?:[a-z0-9_]+|[0-9]+))*$/', $path)) {
                throw new NymlError(
                    "invalid condition ':{$path}'; use a placeholder path like :customer.overdue",
                    $line,
                    $filename,
                );
            }
            $scopes = $item !== null ? [$item, $data] : [$data];

            return TextRenderer::resolve($path, $scopes, $line, $strict, $filename);
        }

        return match (strtolower($expr)) {
            'true', '1', 'yes', 'on' => true,
            'false', '0', 'no', 'off', 'null', '~', '' => false,
            default => throw new NymlError(
                "invalid condition '{$expr}'; use a placeholder (':customer.overdue'), "
                ."an equality (':type = heading'), or a literal (true/false/yes/no)",
                $line,
                $filename,
            ),
        };
    }

    /** Equality literal: quoted string, bool/null literal, or bare word/number. */
    private static function literal(string $raw): mixed
    {
        if (strlen($raw) >= 2
            && (($raw[0] === "'" && str_ends_with($raw, "'"))
                || ($raw[0] === '"' && str_ends_with($raw, '"')))) {
            return substr($raw, 1, -1);
        }

        return match (strtolower($raw)) {
            'true', 'yes', 'on' => true,
            'false', 'no', 'off' => false,
            'null', '~' => null,
            default => is_numeric($raw) ? $raw + 0 : $raw,
        };
    }

    private static function equals(mixed $value, mixed $literal): bool
    {
        if (is_bool($literal) || $literal === null) {
            return $value === $literal
                || (is_string($value) && strtolower($value) === ($literal === null ? '' : ($literal ? 'true' : 'false')));
        }
        if (is_numeric($value) && is_numeric($literal)) {
            return (float) $value === (float) $literal;
        }
        if (is_bool($value)) {
            return ($value ? 'true' : 'false') === strtolower((string) $literal);
        }

        return is_scalar($value) && (string) $value === (string) $literal;
    }
}
