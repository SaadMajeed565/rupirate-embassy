<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

/**
 * Long-form content compiler: human-written body content (blog posts,
 * CMS pages) is data, not template, so it must never reach agent output
 * as one trusted |raw variable. Markdown, HTML (rich-text editors), and
 * block arrays (block editors) all compile to the same typed blocks,
 * which render to sanitized agent markdown.
 *
 * Sanitizing rules, applied once here so every input format is equal:
 *  - raw HTML, scripts, event handlers, and form controls are dropped;
 *  - link/image URLs go through the SafeUrl allowlist;
 *  - headings are demoted one level so content cannot fake the page H1;
 *  - plain text is markdown-escaped, so content cannot spoof Embassy
 *    structure (notably a fake [Action] form block) while intended
 *    emphasis, links, and code survive.
 *
 * Normalized block shapes (assoc arrays):
 *   heading   {type, level, text}          text is sanitized inline markdown
 *   paragraph {type, text}
 *   list      {type, ordered, items}       items: list of {text, items, ordered}
 *   quote     {type, blocks}               nested normalized blocks
 *   code      {type, language, text}       text is literal code
 *   image     {type, url, alt, caption}
 *   table     {type, headers, rows}        cells are sanitized inline markdown
 *   divider   {type}
 *
 * This is a deliberately small hand-rolled subset (no new dependency):
 * common editor output, not full CommonMark/HTML5. Unsupported
 * constructs degrade to escaped paragraph text, never to raw passthrough.
 */
final class Content
{
    private const MAX_INPUT_BYTES = 2_000_000;

    private const MAX_BLOCKS = 2000;

    private const MAX_DEPTH = 32;

    /** Tags whose whole subtree is dropped, contents included. */
    private const DROP_TAGS = [
        'script', 'style', 'iframe', 'object', 'embed', 'form', 'input',
        'button', 'select', 'textarea', 'svg', 'math', 'video', 'audio',
        'source', 'link', 'meta', 'head', 'title', 'noscript', 'template',
        'canvas', 'map', 'base',
    ];

    private function __construct() {}

    // ------------------------------------------------------------------
    // Public API
    // ------------------------------------------------------------------

    /** @return list<array<string, mixed>> normalized blocks */
    public static function fromMarkdown(string $markdown): array
    {
        self::assertSize($markdown);

        return self::parseMarkdown($markdown);
    }

    /** @return list<array<string, mixed>> normalized blocks */
    public static function fromHtml(string $html): array
    {
        self::assertSize($html);

        return self::htmlBlocks(self::parseHtml($html));
    }

    /**
     * Block-editor input: a list of blocks, an Editor.js {blocks: [...]},
     * a TipTap/ProseMirror {type: doc, content: [...]}, a BlockNote list,
     * or any of those as a JSON string.
     *
     * @return list<array<string, mixed>> normalized blocks
     */
    public static function fromBlocks(mixed $input): array
    {
        if (is_string($input)) {
            self::assertSize($input);
            $decoded = json_decode($input, true);
            if (! is_array($decoded)) {
                throw new NymlError('blocks content must be an array or a JSON array/object string');
            }
            $input = $decoded;
        }
        if (is_object($input)) {
            $input = json_decode((string) json_encode($input), true);
        }
        if (! is_array($input)) {
            throw new NymlError('blocks content must be an array or a JSON array/object string');
        }

        return self::normalizeBlocks($input, 0);
    }

    /**
     * Render normalized blocks to sanitized agent markdown. Headings are
     * demoted here (not at compile time) so block data stays faithful.
     *
     * @param  list<array<string, mixed>>  $blocks
     */
    public static function renderMarkdown(array $blocks): string
    {
        $parts = [];
        foreach ($blocks as $block) {
            $rendered = self::renderBlock($block);
            if ($rendered !== '') {
                $parts[] = $rendered;
            }
        }

        return implode("\n\n", $parts);
    }

    /**
     * Plain-text rendering for human props: same structure, no markdown
     * syntax, links reduced to their label text.
     *
     * @param  list<array<string, mixed>>  $blocks
     */
    public static function renderPlain(array $blocks): string
    {
        $parts = [];
        foreach ($blocks as $block) {
            $rendered = self::renderBlockPlain($block);
            if ($rendered !== '') {
                $parts[] = $rendered;
            }
        }

        return implode("\n\n", $parts);
    }

    /** Markdown string in, sanitized agent markdown out. */
    public static function markdown(string $markdown): string
    {
        return self::renderMarkdown(self::fromMarkdown($markdown));
    }

    /** HTML string in, sanitized agent markdown out. */
    public static function html(string $html): string
    {
        return self::renderMarkdown(self::fromHtml($html));
    }

    /** Block input in, sanitized agent markdown out. */
    public static function blocks(mixed $input): string
    {
        return self::renderMarkdown(self::fromBlocks($input));
    }

    private static function assertSize(string $input): void
    {
        if (strlen($input) > self::MAX_INPUT_BYTES) {
            throw new NymlError('content exceeds the '.self::MAX_INPUT_BYTES.' byte limit');
        }
    }

    // ------------------------------------------------------------------
    // Rendering normalized blocks
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $block */
    private static function renderBlock(array $block): string
    {
        return match ($block['type'] ?? null) {
            'heading' => str_repeat('#', min(6, max(2, (int) ($block['level'] ?? 2) + 1)))
                .' '.trim((string) ($block['text'] ?? '')),
            'paragraph' => self::guardLineStart(trim((string) ($block['text'] ?? ''))),
            'list' => self::renderList($block['items'] ?? [], (bool) ($block['ordered'] ?? false), 0),
            'quote' => self::renderQuote($block['blocks'] ?? []),
            'code' => self::renderCode((string) ($block['text'] ?? ''), (string) ($block['language'] ?? '')),
            'image' => self::renderImage($block),
            'table' => self::renderTable($block),
            'divider' => '---',
            default => '',
        };
    }

    /** @param array<string, mixed> $block */
    private static function renderBlockPlain(array $block): string
    {
        return match ($block['type'] ?? null) {
            'heading', 'paragraph' => self::inlinePlain((string) ($block['text'] ?? '')),
            'list' => self::renderListPlain($block['items'] ?? [], (bool) ($block['ordered'] ?? false), 0),
            'quote' => self::renderPlain(is_array($block['blocks'] ?? null) ? $block['blocks'] : []),
            'code' => rtrim((string) ($block['text'] ?? ''), "\n"),
            'image' => trim((string) ($block['caption'] ?? '')) !== ''
                ? self::inlinePlain((string) $block['caption'])
                : self::inlinePlain((string) ($block['alt'] ?? '')),
            'table' => self::renderTablePlain($block),
            'divider' => '',
            default => '',
        };
    }

    /** @param list<mixed> $items */
    private static function renderList(array $items, bool $ordered, int $depth): string
    {
        $lines = [];
        foreach (array_values($items) as $i => $item) {
            if (! is_array($item)) {
                continue;
            }
            $marker = $ordered ? ($i + 1).'.' : '-';
            $lines[] = str_repeat('  ', $depth).$marker.' '.trim((string) ($item['text'] ?? ''));
            if (! empty($item['items']) && is_array($item['items'])) {
                $lines[] = self::renderList($item['items'], (bool) ($item['ordered'] ?? false), $depth + 1);
            }
        }

        return implode("\n", array_filter($lines, static fn (string $l): bool => trim($l) !== ''));
    }

    /** @param list<mixed> $items */
    private static function renderListPlain(array $items, bool $ordered, int $depth): string
    {
        $lines = [];
        foreach (array_values($items) as $i => $item) {
            if (! is_array($item)) {
                continue;
            }
            $marker = $ordered ? ($i + 1).'.' : '-';
            $lines[] = str_repeat('  ', $depth).$marker.' '.self::inlinePlain((string) ($item['text'] ?? ''));
            if (! empty($item['items']) && is_array($item['items'])) {
                $lines[] = self::renderListPlain($item['items'], (bool) ($item['ordered'] ?? false), $depth + 1);
            }
        }

        return implode("\n", $lines);
    }

