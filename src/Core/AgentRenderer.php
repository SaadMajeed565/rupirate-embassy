<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

/**
 * The two agent outputs (reference render_agent_html /
 * render_agent_markdown), golden-locked byte for byte. Canonical agent
 * output ends with a single trailing newline.
 *
 * Both methods take the PAGE node (e.g. $tree->get('show')), mirroring
 * the reference render_agent_html(tree["show"], ...). Passing the whole
 * file tree renders every page node in file order.
 *
 * Options:
 *   secret        ?string  required to render agent forms (signed tokens)
 *   routes        array<string,string>|callable|null  route name => URL
 *                 template with {param}, or resolver callable
 *   base_url      ?string  prepended to root-relative form URLs in the
 *                 markdown action block
 *   strict        bool     default true (missing data throws)
 *   mark_untrusted bool    default true (untrusted-data notice header)
 *   filename      ?string  for error messages
 *   now / clock   int|DateTimeInterface|callable  injectable clock
 *   nonce / nonce_source / nonce_bytes  injectable token nonce
 *   user_id / session_id / sub  token subject binding
 *   token_ttl     ?int     overrides every form's ttl when non-null
 *                 (reference token_ttl parameter)
 *   default_ttl   ?int     token lifetime for forms without their own
 *                 ttl: (default 900; a form's ttl: wins over this)
 */
class AgentRenderer
{
    /** @var array<string, mixed> */
    private array $options;

    /** @param array<string, mixed> $options see class docblock */
    public function __construct(array $options = [])
    {
        $this->options = $options;
    }

    /** @param array<string, mixed> $data */
    public function renderHtml(Node $pageNode, array $data): string
    {
        return $this->render($pageNode, $data, 'html');
    }

