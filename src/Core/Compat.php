<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

use ArrayAccess;
use DateTimeInterface;
use Stringable;

/**
 * @internal Python-reference compatibility helpers. The reference is the
 * normative behaviour where the spec is silent, so scalar stringification,
 * repr() in error messages, title-casing etc. follow Python semantics
 * (e.g. bool => "true"/"false" in placeholders but "True" in str() casts
 * such as token params, float 1500.0 => "1500.0").
 */
final class Compat
{
    private function __construct()
    {
    }

    /** Python str(value) for scalars. */
    public static function pyStr(mixed $value): string
    {
        if ($value === null) {
            return 'None';
        }
        if (is_bool($value)) {
            return $value ? 'True' : 'False';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return self::pyFloat($value);
        }
        if (is_string($value)) {
            return $value;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if ($value instanceof Stringable) {
            return (string) $value;
        }

        return self::pyRepr($value);
    }

    /** Python repr(float): shortest round-trip, integral floats keep ".0". */
    public static function pyFloat(float $value): string
    {
        if (is_nan($value)) {
            return 'nan';
        }
        if (is_infinite($value)) {
            return $value > 0 ? 'inf' : '-inf';
        }
        $encoded = json_encode($value);
        if ($encoded === false) {
            return (string) $value;
        }
        // PHP json_encode gives e.g. 1500 / 1.5 / 1.0e+20; Python str()
        // gives 1500.0 / 1.5 / 1e+20.
        if (preg_match('/^-?\d+$/', $encoded)) {
            return $encoded . '.0';
        }
        if (str_contains($encoded, 'e') || str_contains($encoded, 'E')) {
            $encoded = str_replace('.0e', 'e', strtolower($encoded));
            // Python pads the exponent to two digits: 1e+20, 1.5e-07.
            if (preg_match('/^(.*e[+-])(\d)$/', $encoded, $m)) {
                $encoded = $m[1] . '0' . $m[2];
            }
        }

        return $encoded;
    }

    /** Python repr(value), used inside error messages. */
    public static function pyRepr(mixed $value): string
    {
        if ($value === null) {
            return 'None';
        }
        if (is_bool($value)) {
            return $value ? 'True' : 'False';
        }
        if (is_int($value) || is_float($value)) {
            return self::pyStr($value);
        }
        if (is_string($value)) {
            $escaped = str_replace(
                ['\\', "'", "\n", "\r", "\t"],
                ['\\\\', "\\'", '\\n', '\\r', '\\t'],
                $value,
            );

            return "'" . $escaped . "'";
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                return '[' . implode(', ', array_map(self::pyRepr(...), $value)) . ']';
            }
            $parts = [];
            foreach ($value as $k => $v) {
                $parts[] = self::pyRepr((string) $k) . ': ' . self::pyRepr($v);
            }

            return '{' . implode(', ', $parts) . '}';
        }
        if (is_object($value)) {
            return '<' . $value::class . ' object>';
        }

        return gettype($value);
    }

    /** Python type(value).__name__ analogue for error messages. */
    public static function pyTypeName(mixed $value): string
    {
        return match (true) {
            $value === null => 'NoneType',
            is_bool($value) => 'bool',
            is_int($value) => 'int',
            is_float($value) => 'float',
            is_string($value) => 'str',
            is_array($value) => array_is_list($value) ? 'list' : 'dict',
            is_object($value) => (new \ReflectionClass($value))->getShortName(),
            default => gettype($value),
        };
    }

    /**
     * Placeholder scalar stringification (reference _stringify):
     * null => "", bool => "true"/"false", numbers Python-style,
     * anything else is a strict error (never prints "Array").
     */
    public static function stringify(mixed $value, string $path, ?int $line, ?string $filename): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return self::pyFloat($value);
        }
        if (is_string($value)) {
            return $value;
        }
        throw new NymlError(
            "placeholder :{$path} is a " . self::pyTypeName($value)
            . '; pass a scalar or a formatter',
            $line,
            $filename,
        );
    }

    /** Python str.title(): a letter after a non-letter is upper-cased. */
    public static function title(string $text): string
    {
        $result = preg_replace_callback(
            '/\p{L}+/u',
            static function (array $m): string {
                $word = $m[0];
                $first = mb_substr($word, 0, 1, 'UTF-8');
                $rest = mb_substr($word, 1, null, 'UTF-8');

                return mb_strtoupper($first, 'UTF-8') . mb_strtolower($rest, 'UTF-8');
            },
            $text,
        );

        return $result ?? $text;
    }

    public static function upper(string $text): string
    {
        return mb_strtoupper($text, 'UTF-8');
    }

    /**
     * Does a scope (assoc array, ArrayAccess, or object with public
     * properties) contain $key? The reference only has dicts; supporting
     * objects/ArrayAccess is a PHP-side convenience that does not change
     * array behaviour. Null values count as present.
     */
    public static function scopeHas(mixed $scope, string $key): bool
    {
        if (is_array($scope)) {
            return array_key_exists($key, $scope);
        }
        if ($scope instanceof ArrayAccess) {
            return $scope->offsetExists($key);
        }
        if (is_object($scope)) {
            // Public properties only: a private/protected property must
            // not count as present (reading it would fatal).
            return array_key_exists($key, get_object_vars($scope));
        }

        return false;
    }

    public static function scopeGet(mixed $scope, string $key): mixed
    {
        if (is_array($scope)) {
            return $scope[$key] ?? null;
        }
        if ($scope instanceof ArrayAccess) {
            return $scope->offsetGet($key);
        }
        if (is_object($scope)) {
            return $scope->{$key} ?? null;
        }

        return null;
    }

    /** urllib.parse.quote(value, safe="") — rawurlencode has the same unreserved set. */
    public static function quote(string $value): string
    {
        return rawurlencode($value);
    }
}
