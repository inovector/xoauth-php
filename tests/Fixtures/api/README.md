# API fixtures

The bodies follow X's documented examples (docs.x.com, 2026-12):

- `error-400-invalid-request.json`, `partial-errors.json`: copied from the examples on
  https://docs.x.com/x-api/fundamentals/response-codes-and-errors
- `error-429-rate-limit.json`: copied from the 429 example on
  https://docs.x.com/x-api/fundamentals/rate-limits
- `error-403-missing-scopes.json`, `error-403-unsupported-auth.json`, `error-402-credits-depleted.json`,
  `error-429-usage-capped.json`: X documents these fields (changelog, 2026-12-02) but no full example
  body. They are assembled from the documented field names; the values are illustrative.
