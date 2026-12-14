<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

/**
 * Local `.md` preview formatting for APP_ENV=local only.
 * Renders NYML-produced markdown as a readable ASCII page.
 * Display-only; never used for agent/canonical output.
 */
final class MarkdownPreview
{
    public static function format(string $markdown): string
    {
        $lines = preg_split('/\r\n|\n|\r/', $markdown) ?: [];
        $total = count($lines);
        $prelude = [];
        $sections = [];
        $sectionIndex = -1;

        for ($i = 0; $i < $total; $i++) {
            $line = rtrim($lines[$i]);

            if (preg_match('/^#{1,6}\s+(.+?)\s*$/u', $line, $m) === 1) {
                $sections[] = ['title' => trim($m[1]), 'body' => []];
                $sectionIndex = count($sections) - 1;
                continue;
            }

            if (trim($line) === '[Action]') {
                $block = [];
                $i++;
                while ($i < $total && trim($lines[$i]) !== '[/Action]') {
                    $block[] = rtrim($lines[$i]);
                    $i++;
                }
                if ($sectionIndex < 0) {
                    $sections[] = ['title' => 'Action', 'body' => []];
                    $sectionIndex = count($sections) - 1;
                }
                $sections[$sectionIndex]['body'][] = ['__action__' => self::parseAction($block)];
                continue;
            }

            if ($sectionIndex < 0) {
                $prelude[] = $line;
            } else {
                $sections[$sectionIndex]['body'][] = $line;
            }
        }

        $prelude = self::trimBlankLines($prelude);
        foreach ($sections as &$section) {
            $section['body'] = self::trimMixedBlankLines($section['body']);
        }
        unset($section);

        $inner = self::measure($prelude, $sections);
        $out = [];

        // Top banner
        $out[] = '╔'.str_repeat('═', $inner + 2).'╗';
        $out[] = '║ '.self::center('RUPIRATE EMBASSY', $inner).' ║';
        $out[] = '╚'.str_repeat('═', $inner + 2).'╝';

        if ($prelude !== []) {
            $out[] = '';
            foreach ($prelude as $line) {
                foreach (self::wrap($line, $inner) as $wrapped) {
                    $out[] = $wrapped;
                }
            }
        }

        foreach ($sections as $section) {
            $out[] = '';
            $out[] = self::boxTop((string) $section['title'], $inner);
            $body = $section['body'];
            $rendered = self::renderBody($body, $inner);
            foreach ($rendered['lines'] as $line) {
                $out[] = '│ '.self::pad($line, $inner).' │';
            }
            $out[] = '└'.str_repeat('─', $inner + 2).'┘';
            foreach ($rendered['after'] as $after) {
                foreach (self::wrap($after, $inner + 4) as $wrapped) {
                    $out[] = $wrapped;
                }
            }
        }

        return implode("\n", self::trimTrailing($out))."\n";
    }

    /** @param array<int, mixed> $body @return array{lines:string[],after:string[]} */
    private static function renderBody(array $body, int $inner): array
    {
        $lines = [];
        $after = [];
        $i = 0;
        $count = count($body);

        while ($i < $count) {
            $item = $body[$i];

            if (is_array($item) && isset($item['__action__'])) {
                $action = $item['__action__'];
                $actionLines = self::renderAction($action, $inner);
                foreach ($actionLines['lines'] as $l) {
                    $lines[] = $l;
                }
                foreach ($actionLines['after'] as $l) {
                    $after[] = $l;
                }
                $i++;
                continue;
            }

            $line = (string) $item;

            // Markdown table block
            if (self::isTableLine($line)) {
                $table = [];
                while ($i < $count && is_string($body[$i]) && self::isTableLine((string) $body[$i])) {
                    $table[] = (string) $body[$i];
                    $i++;
                }
                foreach (self::renderTable($table, $inner) as $l) {
                    $lines[] = $l;
                }
                continue;
            }

            // List items
            if (preg_match('/^\s*[-*]\s+(.*)$/u', $line, $m) === 1) {
                $lines[] = '• '.$m[1];
                $i++;
                continue;
            }

            // Key: value lines (align consecutive)
            if (self::isKeyValue($line)) {
                $kv = [];
                while ($i < $count && is_string($body[$i]) && self::isKeyValue((string) $body[$i])) {
                    $kv[] = (string) $body[$i];
                    $i++;
                }
                foreach (self::renderKeyValues($kv, $inner) as $l) {
                    $lines[] = $l;
                }
                continue;
            }

            if (trim($line) === '') {
                if ($lines !== [] && trim((string) end($lines)) !== '') {
                    $lines[] = '';
                }
                $i++;
                continue;
            }

            foreach (self::wrap($line, $inner) as $wrapped) {
                $lines[] = $wrapped;
            }
            $i++;
        }

        while ($lines !== [] && trim((string) end($lines)) === '') {
            array_pop($lines);
        }

        return ['lines' => $lines, 'after' => $after];
    }

