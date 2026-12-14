<?php

declare(strict_types=1);

namespace Rupirate\Embassy;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Livewire\Livewire;
use Rupirate\Embassy\Claim\CacheClaimStore;
use Rupirate\Embassy\Core\ActionToken;
use Rupirate\Embassy\Core\AgentRenderer;
use Rupirate\Embassy\Core\ClaimStore;
use Rupirate\Embassy\Core\FormResolver;
use Rupirate\Embassy\Core\HumanProps;
use Rupirate\Embassy\Core\MarkdownPreview;
use Rupirate\Embassy\Core\Node;
use Rupirate\Embassy\Core\NymlError;
use Rupirate\Embassy\Core\Parser;
use Rupirate\Embassy\Exceptions\EmbassyConfigException;

/**
 * One NYML definition serves human pages and AI agents from the same controller data.
 *
 * Formats are selected per request: agent markdown, JSON (API/SPA), or a human
 * HTML adapter (Inertia, Blade, Livewire view, callback). Detection chooses format only
 * — never authorization.
 */
class EmbassyManager
{
    public function __construct(
        private Application $app,
        private Config $config,
        private VisitorDetector $detector,
    ) {}

    /**
     * Render one NYML definition across frontend styles.
     *
     * $channels (all optional):
     * - inertia: string component name
     * - blade: string view name
     * - livewire: string full-page component / view name
     * - json: callable(array $data, array $embassy, Request $request): mixed
     * - html: callable(array $data, array $embassy, Request $request): mixed
     * - default: string fallback channel
     *
     * String shorthand: page('customers.show', $data, 'Customers/Show') means inertia.
     */
    public function page(string $key, array $data = [], array|string|null $channels = null, ?string $component = null): mixed
    {
        if ($channels === null || is_string($channels)) {
            $channels = ['inertia' => $component ?: $channels ?: $this->componentFor($key)];
        } elseif ($component !== null) {
            $channels['inertia'] = $component;
        }

        $request = $this->app->make(Request::class);
        // embassy.page middleware must not re-negotiate a response this
        // method already negotiated.
        $request->attributes->set('embassy_handled', true);
        $format = $this->detector->format($request);
        [$pageNode, $filename] = $this->loadPageNode($key);
        $normalized = $this->normalizeData($this->withVars($pageNode, $data));

        if ($format === 'agent_markdown') {
            return $this->agentResponse($request, $pageNode, $normalized, $filename);
        }

        $embassyProps = $this->humanProps($pageNode, $normalized, $filename);

        if ($format === 'json') {
            if ($this->hasChannel($channels, 'json')) {
                return $this->jsonResponse($channels['json'], $normalized, $embassyProps, $request);
            }
            // Never answer a JSON caller with an HTML/Inertia page.
            abort(406, 'JSON response is not configured for this endpoint. Add a json channel.');
        }

        $human = $this->selectHumanChannel($channels);
        if ($human === null) {
            throw new EmbassyConfigException(
                "No human response channel configured for '{$key}'. Provide inertia/blade/livewire/json/html."
            );
        }

        return $this->humanResponse($human['type'], $human['value'], $key, $normalized, $embassyProps, $request);
    }

    private function agentResponse(Request $request, Node $pageNode, array $normalized, string $filename): Response
    {
        $renderer = new AgentRenderer([
            'secret' => $this->secret(),
            'routes' => $this->routeResolver(),
            'base_url' => $this->canonicalBaseUrl(),
            'strict' => $this->strict(),
            'mark_untrusted' => (bool) $this->config->get('embassy.mark_untrusted', true),
            'token_ttl' => null,
            'default_ttl' => (int) $this->config->get('embassy.token_ttl', 900),
            'user_id' => $this->userId($request),
            'session_id' => $this->sessionId($request),
            'filename' => $filename,
        ]);

        $body = $renderer->renderMarkdown($pageNode, $normalized);
        if ($request->attributes->get('embassy_md_preview') === true) {
            $body = MarkdownPreview::format($body);
        }

        $cacheControl = 'private, no-store';
        [$metaNode, $contentNode] = AgentRenderer::splitPage($pageNode);
        $cache = $metaNode?->childValue('cache');
        $cacheEnabled = is_string($cache) && in_array(strtolower($cache), ['true', '1', 'yes', 'on'], true);
        if ($cacheEnabled && ! $this->pageHasAgentForm($contentNode)) {
            $cacheControl = 'private, max-age=60';
        }

        return new Response($body, 200, [
            'Content-Type' => 'text/markdown; charset=utf-8',
            'Cache-Control' => $cacheControl,
            'Vary' => 'User-Agent, Accept, Cookie',
        ]);
    }

