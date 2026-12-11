<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Definition files
    |--------------------------------------------------------------------------
    | One .nyml file per area. Negotiate::page('customers.show', $data)
    | reads {path}/customers.nyml and renders its `show:` node.
    | Nested keys map to sub-directories: 'admin.customers.show' reads
    | {path}/admin/customers.nyml, node `show:`.
    */
    'path' => env('NEGOTIATE_PATH', resource_path('negotiate')),

    /*
    |--------------------------------------------------------------------------
    | Signing secret for agent action tokens
    |--------------------------------------------------------------------------
    | Set NEGOTIATE_SECRET to a long random string, or leave null to derive
    | one from APP_KEY (HMAC-SHA256, domain-separated). Rotating the secret
    | invalidates outstanding agent form tokens (they are short-lived).
    | Rendering an agent form with no secret and no APP_KEY is an error.
    */
    'secret' => env('NEGOTIATE_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Strict mode
    |--------------------------------------------------------------------------
    | null = strict everywhere except production. Strict mode throws with
    | filename + line on missing placeholder data and definition errors.
    | Production renders missing values empty (and logs) — raw placeholders
    | never leak to an agent.
    */
    'strict' => env('NEGOTIATE_STRICT'),

    // Emit the untrusted-data notice at the top of both agent outputs.
    'mark_untrusted' => env('NEGOTIATE_MARK_UNTRUSTED', true),

    // Default agent action-token lifetime, seconds. Per-form `ttl:` in the
    // .nyml file overrides this. Write forms should use a shorter TTL.
    'token_ttl' => env('NEGOTIATE_TOKEN_TTL', 900),

    /*
    |--------------------------------------------------------------------------
    | One-time token claim store
    |--------------------------------------------------------------------------
    | Cache store used to claim token jtis atomically (Cache::add).
    | MUST be a shared store with atomic add semantics in production
    | (redis / memcached / database). file/array drivers are a production
    | config error and will throw when a token is claimed.
    | null = the application's default cache store.
    */
    'claim_store' => env('NEGOTIATE_CLAIM_STORE'),

    /*
    |--------------------------------------------------------------------------
    | Vue component mapping
    |--------------------------------------------------------------------------
    | 'customers.show' -> 'Customers/Show' by convention. Override per page
    | here, or per call: Negotiate::page('customers.show', $data, component: 'Customers/Detail').
    */
    'components' => [
        // 'customers.show' => 'Customers/Detail',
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

    // Base URL for absolute URLs in the markdown action block.
    // null = the current request's scheme + host.
    'base_url' => env('NEGOTIATE_BASE_URL', env('APP_URL')),

    // URL offered on a 409 (token already used) so the agent can check the
    // result. String, or null. Per-route check URLs are a future option.
    'check_url' => env('NEGOTIATE_CHECK_URL'),

];
