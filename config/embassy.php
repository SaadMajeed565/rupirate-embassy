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

    /*
    |--------------------------------------------------------------------------
    | Signing secret for agent action tokens
    |--------------------------------------------------------------------------
    | Set EMBASSY_SECRET to a long random string (32+ characters), or
    | leave null to derive one from APP_KEY (HMAC-SHA256,
    | domain-separated). Rotating the secret
    | invalidates outstanding agent form tokens (they are short-lived).
    | Rendering an agent form with no secret and no APP_KEY is an error.
    */
    'secret' => env('EMBASSY_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Strict mode
    |--------------------------------------------------------------------------
    | null = strict everywhere except production. Strict mode throws with
    | filename + line on missing placeholder data and definition errors.
    | Production renders missing values empty (and logs) — raw placeholders
    | never leak to an agent.
    */
    'strict' => env('EMBASSY_STRICT'),

    // Emit the untrusted-data notice at the top of both agent outputs.
    'mark_untrusted' => env('EMBASSY_MARK_UNTRUSTED', true),

    // Default agent action-token lifetime, seconds (1..86400). Per-form
    // `ttl:` in the .nyml file overrides this. Write forms should use a
    // shorter TTL.
    'token_ttl' => env('EMBASSY_TOKEN_TTL', 900),

    /*
    |--------------------------------------------------------------------------
    | One-time token claim store
    |--------------------------------------------------------------------------
    | Cache store used to claim token jtis atomically (Cache::add).
    | MUST be a shared store with atomic add semantics in production
    | (redis / memcached / database / dynamodb). Any other driver
    | (file/array/session/apc/storage/failover/null/custom) is a
    | production config error and will throw when a token is claimed,
    | unless the custom driver is allowlisted below.
    | null = the application's default cache store.
    */
    'claim_store' => env('EMBASSY_CLAIM_STORE'),

    // Extra cache drivers you have verified are shared with atomic
    // add-if-absent semantics, allowlisted for production claims.
    'claim_store_trusted_drivers' => [],

    // Auth guard whose user id binds action tokens (sub: user:<id>).
    // null = the default guard. Set this when agents authenticate via
    // a non-default guard (e.g. 'sanctum').
    'guard' => env('EMBASSY_GUARD'),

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
    | get the agent HTML view (or markdown when Accept asks for it).
    | Detection chooses the output FORMAT only — never authorization.
    */
    'ai_user_agents' => [
        'GPTBot', 'ChatGPT-User', 'OAI-SearchBot',
        'ClaudeBot', 'Claude-Web', 'anthropic-ai',
        'PerplexityBot', 'Perplexity-User',
        'Google-Extended', 'Applebot-Extended',
        'CCBot', 'Bytespider', 'Amazonbot', 'Meta-ExternalAgent',
        'cohere-ai', 'Diffbot', 'YouBot', 'DuckAssistBot',
    ],

    // Default human HTML channel when multiple are available.
    // Supported: inertia, blade, livewire, html. Env sets one default only.
    'default_human' => env('EMBASSY_HUMAN_ADAPTER', 'inertia'),

    // Base URL for absolute URLs in the markdown action block.
    // null = the current request's scheme + host (so local serving on
    // any port emits correct action URLs). Set EMBASSY_BASE_URL in
    // production when a canonical host must be used regardless of the
    // request Host header (and configure trusted proxies).
    'base_url' => env('EMBASSY_BASE_URL'),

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
