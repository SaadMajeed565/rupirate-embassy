# Changelog

## 0.7.0 — 2026-12-17

### Added
- Long-form content compiler (`Rupirate\Embassy\Core\Content`): Markdown, HTML (rich-text editor output), and block arrays (generic, Editor.js, BlockNote, TipTap/ProseMirror) compile to the same typed blocks — heading, paragraph, list, quote, code, image, table, divider — and render sanitized agent markdown. Scripts, event handlers, and form controls are dropped; URLs use the safe allowlist; headings are demoted one level; plain text is escaped so content cannot spoof page structure or a fake `[Action]` form block.
- Content formatters `|markdown`, `|html`, and `|blocks` (general names, last in the chain, never combined with `|raw`; `embassy:validate` accepts them without the `|raw` warning). Human props resolve them to plain text.
- Nested `each:` block templates: `each` can hold a template block rendered per item, with `when:`/`unless:` inside it testing item fields; nested lists read from the current item first. Single-line `each`, `heading`, `empty`, and pagination are unchanged.
- Equality conditions: `when: :type = heading` / `when: :status != draft` (bare, quoted, numeric, or boolean/null literals), backward compatible with truthiness conditions.

## 0.6.0 — 2026-12-15

### Added
- `embassy:make` command to scaffold NYML pages, including optional agent form route/params/fields.
- Laravel 10 support (`illuminate/* ^10.0`, Testbench `^8.0`, PHPUnit `^10.5`) and CI coverage across Laravel 10-13.
- NYML `meta.cache: true|false` controls the HTTP cache header for safe agent pages (pages with agent forms stay non-cacheable).
- Local `.md` preview is ASCII-framed (`RUPIRATE EMBASSY` banner, framed section headings) for local `APP_ENV` only; NYML-rendered content stays unchanged.
- User-triggered AI user-agents (`ChatGPT-User`, `Claude-User`, etc.) are detected first in `embassy.ai_user_agents`.
- Vendored golden fixtures (`tests/fixtures/golden`) so `GoldenTest` runs in CI instead of being skipped; reference goldens still take precedence via `NYML_GOLDEN_DIR`.
- Shared SQL-backed claim-store test proving one-time tokens cannot be replayed across store instances.

### Changed (breaking)
- NYML page shape is now `show.meta` + `show.page`. Move the page title to `meta.title` (required) and content under `page:`.
- Agent/AI-user-agent requests now receive markdown (`text/markdown`) only. HTML agent rendering and HTML submit responses were removed.
- The `.md` URL suffix now runs only when Laravel's `APP_ENV` is `local`; elsewhere it returns `404` unless an explicit `*.md` route exists. `Accept: text/markdown` and AI user-agent negotiation are unchanged.
- Removed redundant overrides in favour of Laravel-native config: `EMBASSY_SECRET` (use `APP_KEY`), `EMBASSY_CLAIM_STORE` (use `CACHE_STORE`), `EMBASSY_GUARD` (use the default/`AUTH_GUARD`), `EMBASSY_BASE_URL` (use `APP_URL`), and `EMBASSY_STRICT` (follows `APP_ENV`: strict outside production).
- Removed leftover HTML-path helpers: unused `AcceptNegotiator::acceptsMarkdown()`, the `PlaceholderEngine` alias, and the HTML token fallback in the testing helper.

### Fixed
- **Security:** agent action URLs use the canonical `APP_URL` or stay relative; the request `Host` header is never used (host-header poisoning).
- **Security:** data values can no longer start a heading, list, blockquote, or thematic break when a template leaves leading whitespace before the placeholder (previously only a bare line-start placeholder was neutralised).
- **Security:** `embassy:validate` warns when a page uses the `|raw` formatter (escaping bypass); docs call out trusted-only use.
- Ambiguous agent submit redirects (no explicit success flash/errors) now return HTTP 202 with `Status: received_unconfirmed` instead of looking like a confirmed 200 success.
- Previous-input echo for validation responses is emitted only when a resolved form schema is available (safe field allowlist); unresolved-form 422s no longer echo request input.
- Missing placeholder data in `when`/`unless` now fails in strict mode (same as other placeholders) instead of silently hiding/showing blocks.
- `ActionToken::verify()` with `claim => true` but no claim store now returns `false` instead of throwing.
- `ActionToken::verify(claim: true, stage: 'auth')` no longer returns `false` for a valid token; pre-controller stages verify without claiming, matching `claim()`'s `not_claimed`.
- CSRF wrapper now respects framework static `neverVerify` via late static binding and guards `Route::excludedMiddleware()` for Laravel 10 route API compatibility.
- The `llms.txt` route path now rejects `..` segments.
- `embassy:make` creates directories with `0755` instead of `0777`.

## 0.5.0 — 2026-12-12

### Added
- `Embassy` facade (`Rupirate\Embassy`) and middleware-first flow: `embassy.page` middleware + `Embassy::provide($data)` with normal controllers. The old `Negotiate` facade remains as a deprecated alias.
- Dynamic form options with the general `each:` loop inside `options:` (`value:` / `label:` per-item templates) populate select/checkbox/radio options from controller data.
- `Rupirate\Embassy\Testing\InteractsWithEmbassy` trait for guest agent feature tests (carries the session cookie).
- Config: `embassy.guard` (token subject guard), `embassy.claim_store_trusted_drivers` (allowlist custom atomic claim drivers).
- Pagination-aware NYML lists: Laravel paginator/cursor paginator normalization and `pagination:` block rendering.
- Conditional rendering with `when` / `unless`.
- Richer form fields/attributes (textarea, checkbox/radio, hidden, file, placeholders/default/help/constraints) and multipart form rendering for file uploads.
- Template helpers: indexed paths (`items.0.name`) and formatters `default`, `count`, `bool`, `json`, `lower`.
- `vars:` defaults and path-safe `include:` preprocessing.
- `embassy:validate` command (`--manifest`) and optional `llms.txt` endpoint config.
- Per-route `embassy.token` check-url argument.