    /** @param array<string,mixed> $action @return array{lines:string[],after:string[]} */
    private static function renderAction(array $action, int $inner): array
    {
        $lines = [];
        $after = [];

        $method = (string) ($action['method'] ?? '');
        $url = (string) ($action['url'] ?? '');
        if ($method !== '' || $url !== '') {
            $line = trim($method.'  '.$url);
            foreach (self::wrap($line, $inner) as $wrapped) {
                $lines[] = $wrapped;
            }
            $lines[] = '';
        }

        $fields = $action['fields'] ?? [];
        if (is_array($fields) && $fields !== []) {
            $rows = [];
            foreach ($fields as $field) {
                if (! is_array($field)) {
                    continue;
                }
                $name = (string) ($field['name'] ?? '');
                $type = (string) ($field['type'] ?? '');
                $req = (string) ($field['required'] ?? '');
                $desc = (string) ($field['description'] ?? '');
                $rows[] = [$name, $type, $req, $desc];
            }
            foreach (self::asciiTable(['Field', 'Type', 'Req', 'Notes'], $rows, $inner) as $l) {
                $lines[] = $l;
            }
            $lines[] = '';
        }

        $submit = (string) ($action['submit'] ?? '');
        $tokenField = (string) ($action['token_field'] ?? '');
        if ($submit !== '') {
            $lines[] = 'Submit        '.$submit;
        }
        if ($tokenField !== '') {
            $lines[] = 'Token field   '.$tokenField;
        }

        $token = (string) ($action['token'] ?? '');
        if ($token !== '') {
            $lines[] = '';
            $lines[] = 'Token:';
            foreach (self::wrap($token, $inner) as $wrapped) {
                $lines[] = $wrapped;
            }
        }

        while ($lines !== [] && trim((string) end($lines)) === '') {
            array_pop($lines);
        }

        return ['lines' => $lines, 'after' => $after];
    }

    /** @param string[] $block @return array<string,mixed> */
    private static function parseAction(array $block): array
    {
        $method = $url = $submit = $tokenField = $token = null;
        $fields = [];
        $inFields = false;

        foreach ($block as $line) {
            $trim = trim($line);
            if ($trim === 'Fields:') {
                $inFields = true;
                continue;
            }
            if ($inFields && str_starts_with($line, '- ')) {
                $fields[] = self::parseField(substr($line, 2));
                continue;
            }
            $inFields = false;

            if (preg_match('/^Method:\s*(.*)$/u', $line, $m) === 1) {
                $method = $m[1];
            } elseif (preg_match('/^URL:\s*(.*)$/u', $line, $m) === 1) {
                $url = $m[1];
            } elseif (preg_match('/^Submit:\s*(.*)$/u', $line, $m) === 1) {
                $submit = $m[1];
            } elseif (preg_match('/^Token field:\s*(.*)$/u', $line, $m) === 1) {
                $tokenField = $m[1];
            } elseif (preg_match('/^Token:\s*(.*)$/u', $line, $m) === 1) {
                $token = $m[1];
            }
        }

        return [
            'method' => $method,
            'url' => $url,
            'fields' => $fields,
            'submit' => $submit,
            'token_field' => $tokenField,
            'token' => $token,
        ];
    }

    /** @return array{name:string,type:string,required:string,description:string} */
    private static function parseField(string $value): array
    {
        $name = $value;
        $type = '';
        $required = '';
        $description = '';
        if (preg_match('/^(.*?)\s+\(([^()]*)\):\s*(.*)$/u', $value, $m) === 1) {
            $name = $m[1];
            $meta = array_map('trim', explode(',', $m[2]));
            $type = $meta[0] ?? '';
            $required = $meta[1] ?? '';
            $description = self::describe($m[3]);
        }
        $required = match ($required) {
            'required' => 'yes',
            'optional' => 'no',
            default => $required,
        };

        return ['name' => $name, 'type' => $type, 'required' => $required, 'description' => $description];
    }

    private static function describe(string $value): string
    {
        $parts = explode('; ', $value);
        $label = (string) array_shift($parts);
        $extras = array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
        if ($extras === []) {
            return $label;
        }
        $extra = implode('; ', $extras);
        // keep options compact
        $extra = str_replace('options: ', '', $extra);
        if ($label === '') {
            return $extra;
        }
        if (str_contains($extra, '=')) {
            return $label === 'Method' ? $extra : $label.' ('.$extra.')';
        }
        return $label.' ('.$extra.')';
    }

