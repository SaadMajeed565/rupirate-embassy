# Embassy

[![Latest Version on Packagist](https://img.shields.io/packagist/v/rupirate/embassy.svg?style=flat-square)](https://packagist.org/packages/rupirate/embassy)
[![Total Downloads](https://img.shields.io/packagist/dt/rupirate/embassy.svg?style=flat-square)](https://packagist.org/packages/rupirate/embassy)
[![Tests](https://github.com/SaadMajeed565/rupirate-embassy/actions/workflows/tests.yml/badge.svg)](https://github.com/SaadMajeed565/rupirate-embassy/actions/workflows/tests.yml)
[![PHP Version](https://img.shields.io/packagist/php-v/rupirate/embassy.svg?style=flat-square)](https://packagist.org/packages/rupirate/embassy)
[![License](https://img.shields.io/packagist/l/rupirate/embassy.svg?style=flat-square)](LICENSE)

Serve the same Laravel page to humans and AI agents.

- Humans get your normal Laravel response (`Inertia::render()`, `view()`, JSON).
- AI agents get semantic markdown/HTML with real forms.
- Agent form submits use a signed one-time `_embassy_token` (not session CSRF).

See [docs/nyml.md](docs/nyml.md) for the NYML language reference.

## How it works

| Visitor | Response |
|---|---|
| Normal browser | Your normal controller response |
| AI user-agent (`GPTBot`, `ClaudeBot`, etc.) | Agent HTML/markdown from your `.nyml` |
| `Accept: text/markdown` or `/page.md` | Agent markdown |

> Visitor detection only chooses format. It never authorizes data/actions. Your normal `authorize()`, auth middleware, validation, and policies still protect the request.

## Requirements

- PHP 8.2+
- Laravel 11 / 12 / 13
- Optional: `inertiajs/inertia-laravel` only if you use the Inertia human channel

## 1. Install

```bash
composer require rupirate/embassy
php artisan vendor:publish --tag=embassy-config
```

Set `.env`:

```env
EMBASSY_SECRET=put-a-long-random-secret-here
EMBASSY_HUMAN_ADAPTER=inertia   # inertia | blade | livewire | html
EMBASSY_CLAIM_STORE=redis       # production: redis | memcached | database
```

Notes:
- `EMBASSY_SECRET` should be stable. If missing, app key is used.
- In production, claim store must be shared/atomic (`redis`, `memcached`, `database`). Do not use `file`/`array`.

## 2. Add `.md` middleware

In `bootstrap/app.php`:

```php
use Rupirate\Embassy\Http\Middleware\EmbassyFormatMiddleware;

->withMiddleware(function (Middleware $middleware) {
    $middleware->prepend(EmbassyFormatMiddleware::class);
})
```

This lets `/customers/42.md` resolve to the same route as `/customers/42`.

## 3. Create a NYML file

Create `resources/embassy/customers.nyml`:

```nyml
show:
  title: # Customer: :customer.name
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

Notes:
- No quotes needed for normal text.
- `|` starts a multiline block; indented lines below it are kept as-is (line breaks preserved).
- Use `:customer.name` placeholders (from your controller data). Filters like `|number` are optional.
- `show:` is the page key used by `embassy.page:customers.show` (or route-name default).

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

Route::middleware(['auth', 'embassy.format', 'embassy.page'])
    ->get('/customers/{customer}', [CustomerController::class, 'show'])
    ->name('customers.show');

Route::middleware(['auth', 'throttle:10,1', 'embassy.token:customers.show,payment'])
    ->post('/customers/{customer}/payments', [CustomerController::class, 'storePayment'])
    ->name('customers.payments.store');
```

What middleware does:
- `embassy.page` (or `embassy.page:customers.show`): for agent/JSON-negotiated requests, renders NYML/JSON using data you pass via `Embassy::provide($data)`. Normal browser HTML passes through.
- `embassy.token:customers.show,payment`: validates signed one-time token for that NYML form. Use it after `auth` and throttling.

## 6. Test it

Normal browser:

```bash
GET /customers/42
```

Returns your normal Inertia/view response.

Agent markdown:

```bash
curl -H "Accept: text/markdown" https://app.test/customers/42
curl https://app.test/customers/42.md
curl -A "GPTBot" https://app.test/customers/42
```

Returns NYML markdown/agent HTML, including a form with a signed `_embassy_token`.

## 7. Agent submits the form

The agent takes the token from the rendered form and posts it:

```bash
curl -X POST https://app.test/customers/42/payments \
  -d "_embassy_token=TOKEN_FROM_PAGE" \
  -d "amount=1500" \
  -d "method=cash"
```

The token is signed, scoped to user/page/form/action, and one-time.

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

## Validate NYML

```bash
php artisan embassy:validate
php artisan embassy:validate customers.show
```

This checks NYML structure, required fields, template paths, and manifest generation.

## Production checklist

- [ ] Set a stable `EMBASSY_SECRET` (or stable `APP_KEY`).
- [ ] Use shared atomic claim store in production: `redis` / `memcached` / `database`.
- [ ] Put `auth`/`can` and throttling before `embassy.token`.
- [ ] Keep real side-effect idempotency in your controller (tokens reduce replay, not business duplicates).
- [ ] Run with HTTPS.
- [ ] Validate NYML in CI: `php artisan embassy:validate`.

## Security notes

- Never expose secrets/tokens in NYML or rendered output.
- Only pass data the current user is allowed to see.
- Agent/user content is untrusted; Embassy escapes output, but your app policies/validation still own authorization.
- See [SECURITY.md](SECURITY.md) for reporting.

## License

MIT
