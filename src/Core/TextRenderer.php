<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

/**
 * Placeholder rendering (reference render_text).
 *
 * Placeholder: ':' + name, name = [a-z_][a-z0-9_]* ('.' [a-z0-9_]+)*,
 * optional formatter chain ('|' name ('(' args ')')?)+, args contain no
 * ':'. A placeholder must be preceded by start, whitespace, or one of
 * ([{#"'>=/ — so "Balance due:", "12:30", "https://…" and ":D" never
 * match, while "(:status)", "#:number", "?status=:status" and
 * "/customers/:id" do. Backtick is deliberately NOT in the set, so a code
 * span such as `:status` stays literal. "::status" escapes to ":status".
 * Trailing punctuation is never swallowed.
 *
 * Inside a markdown table row (line starts with |) an unescaped | is a
 * column separator and ends the placeholder; write the formatter pipe
 * escaped: "| :amount\|number |" renders "| 1,500 |".
 */
class TextRenderer
{
    private const PRE = '(?P<pre>^|[\s(\[{#"\'>=/])';

    private const NAME = '(?P<name>[a-z_][a-z0-9_]*(?:\.(?:[a-z0-9_]+|[0-9]+))*)';

    private const FMT = '[a-z_]+(?:\([^():]*\))?';

    /** Placeholder pattern for a normal line. */
    public static function pattern(): string
    {
        return '~(*UCP)(?P<escape>::(?=[a-z_]))|'
            .self::PRE.':'.self::NAME
            .'(?P<formatters>(?:\|'.self::FMT.')*)~u';
    }

    /** Placeholder pattern inside a markdown table row. */
    public static function tablePattern(): string
    {
        return '~(*UCP)(?P<escape>::(?=[a-z_]))|'
            .self::PRE.':'.self::NAME
            .'(?P<formatters>(?:\\\\\||\|(?=[a-z_]+\())'.self::FMT.')*~u';
    }

    /**
     * Render placeholders in $text against $data (and an optional each:
     * $item scope, whose fields shadow page data).
     *
     * Options: item (array|object|null), strict (bool, default true —
     * missing data throws with filename/line; production renders empty and
     * never leaks the raw placeholder), line (?int source line of the
     * first text line), filename (?string), escape_values (bool, default
     * true).
     *
     * @param  array<string, mixed>  $data
     * @param  array{item?: mixed, strict?: bool, line?: ?int, filename?: ?string, escape_values?: bool, escapeValues?: bool, content_plain?: bool}  $options
     */
    public static function render(string $text, array $data, array $options = []): string
    {
        $item = $options['item'] ?? null;
        $strict = $options['strict'] ?? true;
        $line = $options['line'] ?? null;
        $filename = $options['filename'] ?? null;
        $escapeValues = $options['escape_values'] ?? $options['escapeValues'] ?? true;
        // Syntax linting is separate from missing-data strictness so
        // tooling (embassy:validate) can check syntax without data.
        $strictSyntax = $options['strict_syntax'] ?? $strict;
        // Human props render content formatters as plain text, never markdown.
        $contentPlain = $options['content_plain'] ?? false;

        $scopes = [];
        if ($item !== null) {
            $scopes[] = $item;
        }
        $scopes[] = $data;

        $outLines = [];
        foreach (explode("\n", $text) as $offset => $textLine) {
            $curLine = $line !== null ? $line + $offset : null;
            if ($strictSyntax) {
                self::lintLine($textLine, $curLine, $filename);
            }
            $pattern = str_starts_with(ltrim($textLine), '|')
                ? self::tablePattern()
                : self::pattern();

            $rendered = preg_replace_callback(
                $pattern,
                static function (array $m) use ($scopes, $data, $item, $strict, $curLine, $filename, $escapeValues, $textLine, $contentPlain): string {
                    // PREG_OFFSET_CAPTURE makes every matched group a
                    // [value, offset] pair (unmatched groups are null).
                    $group = static fn (mixed $g): ?string => is_array($g) ? (string) $g[0] : $g;
                    $escape = $group($m['escape'] ?? null);
                    if ($escape !== null && $escape !== '') {
                        return ':';
                    }
                    $pre = $group($m['pre'] ?? null) ?? '';
                    $path = (string) $group($m['name'] ?? null);
                    $formatters = Formatters::parseChain($group($m['formatters'] ?? null) ?? '', $path, $curLine, $filename);
                    $matchOffset = is_array($m[0] ?? null) ? (int) $m[0][1] : 0;
                    $hasDefault = false;
                    foreach ($formatters as [$fname]) {
                        if ($fname === 'default') {
                            $hasDefault = true;
                            break;
                        }
                    }
                    $value = self::resolve($path, $scopes, $curLine, $strict && ! $hasDefault, $filename);

                    $first = explode('.', $path)[0];
                    if ($value === null && ! $strict && ! $hasDefault
                        && ! Compat::scopeHas($data, $first)
                        && ! ($item !== null && Compat::scopeHas($item, $first))) {
                        return $pre; // production: render empty, never leak ':status'
                    }

                    $raw = false;
                    $content = false;
                    foreach ($formatters as $idx => [$name]) {
                        if ($name === 'raw') {
                            $raw = true;
                        }
                        if (in_array($name, Formatters::CONTENT, true)) {
                            // Sanitized output must not be transformed or
                            // un-escaped afterwards: content formatter last,
                            // never combined with |raw.
                            if ($idx !== count($formatters) - 1 || $raw) {
                                throw new NymlError(
                                    "|{$name} must be the last formatter on :{$path} and cannot combine with |raw",
                                    $curLine,
                                    $filename,
                                );
                            }
                            $content = true;
                        }
                    }

                    $out = null;
                    foreach ($formatters as [$name, $args]) {
                        if ($name === 'raw') {
                            continue;
                        }
                        $out = Formatters::apply($name, $args, $value, $path, $curLine, $filename, $contentPlain);
                        $value = $out;
                    }
                    $out ??= Compat::stringify($value, $path, $curLine, $filename);
                    if ($escapeValues && ! $raw && ! $content) {
                        $out = Escaper::escapeValue($out);
                        // Prevent user-controlled values from creating markdown block
                        // structure when a placeholder is rendered at the start of a
                        // line, whether or not the template left leading whitespace
                        // before it (CommonMark allows up to 3 leading spaces for
                        // headings, lists, and thematic breaks).
                        $beforeValue = substr($textLine, 0, $matchOffset + strlen($pre));
                        $atLineStart = trim($beforeValue) === '';
                        if ($atLineStart && $out !== '') {
                            if (preg_match('/^\s*(#{1,6}\s|[-*+]\s|>\s?|\||\d+\.\s|~~~|```|---+\s*$|\*\*\*+\s*$|___+\s*$|=+\s*$)/u', $out) === 1) {
                                $out = "\u{200B}".$out;
                            }
                        }
                    }

                    return $pre.$out;
                },
                $textLine,
                -1,
                $count,
                PREG_UNMATCHED_AS_NULL | PREG_OFFSET_CAPTURE,
            );

            if ($rendered === null) {
                throw new NymlError('could not render text (invalid UTF-8?)', $curLine, $filename);
            }
            $outLines[] = $rendered;
        }

        return implode("\n", $outLines);
    }

