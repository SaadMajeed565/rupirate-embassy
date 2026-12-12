<?php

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
use Rupirate\Embassy\Core\Node;
use Rupirate\Embassy\Core\NymlError;
use Rupirate\Embassy\Core\Parser;
use Rupirate\Embassy\Exceptions\EmbassyConfigException;

/**
 * One NYML definition serves human pages and AI agents from the same controller data.
 *
 * Formats are negotiated per request: agent markdown/html, JSON (API/SPA), or a human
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
    public function page(string $key, array $data = [], array|string|null $channels = null): mixed
    {
        if ($channels === null || is_string($channels)) {
            $channels = ['inertia' => $channels ?: $this->componentFor($key)];
        }

        $request = $this->app->make(Request::class);
        $format = $this->detector->format($request);
        [$pageNode, $filename] = $this->loadPageNode($key);
        $normalized = $this->normalizeData($this->withVars($pageNode, $data));

        if (in_array($format, ['agent_markdown', 'agent_html'], true)) {
            return $this->agentResponse($request, $format, $pageNode, $normalized, $filename);
        }

        $embassyProps = $this->humanProps($pageNode, $normalized, $filename);

        if ($format === 'json') {
            if ($this->hasChannel($channels, 'json')) {
                return $this->jsonResponse($channels['json'], $normalized, $embassyProps, $request);
            }
            // BC: page() / html-only endpoints should not break JSON callers unexpectedly.
            $human = $this->selectHumanChannel($channels);
            if ($human !== null) {
                return $this->humanResponse($human['type'], $human['value'], $key, $normalized, $embassyProps, $request);
            }
            abort(406, 'JSON response is not configured for this endpoint.');
        }

        $human = $this->selectHumanChannel($channels);
        if ($human === null) {
            throw new EmbassyConfigException(
                "No human response channel configured for '{$key}'. Provide inertia/blade/livewire/json/html."
            );
        }

        return $this->humanResponse($human['type'], $human['value'], $key, $normalized, $embassyProps, $request);
    }

    private function agentResponse(Request $request, string $format, Node $pageNode, array $normalized, string $filename): Response
    {
        $renderer = new AgentRenderer([
            'secret' => $this->secret(),
            'routes' => $this->routeResolver(),
            'base_url' => $this->baseUrl($request),
            'strict' => $this->strict(),
            'mark_untrusted' => (bool) $this->config->get('embassy.mark_untrusted', true),
            'token_ttl' => null,
            'default_ttl' => (int) $this->config->get('embassy.token_ttl', 900),
            'user_id' => $this->userId($request),
            'session_id' => $this->sessionId($request),
            'filename' => $filename,
        ]);

        $body = $format === 'agent_markdown'
            ? $renderer->renderMarkdown($pageNode, $normalized)
            : $renderer->renderHtml($pageNode, $normalized);

        return new Response($body, 200, [
            'Content-Type' => $format === 'agent_markdown'
                ? 'text/markdown; charset=utf-8'
                : 'text/html; charset=utf-8',
            'Cache-Control' => 'private, no-store',
            'Vary' => 'User-Agent, Accept, Cookie',
        ]);
    }

    private function withVars(Node $pageNode, array $data): array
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
        $props = $this->humanProps($pageNode, $normalized, $filename);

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

    private function humanProps(Node $pageNode, array $normalized, string $filename): array
    {
        $props = HumanProps::build($pageNode, $normalized, [
            'routes' => $this->routeResolver(),
            'strict' => $this->strict(),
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
        foreach (['inertia', 'blade', 'livewire', 'html', 'json'] as $type) {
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

    public function secret(): ?string
    {
        $secret = $this->config->get('embassy.secret');
        if (is_string($secret) && $secret !== '') {
            return $secret;
        }

        $appKey = $this->config->get('app.key');
        if (is_string($appKey) && $appKey !== '') {
            return hash_hmac('sha256', 'rupirate-embassy:action-token', $appKey);
        }

        return null;
    }

    public function strict(): bool
    {
        $strict = $this->config->get('embassy.strict');
        if ($strict !== null) {
            return filter_var($strict, FILTER_VALIDATE_BOOLEAN);
        }

        return ! $this->app->environment('production');
    }

    public function claimStore(): ClaimStore
    {
        $store = $this->config->get('embassy.claim_store')
            ?: $this->config->get('cache.default');

        $driver = $this->config->get('cache.stores.'.$store.'.driver');

        if ($this->app->environment('production') && in_array($driver, ['file', 'array', null], true)) {
            throw new EmbassyConfigException(
                'embassy claim store must be a shared atomic cache store '
                .'(redis, memcached or database) in production; '
                .'file/array drivers cannot claim one-time tokens safely. '
                .'Set EMBASSY_CLAIM_STORE to a shared store.'
            );
        }

        /** @var CacheFactory $cache */
        $cache = $this->app->make(CacheFactory::class);

        return new CacheClaimStore(
            $cache->store($store),
            $driver,
            $this->app->environment('production'),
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

        $resolved = FormResolver::resolve($formNode, [], [
            'routes' => fn (string $name, array $params) => route($name, $tokenPayload['params'] ?? [], false),
            'strict' => false,
            'filename' => $filename,
        ]);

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
                'embassy secret is not configured (set EMBASSY_SECRET or APP_KEY).'
            );
        }

        return ActionToken::issue(
            $secret,
            $tokenPayload['route'],
            $tokenPayload['params'] ?? [],
            $tokenPayload['method'] ?? 'POST',
            [
                'ttl' => $resolvedForm['ttl'] ?? (int) $this->config->get('embassy.token_ttl', 900),
                'sub' => $tokenPayload['sub'] ?? null,
                'user_id' => $this->userId($request),
                'session_id' => $this->sessionId($request),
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

    /** @return array{0: Node, 1: string} page node + filename */
    public function loadPageNode(string $key): array
    {
        $parts = explode('.', $key);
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

        return [$pageNode, basename($path)];
    }

    private function readNyml(string $path, string $base, array $seen = []): string
    {
        $real = realpath($path);
        $realBase = realpath($base) ?: $base;
        if ($real === false || ! str_starts_with($real, $realBase)) {
            throw new EmbassyConfigException("NYML include path is not allowed: {$path}");
        }
        if (isset($seen[$real])) {
            throw new EmbassyConfigException("NYML include cycle detected: {$path}");
        }
        $seen[$real] = true;
        $source = file_get_contents($real);
        $lines = preg_split('/\r\n|\r|\n/', $source ?: '') ?: [];
        $out = [];
        foreach ($lines as $line) {
            if (preg_match('/^(\s*)include:\s*([A-Za-z0-9_.\/-]+)\s*$/', $line, $m)) {
                $indent = $m[1];
                $include = str_replace('.', '/', $m[2]);
                $includePath = $base.'/'.$include.'.nyml';
                $included = $this->readNyml($includePath, $base, $seen);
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
        foreach ($node->children as $key => $child) {
            if (! $child instanceof Node) {
                continue;
            }
            if ($key === $owner && isset($child->children['form'])) {
                return $child->children['form'];
            }
            if (in_array($key, ['human_only', 'agent_only'], true)) {
                $found = $this->findFormNode($child, $owner);
                if ($found) {
                    return $found;
                }
            }
        }

        return null;
    }

    private function baseUrl(Request $request): ?string
    {
        return $this->config->get('embassy.base_url')
            ?: $request->getSchemeAndHttpHost();
    }

    /** Models/collections/paginators/Arrayable -> plain arrays for the core. */
    private function normalizeData(array $data): array
    {
        $normalize = function ($value) use (&$normalize) {
            if ($value instanceof Paginator || $value instanceof CursorPaginator) {
                return $this->normalizePaginator($value, $normalize);
            }
            if ($value instanceof Arrayable) {
                $value = $value->toArray();
            }
            if (is_array($value)) {
                return array_map($normalize, $value);
            }
            if (is_object($value)) {
                return $normalize(get_object_vars($value));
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
