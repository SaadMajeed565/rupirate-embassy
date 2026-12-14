<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Rupirate\Embassy\EmbassyManager;
use Rupirate\Embassy\VisitorDetector;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class EmbassyPageMiddleware
{
    public function __construct(private EmbassyManager $embassy, private VisitorDetector $detector, private Config $config) {}

    /**
     * Render agent/JSON responses without forcing Embassy::page() in controllers.
     *
     *   Route::middleware(['embassy.format', 'embassy.page:customers.show'])
     *       ->get('/customers/{customer}', fn (Customer $c) => Inertia::render('Customers/Show', $data));
     *
     * - Agent request => NYML from data passed via Embassy::provide($data).
     * - JSON request (and json channel enabled) => JSON from data.
     * - Normal human request => original response passes through (Inertia/view/etc. untouched).
     * - Agent/JSON request with no Embassy::provide($data) fails closed
     *   with 406 instead of silently returning the human page (which
     *   would expose human-only content to agents). Redirects and error
     *   responses pass through untouched.
     */
    public function handle(Request $request, Closure $next, ?string $key = null, string ...$params): SymfonyResponse
    {
        $response = $next($request);

        if ($request->attributes->get('embassy_handled')) {
            return $response;
        }
        if ($response->getStatusCode() >= 400) {
            return $response;
        }

        $format = $this->detector->format($request);
        $isAgent = in_array($format, ['agent_markdown', 'agent_html'], true);
        $isJson = $format === 'json';

        // Human HTML: never interfere; devs can return Inertia::render()/view() freely.
        if (! $isAgent && ! $isJson) {
            return $response;
        }

        $key = $this->resolveKey($request, $key, $params);
        if ($key === null) {
            return $response;
        }

        // For JSON requests with an existing JSON response, keep the original response
        // unless the route explicitly configured a json transform.
        if ($isJson && $response instanceof JsonResponse && ! $this->hasExplicitJsonChannel($request, $key, $params)) {
            return $response;
        }

        $data = $this->extractExplicitData($request);
        if ($data === null) {
            if ($response->isRedirect()) {
                return $response;
            }
            // Fail closed: require Embassy::provide($data) for
            // agent/JSON negotiation. Returning the human response
            // would silently serve human-only content to agents.
            if (function_exists('logger')) {
                logger()->warning(
                    "embassy.page: {$format} request to '{$key}' had no Embassy::provide() data; returning 406."
                );
            }
            $message = 'This page is not available in the requested format.';

            return $isJson
                ? new JsonResponse(['message' => $message], 406)
                : new SymfonyResponse($message."\n", 406, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $channels = $this->channels($request, $key, $params);

        $result = $this->embassy->page($key, $data, $channels);

        return $result instanceof SymfonyResponse ? $result : response($result);
    }

    private function resolveKey(Request $request, ?string $key, array &$params): ?string
    {
        if (is_string($key) && $key !== '') {
            // Allow `embassy.page` with no explicit key when first arg is a channel flag.
            if (in_array($key, ['json', 'inertia', 'blade', 'livewire', 'html'], true) || str_contains($key, '=')) {
                array_unshift($params, $key);
                $key = null;
            }
        }

        if ($key === null || $key === '') {
            $key = $request->route()?->getName();
        }

        return is_string($key) && $key !== '' ? $key : null;
    }

    private function extractExplicitData(Request $request): ?array
    {
        $attr = $request->attributes->get('embassy_data') ?? $request->attributes->get('embassy.data');
        if (is_array($attr)) {
            return $attr;
        }
        if ($attr instanceof Arrayable) {
            $arr = $attr->toArray();

            return is_array($arr) ? $arr : null;
        }

        return null;
    }

    private function hasExplicitJsonChannel(Request $request, string $key, array $params): bool
    {
        $route = $request->route();
        $defaults = $route?->defaults['embassy_channels'] ?? $this->config->get('embassy.pages.'.$key, []);
        if (is_array($defaults) && array_key_exists('json', $defaults)) {
            return true;
        }
        foreach ($params as $param) {
            $param = trim((string) $param);
            if ($param === 'json' || str_starts_with($param, 'json=')) {
                return true;
            }
        }

        return false;
    }

    private function channels(Request $request, string $key, array $params): array
    {
        $route = $request->route();
        $channels = $route?->defaults['embassy_channels'] ?? $this->config->get('embassy.pages.'.$key, []);
        if (! is_array($channels)) {
            $channels = [];
        }

        foreach ($params as $param) {
            $param = trim($param);
            if ($param === '') {
                continue;
            }
            if (str_contains($param, '=')) {
                [$name, $value] = explode('=', $param, 2);
                $name = trim($name);
                $value = trim($value);
                $channels[$name] = $name === 'json' && ($value === '' || $value === 'true' || $value === '1') ? true : $value;

                continue;
            }
            if ($param === 'json') {
                $channels['json'] = true;
            } elseif (in_array($param, ['inertia', 'blade', 'livewire', 'html'], true)) {
                $channels['default'] = $param;
            } else {
                $channels['inertia'] = $param;
                $channels['default'] = $channels['default'] ?? 'inertia';
            }
        }

        if (! isset($channels['inertia']) && $this->config->get('embassy.components.'.$key)) {
            $channels['inertia'] = $this->config->get('embassy.components.'.$key);
        }
        // No implicit json channel; JSON requests keep original JSON unless explicitly configured.

        return $channels;
    }
}
