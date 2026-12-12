<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

use Traversable;

/**
 * Human side contract (reference human_props / human_text).
 *
 * The server resolves placeholders and formatters; Vue components render
 * from these props with {{ }} and never v-html, and never read .nyml
 * files. The payload is plain text, never markdown syntax or agent
 * escaping: template markdown is parsed FIRST, then data values are
 * inserted, so a name containing ** or [x](y) stays literal text. Data
 * values get no backslash or HTML-entity escaping (Vue escapes on
 * output); |raw values are also shown as text.
 *
 * A string without a link stays a string. A string with a link becomes a
 * list of segments [{text}, {text, href}, ...], href through the scheme
 * allowlist. This type instability (string|segments) is deliberate and
 * documented: render a string directly; iterate segments, emitting <a>
 * only when href is present.
 *
 * build() takes the PAGE node (e.g. $tree->get('show')), mirroring the
 * reference human_props(tree["show"], ...). Passing the whole file tree
 * walks every page node, with string keys prefixed by page name.
 */
final class HumanProps
{
    private const SENTINEL = "\x00%d\x00";

    private function __construct() {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array{routes?: array<string, string>|callable|null, strict?: bool, filename?: ?string, default_ttl?: ?int}  $options
     * @return array{strings: array<string, string|list<array{text: string, href?: string}>>,
     *               lists: array<string, array<string, mixed>>,
     *               forms: array<string, array<string, mixed>>}
     */
    public static function build(Node $treeOrPage, array $data, array $options = []): array
    {
        $routes = $options['routes'] ?? null;
        $strict = $options['strict'] ?? true;
        $filename = $options['filename'] ?? null;

        AudienceValidator::validate($treeOrPage, $filename);

        $strings = [];
        $lists = [];
        $forms = [];

        $plain = static fn (Node $node, mixed $item = null): string|array => self::plainValue(
            (string) $node->value,
            $data,
            $item,
            $strict,
            $node->line,
            $filename,
        );

        $isTruthy = static function (mixed $value): bool {
            if (is_bool($value)) {
                return $value;
            }
            if ($value === null || $value === '' || $value === [] || $value === 0 || $value === '0') {
                return false;
            }

            return true;
        };
        $resolveCond = static function (string $expr, array $data) use ($filename): mixed {
            $expr = trim($expr);
            if (str_starts_with($expr, ':')) {
                $path = substr($expr, 1);
                $val = TextRenderer::resolve($path, [$data], null, false, $filename);

                return $val;
            }
            $lower = strtolower($expr);

            return match ($lower) {
                'true','1','yes','on' => true, 'false','0','no','off','null','~','' => false, default => $expr
            };
        };
        $visible = static function (Node $child) use ($isTruthy, $resolveCond, $data): bool {
            if ($child->has('when')) {
                $when = $child->get('when');
                $v = $when?->isLeaf() ? $resolveCond((string) $when->value, $data) : true;
                if (! $isTruthy($v)) {
                    return false;
                }
            }
            if ($child->has('unless')) {
                $unless = $child->get('unless');
                $v = $unless?->isLeaf() ? $resolveCond((string) $unless->value, $data) : false;
                if ($isTruthy($v)) {
                    return false;
                }
            }

            return true;
        };

        $walk = static function (Node $node, string $prefix, ?string $owner) use (
            &$walk, &$strings, &$lists, &$forms, $plain, $data, $routes, $strict, $filename, $options, $visible
        ): void {
            // Audience blocks are transparent to key paths and file
            // position: human_only: content is included in place,
            // agent_only: is left out of human props entirely (text,
            // lists, and forms alike).
            foreach ($node->children as $key => $child) {
                if ($key === 'agent_only' || $key === 'when' || $key === 'unless') {
                    continue;
                }
                if ($key === 'human_only') {
                    $walk($child, $prefix, $owner);

                    continue;
                }
                if (! $visible($child)) {
                    continue;
                }
                $path = $prefix !== '' ? "{$prefix}.{$key}" : $key;
                if ($child->isLeaf()) {
                    $strings[$path] = $plain($child);
                } elseif ($key === 'form') {
                    $resolved = FormResolver::resolve($child, $data, [
                        'routes' => $routes,
                        'strict' => $strict,
                        'filename' => $filename,
                        'default_ttl' => $options['default_ttl'] ?? null,
                    ]);
                    $forms[$owner ?? 'form'] = [
                        'url' => $resolved['url'],
                        'method' => $resolved['method'],
                        'fields' => array_map(
                            static fn (array $field): array => self::humanField($field, $data, $strict, $filename),
                            $resolved['fields'],
                        ),
                        'submit' => self::plainValue(
                            $resolved['submit_template'],
                            $data,
                            null,
                            $strict,
                            null,
                            $filename,
                        ),
                        'agent' => $resolved['agent'],
                    ];
                } elseif ($child->has('each')) {
                    $source = $data[$key] ?? null;
                    $items = self::items($source);
                    $entry = [];
                    if ($child->has('heading')) {
                        $entry['heading'] = $plain($child->get('heading'));
                    }
                    $eachNode = $child->get('each');
                    $entry['items'] = array_map(
                        static fn (mixed $item): string|array => $plain($eachNode, $item),
                        $items,
                    );
                    if ($items === [] && $child->has('empty')) {
                        $entry['empty'] = $plain($child->get('empty'));
                    }
                    $pagination = self::pagination($source);
                    if ($pagination !== null || $child->has('pagination')) {
                        $entry['pagination'] = self::paginationProps($child->get('pagination'), $pagination, $data, $strict, $filename, $plain);
                    }
                    $lists[$key] = $entry;
                } else {
                    $walk($child, $path, $key);
                }
            }
        };

        $walk($treeOrPage, '', null);

        return ['strings' => $strings, 'lists' => $lists, 'forms' => $forms];
    }

    /**
     * Human side lookup like a lang string, e.g. text($tree, 'show.help',
     * $data) on the whole file tree. Audience blocks are transparent:
     * 'show.help' finds the human help whether it is shared or inside
     * human_only:; agent_only: content is not visible here.
     * Returns string, or a segment list when the template has a link.
     *
     * Options: item, strict, filename.
     *
     * @param  array<string, mixed>  $data
     * @param  array{item?: mixed, strict?: bool, filename?: ?string}  $options
     * @return string|list<array{text: string, href?: string}>
     */
    public static function text(Node $tree, string $dottedKey, array $data, array $options = []): string|array
    {
        $strict = $options['strict'] ?? true;
        $filename = $options['filename'] ?? null;
        AudienceValidator::validate($tree, $filename);
        $node = self::findHuman($tree, explode('.', $dottedKey));
        if ($node->isBlock()) {
            throw new NymlError("'{$dottedKey}' is a block, not a text value", $node->line, $filename);
        }

        return self::plainValue(
            (string) $node->value,
            $data,
            $options['item'] ?? null,
            $strict,
            $node->line,
            $filename,
        );
    }

    /**
     * Resolve one template to plain text or link segments. Template
     * markdown is parsed first; data values are sentinel-protected while
     * markers are stripped, then restored literally.
     *
     * @param  array<string, mixed>  $data
     * @return string|list<array{text: string, href?: string}>
     */
    public static function plainValue(
        string $template,
        array $data,
        mixed $item,
        bool $strict,
        ?int $line,
        ?string $filename,
    ): string|array {
        $values = [];
        $protect = static function (array $m) use (&$values, $data, $item, $strict, $line, $filename): string {
            if (($m['escape'] ?? null) !== null && $m['escape'] !== '') {
                return ':';
            }
            $pre = $m['pre'] ?? '';
            // Render just this placeholder, unescaped, via TextRenderer on
            // a synthetic string so formatter/strict rules stay identical.
            $rendered = substr(TextRenderer::render(' '.substr($m[0], strlen($pre)), $data, [
                'item' => $item,
                'strict' => $strict,
                'line' => $line,
                'filename' => $filename,
                'escape_values' => false,
            ]), 1);
            $values[] = $rendered;

            return $pre.sprintf(self::SENTINEL, count($values) - 1);
        };

        $protectedLines = [];
        foreach (explode("\n", $template) as $textLine) {
            $pattern = str_starts_with(ltrim($textLine), '|')
                ? TextRenderer::tablePattern()
                : TextRenderer::pattern();
            $protected = preg_replace_callback(
                $pattern,
                $protect,
                $textLine,
                -1,
                $count,
                PREG_UNMATCHED_AS_NULL,
            );
            if ($protected === null) {
                throw new NymlError('could not render text (invalid UTF-8?)', $line, $filename);
            }
            $protectedLines[] = $protected;
        }
        $text = implode("\n", $protectedLines);

        // Strip template markdown markers (data is sentinel-protected).
        $text = preg_replace('/(*UCP)^#{1,6}\s+/mu', '', $text) ?? $text;
        $text = preg_replace('/(*UCP)^-\s+/mu', '', $text) ?? $text;
        $text = preg_replace('/\*\*([^*]+)\*\*/u', '$1', $text) ?? $text;
        $text = preg_replace('/__([^_]+)__/u', '$1', $text) ?? $text;
        $text = preg_replace('/(*UCP)(?<!\w)\*([^*\n]+)\*(?!\w)/u', '$1', $text) ?? $text;
        $text = preg_replace('/(*UCP)(?<!\w)_([^_\n]+)_(?!\w)/u', '$1', $text) ?? $text;
        $text = preg_replace('/~~([^~]+)~~/u', '$1', $text) ?? $text;
        $text = preg_replace('/`([^`]+)`/u', '$1', $text) ?? $text;

        $restore = static fn (string $chunk): string => preg_replace_callback(
            '/\x00(\d+)\x00/',
            static fn (array $m): string => $values[(int) $m[1]],
            $chunk,
        ) ?? $chunk;

        if (! preg_match_all('/(*UCP)\[([^\]]+)\]\(((?:[^()\s]|\([^)]*\))*)\)/u', $text, $links, PREG_OFFSET_CAPTURE)) {
            return $restore($text);
        }

        $segments = [];
        $pos = 0;
        foreach ($links[0] as $idx => [$full, $start]) {
            if ($start > $pos) {
                $segments[] = ['text' => $restore(substr($text, $pos, $start - $pos))];
            }
            $segments[] = [
                'text' => $restore($links[1][$idx][0]),
                'href' => SafeUrl::sanitize($restore($links[2][$idx][0])),
            ];
            $pos = $start + strlen($full);
        }
        if ($pos < strlen($text)) {
            $segments[] = ['text' => $restore(substr($text, $pos))];
        }

        return array_values(array_filter(
            $segments,
            static fn (array $seg): bool => ($seg['text'] ?? '') !== '' || isset($seg['href']),
        ));
    }

    /** @param list<string> $parts */
    private static function findHuman(Node $node, array $parts): Node
    {
        if ($parts === []) {
            return $node;
        }
        if ($node->isLeaf()) {
            throw new NymlError("key '{$parts[0]}' not found");
        }
        $part = $parts[0];
        $rest = array_slice($parts, 1);
        if ($node->has($part) && ! isset(Nyml::AUDIENCE_BLOCKS[$part])) {
            return self::findHuman($node->get($part), $rest);
        }
        $humanBlock = $node->get('human_only');
        if ($humanBlock !== null && $humanBlock->isBlock() && $humanBlock->has($part)) {
            return self::findHuman($humanBlock->get($part), $rest);
        }

        throw new NymlError("key '{$part}' not found");
    }

    /**
     * @param  array<string, mixed>  $field  resolved field
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function humanField(array $field, array $data, bool $strict, ?string $filename): array
    {
        $out = [
            'name' => $field['name'],
            'label' => self::plainValue($field['label_template'], $data, null, $strict, null, $filename),
            'type' => $field['type'],
            'required' => $field['required'],
        ];
        foreach (['placeholder', 'default', 'help', 'min', 'max', 'step', 'rows', 'cols', 'pattern', 'autocomplete', 'accept', 'inputmode'] as $attr) {
            if (isset($field[$attr])) {
                $out[$attr] = $field[$attr];
            }
        }
        if (isset($field['options'])) {
            $out['options'] = array_map(
                static fn (array $opt): array => [
                    'value' => $opt['value'],
                    'label' => self::plainValue($opt['label_template'], $data, null, $strict, null, $filename),
                ],
                $field['options'],
            );
        }

        return $out;
    }

    /**
     * each: items from page data. Reference: data.get(key) or [] — a
     * missing/empty/falsy value means no items. Lists keep their items;
     * Traversable (e.g. a Laravel Collection) is materialised.
     *
     * @return list<mixed>
     */
    public static function items(mixed $value): array
    {
        if ($value instanceof Traversable && ! is_array($value)) {
            $value = iterator_to_array($value);
        }
        if (is_array($value)) {
            if (isset($value['items']) && is_array($value['items']) && self::looksLikePaginator($value)) {
                return array_values($value['items']);
            }
            if (isset($value['data']) && is_array($value['data']) && self::looksLikePaginator($value)) {
                return array_values($value['data']);
            }
            if ($value === []) {
                return [];
            }
            // plain list/map: if associative paginator-like, don't treat as rows
            if (self::looksLikePaginator($value)) {
                return [];
            }

            return array_values($value);
        }

        return [];
    }

    private static function paginationProps(?Node $node, ?array $pagination, array $data, bool $strict, ?string $filename, callable $plain): array
    {
        $out = is_array($pagination) ? $pagination : [];
        if (! $node instanceof Node) {
            return $out;
        }
        foreach ($node->children as $key => $child) {
            if ($child->isLeaf()) {
                $out[$key] = self::plainValue((string) $child->value, $data, ['pagination' => $out], $strict, $child->line, $filename);
            }
        }

        return $out;
    }

    public static function pagination(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        if (isset($value['pagination']) && is_array($value['pagination'])) {
            return $value['pagination'];
        }
        if (isset($value['meta']) && is_array($value['meta']) && (isset($value['data']) || isset($value['links']))) {
            $meta = $value['meta'];

            return [
                'current_page' => $meta['current_page'] ?? null,
                'last_page' => $meta['last_page'] ?? null,
                'per_page' => $meta['per_page'] ?? null,
                'total' => $meta['total'] ?? null,
                'from' => $meta['from'] ?? null,
                'to' => $meta['to'] ?? null,
                'prev_url' => $value['links']['prev'] ?? null,
                'next_url' => $value['links']['next'] ?? null,
            ];
        }

        return null;
    }

    private static function looksLikePaginator(array $value): bool
    {
        return isset($value['pagination']) || (isset($value['data']) && (isset($value['links']) || isset($value['meta']) || isset($value['current_page'])));
    }
}
