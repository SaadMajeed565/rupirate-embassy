# AGENTS.md

## Project
- Package: `rupirate/embassy` (Laravel package).
- Purpose: serve the same controller data as human UI (Inertia/Blade/Livewire/JSON) and agent UI (NYML markdown/HTML) with signed one-time form tokens.
- PHP: 8.2+. Laravel: 11/12/13.

## Structure
- `src/EmbassyManager.php` — core negotiation/render orchestration.
- `src/Http/Middleware/` — `EmbassyFormatMiddleware` (`.md`), `EmbassyPageMiddleware` (middleware-first negotiation), `EmbassyTokenMiddleware` (signed token submit flow).
- `src/Core/` — NYML parser/renderers/form/token/escape logic. Keep behavior compatible with existing tests/goldens.
- `config/embassy.php` — package config/defaults.
- `tests/Core` — parser/renderer/golden/core behavior. `tests/Feature` — Laravel integration.

## Conventions
- Follow existing code style; run Pint before finalizing PHP changes.
- Prefer middleware-first DX (`embassy.format`, `embassy.page`, `embassy.token`); do not force `Negotiate::page()` in controllers. `Negotiate::page()` is an explicit opt-in API only.
- Keep controllers normal Laravel responses (`Inertia::render()`, `view()`, JSON). Use `Negotiate::provide($data)` only when middleware needs explicit data.
- Never make format detection an auth decision. Preserve escaping/safe-URL/untrusted-data behavior.
- Do not break NYML compatibility/golden expectations unless intentionally updating spec and tests.

## Commands
- Tests (all): `vendor/bin/phpunit`
- Core only: `vendor/bin/phpunit --testsuite=Core`
- Feature only: `vendor/bin/phpunit --testsuite=Feature`
- Format: `vendor/bin/pint --dirty --format agent`
