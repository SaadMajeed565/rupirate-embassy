<?php

namespace Rupirate\Negotiate;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Rupirate\Negotiate\Claim\CacheClaimStore;
use Rupirate\Negotiate\Core\ActionToken;
use Rupirate\Negotiate\Core\AgentRenderer;
use Rupirate\Negotiate\Core\ClaimStore;
use Rupirate\Negotiate\Core\FormResolver;
use Rupirate\Negotiate\Core\HumanProps;
use Rupirate\Negotiate\Core\Node;
use Rupirate\Negotiate\Core\NymlError;
use Rupirate\Negotiate\Core\Parser;
use Rupirate\Negotiate\Exceptions\NegotiateConfigException;

/**
 * Embassy::page('customers.show', $data) — one .nyml definition serves
 * the human Inertia/Vue page and AI agents, from the same controller data.
 *
 * Visitor detection chooses the output format only. It must never change
 * what data a visitor is allowed to see or what actions they are allowed
 * to take. A request claiming to be a known AI bot gets the same
 * authorization as any other request from the same session.
 *
 * Human props shape: the resolved NYML payload (strings/lists/forms) is
 * passed under the `embassy` prop (and `negotiate` for BC); the raw controller $data is passed
 * alongside it (those keys are reserved and overwritten).
 */
class NegotiateManager
{
    public function __construct(
        private Application $app,
        private Config $config,
        private VisitorDetector $detector,
    ) {
    }

    public function page(string $key, array $data = [], ?string $component = null): InertiaResponse|Response
    {
        $request = $this->app->make(Request::class);
        $format = $this->detector->format($request);
        [$pageNode, $filename] = $this->loadPageNode($key);
        $normalized = $this->normalizeData($data);

        if ($format === 'human') {
            $props = HumanProps::build($pageNode, $normalized, [
                'routes' => $this->routeResolver(),
                'strict' => $this->strict(),
                'filename' => $filename,
            ]);

            // Empty maps must JSON-encode as {} not [] for Vue.
            foreach (['strings', 'lists', 'forms'] as $section) {
                if (($props[$section] ?? null) === []) {
                    $props[$section] = new \stdClass();
                }
            }

            return Inertia::render(
                $component ?? $this->componentFor($key),
                array_merge($data, ['embassy' => $props, 'negotiate' => $props])
            );
        }

        $renderer = new AgentRenderer([
            'secret' => $this->secret(),
            'routes' => $this->routeResolver(),
            'base_url' => $this->baseUrl($request),
            'strict' => $this->strict(),
            'mark_untrusted' => (bool) $this->config->get('embassy.mark_untrusted', true),
            'token_ttl' => null, // per-form ttl: in the .nyml wins; else core default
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
            // Agent pages may hold signed tokens / private data.
            'Cache-Control' => 'private, no-store',
            'Vary' => 'User-Agent, Accept, Cookie',
        ]);
    }

    /** 'customers.show' -> 'Customers/Show', config-overridable. */
    public function componentFor(string $key): string
    {
        $override = $this->config->get('embassy.components.' . $key);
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
            // Domain-separated derivation so the token secret is never the
            // raw APP_KEY, while still working with zero extra config.
            return hash_hmac('sha256', 'rupirate-negotiate:action-token', $appKey);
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

        $driver = $this->config->get('cache.stores.' . $store . '.driver');

        if ($this->app->environment('production') && in_array($driver, ['file', 'array', null], true)) {
            throw new NegotiateConfigException(
                'negotiate claim store must be a shared atomic cache store '
                . '(redis, memcached or database) in production; '
                . 'file/array drivers cannot claim one-time tokens safely. '
                . 'Set NEGOTIATE_CLAIM_STORE to a shared store.'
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

    /**
     * Route-name resolver for the core: validates params against the named
     * Laravel route (unknown route / missing / extra params are errors)
     * and returns the path URL.
     */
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
                    "route '{$name}' got unknown params " . json_encode(array_values($extra))
                );
            }

            return route($name, $params, false);
        };
    }

    /**
     * Resolve a form definition for a submit response (422 fresh-token
     * form). Route/params/url come from the verified token payload, so no
     * controller data is needed; labels should be static text.
     */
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

        // The token is authoritative for where the form posts.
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
            throw new NegotiateConfigException(
                'negotiate secret is not configured (set NEGOTIATE_SECRET or APP_KEY).'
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
        // Only bind to a session that actually exists for this request;
        // never start one just to issue a token (stateless agents get
        // sub: null and must present no session cookie on submit).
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
        $path = rtrim((string) $this->config->get('embassy.path'), '/')
            . '/' . implode('/', $parts) . '.nyml';

        if (! is_file($path)) {
            $legacy = resource_path('negotiate/' . implode('/', $parts) . '.nyml');
            if (is_file($legacy)) {
                $path = $legacy;
            } else {
                throw new NegotiateConfigException(
                    "NYML definition not found for '{$key}': expected {$path}"
                );
            }
        }

        $tree = Parser::parse(file_get_contents($path), basename($path));
        $pageNode = $tree->children[$nodeKey] ?? null;
        if (! $pageNode instanceof Node) {
            throw new NegotiateConfigException(
                "NYML page node '{$nodeKey}:' not found in {$path}"
            );
        }

        return [$pageNode, basename($path)];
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

    /** Models/collections/Arrayable -> plain arrays for the core. */
    private function normalizeData(array $data): array
    {
        $normalize = function ($value) use (&$normalize) {
            if ($value instanceof \Illuminate\Contracts\Support\Arrayable) {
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
}
