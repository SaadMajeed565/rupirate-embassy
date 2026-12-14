# Security

If you discover a security issue, please report it privately to the maintainers before opening a public issue.

## Security model

- Visitor detection chooses response format only; it never grants access.
- Controllers must authorize every request and pass only data the current user may see.
- Agent action tokens are signed, short-lived, one-time, and bound to route/params/method/subject.
- One-time token replay protection is not business idempotency. Real side effects (payments/orders) must be idempotent in application code.
- Use a shared atomic cache store for token claims in production (`redis`, `memcached`, `database`, or `dynamodb`). Other drivers are rejected in production unless explicitly allowlisted via `embassy.claim_store_trusted_drivers`.
- Guest tokens are bound to the session: agents must keep cookies between the page request and the submit. Authenticated tokens are bound to the user id.
- The CSRF exemption applies only to a body `_embassy_token` on a route that runs `embassy.token` middleware; query-string tokens never exempt CSRF.
- Markdown action URLs use Laravel's `APP_URL`; they never use the request `Host` header. Set a canonical `APP_URL` in production.
- Action-token signing is derived from `APP_KEY` with domain separation; keep `APP_KEY` strong and stable. No separate `EMBASSY_SECRET` is used.
- The `|raw` formatter disables value escaping. Use it only with trusted values; `embassy:validate` warns when it is present.
