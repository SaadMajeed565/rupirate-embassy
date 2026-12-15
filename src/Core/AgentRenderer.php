<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Core;

/**
 * Agent markdown output (reference render_agent_markdown), golden-locked
 * byte for byte. Canonical agent output ends with a single trailing
 * newline.
 *
 * Rendering takes the PAGE node (e.g. $tree->get('show')). Passing the
 * whole file tree renders every page node in file order.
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
    public function renderMarkdown(Node $pageNode, array $data): string
    {
        return $this->render($pageNode, $data);
    }

    /** @param array<string, mixed> $data */
    public function render(Node $pageNode, array $data): string
    {
        $opts = $this->options;
        $secret = $opts['secret'] ?? null;
        $routes = $opts['routes'] ?? null;
        $baseUrl = $opts['base_url'] ?? $opts['baseUrl'] ?? null;
        $strict = $opts['strict'] ?? true;
        $filename = $opts['filename'] ?? null;
        $markUntrusted = $opts['mark_untrusted'] ?? $opts['markUntrusted'] ?? true;
        $tokenTtl = $opts['token_ttl'] ?? $opts['tokenTtl'] ?? null;

        [$metaNode, $contentNode] = self::splitPage($pageNode);
        AudienceValidator::validate($contentNode, $filename);
        $data = self::withVars($contentNode, $data);
        $data = self::withVars($pageNode, $data);
        if (! Condition::visible($contentNode, $data, $filename, $strict)) {
            $notice = $markUntrusted ? Nyml::UNTRUSTED_NOTICE : null;

            return ($notice !== null ? $notice."\n" : "\n");
        }

        $blocks = [];
        $emitText = static function (string $value, ?int $line, mixed $item = null) use (&$blocks, $data, $strict, $filename): void {
            $blocks[] = TextRenderer::render($value, $data, [
                'item' => $item,
                'strict' => $strict,
                'line' => $line,
                'filename' => $filename,
            ]);
        };

        // $item is the current each: item scope (null outside a list);
        // item fields shadow page data in placeholders and conditions.
        $walk = function (Node $node, mixed $item = null) use (
            &$walk, &$blocks, $emitText, $data, $strict, $filename,
            $secret, $routes, $baseUrl, $tokenTtl, $opts,
        ): void {
            // Audience blocks render in file position: agent_only:
            // content is included in place, human_only: is left out of
            // the agent output entirely (text, lists, and forms). A
            // form inside agent_only: still needs agent: true
            // (default-deny unchanged).
            foreach ($node->children as $key => $child) {
                if ($key === 'human_only' || $key === 'when' || $key === 'unless'
                    || $key === 'vars' || $key === 'let') {
                    continue;
                }
                if ($key === 'agent_only') {
                    if (Condition::visible($child, $data, $filename, $strict, $item)) {
                        $walk($child, $item);
                    }

                    continue;
                }
                if (! Condition::visible($child, $data, $filename, $strict, $item)) {
                    continue;
                }
                if ($child->isLeaf()) {
                    $emitText((string) $child->value, $child->line, $item);
                } elseif ($key === 'form') {
                    // Default-deny first: a human-only form must not
                    // break agent rendering via its route/params.
                    $agentNode = $child->get('agent');
                    if (! $agentNode instanceof Node || ! $agentNode->isLeaf()
                        || strtolower((string) $agentNode->value) !== 'true') {
                        continue;
                    }
                    $formData = is_array($item) ? array_merge($data, $item) : $data;
                    $resolved = FormResolver::resolve($child, $formData, [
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
                    $blocks[] = FormRenderer::markdown($resolved, $token, $baseUrl !== null ? (string) $baseUrl : null);
                } elseif ($child->has('each')) {
                    if ($child->has('heading')) {
                        $heading = $child->get('heading');
                        $emitText((string) $heading->value, $heading->line, $item);
                    }
                    // Nested lists read from the current item first, so a
                    // block template can loop its own sub-items.
                    $source = $item !== null && Compat::scopeHas($item, $key)
                        ? Compat::scopeGet($item, $key)
                        : ($data[$key] ?? null);
                    $items = HumanProps::items($source);
                    $eachNode = $child->get('each');
                    if ($items !== [] && $eachNode->isBlock()) {
                        // Nested template: each item renders the template
                        // block; when:/unless: inside it test item fields
                        // (e.g. ':type = heading'), so one template can
                        // switch shape per item. Items are separated by a
                        // blank line, template lines by single newlines.
                        $renderedItems = [];
                        foreach ($items as $eachItem) {
                            $before = count($blocks);
                            $walk($eachNode, $eachItem);
                            $itemBlocks = array_splice($blocks, $before);
                            $itemBlocks = array_values(array_filter(
                                $itemBlocks,
                                static fn (string $b): bool => trim($b) !== '',
                            ));
                            if ($itemBlocks !== []) {
                                $renderedItems[] = implode("\n", $itemBlocks);
                            }
                        }
                        if ($renderedItems !== []) {
                            $blocks[] = implode("\n\n", $renderedItems);
                        }
                    } elseif ($items !== []) {
                        $renderedItems = array_map(
                            static fn (mixed $eachItem): string => TextRenderer::render(
                                (string) $eachNode->value,
                                $data,
                                [
                                    'item' => $eachItem,
                                    'strict' => $strict,
                                    'line' => $eachNode->line,
                                    'filename' => $filename,
                                ],
                            ),
                            $items,
                        );
                        $blocks[] = implode("\n", $renderedItems);
                    } elseif ($child->has('empty')) {
                        $empty = $child->get('empty');
                        $emitText((string) $empty->value, $empty->line, $item);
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
                                $blocks[] = $lineValue;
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
                            $blocks[] = implode(' | ', $parts);
                        }
                    }
                } else {
                    $walk($child, $item);
                }
            }
        };

        $title = $metaNode?->get('title');
        if ($title instanceof Node && $title->isLeaf() && (string) $title->value !== '') {
            $emitText('# '.ltrim((string) $title->value, "# "), $title->line);
        }
        $walk($contentNode);

        if ($markUntrusted) {
            array_unshift($blocks, Nyml::UNTRUSTED_NOTICE);
        }

        $output = implode("\n", $blocks)."\n";

        return preg_replace_callback(
            '/\[((?:\\.|[^\]])+)\]\(((?:[^()\s]|\([^)]*\))*)\)/u',
            static fn (array $m): string => '['.$m[1].']('.SafeUrl::sanitize(Escaper::unescapeHtml($m[2])).')',
            $output,
        ) ?? $output;
    }

    /**
     * vars:/let: defaults from the page node, merged under caller data.
     * The vars block itself is never rendered.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function withVars(Node $pageNode, array $data): array
    {
        $vars = $pageNode->get('vars') ?? $pageNode->get('let');
        if (! $vars instanceof Node || ! $vars->isBlock()) {
            return $data;
        }
        foreach ($vars->children as $key => $child) {
            if (! array_key_exists($key, $data) && $child instanceof Node && $child->isLeaf()) {
                $data[$key] = $child->value;
            }
        }

        return $data;
    }

    /** @return array{0:?Node,1:Node} meta + content node */
    public static function splitPage(Node $pageNode): array
    {
        $meta = $pageNode->get('meta');
        $page = $pageNode->get('page');
        if (($meta instanceof Node && $meta->isBlock()) || ($page instanceof Node && $page->isBlock())) {
            return [
                $meta instanceof Node && $meta->isBlock() ? $meta : null,
                $page instanceof Node && $page->isBlock() ? $page : Node::block($pageNode->line),
            ];
        }

        return [null, $pageNode];
    }

}