    /** @param list<mixed> $blocks */
    private static function renderQuote(array $blocks): string
    {
        $inner = self::renderMarkdown(array_values(array_filter($blocks, 'is_array')));
        if ($inner === '') {
            return '';
        }

        return implode("\n", array_map(
            static fn (string $line): string => $line === '' ? '>' : '> '.$line,
            explode("\n", $inner),
        ));
    }

    private static function renderCode(string $text, string $language): string
    {
        $language = preg_match('/^[a-zA-Z0-9+#._-]{1,30}$/', trim($language)) ? trim($language) : '';
        $text = rtrim(str_replace(["\r\n", "\r"], "\n", $text), "\n");
        // Fence must be longer than any backtick run inside the code.
        $longest = 0;
        if (preg_match_all('/`+/', $text, $m)) {
            foreach ($m[0] as $run) {
                $longest = max($longest, strlen($run));
            }
        }
        $fence = str_repeat('`', max(3, $longest + 1));

        return $fence.$language."\n".$text."\n".$fence;
    }

    /** @param array<string, mixed> $block */
    private static function renderImage(array $block): string
    {
        $url = SafeUrl::sanitize($block['url'] ?? '');
        $alt = trim((string) ($block['alt'] ?? ''));
        $out = '!['.$alt.']('.$url.')';
        $caption = trim((string) ($block['caption'] ?? ''));
        if ($caption !== '' && $caption !== $alt) {
            $out .= "\n\n*".$caption.'*';
        }

        return $out;
    }

    /** @param array<string, mixed> $block */
    private static function renderTable(array $block): string
    {
        $headers = array_values(array_map('strval', is_array($block['headers'] ?? null) ? $block['headers'] : []));
        $rows = is_array($block['rows'] ?? null) ? $block['rows'] : [];
        if ($headers === [] && $rows !== []) {
            $first = array_values((array) $rows[0]);
            $headers = array_fill(0, count($first), '');
        }
        if ($headers === []) {
            return '';
        }
        $cell = static fn (mixed $c): string => str_replace("\n", ' ', trim((string) $c));
        $lines = [
            '| '.implode(' | ', array_map($cell, $headers)).' |',
            '| '.implode(' | ', array_fill(0, count($headers), '---')).' |',
        ];
        foreach ($rows as $row) {
            $cells = array_values(array_map($cell, (array) $row));
            $cells = array_pad(array_slice($cells, 0, count($headers)), count($headers), '');
            $lines[] = '| '.implode(' | ', $cells).' |';
        }

        return implode("\n", $lines);
    }

    /** @param array<string, mixed> $block */
    private static function renderTablePlain(array $block): string
    {
        $lines = [];
        $headers = is_array($block['headers'] ?? null) ? $block['headers'] : [];
        if ($headers !== []) {
            $lines[] = implode(' | ', array_map(
                static fn (mixed $c): string => self::inlinePlain((string) $c),
                $headers,
            ));
        }
        foreach (is_array($block['rows'] ?? null) ? $block['rows'] : [] as $row) {
            $lines[] = implode(' | ', array_map(
                static fn (mixed $c): string => self::inlinePlain((string) $c),
                (array) $row,
            ));
        }

        return implode("\n", $lines);
    }

    /**
     * A paragraph must not open with block structure the compiler did not
     * intend (heading, list, quote, table, fence, fake [Action] label).
     */
    private static function guardLineStart(string $text): string
    {
        if ($text !== '' && preg_match('/^(#{1,6}\s|[-*+]\s|>\s?|\||\d+[.)]\s|~~~|```|\[)/u', $text) === 1) {
            return '\\'.$text;
        }

        return $text;
    }

    // ------------------------------------------------------------------
    // Inline rendering (sanitized inline markdown)
    // ------------------------------------------------------------------

    /**
     * Escape plain text for inline markdown. Brackets are always escaped
     * so author text can never open a link or a fake [Action] label.
     */
    private static function escapeText(string $text): string
    {
        $text = str_replace(['\\', '`', '[', ']', '*', '~', '|', '<', '>'], [
            '\\\\', '\\`', '\\[', '\\]', '\\*', '\\~', '\\|', '&lt;', '&gt;',
        ], $text);
        // Underscore emphasis only counts at word boundaries in
        // CommonMark; escaping those keeps snake_case readable.
        $text = preg_replace('/(?<![\p{L}\p{N}])_|_(?![\p{L}\p{N}])/u', '\\_', $text) ?? $text;
        // A token field name in prose must not read as a form field.
        $text = str_replace('_embassy_token', '_embassy\\_token', $text);

        return $text;
    }

    /** Strip sanitized inline markdown back to plain text. */
    private static function inlinePlain(string $inline): string
    {
        $text = preg_replace('/!\[((?:\\\\.|[^\]])*)\]\([^)]*\)/u', '$1', $inline) ?? $inline;
        $text = preg_replace('/\[((?:\\\\.|[^\]])*)\]\([^)]*\)/u', '$1', $text) ?? $text;
        $text = preg_replace('/(\*\*|__)(.+?)\1/u', '$2', $text) ?? $text;
        $text = preg_replace('/~~(.+?)~~/u', '$1', $text) ?? $text;
        $text = preg_replace('/(?<!\w)\*([^*\n]+)\*(?!\w)/u', '$1', $text) ?? $text;
        $text = preg_replace('/`([^`]+)`/u', '$1', $text) ?? $text;
        $text = str_replace(['&lt;', '&gt;', '&amp;'], ['<', '>', '&'], $text);

        return trim(stripcslashes($text));
    }

