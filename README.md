# Embassy

[![Latest Version on Packagist](https://img.shields.io/packagist/v/rupirate/embassy.svg?style=flat-square)](https://packagist.org/packages/rupirate/embassy)
[![Total Downloads](https://img.shields.io/packagist/dt/rupirate/embassy.svg?style=flat-square)](https://packagist.org/packages/rupirate/embassy)
[![Tests](https://github.com/SaadMajeed565/rupirate-embassy/actions/workflows/tests.yml/badge.svg)](https://github.com/SaadMajeed565/rupirate-embassy/actions/workflows/tests.yml)
[![PHP Version](https://img.shields.io/packagist/php-v/rupirate/embassy.svg?style=flat-square)](https://packagist.org/packages/rupirate/embassy)
[![License](https://img.shields.io/packagist/l/rupirate/embassy.svg?style=flat-square)](LICENSE)

Serve the same Laravel page to humans and AI agents.

- Humans get your normal Laravel response (`Inertia::render()`, `view()`, JSON).
- AI agents get semantic markdown with real forms.
- Agent form submits use a signed one-time `_embassy_token` (not session CSRF).

See [docs/nyml.md](docs/nyml.md) for the NYML language reference.

## How it works

| Visitor | Response |
|---|---|
| Normal browser | Your normal controller response |
| AI user-agent (`ChatGPT-User`, `Claude-User`, etc.) | Agent markdown from your `.nyml` |
| `Accept: text/markdown` (or `/page.md` in local) | Agent markdown |
| `Accept: application/json` (json channel configured) | JSON |

> Visitor detection only chooses format. It never authorizes data/actions. Your normal `authorize()`, auth middleware, validation, and policies still protect the request.

## Requirements

- PHP 8.2+
- Laravel 10 / 11 / 12 / 13
- Optional: `inertiajs/inertia-laravel` only if you use the Inertia human channel

## 1. Install

```bash
composer require rupirate/embassy
php artisan vendor:publish --tag=embassy-config
```

Set `.env`:

```env
APP_KEY=base64:...              # token signing is derived from this
EMBASSY_HUMAN_ADAPTER=inertia   # inertia | blade | livewire | html
CACHE_STORE=redis               # production: redis | memcached | database | dynamodb
# APP_URL=https://app.test      # canonical host for markdown action URLs
```

Notes:
- No extra secret is needed: action-token signing is derived from `APP_KEY` with domain separation. Keep `APP_KEY` stable (rotating it invalidates outstanding short-lived tokens).
- Token claims use Laravel's default cache store (`CACHE_STORE`). In production it must be shared/atomic (`redis`, `memcached`, `database`, `dynamodb`). Any other driver (`file`, `array`, `session`, `apc`, ...) is a config error and throws. A verified custom atomic driver can be allowlisted via `embassy.claim_store_trusted_drivers`.

## 2. Add `.md` middleware

In `bootstrap/app.php` (Laravel 11+):

```php
use Rupirate\Embassy\Http\Middleware\EmbassyFormatMiddleware;

->withMiddleware(function (Middleware $middleware) {
    $middleware->prepend(EmbassyFormatMiddleware::class);
})
```

On Laravel 10, prepend it in `app/Http/Kernel.php`:

```php
protected $middleware = [
    \Rupirate\Embassy\Http\Middleware\EmbassyFormatMiddleware::class,
    // ...
];
```

This lets `/customers/42.md` resolve to the same route as `/customers/42`.

The `.md` suffix is a local convenience and only runs when Laravel's `APP_ENV` is `local`. Everywhere else (including production) a `.md` URL returns `404` unless an explicit `*.md` route exists; `Accept: text/markdown` and AI user-agent requests are unaffected.

The local `.md` response prepends an ASCII `RUPIRATE EMBASSY` banner and frames NYML section headings; the NYML-rendered content stays unchanged. The canonical agent markdown is unchanged.

## 3. Create a NYML file

Create `resources/embassy/customers.nyml`:

```nyml
show:
  meta:
    title: Customer: :customer.name
    cache: false
  page:
    balance: Balance due: Rs :customer.balance|number

    details:
      heading: ## Details
      note: |
        This is a multiline block.
        Line breaks are preserved.

    payment:
      heading: ## Record payment
      form:
        agent: true
        route: customers.payments.store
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

Or scaffold a starter file and edit the TODOs:

```bash
php artisan embassy:make customers.show \
  --form=payment \
  --route=payments.store \
  --params=customer=:customer.id \
  --field=amount:number:required:Amount \
  --field=method:select:Method
```

Notes:
- No quotes needed for normal text.
- `|` starts a multiline block; indented lines below it are kept as-is (line breaks preserved).
- Use `:customer.name` placeholders (from your controller data). Filters like `|number` are optional.
- `show:` is the page key used by `embassy.page:customers.show` (or route-name default).
- `embassy:make` creates missing nested files and appends new page nodes; it refuses to overwrite an existing page. Field specs are `name:type[:label][:required]`.

## 4. Write a normal controller

```php
<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Rupirate\Embassy;

class CustomerController extends Controller
{
    public function show(Customer $customer)
    {
        $this->authorize('view', $customer);

        $data = [
            'customer' => $customer->only('id', 'name', 'balance'),
        ];

        Embassy::provide($data); // required for agent/markdown/JSON negotiation on normal responses

        return Inertia::render('Customers/Show', $data); // normal human response
    }

    public function storePayment(Request $request, Customer $customer)
    {
        $this->authorize('update', $customer);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:1'],
            'method' => ['required', 'in:cash,bank'],
        ]);

        // business logic...

        return redirect()->route('customers.show', $customer);
    }
}
```

## 5. Register routes

```php
use App\Http\Controllers\CustomerController;

Route::middleware(['auth', 'embassy.page'])
    ->get('/customers/{customer}', [CustomerController::class, 'show'])
    ->name('customers.show');

Route::middleware(['auth', 'throttle:10,1', 'embassy.token:customers.show,payment'])
    ->post('/customers/{customer}/payments', [CustomerController::class, 'storePayment'])
    ->name('customers.payments.store');
```

What middleware does:
- `embassy.page` (or `embassy.page:customers.show`): for agent/JSON-negotiated requests, renders NYML/JSON using data you pass via `Embassy::provide($data)`. Normal browser HTML passes through. If an agent/JSON request reaches a route with `embassy.page` but the controller never called `Embassy::provide($data)`, Embassy fails closed with `406` instead of silently returning the human page. (The `.md` stripper from step 2 is global; do not also add `embassy.format` as route middleware.)
- `embassy.token:customers.show,payment`: validates signed one-time token for that NYML form. Use it after `auth` and throttling. Optional 4th arg sets a 409 check-result URL (`embassy.token:page,form,/result`); fallback is `embassy.check_url` / `EMBASSY_CHECK_URL`.

## 6. Test it

Normal browser:

```bash
GET /customers/42
```

Returns your normal Inertia/view response.

Agent markdown (use a cookie jar — see step 7; add your auth cookie/session if the route requires login):

```bash
curl -c /tmp/jar.txt -H "Accept: text/markdown" https://app.test/customers/42
curl -c /tmp/jar.txt https://app.test/customers/42.md   # local env only
curl -c /tmp/jar.txt -A "ChatGPT-User" https://app.test/customers/42
```

Returns NYML markdown with a described action and signed `_embassy_token`.

## 7. Agent submits the form

The agent takes the token from the rendered form and posts it, carrying the same cookies as the page request:

```bash
curl -b /tmp/jar.txt -c /tmp/jar.txt -X POST https://app.test/customers/42/payments \
  -d "_embassy_token=TOKEN_FROM_PAGE" \
  -d "amount=1500" \
  -d "method=cash"
```

The token is signed, bound to the route, all route parameters, the method, and the subject (authenticated user id, or the guest session), and one-time.

**Guests must keep cookies.** A guest token is bound to the session that rendered the form, so the submit must send the same session cookie (the `-c`/`-b` jar above). Without it you get a generic `403`. Authenticated agents are bound to the user id instead and do not need the session cookie, as long as they stay authenticated as the same user.

Agent submits never receive browser redirects. Responses:

- `200` — success (`Status: ok`), with flash message and `Location`/next link when present.
- `202` — request received but not confirmed as success (`Status: received_unconfirmed`), with `Location`/next link when present.
- `422` — validation failed; includes errors, previous input for fields declared in the NYML form, and a fresh token.
- `403` — invalid/expired/wrong token or subject (generic message).
- `409` — token already used; includes check-result link when configured.

## Inertia / Vue prop

If you use `Embassy::page('customers.show', $data, 'Customers/Show')`, the Inertia response includes your data plus an `embassy` prop (NYML strings/lists/forms).

If you use the middleware-first approach with a normal `Inertia::render(...)` response, the human page stays exactly as your controller returns it.

Render NYML strings as plain text (or safe link segments). Do not use `v-html`.

## Optional: explicit page control

If a specific endpoint needs manual control, use `Embassy::page()`:

```php
use Rupirate\Embassy;

return Embassy::page('customers.show', $data, [
    'inertia' => 'Customers/Show', // human: Inertia component
    'blade' => 'customers.show',    // or Blade view
    'json' => true,                 // JSON requests get JSON
]);
```

Shorthand for Inertia:

```php
return Embassy::page('customers.show', $data, 'Customers/Show');
```

Use this only when you need per-endpoint channel mapping. For normal controllers, prefer `embassy.page` middleware + `Embassy::provide($data)`.

## Conditionals and dynamic options

Hide a block (including a form) with `when:` / `unless:` — for example, only offer the payment form while the order is open:

```nyml
payment:
  when: :order.is_open
  heading: ## Record payment
  form:
    agent: true
    # ...
```

Populate a select from controller data with the `each:` loop inside `options:`:

```nyml
fields:
  product_id:
    label: Product
    type: select
    required: true
    options:
      each: :products
      value: :id
      label: :name (Rs :price|number)
```

`value:` and `label:` are placeholder templates rendered per item; omit them and the value defaults to the item's `id`, the label to its `name`. Static entries combine with the loop in authored order.

## Long-form content (blogs, CMS pages)

A blog body is author-written data, not template. Compile it with a content formatter instead of `|raw`:

```nyml
show:
  meta:
    title: :post.title
    cache: true
  page:
    byline: By :post.author.name — :post.published_at|date(d M Y)
    body: :post.body|markdown
```

The controller stays normal:

```php
use Rupirate\Embassy;

public function show(Post $post)
{
    $data = ['post' => $post->only('title', 'body', 'published_at') + [
        'author' => ['name' => $post->author->name],
    ]];

    Embassy::provide($data);

    return view('posts.show', $data);
}
```

Pick the formatter that matches how the body is stored:

- `:post.body|markdown` — Markdown text
- `:post.body|html` — HTML from a rich-text editor (TipTap, CKEditor, TinyMCE, Filament RichEditor)
- `:post.blocks|blocks` — block array or JSON (Editor.js, BlockNote, TipTap document)

All three compile to the same typed blocks and render sanitized agent Markdown: scripts, event handlers, and form controls are dropped, URLs go through the safe allowlist, headings are demoted so a post cannot fake the page title, and plain text is escaped so content cannot spoof an `[Action]` form block. Emphasis, links, lists, code, images, and tables survive. Human props get the same content as plain text.

Check it:

```bash
curl -H "Accept: text/markdown" https://app.test/posts/42
```

## Testing the guest agent flow

Guest tokens are session-bound and Laravel's test client does not persist cookies across requests, so use the bundled trait:

```php
use Rupirate\Embassy\Testing\InteractsWithEmbassy;

class AgentFlowTest extends TestCase
{
    use InteractsWithEmbassy;

    public function test_guest_agent_can_submit(): void
    {
        [$page, $cookies] = $this->embassyAgentGet('/customers/42');
        $token = $this->embassyToken($page);

        $this->embassyAgentPost('/customers/42/payments', [
            '_embassy_token' => $token, 'amount' => 1500, 'method' => 'cash',
        ], $cookies)->assertOk();
    }
}
```

## Validate NYML

```bash
php artisan embassy:validate
php artisan embassy:validate customers.show
```

This recursively validates every `.nyml` file under `embassy.path` (includes expanded): syntax, placeholder syntax (including glued placeholders like `x:quantity`), condition syntax, audience rules, and every form's route name, route parameters, method, and `ttl` against your real route table. It exits non-zero on the first problem, so it can gate CI. `--manifest` prints the page manifest JSON and does not require controller data.

## Production checklist

- [ ] Keep a stable `APP_KEY` (Embassy derives its token-signing key from it).
- [ ] Set `CACHE_STORE` to a shared atomic store in production: `redis` / `memcached` / `database` / `dynamodb` (database store needs the cache table migrated).
- [ ] Set a canonical `APP_URL` for absolute markdown action URLs; if unset, URLs remain relative.
- [ ] Put `auth`/`can` and throttling before `embassy.token`.
- [ ] Keep real side-effect idempotency in your controller (tokens reduce replay, not business duplicates).
- [ ] Run with HTTPS.
- [ ] Validate NYML in CI: `php artisan embassy:validate`.

## Security notes

- Never expose secrets/tokens in NYML or rendered output.
- Only pass data the current user is allowed to see.
- Agent/user content is untrusted; Embassy escapes output, but your app policies/validation still own authorization.
- Action-token signing is derived from `APP_KEY`; keep it strong and stable.
- Agent form methods must be `POST`/`PUT`/`PATCH`/`DELETE` and token `ttl` is capped at 86400 seconds.
- `|raw` disables value escaping; use it only with trusted data (`embassy:validate` warns when it is used).
- The CSRF exemption applies only to a body `_embassy_token` on a route that actually runs `embassy.token` middleware.
- See [SECURITY.md](SECURITY.md) for reporting.

## License

MIT
