# Errors

Every exception the package throws implements `Inovector\XOAuth\Exception\XOAuthException`.

```
XOAuthException (interface)
├── TransportException           the HTTP client failed: DNS, connection, TLS, timeout. No response.
├── ConfigurationException       e.g. calling the API before withToken(), or an OAuth flow without a Client ID
├── InvalidArgumentException     invalid input; nothing was sent
├── UnexpectedResponseException  X answered in a shape the package doesn't understand
├── MediaReadException           media source unreadable or shorter than its size
├── MediaProcessingException     media processing failed, or waitUntilProcessed() timed out
├── OAuthException               the token, revoke or app-only token endpoint refused
│   └── InvalidGrantException    code, refresh token or OAuth 1.0a token can't be used: sign in again
└── ApiException                 any non-2xx API response
    ├── BadRequestException          400
    ├── AuthenticationException      401
    ├── PaymentRequiredException     402  credits depleted
    ├── ForbiddenException           403
    ├── NotFoundException            404
    ├── ConflictException            409
    ├── RateLimitException           429
    │   └── UsageCapExceededException  429 usage-capped
    └── ServerException              5xx
```

## ApiException

All API errors carry the full response:

```php
try {
    $user->post('tweets', ['text' => 'Hi']);
} catch (ApiException $e) {
    $e->status();          // HTTP status
    $e->problemType();     // e.g. "resource-not-found", "missing-scopes", "client-forbidden"
    $e->problem();         // Problem: type, title, detail, status, raw (X's whole error body)
    $e->problem()?->get('resource_id');  // any extra field X sent
    $e->requestId();       // x-request-id, include it when you contact X support
    $e->response();        // Response: body, headers, rateLimit(), request()
}
```

`problemType()` is the last segment of X's `type` URI, such as `https://api.x.com/2/problems/missing-scopes`. It is matched regardless of the host, because some older problem types still use `api.twitter.com`. It is `null` for `about:blank`.

### ForbiddenException (403)

| `problemType()` | Meaning | Details |
|---|---|---|
| `missing-scopes` | The user token lacks scopes | `missingScopes()`: e.g. `['media.write']` |
| `unsupported-authentication` | The endpoint doesn't accept this kind of token | `providedAuthType()`, `supportedAuthTypes()` |
| `client-forbidden` | Your app isn't allowed to use this endpoint | |
| `not-authorized-for-resource` | Private resource, or an IP allowlist mismatch | `problem()->detail` |
| `dm-safety-rejected`, `dm-safety-limited`, `dm-bad-url` | Direct Message rejected by X's safety checks | |

### PaymentRequiredException (402)

The Pay-Per-Use credit balance is depleted (`credits-depleted`). `billingUrl()` gives the console URL.

### RateLimitException and UsageCapExceededException (429)

```php
try {
    $user->get('tweets/search/recent', ['query' => 'php']);
} catch (RateLimitException $e) {
    $e->retryAfter();  // seconds to wait (retry-after header, or the body's retry_after)
    $e->resetAt();     // DateTimeImmutable when the blocking window resets
    $e->window();      // "1s", "15m" or "24h"
    $e->scope();       // "app" or "user"
}
```

`UsageCapExceededException` extends `RateLimitException`. It means the monthly usage cap was reached, which doesn't reset in minutes. `used()` and `cap()` give the counts. Catch it before `RateLimitException` if you handle the two differently.

The package never retries on its own. If you want retries, add them to your PSR-18 client (for example with `php-http/client-common`'s `RetryPlugin`) or to your job queue, using `retryAfter()`.

## Partial errors

Some requests partially succeed. X returns HTTP 200 with both `data` and `errors`, for example when one ID in a batch lookup doesn't exist. These **don't throw**. A lookup of a single resource that doesn't exist, such as `GET /2/tweets/:id`, can also come back as HTTP 200 with only `errors`, so check `data()` rather than relying on `NotFoundException`:

```php
$response = $user->get('tweets', ['ids' => ['123', '456']]);
$response->data();    // the posts found
$response->errors();  // one entry per item that failed
```

## Checking status codes instead of catching

```php
$x = new XOAuth($id, $secret, options: new ClientOptions(throwOnError: false));

$response = $x->withToken($token)->post('tweets', ['text' => 'Hi']);

if (! $response->isSuccessful()) {
    $response->status();
    $response->problem()?->detail;
}
```

`throwOnError: false` affects only `ApiException`. These still throw, because there is no response to return:
- `TransportException`
- `OAuthException`, from the OAuth endpoints
- local errors such as `InvalidArgumentException`

## OAuthException

The OAuth endpoints (token, revoke, app-only token) report errors as `{"error": "...", "error_description": "..."}`:

```php
try {
    $token = $x->oauth2()->refresh($token);
} catch (OAuthException $e) {
    $e->error();             // "invalid_request", "invalid_scope", "rate_limited", ...
    $e->errorDescription();
    $e->status();
    $e->isTemporary();       // true for 429 and 5xx: retry later
}
```

`InvalidGrantException` means the grant itself is unusable. Retrying won't help. See [Refreshing tokens](refreshing-tokens.md#how-invalidgrantexception-is-chosen).

## Logging

Pass a PSR-3 logger in `ClientOptions` to get one debug entry per request, with:
- the method
- the URL without its query string
- the status and duration
- the `x-request-id`

Transport failures are logged as warnings. The package never logs tokens, secrets, headers, query strings or bodies. Query strings and user info are also removed from the HTTP client's error message, in the log and in `TransportException`.

## Exceptions and secrets

- `response()->request()` on an `ApiException` is the request as sent, with its `Authorization` header. `var_dump()` and `print_r()` of a `Response` show only the method, URL without query, status and request ID.
- For the OAuth endpoints (token, revoke, app-only token), `OAuthException::response()->request()` and `TransportException::request()` return a copy **without** the `Authorization` header and **without** the body, because they hold your client secret and the user's codes and tokens.
- Methods that take secrets mark them `#[\SensitiveParameter]`, so they don't appear in stack traces.