### Fixed
- **Security:** a `_embassy_token` in the query string no longer exempts CSRF (only a body token on a route running `embassy.token` does; excluded middleware is honoured).
- **Security:** agent tokens must bind **all** route parameters; subset/extra-param tokens are rejected.
- **Security:** production claim-store drivers are allowlisted (`redis`/`memcached`/`database`/`dynamodb`); `session`/`apc`/`storage`/`failover`/`null`/custom drivers now fail closed.
- **Security:** data values can no longer inject a link through a link label, spoof emphasis (`*`/`~` escaped), split a table column with `|`, or start a list/heading with leading spaces.
- CSRF exemption now wraps the correct framework class on Laravel 11/12 (`ValidateCsrfToken`) as well as 13 (`PreventRequestForgery`); previously agent submits got 419 on 11/12 outside tests.
- `embassy.page` without `Embassy::provide($data)` fails closed with 406 for agent/JSON requests instead of silently returning the human page.
- `vars:` defaults work in the core renderers and are never rendered as content; `when:`/`unless:` work inside audience blocks and reject bare paths.
- Human-only forms no longer break agent rendering; agent form methods are validated; token `ttl` is bounded (1..86400).
- `embassy:validate` recurses, expands includes, and checks placeholder/condition syntax and every form against the route table; `--manifest` no longer needs controller data.
- `embassy:validate` no longer false-positives on forms whose route has parameters (`params: {table: :table.id}`); declared param names are still checked against the route (missing/extra params fail).
- Markdown action URLs use `EMBASSY_BASE_URL` or the configured `APP_URL`; without either, they remain relative and never use the request `Host`.
- Glued placeholders (`x:quantity`) are a strict-mode error with the fix in the message.
- Previous-input echo denies sensitive names by pattern (`new_password`, `otp_code`, `credit_card`, ...) and never echoes nested structures.
- NYML page keys are validated and definition/include paths cannot escape to a sibling directory; `include:` inside a multiline block is literal.

### Changed (breaking)
- JSON requests to an endpoint with no `json` channel get 406 instead of the human HTML/Inertia response.
- Agent forms with `method: GET` (or an unknown method) are rejected; human-only GET forms still work.
- `Accept: text/html, text/markdown;q=0.1` is treated as human (markdown must be at least as preferred as HTML/JSON).
- Nested list/form prop keys use dotted paths (`section.invoices`, `section.payment`); top-level keys are unchanged.
- Data values containing `*` or `~` are backslash-escaped in agent output (golden files with such values change).

## 0.4.1 — 2026-12-12

### Added
- `embassy.page` middleware for middleware-only negotiation (controllers return data; middleware returns agent NYML / JSON / human channel).

### Fixed
- JSON client detection for API requests (`expectsJson()` fallback) and Inertia/JSON channel selection.
- `inertiajs/inertia-laravel` is now only required when using the `inertia` channel (`suggest`/`require-dev`).

## 0.4.0 — 2026-12-12

### Added
- Unified `Negotiate::page()` channel API for `inertia`, `blade`, `livewire`, `json`, `html` (and `default`) so one endpoint can serve web, SPA/API JSON, and agent NYML.
- JSON/SPA support: `Accept: application/json` returns the configured JSON channel; agent requests still return NYML markdown/HTML.
- Config default `embassy.default_human` / `EMBASSY_HUMAN_ADAPTER` (one env default).
- `SECURITY.md` and expanded feature tests for JSON/Blade channels.

### Changed
- `Negotiate::page()` accepts an array of channels (string component remains Inertia shorthand).
- Visitor negotiation recognizes JSON requests for JSON-capable endpoints.

## 0.3.1 — 2026-12-11

### Fixed
- Laravel 13 compatibility: CSRF exemption no longer registers Closure entries into `ExcludesPaths` (Laravel 13 trims string entries), preventing `trim(): Argument #1 ($string) must be of type string, Closure given` on POST requests.
- Production config now fails fast when `embassy.claim_store` resolves to a non-atomic `file`/`array` driver.

### Changed
- Declared Laravel 13 / Illuminate 13 support in package constraints.
- Added CI workflow and package regression tests for browser CSRF + agent token submits.

## 0.3.0 — 2026-12-11

First usable release, implementing NYML spec v0.3.

- NYML parser (2-space indentation, audience blocks, filename+line errors),
  placeholder engine with fixed formatters (`number`, `money`, `date`,
  `upper`, `title`, `raw`), escaping and untrusted-data marking.
- Agent outputs: plain HTML with real forms, and markdown with described
  `[Action]` blocks — golden-file byte-for-byte against the NYML reference.
- Human side: server-resolved Inertia props (plain text / link segments)
  under the `negotiate` prop, raw controller data alongside.
- Signed one-time action tokens (payload v3, `sub` user/session/stateless
  binding, per-form `ttl:`, atomic claim via Laravel cache).
- Submit responses: never redirect — 200 + Location, 422 + fresh token
  (claim kept), generic 403, 409 + check-result link.
- Visitor detection: AI user-agents, `Accept: text/markdown`, `.md` suffix
  stripped before routing. Detection chooses format only, never access.
- Auto-discovery service provider + `Negotiate` facade alias, publishable
  config (`--tag=embassy-config`), `embassy.format` /
  `embassy.token` middleware aliases.