    /**
     * Parse inline markdown (emphasis, code, links, images, autolinks)
     * into sanitized inline markdown. Inline HTML is converted first:
     * allowed formatting tags become markdown, everything else is
     * stripped with script-like contents removed.
     *
     * @param  array<string, string>  $refs  link reference definitions
     */
    private static function inlineMarkdown(string $text, array $refs = []): string
    {
        $text = self::inlineHtmlToMarkdown($text);

        $out = '';
        $len = strlen($text);
        $i = 0;
        $plain = '';
        $flush = static function () use (&$out, &$plain): void {
            if ($plain !== '') {
                $out .= self::escapeText(html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $plain = '';
            }
        };

        while ($i < $len) {
            $rest = substr($text, $i);

            // Backslash escape in source: literal next character.
            if ($rest[0] === '\\' && $i + 1 < $len && str_contains('\\`*_{}[]()#+-.!|~<>', $text[$i + 1])) {
                $plain .= $text[$i + 1];
                $i += 2;
                continue;
            }
            // Code span (one or more backticks).
            if (preg_match('/^(`+)(.+?)\1/s', $rest, $m) && ! str_contains($m[2], "\n\n")) {
                $flush();
                $code = trim(str_replace("\n", ' ', $m[2]));
                $fence = str_contains($code, '`') ? '``' : '`';
                $pad = str_starts_with($code, '`') || str_ends_with($code, '`') ? ' ' : '';
                $out .= $fence.$pad.$code.$pad.$fence;
                $i += strlen($m[0]);
                continue;
            }
            // Image / link, inline or reference style.
            $inlineLink = preg_match('/^(!?)\[((?:\\\\.|[^\]])*)\]\(\s*((?:[^()\s]|\([^)]*\))+)(?:\s+"[^"]*")?\s*\)/', $rest, $m);
            $refLink = $inlineLink ? 0 : preg_match('/^(!?)\[((?:\\\\.|[^\]])*)\]\[([^\]]*)\]/', $rest, $m2);
            if ($inlineLink || $refLink) {
                $isRef = (bool) $refLink;
                $match = $isRef ? $m2 : $m;
                $url = $isRef
                    ? ($refs[strtolower(trim($match[3] !== '' ? $match[3] : $match[2]))] ?? null)
                    : $match[3];
                if ($url !== null) {
                    $flush();
                    $label = self::inlineMarkdown(stripcslashes($match[2]), $refs);
                    $safe = SafeUrl::sanitize(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    if ($match[1] === '!') {
                        $out .= '!['.self::inlinePlain($label).']('.$safe.')';
                    } else {
                        // A link labelled like an Embassy action is a spoof.
                        if (preg_match('/^\[?\s*action\s*\]?$/i', self::inlinePlain($label))) {
                            $label = '\\[Action\\]';
                        }
                        $out .= '['.$label.']('.$safe.')';
                    }
                    $i += strlen($match[0]);
                    continue;
                }
            }
            // Autolink <https://...> or <mail@example.com>.
            if (preg_match('/^<((?:https?|mailto|tel):[^>\s]+|[^>\s@]+@[^>\s@]+\.[^>\s@]+)>/i', $rest, $m)) {
                $flush();
                $url = str_contains($m[1], ':') ? $m[1] : 'mailto:'.$m[1];
                $out .= '['.self::escapeText($m[1]).']('.SafeUrl::sanitize($url).')';
                $i += strlen($m[0]);
                continue;
            }
            // Emphasis: **bold**, __bold__, ~~strike~~, *italic*, _italic_.
            $emphasis = null;
            foreach ([['**', '**'], ['__', '**'], ['~~', '~~'], ['*', '*'], ['_', '*']] as [$open, $wrap]) {
                if (str_starts_with($rest, $open)) {
                    $close = strpos($rest, $open, strlen($open));
                    if ($close !== false && $close > strlen($open)) {
                        $inner = substr($rest, strlen($open), $close - strlen($open));
                        if (! str_contains($inner, "\n\n") && trim($inner) !== ''
                            && ! str_starts_with($inner, ' ') && ! str_ends_with($inner, ' ')) {
                            $emphasis = [$wrap, $inner, $close + strlen($open)];
                            break;
                        }
                    }
                }
            }
            if ($emphasis !== null) {
                $flush();
                $out .= $emphasis[0].self::inlineMarkdown($emphasis[1], $refs).$emphasis[0];
                $i += $emphasis[2];
                continue;
            }

            $plain .= $rest[0];
            $i++;
        }
        $flush();

        return trim(preg_replace('/[ \t]+/', ' ', $out) ?? $out);
    }

    /**
     * Convert allowed inline HTML formatting to markdown markers and
     * strip every other tag. Script-like element contents are removed
     * entirely; event-handler attributes never survive because no
     * attribute is copied except href/src/alt, which are re-validated.
     */
    private static function inlineHtmlToMarkdown(string $text): string
    {
        if (! str_contains($text, '<')) {
            return $text;
        }
        // Protect code spans: tags inside backticks are literal text.
        $codes = [];
        $text = preg_replace_callback('/(`+)(.+?)\1/s', static function (array $m) use (&$codes): string {
            $codes[] = $m[0];

            return "\x00".(count($codes) - 1)."\x00";
        }, $text) ?? $text;

        $drop = implode('|', self::DROP_TAGS);
        $text = preg_replace('#<('.$drop.')\b[^>]*>.*?</\1\s*>#is', '', $text) ?? $text;
        $text = preg_replace('#</?('.$drop.')\b[^>]*/?>#i', '', $text) ?? $text;

        $text = preg_replace_callback(
            '#<a\b([^>]*)>(.*?)</a\s*>#is',
            static function (array $m): string {
                $href = self::htmlAttr($m[1], 'href') ?? '#';
                $label = trim(strip_tags($m[2]));

                return '['.$label.']('.SafeUrl::sanitize(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8')).')';
            },
            $text,
        ) ?? $text;
        $text = preg_replace_callback(
            '#<img\b([^>]*)/?>#is',
            static function (array $m): string {
                $src = self::htmlAttr($m[1], 'src') ?? '#';
                $alt = self::htmlAttr($m[1], 'alt') ?? '';

                return '!['.trim(strip_tags($alt)).']('.SafeUrl::sanitize(html_entity_decode($src, ENT_QUOTES | ENT_HTML5, 'UTF-8')).')';
            },
            $text,
        ) ?? $text;
        foreach ([
            '#<(strong|b)\b[^>]*>(.*?)</\1\s*>#is' => '**$2**',
            '#<(em|i)\b[^>]*>(.*?)</\1\s*>#is' => '*$2*',
            '#<(s|del|strike)\b[^>]*>(.*?)</\1\s*>#is' => '~~$2~~',
            '#<code\b[^>]*>(.*?)</code\s*>#is' => '`$1`',
            '#<br\s*/?>#i' => "\n",
        ] as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }
        // Any remaining tag is stripped, its text kept.
        $text = preg_replace('#</?[a-zA-Z][^>]*>#', '', $text) ?? $text;
        $text = preg_replace('/<!--.*?-->/s', '', $text) ?? $text;

        return preg_replace_callback(
            '/\x00(\d+)\x00/',
            static fn (array $m): string => $codes[(int) $m[1]] ?? '',
            $text,
        ) ?? $text;
    }

    /** Read one attribute from a raw HTML attribute string. */
    private static function htmlAttr(string $attrs, string $name): ?string
    {
        if (preg_match('/\b'.preg_quote($name, '/').'\s*=\s*"([^"]*)"/i', $attrs, $m)
            || preg_match("/\\b".preg_quote($name, '/')."\\s*=\\s*'([^']*)'/i", $attrs, $m)
            || preg_match('/\b'.preg_quote($name, '/').'\s*=\s*([^\s>]+)/i', $attrs, $m)) {
            return $m[1];
        }

        return null;
    }

    /** Plain author text (block-editor text nodes) to inline markdown. */
    private static function inlinePlainText(string $text): string
    {
        if (preg_match('/<[a-zA-Z][^>]*>/', $text)) {
            return self::inlineMarkdown($text);
        }

        return trim(self::escapeText(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    // ------------------------------------------------------------------
    // Markdown -> blocks
    // ------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    private static function parseMarkdown(string $markdown): array
    {
        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
        // Drop script-like HTML blocks before line parsing.
        $drop = implode('|', self::DROP_TAGS);
        $markdown = preg_replace('#<('.$drop.')\b[^>]*>.*?</\1\s*>#is', '', $markdown) ?? $markdown;
        $lines = explode("\n", $markdown);

        // Link reference definitions: [id]: url "title"
        $refs = [];
        foreach ($lines as $idx => $line) {
            if (preg_match('/^\s{0,3}\[([^\]]+)\]:\s*(\S+)(?:\s+"[^"]*")?\s*$/', $line, $m)) {
                $refs[strtolower(trim($m[1]))] = trim($m[2], '<>');
                $lines[$idx] = '';
            }
        }

        $blocks = [];
        $i = 0;
        $count = count($lines);
        while ($i < $count && count($blocks) < self::MAX_BLOCKS) {
            $line = $lines[$i];
            $trim = trim($line);
            if ($trim === '') {
                $i++;
                continue;
            }

            // Fenced code.
            if (preg_match('/^\s{0,3}(```+|~~~+)\s*([a-zA-Z0-9+#._-]*)\s*$/', $line, $m)) {
                $fence = $m[1];
                $body = [];
                $i++;
                while ($i < $count && ! preg_match('/^\s{0,3}'.preg_quote($fence[0], '/').'{'.strlen($fence).',}\s*$/', $lines[$i])) {
                    $body[] = $lines[$i];
                    $i++;
                }
                $i++; // closing fence (or EOF)
                $blocks[] = ['type' => 'code', 'language' => $m[2], 'text' => implode("\n", $body)];
                continue;
            }

            // ATX heading.
            if (preg_match('/^\s{0,3}(#{1,6})\s+(.*?)\s*#*\s*$/', $line, $m)) {
                $blocks[] = [
                    'type' => 'heading',
                    'level' => strlen($m[1]),
                    'text' => self::inlineMarkdown($m[2], $refs),
                ];
                $i++;
                continue;
            }

            // Thematic break.
            if (preg_match('/^\s{0,3}([-*_])(?:\s*\1){2,}\s*$/', $line)) {
                $blocks[] = ['type' => 'divider'];
                $i++;
                continue;
            }

            // Blockquote: collect, strip markers, compile recursively.
            if (preg_match('/^\s{0,3}>/', $line)) {
                $inner = [];
                while ($i < $count && (preg_match('/^\s{0,3}>\s?(.*)$/', $lines[$i], $m) || trim($lines[$i]) !== '' && $inner !== [] && ! self::startsBlock($lines[$i]))) {
                    $inner[] = $m[1] ?? $lines[$i];
                    $i++;
                    if ($i < $count && trim($lines[$i]) === '') {
                        break;
                    }
                }
                $innerBlocks = self::parseMarkdown(implode("\n", $inner));
                if ($innerBlocks !== []) {
                    $blocks[] = ['type' => 'quote', 'blocks' => $innerBlocks];
                }
                continue;
            }

            // Table: header row + separator row.
            if (str_contains($line, '|') && $i + 1 < $count
                && preg_match('/^\s*\|?[\s:|-]+\|?\s*$/', $lines[$i + 1])
                && str_contains($lines[$i + 1], '-')) {
                $headers = array_map(
                    static fn (string $c): string => self::inlineMarkdown($c, $refs),
                    self::splitTableRow($line),
                );
                $i += 2;
                $rows = [];
                while ($i < $count && trim($lines[$i]) !== '' && str_contains($lines[$i], '|')) {
                    $rows[] = array_map(
                        static fn (string $c): string => self::inlineMarkdown($c, $refs),
                        self::splitTableRow($lines[$i]),
                    );
                    $i++;
                }
                $blocks[] = ['type' => 'table', 'headers' => $headers, 'rows' => $rows];
                continue;
            }

            // List (possibly nested by indentation).
            if (preg_match('/^(\s*)([-*+]|\d+[.)])\s+/', $line)) {
                [$list, $i] = self::parseMarkdownList($lines, $i, $refs);
                $blocks[] = $list;
                continue;
            }

            // Standalone image.
            if (preg_match('/^\s*!\[((?:\\\\.|[^\]])*)\]\(\s*([^()\s]+)(?:\s+"([^"]*)")?\s*\)\s*$/', $line, $m)) {
                $blocks[] = [
                    'type' => 'image',
                    'url' => SafeUrl::sanitize(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                    'alt' => self::inlinePlain(self::inlineMarkdown(stripcslashes($m[1]), $refs)),
                    'caption' => isset($m[3]) && $m[3] !== '' ? self::inlineMarkdown($m[3], $refs) : '',
                ];
                $i++;
                continue;
            }

            // Raw HTML block: hand the chunk to the HTML compiler.
            if (preg_match('/^\s{0,3}<[a-zA-Z][^>]*>/', $line)) {
                $chunk = [];
                while ($i < $count && trim($lines[$i]) !== '') {
                    $chunk[] = $lines[$i];
                    $i++;
                }
                foreach (self::fromHtml(implode("\n", $chunk)) as $htmlBlock) {
                    $blocks[] = $htmlBlock;
                }
                continue;
            }

            // Paragraph (with setext heading support).
            $para = [$trim];
            $i++;
            $setext = null;
            while ($i < $count && trim($lines[$i]) !== '') {
                if (preg_match('/^\s{0,3}(=+|-+)\s*$/', $lines[$i], $m) && count($para) === 1) {
                    $setext = $m[1][0] === '=' ? 1 : 2;
                    $i++;
                    break;
                }
                if (self::startsBlock($lines[$i])) {
                    break;
                }
                $para[] = trim($lines[$i]);
                $i++;
            }
            $text = self::inlineMarkdown(implode(' ', $para), $refs);
            if ($text !== '') {
                $blocks[] = $setext !== null
                    ? ['type' => 'heading', 'level' => $setext, 'text' => $text]
                    : ['type' => 'paragraph', 'text' => $text];
            }
        }

        return $blocks;
    }

    /** Does this line start a new block (ending a paragraph/quote)? */
    private static function startsBlock(string $line): bool
    {
        return preg_match('/^\s{0,3}(#{1,6}\s|```|~~~|>\s?|[-*+]\s|\d+[.)]\s)/', $line) === 1
            || preg_match('/^\s{0,3}([-*_])(?:\s*\1){2,}\s*$/', $line) === 1;
    }

    /** @return list<string> */
    private static function splitTableRow(string $line): array
    {
        $line = trim($line);
        $line = preg_replace('/^\||\|$/', '', $line) ?? $line;
        $cells = preg_split('/(?<!\\\\)\|/', $line) ?: [];

        return array_map(static fn (string $c): string => trim(str_replace('\\|', '|', $c)), $cells);
    }

    /**
     * @param  list<string>  $lines
     * @param  array<string, string>  $refs
     * @return array{0: array<string, mixed>, 1: int} list block + next line index
     */
    private static function parseMarkdownList(array $lines, int $start, array $refs): array
    {
        $count = count($lines);
        $baseIndent = null;
        $ordered = false;
        /** @var list<array{indent: int, ordered: bool, text: string}> $flat */
        $flat = [];
        $i = $start;
        while ($i < $count) {
            $line = $lines[$i];
            if (trim($line) === '') {
                // Blank line: list continues only if a list item follows.
                $next = $i + 1;
                if ($next < $count && preg_match('/^(\s*)([-*+]|\d+[.)])\s+/', $lines[$next])) {
                    $i++;
                    continue;
                }
                break;
            }
            if (preg_match('/^(\s*)([-*+]|\d+[.)])\s+(.*)$/', $line, $m)) {
                $indent = strlen(str_replace("\t", '  ', $m[1]));
                $baseIndent ??= $indent;
                if ($indent < $baseIndent) {
                    break;
                }
                $isOrdered = (bool) preg_match('/^\d/', $m[2]);
                if ($flat === []) {
                    $ordered = $isOrdered;
                } elseif ($indent === $baseIndent && $isOrdered !== $ordered) {
                    break; // marker kind changed: a new list starts here
                }
                $text = preg_replace('/^\[[ xX]\]\s+/', '', $m[3]) ?? $m[3]; // task list
                $flat[] = ['indent' => $indent, 'ordered' => $isOrdered, 'text' => trim($text)];
                $i++;
                continue;
            }
            // Continuation line of the current item.
            if ($flat !== [] && preg_match('/^\s{2,}(\S.*)$/', $line, $m)) {
                $flat[count($flat) - 1]['text'] .= ' '.trim($m[1]);
                $i++;
                continue;
            }
            break;
        }

        $pos = 0;
        $build = static function (int $indent) use (&$build, &$pos, $flat, $refs): array {
            $items = [];
            while ($pos < count($flat)) {
                $entry = $flat[$pos];
                if ($entry['indent'] < $indent) {
                    break;
                }
                if ($entry['indent'] > $indent) {
                    // Nested items belong to the previous item.
                    if ($items === []) {
                        $pos++;
                        continue;
                    }
                    $items[count($items) - 1]['items'] = $build($entry['indent']);
                    $items[count($items) - 1]['ordered'] = $entry['ordered'];
                    continue;
                }
                $items[] = [
                    'text' => self::inlineMarkdown($entry['text'], $refs),
                    'items' => [],
                    'ordered' => false,
                ];
                $pos++;
            }

            return $items;
        };

        return [
            ['type' => 'list', 'ordered' => $ordered, 'items' => $build($baseIndent ?? 0)],
            $i,
        ];
    }

    // ------------------------------------------------------------------
    // HTML -> blocks (hand-rolled tokenizer; no ext-dom dependency)
    // ------------------------------------------------------------------

    /**
     * Parse HTML into a light node tree. Node shape:
     * {tag: string, attrs: string, children: list<node|string>}.
     * Only href/src/alt/class attributes are ever read back out, so
     * event handlers and style attributes cannot survive by construction.
     *
     * @return list<array<string, mixed>|string>
     */
    private static function parseHtml(string $html): array
    {
        $html = preg_replace('/<!--.*?-->/s', '', $html) ?? $html;
        $void = ['br', 'hr', 'img', 'input', 'meta', 'link', 'source', 'wbr', 'col'];
        $root = ['tag' => '#root', 'attrs' => '', 'children' => []];
        /** @var list<array<string, mixed>> $stack */
        $stack = [$root];
        $parts = preg_split(
            '/(<\/?[a-zA-Z][a-zA-Z0-9-]*\b[^>]*?\/?>)/s',
            $html,
            -1,
            PREG_SPLIT_DELIM_CAPTURE,
        ) ?: [];

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            if (! preg_match('/^<(\/?)([a-zA-Z][a-zA-Z0-9-]*)\b([^>]*?)(\/?)>$/s', $part, $m)) {
                $stack[count($stack) - 1]['children'][] = $part;
                continue;
            }
            $tag = strtolower($m[2]);
            if ($m[1] === '/') {
                // Close: pop up to the matching open tag, ignore strays.
                for ($depth = count($stack) - 1; $depth >= 1; $depth--) {
                    if ($stack[$depth]['tag'] === $tag) {
                        while (count($stack) > $depth) {
                            $node = array_pop($stack);
                            $stack[count($stack) - 1]['children'][] = $node;
                        }
                        break;
                    }
                }
                continue;
            }
            // Implied closes common in editor output: <p>..<p>, <li>..<li>.
            $top = $stack[count($stack) - 1]['tag'];
            if (($tag === 'p' && $top === 'p') || ($tag === 'li' && $top === 'li')
                || (in_array($tag, ['td', 'th'], true) && in_array($top, ['td', 'th'], true))
                || ($tag === 'tr' && $top === 'tr')) {
                $node = array_pop($stack);
                $stack[count($stack) - 1]['children'][] = $node;
            }
            $node = ['tag' => $tag, 'attrs' => $m[3], 'children' => []];
            if ($m[4] === '/' || in_array($tag, $void, true)) {
                $stack[count($stack) - 1]['children'][] = $node;
            } elseif (count($stack) < self::MAX_DEPTH) {
                $stack[] = $node;
            } else {
                $stack[count($stack) - 1]['children'][] = $node;
            }
        }
        while (count($stack) > 1) {
            $node = array_pop($stack);
            $stack[count($stack) - 1]['children'][] = $node;
        }

        return $stack[0]['children'];
    }

    /**
     * @param  list<array<string, mixed>|string>  $nodes
     * @return list<array<string, mixed>>
     */
    private static function htmlBlocks(array $nodes): array
    {
        $blocks = [];
        $inlineBuffer = [];
        $flushInline = static function () use (&$blocks, &$inlineBuffer): void {
            if ($inlineBuffer !== []) {
                $text = trim(self::htmlInline($inlineBuffer));
                if ($text !== '') {
                    $blocks[] = ['type' => 'paragraph', 'text' => $text];
                }
                $inlineBuffer = [];
            }
        };

        foreach ($nodes as $node) {
            if (is_string($node)) {
                if (trim($node) !== '') {
                    $inlineBuffer[] = $node;
                }
                continue;
            }
            $tag = (string) $node['tag'];
            if (in_array($tag, self::DROP_TAGS, true)) {
                continue;
            }
            if (preg_match('/^h([1-6])$/', $tag, $m)) {
                $flushInline();
                $text = trim(self::htmlInline($node['children']));
                if ($text !== '') {
                    $blocks[] = ['type' => 'heading', 'level' => (int) $m[1], 'text' => $text];
                }
            } elseif ($tag === 'p') {
                $flushInline();
                // A paragraph wrapping only an image is an image block.
                $only = self::onlyChild($node, 'img');
                if ($only !== null) {
                    $blocks[] = self::htmlImage($only);
                } else {
                    $text = trim(self::htmlInline($node['children']));
                    if ($text !== '') {
                        $blocks[] = ['type' => 'paragraph', 'text' => $text];
                    }
                }
            } elseif ($tag === 'ul' || $tag === 'ol') {
                $flushInline();
                $blocks[] = [
                    'type' => 'list',
                    'ordered' => $tag === 'ol',
                    'items' => self::htmlListItems($node),
                ];
            } elseif ($tag === 'blockquote') {
                $flushInline();
                $inner = self::htmlBlocks($node['children']);
                if ($inner === []) {
                    $text = trim(self::htmlInline($node['children']));
                    $inner = $text !== '' ? [['type' => 'paragraph', 'text' => $text]] : [];
                }
                if ($inner !== []) {
                    $blocks[] = ['type' => 'quote', 'blocks' => $inner];
                }
            } elseif ($tag === 'pre') {
                $flushInline();
                $language = '';
                $codeNode = self::onlyChild($node, 'code');
                $class = self::htmlAttr((string) ($codeNode['attrs'] ?? $node['attrs']), 'class') ?? '';
                if (preg_match('/language-([a-zA-Z0-9+#._-]+)/', $class, $m)) {
                    $language = $m[1];
                }
                $blocks[] = [
                    'type' => 'code',
                    'language' => $language,
                    'text' => rtrim(html_entity_decode(self::htmlText($node['children']), ENT_QUOTES | ENT_HTML5, 'UTF-8'), "\n"),
                ];
            } elseif ($tag === 'hr') {
                $flushInline();
                $blocks[] = ['type' => 'divider'];
            } elseif ($tag === 'img') {
                $flushInline();
                $blocks[] = self::htmlImage($node);
            } elseif ($tag === 'figure') {
                $flushInline();
                $img = self::findChild($node, 'img');
                if ($img !== null) {
                    $image = self::htmlImage($img);
                    $caption = self::findChild($node, 'figcaption');
                    if ($caption !== null) {
                        $image['caption'] = trim(self::htmlInline($caption['children']));
                    }
                    $blocks[] = $image;
                }
            } elseif ($tag === 'table') {
                $flushInline();
                $table = self::htmlTable($node);
                if ($table !== null) {
                    $blocks[] = $table;
                }
            } elseif (in_array($tag, ['div', 'section', 'article', 'main', 'header', 'footer', 'li', 'details', 'summary', 'body', 'html'], true)) {
                $flushInline();
                foreach (self::htmlBlocks($node['children']) as $child) {
                    $blocks[] = $child;
                }
            } else {
                // Inline element at block level: buffer it.
                $inlineBuffer[] = $node;
            }
            if (count($blocks) >= self::MAX_BLOCKS) {
                break;
            }
        }
        $flushInline();

        return $blocks;
    }

    /** @param array<string, mixed> $node @return list<array<string, mixed>> */
    private static function htmlListItems(array $node): array
    {
        $items = [];
        foreach ($node['children'] as $child) {
            if (! is_array($child) || $child['tag'] !== 'li') {
                continue;
            }
            $inline = [];
            $nested = [];
            $nestedOrdered = false;
            foreach ($child['children'] as $part) {
                if (is_array($part) && in_array($part['tag'], ['ul', 'ol'], true)) {
                    $nestedOrdered = $part['tag'] === 'ol';
                    $nested = self::htmlListItems($part);
                } elseif (is_array($part) && $part['tag'] === 'p') {
                    foreach ($part['children'] as $pChild) {
                        $inline[] = $pChild;
                    }
                } else {
                    $inline[] = $part;
                }
            }
            $items[] = [
                'text' => trim(self::htmlInline($inline)),
                'items' => $nested,
                'ordered' => $nestedOrdered,
            ];
        }

        return $items;
    }

    /** @param array<string, mixed> $node @return array<string, mixed>|null */
    private static function htmlTable(array $node): ?array
    {
        $headers = [];
        $rows = [];
        $walkRows = static function (array $nodes) use (&$walkRows, &$headers, &$rows): void {
            foreach ($nodes as $child) {
                if (! is_array($child)) {
                    continue;
                }
                if ($child['tag'] === 'tr') {
                    $cells = [];
                    $isHeader = false;
                    foreach ($child['children'] as $cell) {
                        if (is_array($cell) && in_array($cell['tag'], ['th', 'td'], true)) {
                            $isHeader = $isHeader || $cell['tag'] === 'th';
                            $cells[] = trim(self::htmlInline($cell['children']));
                        }
                    }
                    if ($cells === []) {
                        continue;
                    }
                    if ($isHeader && $headers === [] && $rows === []) {
                        $headers = $cells;
                    } else {
                        $rows[] = $cells;
                    }
                } elseif (in_array($child['tag'], ['thead', 'tbody', 'tfoot'], true)) {
                    $walkRows($child['children']);
                }
            }
        };
        $walkRows($node['children']);
        if ($headers === [] && $rows === []) {
            return null;
        }

        return ['type' => 'table', 'headers' => $headers, 'rows' => $rows];
    }

    /** @param array<string, mixed> $node @return array<string, mixed> */
    private static function htmlImage(array $node): array
    {
        return [
            'type' => 'image',
            'url' => SafeUrl::sanitize(html_entity_decode(self::htmlAttr((string) $node['attrs'], 'src') ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            'alt' => self::escapeText(trim(html_entity_decode(self::htmlAttr((string) $node['attrs'], 'alt') ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'))),
            'caption' => '',
        ];
    }

    /**
     * The single element child with $tag, ignoring whitespace text.
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>|null
     */
    private static function onlyChild(array $node, string $tag): ?array
    {
        $found = null;
        foreach ($node['children'] as $child) {
            if (is_string($child) && trim($child) === '') {
                continue;
            }
            if (! is_array($child) || $child['tag'] !== $tag || $found !== null) {
                return null;
            }
            $found = $child;
        }

        return $found;
    }

    /** @param array<string, mixed> $node @return array<string, mixed>|null */
    private static function findChild(array $node, string $tag): ?array
    {
        foreach ($node['children'] as $child) {
            if (is_array($child) && $child['tag'] === $tag) {
                return $child;
            }
        }

        return null;
    }

    /** Raw text content of HTML nodes (for <pre>). @param list<mixed> $nodes */
    private static function htmlText(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            if (is_string($node)) {
                $out .= $node;
            } elseif (is_array($node) && ! in_array($node['tag'], self::DROP_TAGS, true)) {
                $out .= $node['tag'] === 'br' ? "\n" : self::htmlText($node['children']);
            }
        }

        return $out;
    }

    /**
     * Inline HTML nodes to sanitized inline markdown. Only formatting
     * tags survive; links/images are re-validated through SafeUrl.
     *
     * @param  list<mixed>  $nodes
     */
    private static function htmlInline(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            if (is_string($node)) {
                $out .= self::escapeText(html_entity_decode($node, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                continue;
            }
            if (! is_array($node)) {
                continue;
            }
            $tag = (string) $node['tag'];
            if (in_array($tag, self::DROP_TAGS, true)) {
                continue;
            }
            $inner = self::htmlInline($node['children']);
            $out .= match ($tag) {
                'strong', 'b' => trim($inner) !== '' ? '**'.trim($inner).'**' : '',
                'em', 'i' => trim($inner) !== '' ? '*'.trim($inner).'*' : '',
                's', 'del', 'strike' => trim($inner) !== '' ? '~~'.trim($inner).'~~' : '',
                'code' => '`'.trim(self::inlinePlain($inner)).'`',
                'br' => "\n",
                'a' => self::htmlLink($node, $inner),
                'img' => '!['.self::escapeText(trim(html_entity_decode(self::htmlAttr((string) $node['attrs'], 'alt') ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8')))
                    .']('.SafeUrl::sanitize(html_entity_decode(self::htmlAttr((string) $node['attrs'], 'src') ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8')).')',
                default => $inner,
            };
        }

        return preg_replace('/[ \t]+/', ' ', $out) ?? $out;
    }

    /** @param array<string, mixed> $node */
    private static function htmlLink(array $node, string $inner): string
    {
        $href = SafeUrl::sanitize(html_entity_decode(self::htmlAttr((string) $node['attrs'], 'href') ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $label = trim($inner) !== '' ? trim($inner) : self::escapeText($href);
        if (preg_match('/^\[?\s*action\s*\]?$/i', self::inlinePlain($label))) {
            $label = '\\[Action\\]';
        }

        return '['.$label.']('.$href.')';
    }

    // ------------------------------------------------------------------
    // Block arrays -> normalized blocks
    // ------------------------------------------------------------------

    /**
     * Normalize editor block shapes. Recognized inputs per block:
     * generic {type, text/content, level, items, url...}, Editor.js
     * {type, data: {...}}, BlockNote {type, props, content, children},
     * TipTap/ProseMirror nodes {type, attrs, content, marks}.
     *
     * @param  array<mixed>  $input
     * @return list<array<string, mixed>>
     */
    private static function normalizeBlocks(array $input, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            return [];
        }
        // Editor.js envelope / TipTap doc / single block.
        if (isset($input['blocks']) && is_array($input['blocks'])) {
            $input = $input['blocks'];
        } elseif (($input['type'] ?? null) === 'doc' && is_array($input['content'] ?? null)) {
            $input = $input['content'];
        } elseif (isset($input['type']) && is_string($input['type'])) {
            $input = [$input];
        }

        $blocks = [];
        foreach (array_values($input) as $entry) {
            if (count($blocks) >= self::MAX_BLOCKS) {
                break;
            }
            if (is_string($entry)) {
                $text = self::inlinePlainText($entry);
                if ($text !== '') {
                    $blocks[] = ['type' => 'paragraph', 'text' => $text];
                }
                continue;
            }
            if (! is_array($entry)) {
                continue;
            }
            foreach (self::normalizeBlock($entry, $depth) as $block) {
                $blocks[] = $block;
            }
        }

        return self::mergeAdjacentLists($blocks);
    }

    /**
     * One input block may expand to several normalized blocks (TipTap
     * containers, BlockNote children, consecutive list items are handled
     * by the caller shape, so list items stay single-item lists here and
     * merge below in normalizeBlocks via mergeAdjacentLists).
     *
     * @param  array<string, mixed>  $entry
     * @return list<array<string, mixed>>
     */
    private static function normalizeBlock(array $entry, int $depth): array
    {
        $type = strtolower((string) ($entry['type'] ?? 'paragraph'));
        $data = is_array($entry['data'] ?? null) ? $entry['data'] : [];
        $props = is_array($entry['props'] ?? null) ? $entry['props'] : [];
        $attrs = is_array($entry['attrs'] ?? null) ? $entry['attrs'] : [];
        $get = static fn (string ...$keys): mixed => self::firstKey([$entry, $data, $props, $attrs], $keys);

        $text = static fn (): string => self::blockInline($get('text', 'content', 'caption'), $depth);

        $blocks = match ($type) {
            'heading', 'header', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => [[
                'type' => 'heading',
                'level' => self::clampLevel($get('level') ?? (preg_match('/^h([1-6])$/', $type, $m) ? (int) $m[1] : 2)),
                'text' => $text(),
            ]],
            'paragraph', 'text', 'p' => [['type' => 'paragraph', 'text' => $text()]],
            'quote', 'blockquote' => [self::quoteBlock($entry, $data, $depth)],
            'code', 'codeblock', 'code_block' => [[
                'type' => 'code',
                'language' => (string) ($get('language', 'lang') ?? ''),
                'text' => self::blockCodeText($get('code', 'text', 'content')),
            ]],
            'image', 'img', 'picture' => [self::imageBlock($entry, $data, $props, $attrs)],
            'divider', 'delimiter', 'horizontalrule', 'horizontal_rule', 'hr', 'separator' => [['type' => 'divider']],
            'table' => [self::tableBlock($entry, $data, $depth)],
            'list', 'unorderedlist', 'orderedlist', 'bulletlist', 'numberedlist' => [[
                'type' => 'list',
                'ordered' => str_contains($type, 'ordered') || str_contains($type, 'numbered')
                    || strtolower((string) ($get('style', 'ordered') ?? '')) === 'ordered'
                    || ($get('ordered') ?? false) === true,
                'items' => self::normalizeItems($get('items', 'content') ?? [], $depth),
            ]],
            // BlockNote / TipTap single list items: one-item lists that
            // mergeAdjacentLists folds back into one list.
            'bulletlistitem', 'numberedlistitem', 'checklistitem', 'listitem', 'taskitem' => [[
                'type' => 'list',
                'ordered' => $type === 'numberedlistitem',
                'items' => [[
                    'text' => $text(),
                    'items' => self::childListItems($entry, $depth),
                    'ordered' => false,
                ]],
            ]],
            'doc', 'document' => self::normalizeBlocks(is_array($entry['content'] ?? null) ? $entry['content'] : [], $depth + 1),
            default => self::unknownBlock($entry, $data, $depth),
        };

        // BlockNote children render after their parent block.
        if (is_array($entry['children'] ?? null) && $entry['children'] !== []
            && ! in_array($type, ['bulletlistitem', 'numberedlistitem', 'checklistitem', 'listitem', 'taskitem'], true)) {
            $blocks = array_merge($blocks, self::normalizeBlocks($entry['children'], $depth + 1));
        }

        return array_values(array_filter($blocks, static function (array $block): bool {
            return ! (in_array($block['type'], ['heading', 'paragraph'], true) && trim((string) ($block['text'] ?? '')) === '')
                && ! ($block['type'] === 'list' && ($block['items'] ?? []) === [])
                && ! ($block['type'] === 'quote' && ($block['blocks'] ?? []) === []);
        }));
    }

    /**
     * Fold consecutive one-item lists of the same kind (BlockNote /
     * TipTap list items) into a single list block.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array<string, mixed>>
     */
    private static function mergeAdjacentLists(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            $last = count($out) - 1;
            if ($block['type'] === 'list' && $last >= 0 && $out[$last]['type'] === 'list'
                && ($out[$last]['ordered'] ?? false) === ($block['ordered'] ?? false)
                && count($block['items'] ?? []) === 1) {
                $out[$last]['items'][] = $block['items'][0];
                continue;
            }
            $out[] = $block;
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $sources @param list<string> $keys */
    private static function firstKey(array $sources, array $keys): mixed
    {
        foreach ($keys as $key) {
            foreach ($sources as $source) {
                if (array_key_exists($key, $source) && $source[$key] !== null && $source[$key] !== '') {
                    return $source[$key];
                }
            }
        }

        return null;
    }

    private static function clampLevel(mixed $level): int
    {
        return min(6, max(1, is_numeric($level) ? (int) $level : 2));
    }

    /**
     * Inline content from block shapes: string (plain or inline HTML),
     * BlockNote inline array, TipTap text nodes with marks, link nodes.
     */
    private static function blockInline(mixed $content, int $depth): string
    {
        if ($content === null || $depth > self::MAX_DEPTH) {
            return '';
        }
        if (is_string($content) || is_numeric($content)) {
            return self::inlinePlainText((string) $content);
        }
        if (! is_array($content)) {
            return '';
        }
        // Single inline node assoc.
        if (isset($content['type']) || isset($content['text'])) {
            $content = [$content];
        }
        $out = '';
        foreach ($content as $node) {
            if (is_string($node)) {
                $out .= self::inlinePlainText($node).' ';
                continue;
            }
            if (! is_array($node)) {
                continue;
            }
            $nodeType = strtolower((string) ($node['type'] ?? 'text'));
            if ($nodeType === 'hardbreak' || $nodeType === 'hard_break') {
                $out .= "\n";
                continue;
            }
            if ($nodeType === 'link') {
                $href = $node['href'] ?? $node['attrs']['href'] ?? $node['url'] ?? '#';
                $label = self::blockInline($node['content'] ?? $node['text'] ?? '', $depth + 1);
                if (preg_match('/^\[?\s*action\s*\]?$/i', self::inlinePlain($label))) {
                    $label = '\\[Action\\]';
                }
                $out .= '['.trim($label).']('.SafeUrl::sanitize($href).') ';
                continue;
            }
            $text = self::inlinePlainText((string) ($node['text'] ?? ''));
            if ($text === '' && isset($node['content'])) {
                $text = self::blockInline($node['content'], $depth + 1);
            }
            // BlockNote styles / generic flags / TipTap marks.
            $styles = is_array($node['styles'] ?? null) ? $node['styles'] : [];
            $marks = [];
            foreach (is_array($node['marks'] ?? null) ? $node['marks'] : [] as $mark) {
                if (is_array($mark) && isset($mark['type'])) {
                    $marks[strtolower((string) $mark['type'])] = $mark;
                }
            }
            $has = static fn (string ...$names): bool => (bool) array_filter(
                $names,
                static fn (string $n): bool => ! empty($styles[$n]) || ! empty($node[$n]) || isset($marks[$n]),
            );
            if (isset($marks['link'])) {
                $href = $marks['link']['attrs']['href'] ?? '#';
                $label = trim($text);
                if (preg_match('/^\[?\s*action\s*\]?$/i', self::inlinePlain($label))) {
                    $label = '\\[Action\\]';
                }
                $text = '['.$label.']('.SafeUrl::sanitize($href).')';
            } elseif ($has('code')) {
                $text = '`'.trim(self::inlinePlain($text)).'`';
            } else {
                if ($has('bold', 'strong')) {
                    $text = '**'.trim($text).'**';
                }
                if ($has('italic', 'em')) {
                    $text = '*'.trim($text).'*';
                }
                if ($has('strike', 'strikethrough', 's')) {
                    $text = '~~'.trim($text).'~~';
                }
            }
            $out .= $text.' ';
        }

        return trim(preg_replace('/[ \t]+/', ' ', $out) ?? $out);
    }

    /** Code text from string or TipTap content nodes (literal, unescaped). */
    private static function blockCodeText(mixed $content): string
    {
        if (is_string($content) || is_numeric($content)) {
            return rtrim((string) $content, "\n");
        }
        if (is_array($content)) {
            $out = '';
            foreach ($content as $node) {
                if (is_string($node)) {
                    $out .= $node;
                } elseif (is_array($node)) {
                    $out .= (string) ($node['text'] ?? self::blockCodeText($node['content'] ?? ''));
                }
            }

            return rtrim($out, "\n");
        }

        return '';
    }

    /**
     * List items from strings, Editor.js {content, items}, TipTap
     * listItem nodes, or generic {text, items}.
     *
     * @return list<array<string, mixed>>
     */
    private static function normalizeItems(mixed $items, int $depth): array
    {
        if (! is_array($items) || $depth > self::MAX_DEPTH) {
            return [];
        }
        $out = [];
        foreach (array_values($items) as $item) {
            if (is_string($item) || is_numeric($item)) {
                $out[] = ['text' => self::inlinePlainText((string) $item), 'items' => [], 'ordered' => false];
                continue;
            }
            if (! is_array($item)) {
                continue;
            }
            // TipTap listItem: content holds paragraph + optional nested list.
            if (strtolower((string) ($item['type'] ?? '')) === 'listitem' && is_array($item['content'] ?? null)) {
                $text = '';
                $nested = [];
                $nestedOrdered = false;
                foreach ($item['content'] as $part) {
                    if (! is_array($part)) {
                        continue;
                    }
                    $partType = strtolower((string) ($part['type'] ?? ''));
                    if (in_array($partType, ['bulletlist', 'orderedlist'], true)) {
                        $nestedOrdered = $partType === 'orderedlist';
                        $nested = self::normalizeItems($part['content'] ?? [], $depth + 1);
                    } elseif ($text === '') {
                        $text = self::blockInline($part['content'] ?? $part['text'] ?? '', $depth + 1);
                    }
                }
                $out[] = ['text' => $text, 'items' => $nested, 'ordered' => $nestedOrdered];
                continue;
            }
            $out[] = [
                'text' => self::blockInline($item['content'] ?? $item['text'] ?? '', $depth + 1),
                'items' => self::normalizeItems($item['items'] ?? $item['children'] ?? [], $depth + 1),
                'ordered' => (bool) ($item['ordered'] ?? false),
            ];
        }

        return $out;
    }

    /** BlockNote children of a list item, as nested items. @return list<array<string, mixed>> */
    private static function childListItems(array $entry, int $depth): array
    {
        $items = [];
        foreach (is_array($entry['children'] ?? null) ? $entry['children'] : [] as $child) {
            if (! is_array($child)) {
                continue;
            }
            $items[] = [
                'text' => self::blockInline($child['content'] ?? $child['text'] ?? '', $depth + 1),
                'items' => self::childListItems($child, $depth + 1),
                'ordered' => strtolower((string) ($child['type'] ?? '')) === 'numberedlistitem',
            ];
        }

        return $items;
    }

    /** @param array<string, mixed> $entry @param array<string, mixed> $data @return array<string, mixed> */
    private static function quoteBlock(array $entry, array $data, int $depth): array
    {
        $content = $entry['content'] ?? $data['text'] ?? $entry['text'] ?? null;
        if (is_array($content) && isset($content[0]) && is_array($content[0]) && isset($content[0]['type'])
            && ! in_array(strtolower((string) $content[0]['type']), ['text', 'link'], true)) {
            $inner = self::normalizeBlocks($content, $depth + 1);
        } else {
            $text = self::blockInline($content, $depth);
            $inner = $text !== '' ? [['type' => 'paragraph', 'text' => $text]] : [];
            $caption = $data['caption'] ?? $entry['caption'] ?? null;
            if (is_string($caption) && trim($caption) !== '') {
                $inner[] = ['type' => 'paragraph', 'text' => '— '.self::inlinePlainText($caption)];
            }
        }

        return ['type' => 'quote', 'blocks' => $inner];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $props
     * @param  array<string, mixed>  $attrs
     * @return array<string, mixed>
     */
    private static function imageBlock(array $entry, array $data, array $props, array $attrs): array
    {
        $url = $entry['url'] ?? $entry['src'] ?? $props['url'] ?? $attrs['src']
            ?? $data['url'] ?? $data['file']['url'] ?? '';
        $caption = $entry['caption'] ?? $props['caption'] ?? $data['caption'] ?? '';
        $alt = $entry['alt'] ?? $props['alt'] ?? $attrs['alt'] ?? $caption;

        return [
            'type' => 'image',
            'url' => SafeUrl::sanitize($url),
            'alt' => self::escapeText(trim((string) $alt)),
            'caption' => is_string($caption) && trim($caption) !== '' ? self::inlinePlainText($caption) : '',
        ];
    }

    /** @param array<string, mixed> $entry @param array<string, mixed> $data @return array<string, mixed> */
    private static function tableBlock(array $entry, array $data, int $depth): array
    {
        $headers = [];
        $rows = [];
        // Generic {headers, rows}.
        if (is_array($entry['headers'] ?? null) || is_array($entry['rows'] ?? null)) {
            $headers = array_map(
                static fn (mixed $c): string => self::blockInline($c, $depth),
                array_values((array) ($entry['headers'] ?? [])),
            );
            foreach ((array) ($entry['rows'] ?? []) as $row) {
                $rows[] = array_map(
                    static fn (mixed $c): string => self::blockInline($c, $depth),
                    array_values((array) $row),
                );
            }

            return ['type' => 'table', 'headers' => $headers, 'rows' => $rows];
        }
        // Editor.js {data: {content: [[cell, ...], ...], withHeadings}}.
        if (is_array($data['content'] ?? null)) {
            foreach (array_values($data['content']) as $idx => $row) {
                $cells = array_map(
                    static fn (mixed $c): string => self::blockInline($c, $depth),
                    array_values((array) $row),
                );
                if ($idx === 0 && ! empty($data['withHeadings'])) {
                    $headers = $cells;
                } else {
                    $rows[] = $cells;
                }
            }

            return ['type' => 'table', 'headers' => $headers, 'rows' => $rows];
        }
        // BlockNote {content: {type: tableContent, rows: [{cells: [...]}]}}.
        $content = $entry['content'] ?? null;
        if (is_array($content) && is_array($content['rows'] ?? null)) {
            foreach (array_values($content['rows']) as $idx => $row) {
                $cells = [];
                foreach ((array) ($row['cells'] ?? []) as $cell) {
                    $cells[] = self::blockInline(is_array($cell) ? ($cell['content'] ?? $cell) : $cell, $depth);
                }
                if ($idx === 0 && ! empty($content['headerRows'])) {
                    $headers = $cells;
                } else {
                    $rows[] = $cells;
                }
            }

            return ['type' => 'table', 'headers' => $headers, 'rows' => $rows];
        }
        // TipTap table > tableRow > tableHeader/tableCell > paragraph.
        if (is_array($content)) {
            foreach ($content as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $cells = [];
                $isHeader = false;
                foreach ((array) ($row['content'] ?? []) as $cell) {
                    if (! is_array($cell)) {
                        continue;
                    }
                    $isHeader = $isHeader || strtolower((string) ($cell['type'] ?? '')) === 'tableheader';
                    $cellText = '';
                    foreach ((array) ($cell['content'] ?? []) as $part) {
                        if (is_array($part)) {
                            $cellText .= self::blockInline($part['content'] ?? $part['text'] ?? '', $depth + 1).' ';
                        }
                    }
                    $cells[] = trim($cellText);
                }
                if ($cells === []) {
                    continue;
                }
                if ($isHeader && $headers === [] && $rows === []) {
                    $headers = $cells;
                } else {
                    $rows[] = $cells;
                }
            }
        }

        return ['type' => 'table', 'headers' => $headers, 'rows' => $rows];
    }

    /**
     * Unknown block type: keep any text it carries as a paragraph,
     * otherwise drop it. Never pass unknown structure through.
     *
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private static function unknownBlock(array $entry, array $data, int $depth): array
    {
        $text = self::blockInline($entry['text'] ?? $data['text'] ?? $entry['content'] ?? null, $depth);
        if ($text !== '') {
            return [['type' => 'paragraph', 'text' => $text]];
        }
        if (is_array($entry['children'] ?? null)) {
            return self::normalizeBlocks($entry['children'], $depth + 1);
        }

        return [];
    }
}