    /** @param string[] $tableLines @return string[] */
    private static function renderTable(array $tableLines, int $inner): array
    {
        $rows = [];
        foreach ($tableLines as $line) {
            $line = trim($line);
            if ($line === '' || preg_match('/^\|?[\s:|-]+\|?$/', $line)) {
                // separator; keep as marker
                if (preg_match('/^\|?[\s:|-]+\|?$/', $line) && str_contains($line, '-')) {
                    $rows[] = '__sep__';
                }
                continue;
            }
            if (str_starts_with($line, '|')) {
                $line = trim($line, '|');
            }
            $cells = array_map(static fn (string $c): string => trim($c), explode('|', $line));
            $rows[] = $cells;
        }
        // remove sep markers but keep position? simple: render as ascii table
        $dataRows = array_values(array_filter($rows, static fn ($r) => $r !== '__sep__'));
        if ($dataRows === []) {
            return [];
        }
        $headers = array_map('strval', $dataRows[0]);
        $body = array_slice($dataRows, 1);
        $bodyRows = [];
        foreach ($body as $r) {
            $bodyRows[] = array_map('strval', is_array($r) ? $r : [$r]);
        }
        return self::asciiTable($headers, $bodyRows, $inner);
    }

    /**
     * @param string[] $headers
     * @param array<int,array<int,string>> $rows
     * @return string[]
     */
    private static function asciiTable(array $headers, array $rows, int $inner): array
    {
        $widths = [];
        foreach ($headers as $i => $h) {
            $widths[$i] = self::len($h);
        }
        foreach ($rows as $row) {
            foreach (array_values($row) as $i => $cell) {
                $widths[$i] = max($widths[$i] ?? 0, self::len((string) $cell));
            }
        }
        // shrink last column if too wide
        $total = array_sum($widths) + (3 * (max(count($widths) - 1, 0)));
        if ($total > $inner && count($widths) > 1) {
            $last = count($widths) - 1;
            $other = $total - $widths[$last];
            $widths[$last] = max(10, $inner - $other);
        }

        $format = static function (array $row) use ($widths): string {
            $cells = [];
            $last = count($widths) - 1;
            foreach (array_values($row) as $i => $cell) {
                $value = (string) $cell;
                $cells[] = $i === $last ? $value : self::pad($value, $widths[$i] ?? self::len($value));
            }
            return implode('  ', $cells); // two spaces for readability
        };

        $sep = [];
        foreach ($widths as $w) {
            $sep[] = str_repeat('─', $w);
        }
        $lines = [];
        $lines[] = $format($headers);
        $lines[] = implode('──', $sep);
        foreach ($rows as $row) {
            // wrap last cell if needed
            $last = count($widths) - 1;
            $rowVals = array_values($row);
            $lastVal = (string) ($rowVals[$last] ?? '');
            $maxLast = $widths[$last] ?? self::len($lastVal);
            if (self::len($lastVal) > $maxLast && $maxLast > 10) {
                $wrapped = self::wrap($lastVal, $maxLast);
                $rowVals[$last] = array_shift($wrapped) ?? '';
                $lines[] = $format($rowVals);
                foreach ($wrapped as $cont) {
                    $empty = array_fill(0, max(count($widths), 1), '');
                    $empty[$last] = $cont;
                    $lines[] = $format($empty);
                }
            } else {
                $lines[] = $format($row);
            }
        }
        return $lines;
    }

    /** @param string[] $lines @return string[] */
    private static function renderKeyValues(array $lines, int $inner): array
    {
        $pairs = [];
        $maxKey = 0;
        foreach ($lines as $line) {
            if (preg_match('/^([^:]+):\s*(.*)$/u', $line, $m) === 1) {
                $key = trim($m[1]);
                $val = trim($m[2]);
                $pairs[] = [$key, $val];
                $maxKey = max($maxKey, self::len($key));
            } else {
                $pairs[] = [null, $line];
            }
        }
        $maxKey = min($maxKey, 24);
        $out = [];
        foreach ($pairs as [$key, $val]) {
            if ($key === null) {
                foreach (self::wrap((string) $val, $inner) as $w) $out[] = $w;
                continue;
            }
            $prefix = self::pad($key, $maxKey).'  ';
            $avail = max(10, $inner - self::len($prefix));
            $wrapped = self::wrap((string) $val, $avail);
            $out[] = $prefix.(array_shift($wrapped) ?? '');
            foreach ($wrapped as $cont) {
                $out[] = str_repeat(' ', self::len($prefix)).$cont;
            }
        }
        return $out;
    }

