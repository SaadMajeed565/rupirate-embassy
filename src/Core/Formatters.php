<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * The formatter set: number, money, date, upper, lower, title, default,
 * count, bool, json, raw, plus the content formatters markdown, html,
 * and blocks, which compile long-form author content through the
 * Content sanitizer. An unknown formatter is an error, never silence.
 * Arguments go in parentheses and contain no colons.
 */
final class Formatters
{
    /** @var list<string> */
    public const NAMES = ['raw', 'number', 'money', 'date', 'upper', 'lower', 'title', 'default', 'count', 'bool', 'json', 'markdown', 'html', 'blocks'];

    /**
     * Formatters whose output is already sanitized markdown (or plain
     * text for human props): TextRenderer must not escape it again, and
     * it must be the last formatter in the chain.
     *
     * @var list<string>
     */
    public const CONTENT = ['markdown', 'html', 'blocks'];

    private function __construct() {}

    /**
     * Parse a raw formatter chain such as "|number" or "\|date(d M Y)|upper"
     * (reference _parse_formatters).
     *
     * @return list<array{0: string, 1: string}> [name, args] pairs
     */
    public static function parseChain(string $raw, string $path, ?int $line, ?string $filename): array
    {
        if ($raw === '') {
            return [];
        }
        $parts = preg_split('/(?<!\\\\)\|/', str_replace('\\|', "\x00", $raw)) ?: [];
        $formatters = [];
        foreach ($parts as $part) {
            $part = trim(str_replace("\x00", '|', $part), '|');
            if ($part === '') {
                continue;
            }
            if (! preg_match('/^([a-z_]+)(?:\(([^():]*)\))?$/', $part, $m)) {
                throw new NymlError("malformed formatter |{$part} on :{$path}", $line, $filename);
            }
            $name = $m[1];
            $args = trim($m[2] ?? '');
            if (! in_array($name, self::NAMES, true)) {
                throw new NymlError("unknown formatter |{$name} on :{$path}", $line, $filename);
            }
            $formatters[] = [$name, $args];
        }

        return $formatters;
    }

    /**
     * Apply one formatter. "raw" is handled by the caller (it only disables
     * escaping) and returns the stringified value here. Content formatters
     * return sanitized markdown, or plain text when $plain is set (human
     * props never receive markdown syntax).
     */
    public static function apply(
        string $name,
        string $args,
        mixed $value,
        string $path,
        ?int $line,
        ?string $filename,
        bool $plain = false,
    ): string {
        return match ($name) {
            'number' => self::number($value, $path, $line, $filename),
            'money' => self::money($value, $args, $path, $line, $filename),
            'date' => self::date($value, $args, $path, $line, $filename),
            'upper' => Compat::upper(Compat::stringify($value, $path, $line, $filename)),
            'lower' => mb_strtolower(Compat::stringify($value, $path, $line, $filename), 'UTF-8'),
            'title' => Compat::title(Compat::stringify($value, $path, $line, $filename)),
            'default' => self::defaultValue($value, $args),
            'count' => (string) self::countValue($value),
            'bool' => self::boolValue($value),
            'json' => self::jsonValue($value, $path, $line, $filename),
            'raw' => Compat::stringify($value, $path, $line, $filename),
            'markdown' => self::content($value, $path, $line, $filename, $plain, 'markdown'),
            'html' => self::content($value, $path, $line, $filename, $plain, 'html'),
            'blocks' => self::content($value, $path, $line, $filename, $plain, 'blocks'),
            default => throw new NymlError("unknown formatter |{$name} on :{$path}", $line, $filename),
        };
    }

    /**
     * Compile long-form content through the Content sanitizer. Unlike
     * |raw this is safe for author-written content: structure survives,
     * scripts, unsafe URLs, and fake Embassy structure do not.
     */
    private static function content(
        mixed $value,
        string $path,
        ?int $line,
        ?string $filename,
        bool $plain,
        string $kind,
    ): string {
        if ($value === null || $value === '') {
            return '';
        }
        try {
            $blocks = match ($kind) {
                'markdown' => Content::fromMarkdown(self::contentString($value, $path, $kind, $line, $filename)),
                'html' => Content::fromHtml(self::contentString($value, $path, $kind, $line, $filename)),
                default => Content::fromBlocks($value),
            };
        } catch (NymlError $e) {
            throw new NymlError(":{$path}|{$kind} ".$e->getMessage(), $line, $filename);
        }

        return $plain ? Content::renderPlain($blocks) : Content::renderMarkdown($blocks);
    }

    private static function contentString(
        mixed $value,
        string $path,
        string $kind,
        ?int $line,
        ?string $filename,
    ): string {
        if (! is_string($value) && ! is_numeric($value)) {
            throw new NymlError(
                ":{$path}|{$kind} needs a string, got ".Compat::pyTypeName($value),
                $line,
                $filename,
            );
        }

        return (string) $value;
    }

    public static function number(mixed $value, string $path, ?int $line, ?string $filename): string
    {
        $num = self::toFloat($value, 'number', $path, $line, $filename);

        return self::grouped($num, $num === floor($num) ? 0 : 2);
    }

    public static function money(mixed $value, string $args, string $path, ?int $line, ?string $filename): string
    {
        $num = self::toFloat($value, 'money', $path, $line, $filename);
        $amount = self::grouped($num, 2);

        return $args !== '' ? "{$args} {$amount}" : $amount;
    }

