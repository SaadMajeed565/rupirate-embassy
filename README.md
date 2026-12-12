# Embassy

[![Latest Version on Packagist](https://img.shields.io/packagist/v/rupirate/embassy.svg?style=flat-square)](https://packagist.org/packages/rupirate/embassy)
[![Total Downloads](https://img.shields.io/packagist/dt/rupirate/embassy.svg?style=flat-square)](https://packagist.org/packages/rupirate/embassy)
[![Tests](https://github.com/SaadMajeed565/rupirate-embassy/actions/workflows/tests.yml/badge.svg)](https://github.com/SaadMajeed565/rupirate-embassy/actions/workflows/tests.yml)
[![PHP Version](https://img.shields.io/packagist/php-v/rupirate/embassy.svg?style=flat-square)](https://packagist.org/packages/rupirate/embassy)
[![License](https://img.shields.io/packagist/l/rupirate/embassy.svg?style=flat-square)](LICENSE)

> Package: `rupirate/embassy`

Serve Laravel pages to humans and AI agents from one source: your normal Laravel responses for humans,
semantic HTML/markdown with signed one-time form actions so agents can interact,
not just read.

Embassy lets you keep normal Laravel controller responses (`Inertia::render()`, `view()`, JSON resources/arrays) and add agent/JSON negotiation with middleware.

One `.nyml` definition serves both the human page and AI agents, from the same controller data. Humans keep your normal UI; AI agents get a plain
Web 1.0-style page (semantic HTML, or markdown) with **working forms** —
signed, one-time action tokens instead of session CSRF, so cookieless agents
can actually submit.

```php
// routes/web.php
Route::middleware(['auth:sanctum', 'embassy.format', 'embassy.page:customers.show'])
    ->get('/customers/{customer}', [CustomerController::class, 'show'])
    ->name('customers.show');
```

```php
// app/Http/Controllers/CustomerController.php
public function show(Customer $customer)
{
    $this->authorize('view', $customer);

    $data = [
        'customer' => $customer->only('id', 'name', 'balance'),
        'invoices' => $invoices,
    ];

    Negotiate::provide($data); // optional but explicit for Inertia/view responses

    return Inertia::render('Customers/Show', $data);
}
```

```nyml
# resources/embassy/customers.nyml  (one file per area — that's the whole per-page cost)
show:
  title: # Customer: :customer.name
  balance: Balance due: Rs :customer.balance|number
  human_only:
    help: Click a row to see the invoice. Read the [refund policy](/refunds) before recording a payment.
  agent_only:
    help: To record a payment, use the action below. Read the [refund policy](/refunds) before recording a payment.
  invoices:
    heading: ## Invoices
    each: - #:number — Rs :amount|number (:status)
    empty: - No invoices yet.
  payment:
    heading: ## Record payment
    form:
      agent: true
      route: payments.store
      params:
        customer: :customer.id
      method: POST
      ttl: 300
      fields:
        amount:
          label: Amount
          type: number
          required: true
        method:
          label: Method
          type: select
          options:
            cash: Cash
            bank: Bank
      submit: Record payment
```

No bot logic in controllers. The same URL serves:

| Visitor | Response |
|---|---|
| Browser | Your normal Laravel response (`Inertia::render()`, `view()`, JSON) |
| AI user-agent (GPTBot, ClaudeBot, …) | Agent HTML with a real `<form>` and hidden `_embassy_token` |
| `Accept: text/markdown`, or `/customers/42.md` | Agent markdown with a described `[Action]` block |

> Visitor detection chooses the output format only. It must never change what data a visitor is allowed to see or what actions they are allowed to take. A request claiming to be a known AI bot gets the same authorization as any other request from the same session.

## Advanced: explicit channel control

Default human channel is configured once (`EMBASSY_HUMAN_ADAPTER=inertia|blade|livewire|html`).
If you need explicit per-endpoint control, `Negotiate::page()` is available:

```php
public function show(Customer $customer)
{
    $this->authorize('view', $customer);

    $data = [
        'customer' => $customer->only('id', 'name', 'balance'),
        'invoices' => $customer->invoices->get(['number', 'amount', 'status']),
    ];

    return Negotiate::page('customers.show', $data, [
        'inertia' => 'Customers/Show',
        'blade' => 'customers.show',
        'json' => true,
    ]);
}
```

Prefer the middleware-first approach for normal Laravel controllers.

### Middleware-only (no Negotiate::page() in controller)

Controllers can just return data; middleware negotiates the response:

```php
Route::middleware(['auth:sanctum', 'embassy.format', 'embassy.page']) // key defaults to route name
    ->get('/customers/{customer}', [CustomerController::class, 'show'])
    ->name('customers.show');
```

Or set an explicit key:

```php
Route::middleware(['embassy.format', 'embassy.page:customers.show'])
    ->get('/customers/{customer}', [CustomerController::class, 'show']);
```

```php
public function show(Customer $customer): array
{
    $this->authorize('view', $customer);

    return [
        'customer' => $customer->only('id', 'name', 'balance'),
        'invoices' => $customer->invoices->map->only(['number', 'amount', 'status'])->all(),
    ];
}
```

- JSON client => JSON (passthrough)
- Agent (`Accept: text/markdown` / `.md` / AI UA) => NYML
- Browser => default human channel (`EMBASSY_HUMAN_ADAPTER`) / configured page channel

You can also set channels in `config/embassy.php` (`embassy.pages.*`) or route defaults (`embassy_channels`).

### Separate Vue SPA (no Inertia)

Same endpoint, same controller data; SPA stays separate and consumes JSON:

```php
Route::middleware(['auth:sanctum', 'embassy.format', 'embassy.page:customers.show'])
    ->get('/customers/{customer}', [CustomerController::class, 'show'])
    ->name('customers.show');
```

```php
public function show(Customer $customer): JsonResponse
{
    $this->authorize('view', $customer);

    return response()->json([
        'customer' => $customer->only('id', 'name', 'balance'),
        'invoices' => $customer->invoices,
    ]);
}
```

Set default human fallback in config/env (one default): `EMBASSY_HUMAN_ADAPTER=inertia|blade|livewire|json`.

## Requirements

- PHP 8.2+
- Laravel 11, 12, or 13
- `inertiajs/inertia-laravel` ^1.0|^2.0 only when using the `inertia` channel
- A shared cache store with atomic add semantics in production
  (redis / memcached / database) for one-time token claims.
  file/array drivers are a production config error (fails fast in production).

## Install

```bash
composer require rupirate/embassy
php artisan vendor:publish --tag=embassy-config   # optional; defaults work
```

The service provider and `Negotiate` facade alias are auto-discovered.

## Wire up middleware

Two pieces, both opt-in and explicit:

**1. `.md` suffix stripping** — global, before routing, in `bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware) {
    $middleware->prepend(
        \Rupirate\Embassy\Http\Middleware\EmbassyFormatMiddleware::class
    );
})
```

**2. Token enforcement on agent form submit routes** — after `auth` and
`throttle` so 401/429 failures don't burn the one-time token. The parameters
name the NYML page + form owner so validation failures can re-render the
form with a fresh token:

```php
Route::post('/customers/{customer}/payments', [CustomerController::class, 'storePayment'])
    ->name('payments.store')
    ->middleware(['auth', 'throttle:60,1', 'embassy.token:customers.show,payment']);
```

Your controller stays normal Laravel: validate, save, redirect with a flash
message. For agent submits the middleware converts outcomes — never a
redirect:

| Case | Agent response |
|---|---|
| Success (controller redirect) | `200` + `Location` header + next-page link, flash message as body |
| Validation failed | `422`, errors + previous input (passwords/tokens/cards never echoed) + form with a **fresh** token; the old token stays claimed |
| Token invalid / expired / wrong user or session | generic `403` (no oracle for which check failed) |
| Token already used | `409` + check-result link when `EMBASSY_CHECK_URL` is set |

Session CSRF: a request carrying `_embassy_token` to a route protected by
`embassy.token` is exempt from session CSRF — the signed token bound to
the user/session is the CSRF defence, and invalid tokens are rejected before
your controller runs. Without `embassy.token` on the route there is no
exemption (fails closed). Human forms keep normal session CSRF; no agent
token ever appears in human props.

## Human side

- **Inertia/Vue:** return your normal `Inertia::render(...)` response. Add `embassy.page` middleware and call `Negotiate::provide($data)` when the middleware needs explicit data.
- **Blade/Livewire:** return your normal `view(...)` response.
- **JSON/SPA API:** return your normal JSON/Resource response.

NYML strings are plain text, or link segments `[{text}, {text, href}]` when a template contains a link — handle both, render with `{{ }}`, never `v-html`. See [examples/vue/Customers/Show.vue](examples/vue/Customers/Show.vue) and [examples/](examples/).

## Configuration

`config/embassy.php` (publish with `--tag=embassy-config`):

| Env | Default | Meaning |
|---|---|---|
| `EMBASSY_PATH` | `resource_path('embassy')` | Where `.nyml` files live |
| `EMBASSY_SECRET` | derived from `APP_KEY` | Token signing secret |
| `EMBASSY_STRICT` | strict except production | Missing data throws vs renders empty + logs |
| `EMBASSY_MARK_UNTRUSTED` | `true` | Untrusted-data notice on agent outputs |
| `EMBASSY_TOKEN_TTL` | `900` | Default token lifetime, seconds (per-form `ttl:` wins) |
| `EMBASSY_CLAIM_STORE` | default cache store | Shared atomic store for one-time claims |
| `EMBASSY_BASE_URL` | `APP_URL` / request host | Absolute URLs in markdown action blocks |
| `EMBASSY_CHECK_URL` | — | Check-result URL sent on `409` |

Also in config: `components` (page → Inertia component overrides) and
`ai_user_agents` (the detection list).

## Security rules

- **Detection is format, not access.** Authorize in the controller and pass
  only data the current user may see, whatever block displays it.
  `human_only:`/`agent_only:` control presentation, not access — never put
  secrets in `human_only:`.
- **Agent forms are default-deny:** a form reaches agents only with
  `agent: true`, and always goes through the route's normal auth,
  validation, and throttling. The token does not authenticate anyone —
  cookieless agents on authenticated routes still need real auth
  (e.g. bearer tokens).
- **Tokens are one-time and bound** to route + params + method + subject
  (`user:<id>`, `session:<hash>` for cookie-keeping guests, `null` only when
  truly stateless) + expiry. Replay gets `409`. A one-time token stops
  replay of one form, not a second payment from a freshly loaded form —
  your app must check for duplicates.
- **Data is untrusted:** values are escaped so they cannot spoof headings,
  links, or forms, link hrefs go through a scheme allowlist, and agent
  outputs carry an untrusted-data notice. This reduces prompt-injection
  risk; it does not remove it. Authorization is the real guard.
- Agent pages and submit responses send `Cache-Control: private, no-store`
  and correct `Vary` headers — never shared-cache token/private pages.

## NYML in 30 seconds

- 2-space indentation, first `:` splits key from raw markdown value, no quotes.
- Placeholders are Laravel-lang style: `:customer.name`, `:amount|number`,
  `:created|date(d M Y)`, `::status` for a literal. Formatters are a fixed
  set: `number`, `money`, `date`, `upper`, `title`, `raw`.
- `each:` lists (block name = data key, optional `heading:`/`empty:`/`pagination:`). Laravel paginators/collections are normalized automatically.
- `form:` blocks (route **name** only, never a literal path), with field types/attrs (`text/number/select/textarea/checkbox/radio/hidden/file/...`, `placeholder/default/help/min/max/step/pattern/autocomplete/accept`).
- `human_only:`/`agent_only:` audience blocks. Optional `when:` / `unless:` for declarative visibility.
- `vars:` page defaults, and `include: path.to.file` preprocessing (path-safe, within `embassy.path`).
- Formatters: `number`, `money`, `date`, `upper`, `lower`, `title`, `default`, `count`, `bool`, `json`, `raw`.
- Full spec: NYML v0.3 (`SPEC-v0.3.md` in the nyml spec workspace).
  This package passes the shared golden files byte for byte.

## Tests

```bash
composer install
vendor/bin/phpunit            # Core (golden byte-for-byte) + Feature (Testbench)
vendor/bin/phpunit --testsuite=Core
vendor/bin/phpunit --testsuite=Feature
```

## Production checklist

- Use a shared atomic cache store for claims (`redis` / `memcached` / `database`); `file`/`array` are rejected in production.
- Keep `APP_KEY` / `EMBASSY_SECRET` stable and secret; rotating them invalidates outstanding agent tokens.
- Apply `embassy.token:page,form` after `auth` and `throttle` on every agent-submitted write route.
- Authorize in the controller and pass only data the current user may see; agent format never grants access.
- Enforce application-level idempotency for real side effects (payments/orders). One-time tokens prevent replay of the same token, not a second intentional submit from a fresh form.
- Keep `embassy.token` route params (`page,form`) in place so 422 responses can re-render a fresh form; keep form labels static.

## Notes

- Agent form token field is `_embassy_token`.
- Human Inertia payload is exposed as `embassy`.

## Tooling

```bash
php artisan embassy:validate                 # validate all .nyml files
php artisan embassy:validate customers.show --manifest
```

Optional `llms.txt` (config): set `EMBASSY_LLMS_ENABLED=true` and `embassy.llms.pages`.

## Known gaps

- Full formal NYML spec/schema publication is still separate (runtime/spec evolved in package).
- Per-route 409 check URL is supported by middleware arg; richer action manifest endpoints can be expanded further.

## License

MIT
