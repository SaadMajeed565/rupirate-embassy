<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Definition files
    |--------------------------------------------------------------------------
    | One .nyml file per area. Embassy::page('customers.show', $data)
    | reads {path}/customers.nyml and renders its `show:` node.
    | Nested keys map to sub-directories: 'admin.customers.show' reads
    | {path}/admin/customers.nyml, node `show:`.
    */
    'path' => env('EMBASSY_PATH', resource_path('embassy')),

    // Strict mode follows Laravel's environment: strict outside
    // production (uses APP_ENV). Strict throws with filename + line on
    // missing placeholder data and definition errors; production renders
    // missing values empty (and logs) so raw placeholders never leak.

    // Emit the untrusted-data notice at the top of the agent output.
    'mark_untrusted' => env('EMBASSY_MARK_UNTRUSTED', true),

    // Default agent action-token lifetime, seconds (1..86400). Per-form
    // `ttl:` in the .nyml file overrides this. Write forms should use a
    // shorter TTL.
    'token_ttl' => env('EMBASSY_TOKEN_TTL', 900),

    // One-time token claims use the app's default cache store
    // (config('cache.default') / CACHE_STORE). In production it MUST be a
    // shared store with atomic add semantics (redis / memcached / database
    // / dynamodb); other drivers throw when a token is claimed unless the
    // driver is allowlisted below.

    // Extra cache drivers you have verified are shared with atomic
    // add-if-absent semantics, allowlisted for production claims.
    'claim_store_trusted_drivers' => [],

    /*
    |--------------------------------------------------------------------------
    | Vue component mapping
    |--------------------------------------------------------------------------
    | 'customers.show' -> 'Customers/Show' by convention. Override per page
    | here, or per call: Embassy::page('customers.show', $data, component: 'Customers/Detail').
    */
    'components' => [
        // 'customers.show' => 'Customers/Detail',
    ],

    /*
    |--------------------------------------------------------------------------
    | Page channel mappings (used by embassy.page middleware)
    |--------------------------------------------------------------------------
    | Define per-page channels when using middleware-only mode.
    */
    'pages' => [
        // 'customers.show' => [
        //     'inertia' => 'Customers/Show',
        //     'blade' => 'customers.show',
        //     'json' => true,
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | AI user-agents
    |--------------------------------------------------------------------------
    | Requests whose User-Agent contains any of these (case-insensitive)
    | get the agent markdown view. User-triggered agents come first.
    | Detection chooses the output FORMAT only — never authorization.
    */
    'ai_user_agents' => [
        'ChatGPT-User',
        'Claude-User',
        'Claude-Agent',
        'Google-Agent',
        'Perplexity-User',
        'OAI-SearchBot',
        'Claude-SearchBot',
        'Google-GeminiNotebook',
        'MistralAI-User',
        'Meta-ExternalFetcher',
        'Amzn-User',
        'DuckAssistBot',
    ],

    // Default human HTML channel when multiple are available.
    // Supported: inertia, blade, livewire, html. Env sets one default only.
    'default_human' => env('EMBASSY_HUMAN_ADAPTER', 'inertia'),

    // Markdown action URLs use Laravel's APP_URL (config('app.url')). If it
    // is unset, URLs remain relative. The request Host header is never used.

    // URL offered on a 409 (token already used) so the agent can check the
    // result. String, or null. Per-route check URL can be passed as the 3rd
    // embassy.token middleware argument.
    'check_url' => env('EMBASSY_CHECK_URL'),

    'llms' => [
        'enabled' => env('EMBASSY_LLMS_ENABLED', false),
        'path' => env('EMBASSY_LLMS_PATH', '/llms.txt'),
        'pages' => [
            // 'Customers' => '/customers/1.md',
        ],
    ],

];
