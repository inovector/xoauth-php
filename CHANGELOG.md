# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - 2026-12-05

First release.

### Added

- `XOAuth` client with `withToken()` and `withAuthenticator()`, which derive per-token clients that share the HTTP client.
- Generic `get`, `post`, `put`, `delete` and `request` on any X API v2 path, with JSON, form (`Body::form`) and raw (`Body::raw`) bodies.
- OAuth 2.0 Authorization Code with PKCE (S256) for confidential and public clients: `authorizationRequest()`, `exchangeCode()`, `refresh()`, `revoke()`.
- `AccessToken` with `isExpired($leeway)`, `hasScope()` and `toArray()` / `fromArray()`.
- `InvalidGrantException` for unusable codes and refresh tokens.
- OAuth 1.0a → OAuth 2.0 token exchange: `exchangeOAuth1Token()`, deprecated from the start because X retires it on 2027-01-31.
- App-only Bearer tokens: `requestAppOnlyToken()`, `invalidateAppOnlyToken()`.
- `Response` with `status()`, `json()`, `object()`, `data()`, `errors()`, `problem()`, `headers()`, `requestId()` and `rateLimit()` (15-minute and 24-hour windows, `retry-after`).
- Typed exceptions mapped from status and problem type, with a `throwOnError` option:
  - 400, 401, 402 (`billingUrl`), 403 (`missingScopes`, `supportedAuthTypes`), 404, 409
  - 429 (`retryAfter`, `resetAt`, `window`, `scope`), usage cap (`used`, `cap`), 5xx
  - transport errors
- Media upload v2:
  - simple and chunked upload from a file, a PHP stream or a PSR-7 stream, with raw multipart chunks
  - non-blocking processing status, opt-in `waitUntilProcessed()`
  - alt text and subtitles
- PSR-3 logging without secrets; PSR-20 clock.
- Secrets stay out of debug output: `AccessToken` serializes to a redacted view, OAuth exceptions keep the request without credentials, and secret parameters are marked `#[\SensitiveParameter]`.

[Unreleased]: https://github.com/inovector/xoauth-php/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/inovector/xoauth-php/releases/tag/v0.1.0
