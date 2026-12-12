# Changelog

## 0.5.0 — 2026-12-12

### Added
- Pagination-aware NYML lists: Laravel paginator/cursor paginator normalization and `pagination:` block rendering.
- Conditional rendering with `when` / `unless`.
- Richer form fields/attributes (textarea, checkbox/radio, hidden, file, placeholders/default/help/constraints) and multipart form rendering for file uploads.
- Template helpers: indexed paths (`items.0.name`) and formatters `default`, `count`, `bool`, `json`, `lower`.
- `vars:` defaults and path-safe `include:` preprocessing.
- `embassy:validate` command (`--manifest`) and optional `llms.txt` endpoint config.
- Per-route `embassy.token` check-url argument.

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