    private static function defaultValue(mixed $value, string $args): string
    {
        if ($value === null || $value === '' || $value === false) {
            return $args;
        }
        if (is_array($value) && $value === []) {
            return $args;
        }

        return Compat::stringify($value, 'value', null, null);
    }

    private static function countValue(mixed $value): int
    {
        if ($value === null) {
            return 0;
        }
        if (is_array($value)) {
            return count($value);
        }
        if ($value instanceof \Countable) {
            return count($value);
        }
        if ($value instanceof \Traversable) {
            return iterator_count($value);
        }
        if (is_string($value)) {
            return mb_strlen($value);
        }

        return 0;
    }

    private static function boolValue(mixed $value): string
    {
        $truthy = is_bool($value) ? $value : ($value !== null && $value !== '' && $value !== 0 && $value !== '0' && $value !== []);

        return $truthy ? 'true' : 'false';
    }

    private static function jsonValue(mixed $value, string $path, ?int $line, ?string $filename): string
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new NymlError(":{$path}|json could not encode value", $line, $filename);
        }

        return $json;
    }

    /**
     * PHP-style format argument (default Y-m-d) over an ISO date/datetime
     * string or a DateTimeInterface. Only the reference token set is
     * mapped (Y y m d H i s M F D l j n); every other character is literal,
     * exactly as in the reference (so e.g. "e" or "T" do not become PHP
     * format codes).
     */
    public static function date(mixed $value, string $args, string $path, ?int $line, ?string $filename): string
    {
        $fmt = $args !== '' ? $args : 'Y-m-d';
        if ($value instanceof DateTimeInterface) {
            $dt = DateTimeImmutable::createFromInterface($value);
        } elseif (is_string($value)) {
            $dt = self::parseIsoDate($value);
            if ($dt === null) {
                throw new NymlError(
                    ":{$path}|date needs an ISO date, got ".Compat::pyRepr($value),
                    $line,
                    $filename,
                );
            }
        } else {
            throw new NymlError(
                ":{$path}|date needs a date, got ".Compat::pyRepr($value),
                $line,
                $filename,
            );
        }

        $monthsShort = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        $monthsLong = ['January', 'February', 'March', 'April', 'May', 'June', 'July',
            'August', 'September', 'October', 'November', 'December'];
        $daysShort = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
        $daysLong = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $month = (int) $dt->format('n');
        $weekday = (int) $dt->format('N'); // 1 (Mon) .. 7 (Sun)

        $tokens = [
            'Y' => $dt->format('Y'),
            'y' => $dt->format('y'),
            'm' => $dt->format('m'),
            'd' => $dt->format('d'),
            'H' => $dt->format('H'),
            'i' => $dt->format('i'),
            's' => $dt->format('s'),
            'M' => $monthsShort[$month - 1],
            'F' => $monthsLong[$month - 1],
            'D' => $daysShort[$weekday - 1],
            'l' => $daysLong[$weekday - 1],
            'j' => (string) (int) $dt->format('j'),
            'n' => (string) $month,
        ];

        $out = '';
        foreach (str_split($fmt) as $ch) {
            $out .= $tokens[$ch] ?? $ch;
        }

        return $out;
    }

    private static function parseIsoDate(string $value): ?DateTimeImmutable
    {
        // datetime.fromisoformat() shape: date, optionally time (T or space
        // separator), optional fractional seconds and UTC offset / Z.
        $pattern = '/^(\d{4})-(\d{2})-(\d{2})'
            .'(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?'
            .'(Z|[+-]\d{2}:?\d{2}(?::?\d{2})?)?)?$/';
        if (! preg_match($pattern, trim($value), $m)) {
            return null;
        }
        if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        $hour = (int) ($m[4] ?? 0);
        $minute = (int) ($m[5] ?? 0);
        $second = (int) ($m[6] ?? 0);
        if ($hour > 23 || $minute > 59 || $second > 60) {
            return null;
        }
        try {
            return new DateTimeImmutable(str_replace('Z', '+00:00', trim($value)));
        } catch (\Throwable) {
            return null;
        }
    }

    private static function toFloat(mixed $value, string $formatter, string $path, ?int $line, ?string $filename): float
    {
        // Python float(value): numbers, numeric strings, and bool.
        if (is_bool($value)) {
            return $value ? 1.0 : 0.0;
        }
        if (is_int($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric(trim($value))) {
            $value = (float) trim($value);
        }
        if (is_float($value) && is_finite($value)) {
            return $value;
        }

        throw new NymlError(
            ":{$path}|{$formatter} needs a number, got ".Compat::pyRepr($value),
            $line,
            $filename,
        );
    }

    /**
     * Thousands separators with a fixed decimal count, matching Python
     * f"{num:,.2f}" rounding (sprintf uses the same binary rounding;
     * number_format() would round half away from zero instead).
     */
    private static function grouped(float $num, int $decimals): string
    {
        $formatted = sprintf('%.'.$decimals.'f', $num);
        $negative = str_starts_with($formatted, '-');
        if ($negative) {
            $formatted = substr($formatted, 1);
        }
        [$intPart, $fracPart] = array_pad(explode('.', $formatted, 2), 2, null);
        $grouped = '';
        while (strlen($intPart) > 3) {
            $grouped = ','.substr($intPart, -3).$grouped;
            $intPart = substr($intPart, 0, -3);
        }
        $grouped = $intPart.$grouped;
        if ($fracPart !== null) {
            $grouped .= '.'.$fracPart;
        }

        return ($negative ? '-' : '').$grouped;
    }
}