    private function withVars(Node $pageNode, array $data): array
    {
        return AgentRenderer::withVars($pageNode, $data);
    }

    /**
     * Store data for embassy.page middleware when returning Inertia/view responses.
     */
    public function provide(array $data): array
    {
        $this->app->make(Request::class)->attributes->set('embassy_data', $data);

        return $data;
    }

    public function manifest(string $key, array $data = []): array
    {
        [$pageNode, $filename] = $this->loadPageNode($key);
        $normalized = $this->normalizeData($this->withVars($pageNode, $data));
        // A manifest describes the page shape; it must not require
        // controller data, so missing placeholders render empty here.
        $props = $this->humanProps($pageNode, $normalized, $filename, false);

        $strings = $props['strings'] ?? [];
        $lists = $props['lists'] ?? [];
        $forms = $props['forms'] ?? [];

        return [
            'key' => $key,
            'strings' => array_keys(is_array($strings) ? $strings : (array) $strings),
            'lists' => array_keys(is_array($lists) ? $lists : (array) $lists),
            'forms' => is_array($forms) ? $forms : (array) $forms,
        ];
    }

    private function humanProps(Node $pageNode, array $normalized, string $filename, ?bool $strict = null): array
    {
        $props = HumanProps::build($pageNode, $normalized, [
            'routes' => $this->routeResolver(),
            'strict' => $strict ?? $this->strict(),
            'filename' => $filename,
        ]);

        foreach (['strings', 'lists', 'forms'] as $section) {
            if (($props[$section] ?? null) === []) {
                $props[$section] = new \stdClass;
            }
        }

        return $props;
    }

    /** @return array{type:string,value:mixed}|null */
    private function selectHumanChannel(array $channels): ?array
    {
        $default = $channels['default'] ?? $this->config->get('embassy.default_human', 'inertia');
        $candidates = [];
        if (is_string($default) && $this->hasChannel($channels, $default)) {
            $candidates[] = $default;
        }
        foreach (['inertia', 'blade', 'livewire', 'html'] as $type) {
            if (! in_array($type, $candidates, true) && $this->hasChannel($channels, $type)) {
                $candidates[] = $type;
            }
        }

        foreach ($candidates as $type) {
            return ['type' => $type, 'value' => $channels[$type]];
        }

        return null;
    }

    private function hasChannel(array $channels, string $name): bool
    {
        return array_key_exists($name, $channels) && $channels[$name] !== null && $channels[$name] !== false;
    }

    private function humanResponse(string $type, mixed $value, string $key, array $data, array $embassyProps, Request $request): mixed
    {
        $payload = array_merge($data, ['embassy' => $embassyProps]);

        return match ($type) {
            'inertia' => $this->inertiaResponse(is_string($value) && $value !== '' ? $value : $this->componentFor($key), $payload),
            'blade' => view((string) $value, $payload),
            'livewire' => $this->livewireResponse((string) $value, $payload),
            'json' => $this->jsonResponse($value, $data, $embassyProps, $request),
            'html' => is_callable($value) ? $value($data, $embassyProps, $request) : response((string) $value),
            default => throw new EmbassyConfigException("Unsupported human channel '{$type}'."),
        };
    }

    private function livewireResponse(string $value, array $payload): mixed
    {
        // Full-page Livewire v3/v4 component class or view name.
        if (class_exists($value) && class_exists(Livewire::class)) {
            return app()->call($value);
        }

        return view($value, $payload);
    }

