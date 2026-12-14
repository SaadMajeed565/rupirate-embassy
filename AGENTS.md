# AGENTS.md

## Project
- Package: `rupirate/embassy` (Laravel package).
- Purpose: serve the same controller data as human UI (Inertia/Blade/Livewire/JSON) and agent UI (NYML markdown/HTML) with signed one-time form tokens.
- PHP: 8.2+. Laravel: 10/11/12/13.

## Structure
- `src/EmbassyManager.php` — core negotiation/render orchestration.
- `src/Http/Middleware/` — `EmbassyFormatMiddleware` (`.md`), `EmbassyPageMiddleware` (middleware-first negotiation), `EmbassyTokenMiddleware` (signed token submit flow).
- `src/Core/` — NYML parser/renderers/form/token/escape logic. Keep behavior compatible with existing tests/goldens.
- `src/Testing/` — `InteractsWithEmbassy` feature-test trait. `src/Facades/Negotiate.php` — deprecated pre-0.5 facade alias.
- `config/embassy.php` — package config/defaults.
- `tests/Core` — parser/renderer/golden/core behavior. `tests/Feature` — Laravel integration.

## Conventions
- Follow existing code style; run Pint before finalizing PHP changes.
- Prefer middleware-first DX (`embassy.format`, `embassy.page`, `embassy.token`); do not force `Embassy::page()` in controllers. `Embassy::page()` is an explicit opt-in API only.
- Keep controllers normal Laravel responses (`Inertia::render()`, `view()`, JSON). When using `embassy.page` middleware, call `Embassy::provide($data)` explicitly; middleware must not scrape response payloads.
- Never make format detection an auth decision. Preserve escaping/safe-URL/untrusted-data behavior.
- CSRF exemption: body `_embassy_token` only, only on routes running `embassy.token`; wrap the framework CSRF class for the Laravel version (PreventRequestForgery 13, ValidateCsrfToken 11/12, VerifyCsrfToken 10 / fallback).
- Do not break NYML compatibility/golden expectations unless intentionally updating spec and tests.

## README / docs writing style (lock this)
- Keep README and docs short, practical, and step-by-step. No marketing fluff.
- README structure/order: one-line purpose, "How it works" table, Requirements, numbered setup steps (Install/env, middleware, NYML file, normal controller, routes, test/submit), then optional/advanced, validation, production checklist, security notes, license.
- Docs go in `docs/`. `docs/nyml.md` is NYML-language-only (grammar/features/syntax), no Laravel/Embassy integration details.
- Docs should follow the same tone: plain words, small sections, copy-paste examples, "what it is / syntax / example" flow.
- Use concrete code blocks. Prefer Laravel-normal controller examples in README (`Inertia::render()`, `view()`, JSON) and middleware-first setup.
- Show imports in examples (`use Rupirate\Embassy;`).
- NYML examples must use real Embassy NYML syntax (no quotes needed for normal text, `|` only for multiline blocks, `:path` placeholders, `form:` with `route/params/fields/submit`).
- Label optional/advanced sections clearly; keep the default path obvious.
- Include copy-paste curl/command checks where useful (`embassy:validate`, `.md`, markdown Accept).

## Commands
- Tests (all): `vendor/bin/phpunit`
- Core only: `vendor/bin/phpunit --testsuite=Core`
- Feature only: `vendor/bin/phpunit --testsuite=Feature`
- Format: Pint is not a require-dev dependency (current Pint requires PHP ^8.3 and older releases are blocked by a security advisory, which breaks the PHP 8.2 CI matrix). Run Pint from a separate PHP 8.3+ install: `pint --dirty --format agent`