    /** @param array<string, mixed> $data */
    public function renderMarkdown(Node $pageNode, array $data): string
    {
        return $this->render($pageNode, $data, 'markdown');
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  'html'|'markdown'  $format
     */
    public function render(Node $pageNode, array $data, string $format): string
    {
        $opts = $this->options;
        $secret = $opts['secret'] ?? null;
        $routes = $opts['routes'] ?? null;
        $baseUrl = $opts['base_url'] ?? $opts['baseUrl'] ?? null;
        $strict = $opts['strict'] ?? true;
        $filename = $opts['filename'] ?? null;
        $markUntrusted = $opts['mark_untrusted'] ?? $opts['markUntrusted'] ?? true;
        $tokenTtl = $opts['token_ttl'] ?? $opts['tokenTtl'] ?? null;

        AudienceValidator::validate($pageNode, $filename);

        $blocks = [];
        $emitText = static function (string $value, ?int $line) use (&$blocks, $data, $strict, $filename, $format): void {
            $rendered = TextRenderer::render($value, $data, [
                'strict' => $strict,
                'line' => $line,
                'filename' => $filename,
                'format' => $format,
            ]);
            if ($format === 'html') {
                array_push($blocks, ...self::textToHtml($rendered));
            } else {
                $blocks[] = $rendered;
            }
        };

        $isTruthy = static function (mixed $value): bool {
            if (is_bool($value)) {
                return $value;
            }
            if ($value === null || $value === '' || $value === [] || $value === 0 || $value === '0') {
                return false;
            }

            return true;
        };
        $resolveCond = static function (string $expr) use ($data, $filename): mixed {
            $expr = trim($expr);
            if (str_starts_with($expr, ':')) {
                return TextRenderer::resolve(substr($expr, 1), [$data], null, false, $filename);
            }
            $lower = strtolower($expr);

            return match ($lower) {
                'true','1','yes','on' => true, 'false','0','no','off','null','~','' => false, default => $expr
            };
        };
        $visible = static function (Node $node) use ($isTruthy, $resolveCond): bool {
            $when = $node->get('when');
            if ($when instanceof Node && $when->isLeaf() && ! $isTruthy($resolveCond((string) $when->value))) {
                return false;
            }
            $unless = $node->get('unless');
            if ($unless instanceof Node && $unless->isLeaf() && $isTruthy($resolveCond((string) $unless->value))) {
                return false;
            }

            return true;
        };

        $walk = function (Node $node) use (
            &$walk, &$blocks, $emitText, $data, $strict, $filename, $format,
            $secret, $routes, $baseUrl, $tokenTtl, $opts, $visible,
        ): void {
            // Audience blocks render in file position: agent_only:
            // content is included in place, human_only: is left out of
            // both agent outputs entirely (text, lists, and forms). A
            // form inside agent_only: still needs agent: true
            // (default-deny unchanged).
            foreach ($node->children as $key => $child) {
                if ($key === 'human_only' || $key === 'when' || $key === 'unless') {
                    continue;
                }
                if ($key === 'agent_only') {
                    $walk($child);

                    continue;
                }
                if (! $visible($child)) {
                    continue;
                }
                if ($child->isLeaf()) {
                    $emitText((string) $child->value, $child->line);
                } elseif ($key === 'form') {
                    $resolved = FormResolver::resolve($child, $data, [
                        'routes' => $routes,
                        'strict' => $strict,
                        'filename' => $filename,
                        'default_ttl' => $opts['default_ttl'] ?? $opts['defaultTtl'] ?? null,
                    ]);
                    if (! $resolved['agent']) {
                        continue; // default-deny: absent from agent output
                    }
                    if ($secret === null || $secret === '') {
                        throw new NymlError(
                            'a secret is required to render agent forms (signed action tokens)',
                            null,
                            $filename,
                        );
                    }
                    $token = ActionToken::issue(
                        (string) $secret,
                        $resolved['route'],
                        $resolved['params'],
                        $resolved['method'],
                        [
                            'now' => $opts['now'] ?? null,
                            'clock' => $opts['clock'] ?? null,
                            'ttl' => $tokenTtl !== null ? (int) $tokenTtl : $resolved['ttl'],
                            'sub' => $opts['sub'] ?? null,
                            'user_id' => $opts['user_id'] ?? $opts['userId'] ?? null,
                            'session_id' => $opts['session_id'] ?? $opts['sessionId'] ?? null,
                            'nonce' => $opts['nonce'] ?? null,
                            'nonce_bytes' => $opts['nonce_bytes'] ?? null,
                            'nonce_source' => $opts['nonce_source'] ?? $opts['nonceSource'] ?? null,
                        ],
                    );
                    $blocks[] = $format === 'html'
                        ? FormRenderer::html($resolved, $token)
                        : FormRenderer::markdown($resolved, $token, $baseUrl !== null ? (string) $baseUrl : null);
                } elseif ($child->has('each')) {
                    if ($child->has('heading')) {
                        $heading = $child->get('heading');
                        $emitText((string) $heading->value, $heading->line);
                    }
                    $source = $data[$key] ?? null;
                    $items = HumanProps::items($source);
                    $eachNode = $child->get('each');
                    if ($items !== []) {
                        $renderedItems = array_map(
                            static fn (mixed $item): string => TextRenderer::render(
                                (string) $eachNode->value,
                                $data,
                                [
                                    'item' => $item,
                                    'strict' => $strict,
                                    'line' => $eachNode->line,
                                    'filename' => $filename,
                                ],
                            ),
                            $items,
                        );
                        if ($format === 'html') {
                            array_push($blocks, ...self::textToHtml(implode("\n", $renderedItems)));
                        } else {
                            $blocks[] = implode("\n", $renderedItems);
                        }
                    } elseif ($child->has('empty')) {
                        $empty = $child->get('empty');
                        $emitText((string) $empty->value, $empty->line);
                    }
                    $pagination = HumanProps::pagination($source);
                    $pNode = $child->get('pagination');
                    if (($pagination !== null || $pNode instanceof Node) && $pNode instanceof Node) {
                        foreach ($pNode->children as $pKey => $pChild) {
                            if ($pChild instanceof Node && $pChild->isLeaf()) {
                                $lineValue = TextRenderer::render((string) $pChild->value, $data, [
                                    'item' => ['pagination' => $pagination ?? []],
                                    'strict' => $strict,
                                    'line' => $pChild->line,
                                    'filename' => $filename,
                                ]);
                                if ($format === 'html') {
                                    array_push($blocks, ...self::textToHtml($lineValue));
                                } else {
                                    $blocks[] = $lineValue;
                                }
                            }
                        }
                    } elseif (is_array($pagination)) {
                        $parts = [];
                        if (! empty($pagination['prev_url'])) {
                            $parts[] = '[Previous]('.$pagination['prev_url'].')';
                        }
                        if (! empty($pagination['next_url'])) {
                            $parts[] = '[Next]('.$pagination['next_url'].')';
                        }
                        if ($parts !== []) {
                            $lineValue = implode(' | ', $parts);
                            if ($format === 'html') {
                                array_push($blocks, ...self::textToHtml($lineValue));
                            } else {
                                $blocks[] = $lineValue;
                            }
                        }
                    }
                } else {
                    $walk($child);
                }
            }
        };

        $walk($pageNode);

        if ($markUntrusted) {
            $notice = $format === 'html'
                ? '<p data-embassy-notice="untrusted-data">'.Nyml::UNTRUSTED_NOTICE.'</p>'
                : Nyml::UNTRUSTED_NOTICE;
            array_unshift($blocks, $notice);
        }

        $output = implode("\n", $blocks)."\n";
        if ($format === 'markdown') {
            $output = preg_replace_callback(
                '/\[([^\]]+)\]\(((?:[^()\s]|\([^)]*\))*)\)/u',
                static fn (array $m): string => '['.$m[1].']('.SafeUrl::sanitize(Escaper::unescapeHtml($m[2])).')',
                $output,
            ) ?? $output;
        }

        return $output;
    }

    /**
     * Minimal markdown inline -> HTML for authored template text.
     * Data values were already escaped by TextRenderer.
     */
    public static function inlineHtml(string $text): string
    {
        $text = preg_replace_callback(
            '/(*UCP)(?<!\\\\)\\[([^\\]]+)\\]\\(((?:[^()\\s]|\\([^)]*\\))*)\\)/u',
            static fn (array $m): string => '<a href="'
                .Escaper::html(SafeUrl::sanitize(Escaper::unescapeHtml($m[2])))
                .'">'.$m[1].'</a>',
            $text,
        ) ?? $text;
        $text = preg_replace('/(?<!\\\\)\\*\\*([^*]+)\\*\\*/u', '<strong>$1</strong>', $text) ?? $text;
        $text = preg_replace('/(?<!\\\\)`([^`]+)`/u', '<code>$1</code>', $text) ?? $text;
        // Unescape markdown punctuation that was escaped for agent markdown safety.
        $text = str_replace(['\\\\`', '\\\\[', '\\\\]', '\\\\|', '\\\\\\\\'], ['`', '[', ']', '|', '\\\\'], $text);

        return $text;
    }

    /** @return list<string> HTML blocks */
    public static function textToHtml(string $rendered): array
    {
        $blocks = [];
        $lines = explode("\n", $rendered);
        $i = 0;
        $count = count($lines);
        while ($i < $count) {
            $line = $lines[$i];
            if (trim($line) === '') {
                $i++;

                continue;
            }
            if (preg_match('/^(#{1,6})\s+(.*)$/u', $line, $m)) {
                $level = strlen($m[1]);
                $blocks[] = "<h{$level}>".self::inlineHtml($m[2])."</h{$level}>";
                $i++;

                continue;
            }
            if (str_starts_with(ltrim($line), '- ')) {
                $items = [];
                while ($i < $count && str_starts_with(ltrim($lines[$i]), '- ')) {
                    $items[] = '  <li>'.self::inlineHtml(substr(ltrim($lines[$i]), 2)).'</li>';
                    $i++;
                }
                $blocks[] = "<ul>\n".implode("\n", $items)."\n</ul>";

                continue;
            }
            if (str_starts_with(ltrim($line), '|')) {
                $rows = [];
                while ($i < $count && str_starts_with(ltrim($lines[$i]), '|')) {
                    $rows[] = trim($lines[$i]);
                    $i++;
                }
                $blocks[] = self::tableHtml($rows);

                continue;
            }
            $para = [$line];
            $i++;
            while ($i < $count && trim($lines[$i]) !== ''
                && ! preg_match('/^#{1,6}\s/u', $lines[$i])
                && ! str_starts_with(ltrim($lines[$i]), '- ')
                && ! str_starts_with(ltrim($lines[$i]), '|')) {
                $para[] = $lines[$i];
                $i++;
            }
            $blocks[] = '<p>'.implode("<br>\n", array_map(self::inlineHtml(...), $para)).'</p>';
        }

        return $blocks;
    }

    /** @param list<string> $rows */
    private static function tableHtml(array $rows): string
    {
        $cells = static fn (string $row): array => array_map(
            static fn (string $c): string => trim($c),
            explode('|', trim($row, '|')),
        );
        $out = ['<table>'];
        $body = $rows;
        if (count($rows) >= 2 && preg_match('/^[|\s:\-]+$/', $rows[1])) {
            $out[] = '  <thead><tr>'.implode('', array_map(
                static fn (string $c): string => '<th>'.self::inlineHtml($c).'</th>',
                $cells($rows[0]),
            )).'</tr></thead>';
            $body = array_slice($rows, 2);
        }
        $out[] = '  <tbody>';
        foreach ($body as $row) {
            $out[] = '    <tr>'.implode('', array_map(
                static fn (string $c): string => '<td>'.self::inlineHtml($c).'</td>',
                $cells($row),
            )).'</tr>';
        }
        $out[] = '  </tbody>';
        $out[] = '</table>';

        return implode("\n", $out);
    }
}
