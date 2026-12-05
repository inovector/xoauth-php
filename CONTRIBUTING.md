# Contributing

Thanks for helping. This package is used in production, so it values correctness, a stable API and tests over features.

## Scope

The package is a **thin client**: authentication, HTTP, errors and media upload. Before opening a pull request for any of these, open an issue to discuss it:

- per-endpoint methods
- response DTOs
- token storage, automatic refresh or retries
- framework-specific code

## Setup

```bash
git clone https://github.com/inovector/xoauth-php.git
cd xoauth-php
composer install
```

## Checks

Run all of these before pushing. CI runs them on PHP 8.3 to 8.6, with the lowest and the highest dependencies.

```bash
composer test        # Pest
composer analyse     # PHPStan, level max
composer lint        # Pint (composer format to fix)
```

## Rules

- **Tests ship with every change.** CI keeps coverage at 95% or above.
- **No live calls.** Tests use `php-http/mock-client`.
- **Fixtures come from X.** Base JSON fixtures on X's documented examples (docs.x.com). When X documents fields but no example, say so in the fixture folder's README.
- **Verify X's behaviour.** Link the X documentation that supports any change to how the package talks to X. If the behaviour is undocumented, say so in the pull request.
- **Public API is a promise.** Everything not marked `@internal` is covered by semantic versioning. Breaking changes wait for a major version; deprecate first.
- **Secrets never leak.** Never log or print tokens, secrets, query strings or bodies, and never put them in exception messages. Add a test when you touch anything that handles them.
- **Update CHANGELOG.md** under "Unreleased".

## Reporting bugs

Use the bug report template. Include the `x-request-id` of the failing response when you have one. **Remove every token and secret** before you post code or logs.