    private function inertiaResponse(string $component, array $payload): mixed
    {
        if (! class_exists(Inertia::class)) {
            throw new EmbassyConfigException(
                'The inertia channel requires inertiajs/inertia-laravel. Install it or use blade/json/html/livewire.'
            );
        }

        return Inertia::render($component, $payload);
    }

    private function jsonResponse(mixed $handler, array $data, array $embassyProps, Request $request): mixed
    {
        $value = $handler;
        if ($handler === true || $handler === 'passthrough') {
            $value = $data;
        } elseif (is_callable($handler)) {
            $value = $handler($data, $embassyProps, $request);
        }

        if ($value instanceof Response || $value instanceof JsonResponse || $value instanceof Responsable) {
            return $value;
        }
        if ($value instanceof JsonResource) {
            return $value;
        }
        if ($value instanceof Arrayable) {
            return response()->json($value->toArray());
        }

        return response()->json($value);
    }

    /** 'customers.show' -> 'Customers/Show', config-overridable. */
    public function componentFor(string $key): string
    {
        $override = $this->config->get('embassy.components.'.$key);
        if (is_string($override) && $override !== '') {
            return $override;
        }

        return collect(explode('.', $key))
            ->map(fn (string $part) => str($part)->studly()->toString())
            ->implode('/');
    }

    /**
     * Action-token signing key. Derived from APP_KEY with domain
     * separation, so no extra environment variable is needed and the
     * key is never reused for another protocol.
     */
    public function secret(): ?string
    {
        $appKey = $this->config->get('app.key');
        if (is_string($appKey) && $appKey !== '') {
            return hash_hmac('sha256', 'rupirate-embassy:action-token', $appKey);
        }

        return null;
    }

    public function strict(): bool
    {
        return ! $this->app->environment('production');
    }

    public function claimStore(): ClaimStore
    {
        $store = $this->config->get('cache.default');

        $driver = $this->config->get('cache.stores.'.$store.'.driver');
        $trusted = $this->config->get('embassy.claim_store_trusted_drivers', []);
        $trusted = is_array($trusted) ? array_values(array_filter($trusted, 'is_string')) : [];

        if ($this->app->environment('production')
            && ! in_array($driver, array_merge(CacheClaimStore::TRUSTED_DRIVERS, $trusted), true)) {
            throw new EmbassyConfigException(
                'embassy claim store must be a shared atomic cache store '
                .'(redis, memcached, database or dynamodb) in production; '
                .'driver '.var_export($driver, true).' cannot claim '
                .'one-time tokens safely. Set CACHE_STORE to a shared '
                .'store, or allowlist a custom atomic driver via '
                .'embassy.claim_store_trusted_drivers.'
            );
        }

        /** @var CacheFactory $cache */
        $cache = $this->app->make(CacheFactory::class);

        return new CacheClaimStore(
            $cache->store($store),
            $driver,
            $this->app->environment('production'),
            $trusted,
        );
    }

    public function routeResolver(): callable
    {
        return function (string $name, array $params): string {
            $route = Route::getRoutes()->getByName($name);
            if (! $route) {
                throw new NymlError("unknown route '{$name}'");
            }

            $needed = $route->parameterNames();
            foreach ($needed as $param) {
                if (! array_key_exists($param, $params)) {
                    throw new NymlError("route '{$name}' needs param '{$param}'");
                }
            }
            $extra = array_diff(array_keys($params), $needed);
            if ($extra) {
                throw new NymlError(
                    "route '{$name}' got unknown params ".json_encode(array_values($extra))
                );
            }

            return route($name, $params, false);
        };
    }

