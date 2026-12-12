# Security

If you discover a security issue, please report it privately to the maintainers before opening a public issue.

## Security model

- Visitor detection chooses response format only; it never grants access.
- Controllers must authorize every request and pass only data the current user may see.
- Agent action tokens are signed, short-lived, one-time, and bound to route/params/method/subject.
- One-time token replay protection is not business idempotency. Real side effects (payments/orders) must be idempotent in application code.
- Use a shared atomic cache store for token claims in production (`redis`, `memcached`, or `database`).