    private static function isTableLine(string $line): bool
    {
        $line = trim($line);
        return str_starts_with($line, '|') && substr_count($line, '|') >= 2;
    }

    private static function isKeyValue(string $line): bool
    {
        if (str_starts_with(trim($line), '- ')) return false;
        if (str_starts_with(trim($line), '#')) return false;
        if (str_starts_with(trim($line), '[')) return false;
        return preg_match('/^[A-Za-z][^:]{0,40}:\s+\S/u', $line) === 1;
    }

    private static function boxTop(string $title, int $inner): string
    {
        $label = '─ '.$title.' ';
        $remaining = max(0, $inner + 2 - self::len($label));
        return '┌'.$label.str_repeat('─', $remaining).'┐';
    }

    /** @return string[] */
    private static function wrap(string $text, int $width): array
    {
        if ($text === '') return [''];
        if (self::len($text) <= $width) return [$text];
        $words = preg_split('/\s+/u', $text) ?: [$text];
        $lines = [];
        $current = '';
        foreach ($words as $word) {
            if ($word === '') continue;
            if ($current === '') {
                if (self::len($word) <= $width) {
                    $current = $word;
                } else {
                    // hard break long token
                    while (self::len($word) > $width) {
                        $lines[] = mb_substr($word, 0, $width, 'UTF-8');
                        $word = mb_substr($word, $width, null, 'UTF-8');
                    }
                    $current = $word;
                }
                continue;
            }
            $candidate = $current.' '.$word;
            if (self::len($candidate) <= $width) {
                $current = $candidate;
            } else {
                $lines[] = $current;
                if (self::len($word) <= $width) {
                    $current = $word;
                } else {
                    while (self::len($word) > $width) {
                        $lines[] = mb_substr($word, 0, $width, 'UTF-8');
                        $word = mb_substr($word, $width, null, 'UTF-8');
                    }
                    $current = $word;
                }
            }
        }
        if ($current !== '') $lines[] = $current;
        return $lines === [] ? [''] : $lines;
    }

    /** @param string[] $lines @return string[] */
    private static function trimBlankLines(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $line = (string) $line;
            if (trim($line) === '' && $out === []) continue;
            if (trim($line) === '' && trim((string) end($out)) === '') continue;
            $out[] = $line;
        }
        while ($out !== [] && trim((string) end($out)) === '') array_pop($out);
        return $out;
    }

    /** @param array<int,mixed> $lines @return array<int,mixed> */
    private static function trimMixedBlankLines(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $isBlank = is_string($line) && trim($line) === '';
            $prevBlank = $out !== [] && is_string(end($out)) && trim((string) end($out)) === '';
            if ($isBlank && ($out === [] || $prevBlank)) continue;
            $out[] = $line;
        }
        while ($out !== [] && is_string(end($out)) && trim((string) end($out)) === '') array_pop($out);
        return $out;
    }

    /** @param string[] $lines @return string[] */
    private static function trimTrailing(array $lines): array
    {
        while ($lines !== [] && trim((string) end($lines)) === '') array_pop($lines);
        return $lines;
    }

    /**
     * @param string[] $prelude
     * @param array<int,array{title:string,body:array<int,mixed>}> $sections
     */
    private static function measure(array $prelude, array $sections): int
    {
        $max = 62;
        foreach ($prelude as $line) {
            $max = max($max, min(self::len($line), 110));
        }
        foreach ($sections as $section) {
            $max = max($max, self::len((string) $section['title']) + 4);
            foreach ($section['body'] as $item) {
                if (is_array($item) && isset($item['__action__'])) {
                    $a = $item['__action__'];
                    $max = max($max, min(self::len(trim((string)($a['method'] ?? '').'  '.(string)($a['url'] ?? ''))), 110));
                    foreach (($a['fields'] ?? []) as $f) {
                        if (is_array($f)) {
                            $max = max($max, min(self::len((string)($f['name'] ?? '').' '.(string)($f['type'] ?? '').' '.(string)($f['description'] ?? '')) + 16, 110));
                        }
                    }
                    continue;
                }
                $max = max($max, min(self::len((string) $item), 110));
            }
        }
        return max(62, min($max, 110));
    }

    private static function len(string $value): int
    {
        return mb_strlen($value, 'UTF-8');
    }

    private static function pad(string $value, int $width): string
    {
        $len = self::len($value);
        if ($len >= $width) {
            return $value;
        }
        return $value.str_repeat(' ', $width - $len);
    }

    private static function center(string $value, int $width): string
    {
        $len = self::len($value);
        if ($len >= $width) return $value;
        $left = intdiv($width - $len, 2);
        $right = $width - $len - $left;
        return str_repeat(' ', $left).$value.str_repeat(' ', $right);
    }
}