    public function resolveFormForSubmit(string $pageKey, string $formOwner, array $tokenPayload): ?array
    {
        try {
            [$pageNode, $filename] = $this->loadPageNode($pageKey);
        } catch (\Throwable) {
            return null;
        }

        $formNode = $this->findFormNode($pageNode, $formOwner);
        if (! $formNode) {
            return null;
        }

        try {
            $resolved = FormResolver::resolve($formNode, [], [
                'routes' => fn (string $name, array $params) => route($name, $tokenPayload['params'] ?? [], false),
                'strict' => false,
                'filename' => $filename,
            ]);
        } catch (\Throwable) {
            return null; // 422 without a form block beats a 500
        }

        $resolved['route'] = $tokenPayload['route'];
        $resolved['params'] = $tokenPayload['params'] ?? [];
        $resolved['method'] = $tokenPayload['method'] ?? $resolved['method'];
        $resolved['url'] = route($tokenPayload['route'], $resolved['params'], false);

        return $resolved;
    }

    public function freshToken(array $tokenPayload, ?array $resolvedForm, Request $request): string
    {
        $secret = $this->secret();
        if (! $secret) {
            throw new EmbassyConfigException(
                'APP_KEY is not configured; Embassy derives its token secret from APP_KEY.'
            );
        }

        return ActionToken::issue(
            $secret,
            $tokenPayload['route'],
            $tokenPayload['params'] ?? [],
            $tokenPayload['method'] ?? 'POST',
            [
                'ttl' => $resolvedForm['ttl'] ?? (int) $this->config->get('embassy.token_ttl', 900),
                // Preserve the exact subject binding: a stateless token
                // must stay stateless, not silently become session-bound
                // because this request happened to start a session.
                'sub' => $tokenPayload['sub'] ?? null,
                'user_id' => ($tokenPayload['sub'] ?? null) !== null ? $this->userId($request) : null,
                'session_id' => ($tokenPayload['sub'] ?? null) !== null ? $this->sessionId($request) : null,
            ]
        );
    }

    public function userId(Request $request): mixed
    {
        return $request->user()?->getAuthIdentifier();
    }

    public function sessionId(Request $request): ?string
    {
        if ($request->hasSession() && $request->session()->isStarted()) {
            return $request->session()->getId() ?: null;
        }

        return null;
    }