    /** Alias matching the reference function name. */
    public static function renderText(string $text, array $data, array $options = []): string
    {
        return self::render($text, $data, $options);
    }

    /**
     * Strict-mode syntax lint: a placeholder glued to a word character
     * ('x:quantity') never matches the placeholder grammar and would
     * render literally with no error. Flag it with the fix. Times
     * (12:30), URLs (https://), and '::name' escapes do not match.
     */
    private static function lintLine(string $textLine, ?int $line, ?string $filename): void
    {
        if (! preg_match_all('/([A-Za-z0-9_]):([a-z_][a-z0-9_]*(?:\.[a-z0-9_]+)*)/', $textLine, $matches, PREG_OFFSET_CAPTURE)) {
            return;
        }
        foreach ($matches[0] as $i => [$full, $offset]) {
            // A colon inside a URL token (https://host/path:thing) is
            // literal text, not a glued placeholder.
            $before = substr($textLine, 0, $offset);
            $tokenStart = max(strrpos($before, ' '), strrpos($before, '('), strrpos($before, '['));
            $token = $tokenStart === false ? $before : substr($before, $tokenStart + 1);
            if (str_contains($token, '://')) {
                continue;
            }
            $glued = $matches[1][$i][0];
            $name = $matches[2][$i][0];
            throw new NymlError(
                "placeholder ':{$name}' is glued to '{$glued}' and would render literally; "
                ."write '{$glued} :{$name}' (with a space) or escape it as '::{$name}'",
                $line,
                $filename,
            );
        }
    }

    /**
     * Resolve a dotted path through the scopes (item first, then page
     * data). If the first segment exists in a scope but a later segment
     * does not, resolution stops there (no fall-through to the next
     * scope), exactly as in the reference.
     *
     * @param  list<mixed>  $scopes
     */
    public static function resolve(string $path, array $scopes, ?int $line, bool $strict, ?string $filename): mixed
    {
        $parts = explode('.', $path);
        foreach ($scopes as $scope) {
            if (Compat::scopeHas($scope, $parts[0])) {
                $value = Compat::scopeGet($scope, $parts[0]);
                $missing = false;
                foreach (array_slice($parts, 1) as $part) {
                    if (Compat::scopeHas($value, $part)) {
                        $value = Compat::scopeGet($value, $part);
                    } else {
                        $missing = true;
                        break;
                    }
                }
                if (! $missing) {
                    return $value;
                }
                break;
            }
        }
        if ($strict) {
            throw new NymlError("placeholder :{$path} not provided", $line, $filename);
        }

        return null;
    }
}