    /**
     * Validate every definition file under embassy.path (recursively):
     * parse with includes expanded, check placeholder syntax, audience
     * rules, and every form's route/method/ttl/params against the real
     * route table. Returns a list of ['key' => page key, 'file' => path].
     * Throws on the first problem.
     *
     * @return list<array{key: string, file: string}>
     */
    public function validateDefinitions(?string $onlyKey = null): array
    {
        $base = rtrim((string) $this->config->get('embassy.path'), '/');
        if (! is_dir($base)) {
            throw new EmbassyConfigException("Embassy path not found: {$base}");
        }

        if ($onlyKey !== null) {
            [$pageNode, $filename] = $this->loadPageNode($onlyKey);
            $this->validatePageNode($pageNode, $filename);

            return [['key' => $onlyKey, 'file' => $filename]];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.nyml')) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        $validated = [];
        foreach ($files as $path) {
            if (str_starts_with(basename($path), '_')) {
                continue; // include partial; validated via including pages
            }
            $relative = substr($path, strlen($base) + 1, -strlen('.nyml'));
            $fileKey = str_replace('/', '.', $relative);
            $tree = Parser::parse($this->readNyml($path, $base), basename($path));
            foreach ($tree->children as $nodeKey => $pageNode) {
                if (! $pageNode instanceof Node || ! $pageNode->isBlock()) {
                    continue;
                }
                $this->assertPageShape($pageNode, basename($path));
                $this->validatePageNode($pageNode, basename($path));
                $validated[] = ['key' => $fileKey.'.'.$nodeKey, 'file' => $path];
            }
        }

        return $validated;
    }

    private function validatePageNode(Node $pageNode, string $filename): void
    {
        [, $contentNode] = AgentRenderer::splitPage($pageNode);
        // Placeholder syntax + condition syntax, without needing data.
        $walk = function (Node $node) use (&$walk, $filename): void {
            foreach ($node->children as $key => $child) {
                if (! $child instanceof Node) {
                    continue;
                }
                if ($child->isLeaf()) {
                    if ($key === 'when' || $key === 'unless') {
                        \Rupirate\Embassy\Core\Condition::resolve((string) $child->value, [], $child->line, $filename);
                    } elseif ($key !== 'route' && $key !== 'method' && $key !== 'ttl'
                        && $key !== 'agent') {
                        \Rupirate\Embassy\Core\TextRenderer::render((string) $child->value, [], [
                            'strict' => false,
                            'strict_syntax' => true,
                            'line' => $child->line,
                            'filename' => $filename,
                        ]);
                    }
                } else {
                    $walk($child);
                }
            }
        };
        $walk($contentNode);

        // Every form: route exists, params match the route, method/ttl valid.
        $forms = function (Node $node) use (&$forms, $filename): void {
            foreach ($node->children as $key => $child) {
                if (! $child instanceof Node || $child->isLeaf()) {
                    continue;
                }
                if ($key === 'form') {
                    // Unknown field keys are author typos or removed
                    // language keys; runtime ignores them, so validation
                    // is where they must fail loudly instead of silently
                    // doing nothing.
                    $knownFieldKeys = ['label', 'type', 'required', 'placeholder', 'default',
                        'help', 'min', 'max', 'step', 'rows', 'cols', 'pattern',
                        'autocomplete', 'accept', 'inputmode', 'options', 'when', 'unless'];
                    $fieldsNode = $child->get('fields');
                    if ($fieldsNode !== null && $fieldsNode->isBlock()) {
                        foreach ($fieldsNode->children as $fieldName => $fieldNode) {
                            if (! $fieldNode instanceof Node || ! $fieldNode->isBlock()) {
                                continue;
                            }
                            foreach ($fieldNode->children as $fieldKey => $fieldChild) {
                                if (! in_array($fieldKey, $knownFieldKeys, true)) {
                                    throw new \Rupirate\Embassy\Core\NymlError(
                                        "unknown field key '{$fieldKey}' on field '{$fieldName}'",
                                        $fieldChild instanceof Node ? $fieldChild->line : null,
                                        $filename,
                                    );
                                }
                            }
                        }
                    }
                    // Validation has no controller data, so a declared
                    // param like `table: :table.id` resolves to '' and
                    // route() would throw "missing parameter" even though
                    // the NYML is valid. Substitute a dummy value only
                    // for placeholder params that resolved empty; the
                    // resolver still checks the route exists and that
                    // declared param names match (missing/extra fail),
                    // and a literal empty param still fails as at runtime.
                    $resolver = $this->routeResolver();
                    $paramsNode = $child->get('params');
                    $routes = function (string $name, array $params) use ($resolver, $paramsNode): string {
                        foreach ($params as $pname => $value) {
                            $template = $paramsNode?->get($pname)?->value ?? '';
                            if ($value === '' && str_contains($template, ':')) {
                                $params[$pname] = '0';
                            }
                        }

                        return $resolver($name, $params);
                    };
                    \Rupirate\Embassy\Core\FormResolver::resolve($child, [], [
                        'routes' => $routes,
                        'strict' => false,
                        'filename' => $filename,
                        'default_ttl' => (int) $this->config->get('embassy.token_ttl', 900),
                    ]);
                } else {
                    $forms($child);
                }
            }
        };
        $forms($contentNode);
    }

    /** @return array{0: Node, 1: string} page node + filename */
    public function loadPageNode(string $key): array
    {
        $parts = explode('.', $key);
        if (count($parts) < 2
            || array_filter($parts, fn (string $part) => ! preg_match('/^[A-Za-z0-9_-]+$/', $part)) !== []) {
            throw new EmbassyConfigException(
                "Invalid NYML page key '{$key}': expected 'file.node' "
                ."(e.g. 'customers.show'), optionally nested ('admin.customers.show')."
            );
        }
        $nodeKey = array_pop($parts);
        $base = rtrim((string) $this->config->get('embassy.path'), '/');
        $path = $base.'/'.implode('/', $parts).'.nyml';

        if (! is_file($path)) {
            throw new EmbassyConfigException(
                "NYML definition not found for '{$key}': expected {$path}"
            );
        }

        $tree = Parser::parse($this->readNyml($path, $base), basename($path));
        $pageNode = $tree->children[$nodeKey] ?? null;
        if (! $pageNode instanceof Node) {
            throw new EmbassyConfigException(
                "NYML page node '{$nodeKey}:' not found in {$path}"
            );
        }
        $this->assertPageShape($pageNode, basename($path));

        return [$pageNode, basename($path)];
    }

    private function readNyml(string $path, string $base, array $seen = [], int $depth = 0): string
    {
        if ($depth > 20) {
            throw new EmbassyConfigException("NYML include depth exceeded: {$path}");
        }
        $real = realpath($path);
        $realBase = realpath($base) ?: $base;
        if ($real === false || ! str_starts_with($real, rtrim($realBase, '/').'/')) {
            throw new EmbassyConfigException("NYML include path is not allowed: {$path}");
        }
        if (isset($seen[$real])) {
            throw new EmbassyConfigException("NYML include cycle detected: {$path}");
        }
        $seen[$real] = true;
        $source = @file_get_contents($real);
        if ($source === false) {
            throw new EmbassyConfigException("NYML file could not be read: {$path}");
        }
        $lines = preg_split('/\r\n|\r|\n/', $source) ?: [];
        $out = [];
        $multilineIndent = null;
        foreach ($lines as $line) {
            // An include: line inside a | multiline block is literal
            // content, not a preprocessor directive.
            if ($multilineIndent !== null) {
                $indent = strlen($line) - strlen(ltrim($line, ' '));
                if (trim($line) === '' || $indent >= $multilineIndent) {
                    $out[] = $line;

                    continue;
                }
                $multilineIndent = null;
            }
            if (preg_match('/^(\s*)[a-z_][a-z0-9_]*:\s*\|\s*$/', $line, $mm)) {
                $multilineIndent = strlen($mm[1]) + 2;
                $out[] = $line;

                continue;
            }
            if (preg_match('/^(\s*)include:\s*([A-Za-z0-9_.\/-]+)\s*$/', $line, $m)) {
                $indent = $m[1];
                $include = str_replace('.', '/', $m[2]);
                $includePath = $base.'/'.$include.'.nyml';
                $included = $this->readNyml($includePath, $base, $seen, $depth + 1);
                $includedLines = preg_split('/\r\n|\r|\n/', rtrim($included, "\n")) ?: [];
                $min = null;
                foreach ($includedLines as $incLine) {
                    if (trim($incLine) === '') {
                        continue;
                    }
                    $n = strlen($incLine) - strlen(ltrim($incLine, ' '));
                    $min = $min === null ? $n : min($min, $n);
                }
                $min ??= 0;
                foreach ($includedLines as $incLine) {
                    if ($incLine === '') {
                        $out[] = '';

                        continue;
                    }
                    $out[] = $indent.substr($incLine, $min);
                }

                continue;
            }
            $out[] = $line;
        }

        return implode("\n", $out)."\n";
    }

    private function findFormNode(Node $node, string $owner): ?Node
    {
        [, $content] = AgentRenderer::splitPage($node);
        foreach ($content->children as $key => $child) {
            if (! $child instanceof Node) {
                continue;
            }
            if ($key === $owner && isset($child->children['form'])) {
                return $child->children['form'];
            }
            if (in_array($key, ['human_only', 'agent_only'], true)) {
                $found = $this->findFormNodeIn($child, $owner);
                if ($found) {
                    return $found;
                }
            }
        }

        return null;
    }

    private function findFormNodeIn(Node $node, string $owner): ?Node
    {
        foreach ($node->children as $key => $child) {
            if (! $child instanceof Node) {
                continue;
            }
            if ($key === $owner && isset($child->children['form'])) {
                return $child->children['form'];
            }
            if (in_array($key, ['human_only', 'agent_only'], true)) {
                $found = $this->findFormNodeIn($child, $owner);
                if ($found) {
                    return $found;
                }
            }
        }

        return null;
    }

    private function pageHasAgentForm(Node $node): bool
    {
        foreach ($node->children as $key => $child) {
            if (! $child instanceof Node || $child->isLeaf()) {
                continue;
            }
            if ($key === 'form') {
                $agent = $child->childValue('agent');
                if (is_string($agent) && strtolower($agent) === 'true') {
                    return true;
                }
            }
            if ($this->pageHasAgentForm($child)) {
                return true;
            }
        }
        return false;
    }

    private function assertPageShape(Node $pageNode, string $filename): void
    {
        $meta = $pageNode->get('meta');
        $page = $pageNode->get('page');
        if (! $meta instanceof Node || ! $meta->isBlock() || ! $page instanceof Node || ! $page->isBlock()) {
            throw new EmbassyConfigException(
                "NYML page must contain 'meta:' and 'page:' blocks in {$filename}."
            );
        }
        $title = $meta->childValue('title');
        if (! is_string($title) || trim($title) === '') {
            throw new EmbassyConfigException("NYML meta.title is required in {$filename}.");
        }
        foreach (array_keys($meta->children) as $key) {
            if (! in_array($key, ['title', 'cache'], true)) {
                throw new EmbassyConfigException("Unknown meta key '{$key}' in {$filename}.");
            }
        }
        $cache = $meta->childValue('cache');
        if ($cache !== null && ! in_array(strtolower($cache), ['true', 'false', '1', '0', 'yes', 'no', 'on', 'off'], true)) {
            throw new EmbassyConfigException("meta.cache must be boolean in {$filename}.");
        }
    }

    public function canonicalBaseUrl(): ?string
    {
        $baseUrl = $this->config->get('app.url');

        return is_string($baseUrl) && trim($baseUrl) !== ''
            ? rtrim($baseUrl, '/')
            : null;
    }

    /** Models/collections/paginators/Arrayable -> plain arrays for the core. */
    private function normalizeData(array $data): array
    {
        $normalize = function ($value) use (&$normalize) {
            if ($value instanceof Paginator || $value instanceof CursorPaginator) {
                return $this->normalizePaginator($value, $normalize);
            }
            if ($value instanceof \DateTimeInterface) {
                return $value; // date formatter handles it; do not flatten to []
            }
            if ($value instanceof \BackedEnum) {
                return $value->value;
            }
            if ($value instanceof \UnitEnum) {
                return $value->name;
            }
            if ($value instanceof Arrayable) {
                $value = $value->toArray();
            }
            if (is_array($value)) {
                return array_map($normalize, $value);
            }
            if (is_object($value)) {
                $vars = get_object_vars($value);
                if ($vars !== []) {
                    return $normalize($vars);
                }

                return $value instanceof \Stringable ? (string) $value : $value;
            }

            return $value;
        };

        return array_map($normalize, $data);
    }

    private function normalizePaginator(mixed $paginator, callable $normalize): array
    {
        $items = method_exists($paginator, 'items') ? $paginator->items() : [];
        $items = array_map($normalize, is_array($items) ? $items : iterator_to_array($items));

        $out = [
            'items' => array_values($items),
            'pagination' => [
                'current_page' => method_exists($paginator, 'currentPage') ? $paginator->currentPage() : null,
                'per_page' => method_exists($paginator, 'perPage') ? $paginator->perPage() : null,
                'next_url' => method_exists($paginator, 'nextPageUrl') ? $paginator->nextPageUrl() : null,
                'prev_url' => method_exists($paginator, 'previousPageUrl') ? $paginator->previousPageUrl() : null,
            ],
        ];

        if ($paginator instanceof LengthAwarePaginator) {
            $out['pagination']['total'] = $paginator->total();
            $out['pagination']['last_page'] = $paginator->lastPage();
            $out['pagination']['from'] = $paginator->firstItem();
            $out['pagination']['to'] = $paginator->lastItem();
        }

        return $out;
    }
}
