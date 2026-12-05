# Architecture proposal: `inovector/xoauth` 1.0

Status: **approved 2026-12-04**, with the decisions in §9 applied. Facts referenced as F-x.y are in `01-findings.md`.

## 0. Constraints

**Timeline.** OAuth 1.0a is retired on 31 Jan 2027, about 8 weeks from today (F-1.3). After that date the 1.0a → 2.0 token exchange stops working too (F-1.6).

**Release plan:**

| Release | Target date | Contents |
|---|---|---|
| 1.0.0-beta | ~2026-12-21 | Feature-complete API |
| 1.0.0 | early January 2027 | Stable release |

This leaves users roughly three weeks to run their token-exchange jobs.

## 1. Dependencies

```json
"require": {
  "php": "^8.3",
  "psr/http-client": "^1.0",
  "psr/http-factory": "^1.0",
  "psr/http-message": "^1.1 || ^2.0",
  "psr/log": "^1.1 || ^2.0 || ^3.0",
  "psr/clock": "^1.0"
},
"suggest": {
  "php-http/discovery": "finds an installed PSR-18 client and PSR-17 factories when none is passed"
},
"require-dev": {
  "pestphp/pest": "^4", "php-http/mock-client": "^1.6", "nyholm/psr7": "^1.8",
  "phpstan/phpstan": "^2", "laravel/pint": "^1"
}
```

Notes on the dependency choices:

- **PSR-20 clock** (`psr/clock`) is only an interface. It makes `isExpired()` and the rate-limit reset times testable without `sleep()`.
- **No Guzzle or Symfony requirement.** You pass a PSR-18 client and PSR-17 factories. When one is missing and `php-http/discovery` is installed, it finds whatever is installed; explicit injection always wins.
- **`php-http/discovery` is optional (since 0.2.0).** It is a Composer plugin, and Composer reads `allow-plugins` only from the root project, so as a hard dependency it made every project that installs the package, directly or through another package, confirm the plugin. Without it, a missing HTTP argument throws `ConfigurationException` naming both ways out.
- **No `ext-curl` requirement.** Unlike abraham, the package never calls curl itself.
- **Multipart bodies** are built by a small internal builder. A chunk is at most 8 MB, so building it in memory is fine. This avoids a dependency on `php-http/multipart-stream-builder`.

## 2. Package layout

```
src/
  XOAuth.php                     immutable entry point: get/post/put/delete/request, withToken, oauth2(), media()
  ClientOptions.php              readonly: baseUri, authorizeUri, throwOnError, userAgent, logger, clock
  Body.php                       Body::json([...]) | Body::form([...]) | Body::none()   (multipart is internal)
  Auth/
    Authenticator.php            interface: authenticate(RequestInterface): RequestInterface
    BearerToken.php              app-only token or OAuth 2.0 user access token (string or AccessToken)
  OAuth2/
    OAuth2Client.php             authorizationRequest, exchangeCode, refresh, revoke, exchangeOAuth1Token,
                                 requestAppOnlyToken, invalidateAppOnlyToken
    AuthorizationRequest.php     readonly: url, state, codeVerifier, redirectUri, scopes; toArray/fromArray; stateMatches()
    Pkce.php                     verifier (CSPRNG, 64 chars of [A-Za-z0-9-._~]), S256 challenge
    AccessToken.php              readonly: accessToken, refreshToken, expiresAt, scopes, tokenType; isExpired(leeway)
    Scope.php                    enum (the F-2.6 list plus timeline.read, ads.read, ads.write from F-1.7)
  Http/
    Response.php                 status, headers, body(), json(), data(), errors(), rateLimit(), requestId(), request(), psrResponse()
    RateLimit.php                readonly: limit, remaining, resetAt, retryAfter, app24h, user24h
    RateLimitWindow.php          readonly: limit, remaining, resetAt
    Transport.php                @internal: PSR-18 send, logging, error mapping
  Media/
    MediaUploader.php            upload, uploadSimple, uploadChunked, initialize/append/finalize, status, setAltText, waitUntilProcessed
    MediaSource.php              fromPath / fromResource / fromStream(PSR-7) + size + mimeType
    MediaCategory.php            enum (F-5.9)
    ProcessingState.php          enum pending|in_progress|succeeded|failed
    UploadedMedia.php            readonly: id, mediaKey, size, processing (?ProcessingInfo), expiresAfterSecs
    ProcessingInfo.php           readonly: state, checkAfterSecs, progressPercent
  Exception/                     see §6
  Support/Secret.php             @internal: masks secrets in __debugInfo and logs
```

**Public API boundary.** Everything not marked `@internal` is covered by semver; `Transport`, `Secret` and the multipart builder are internal.

## 3. Public API sketches

### 3.1 Construction and deriving per-user clients

```php
use Inovector\XOAuth\XOAuth;
use Inovector\XOAuth\ClientOptions;

// Once, at boot. Share it; it is immutable.
$x = new XOAuth(
    clientId: $_ENV['X_CLIENT_ID'],          // needed for the OAuth 2.0 user flows
    clientSecret: $_ENV['X_CLIENT_SECRET'],  // null = public client (client_id is sent in the body)
    options: new ClientOptions(throwOnError: true),
    httpClient: null, requestFactory: null, streamFactory: null,  // null = php-http/discovery, if installed
);

$user = $x->withToken($accessToken);   // AccessToken|string. Shares the HTTP client; only the auth changes.
$app  = $x->withToken($appBearer);     // a plain string is sent as "Authorization: Bearer ..."
```

### 3.2 Logging a user in (Authorization Code + PKCE)

```php
use Inovector\XOAuth\OAuth2\{Scope, AuthorizationRequest};

// /login
$auth = $x->oauth2()->authorizationRequest(
    redirectUri: 'https://app.test/x/callback',
    scopes: [Scope::TweetRead, Scope::TweetWrite, Scope::UsersRead, Scope::MediaWrite, Scope::OfflineAccess],
);
$_SESSION['x_auth'] = $auth->toArray();   // state + code_verifier + redirect_uri; the app stores it
header('Location: ' . $auth->url);

// /x/callback
$pending = AuthorizationRequest::fromArray($_SESSION['x_auth']);
unset($_SESSION['x_auth']);
if (! $pending->stateMatches($_GET['state'] ?? '')) {          // hash_equals
    throw new RuntimeException('State mismatch');
}
$token = $x->oauth2()->exchangeCode($_GET['code'], $pending->codeVerifier, $pending->redirectUri);  // AccessToken
$db->saveToken($userId, $token->toArray());
```

### 3.3 Refreshing

The package offers refresh as a method only. When to refresh, how to store the result and how to serialize refreshes per user is up to the application. The refresh guide covers that.

```php
use Inovector\XOAuth\Exception\InvalidGrantException;

$token = AccessToken::fromArray($db->loadToken($userId));
if ($token->isExpired(leewaySeconds: 300)) {
    try {
        $token = $x->oauth2()->refresh($token);      // full new set: access token, rotated refresh token, expiry, scopes
        $db->saveToken($userId, $token->toArray());  // BEFORE using it (F-3.3)
    } catch (InvalidGrantException $e) {
        // The refresh token was used, revoked or expired: send the user through login again
    }
}
```

### 3.5 Posting with media

```php
use Inovector\XOAuth\Media\{MediaSource, MediaCategory};

$user = $x->withToken($token);

// Image: one-shot upload, then alt text
$img = $user->media()->upload(MediaSource::fromPath('/tmp/cat.jpg'), MediaCategory::TweetImage);
$user->media()->setAltText($img->id, 'A cat on a keyboard');

// Video from remote storage, streamed in 4 MiB multipart chunks
$vid = $user->media()->upload(
    MediaSource::fromResource($s3->readStream('v.mp4'), size: $bytes, mimeType: 'video/mp4'),
    MediaCategory::TweetVideo,
);

// Non-blocking: the caller decides when to poll again (e.g. re-queue a job)
if ($vid->isProcessing()) {
    $queue->later($vid->processing->checkAfterSecs, new CheckMedia($vid->id));
}
// ... later
$vid = $user->media()->status($vid->id);   // ->isReady(), ->isFailed(), ->processing->progressPercent

// Opt-in blocking helper (sleeps for check_after_secs between polls)
$vid = $user->media()->waitUntilProcessed($vid, timeoutSeconds: 600);

$user->post('tweets', ['text' => 'Hello', 'media' => ['media_ids' => [$img->id]]]);
```

### 3.6 Calling an arbitrary endpoint

```php
$res = $user->get('tweets/search/recent', ['query' => 'php', 'max_results' => 10]);

$res->status();                  // 200
$res->json();                    // array: whole JSON document, decoded once and cached
$res->object();                  // stdClass: the same document as objects, for whoever prefers ->
$res->json('data.id');           // dot-path lookup into the array, null if missing
$res->data();                    // shortcut for json('data')
$res->errors();                  // partial errors in a 200 response (F-6.3)
$res->rateLimit()->remaining;    // int|null
$res->rateLimit()->resetAt;      // DateTimeImmutable|null
$res->requestId();               // x-request-id
$res->header('content-type');

$user->post('tweets', ['text' => 'hi']);                         // array body = JSON
$user->post('some/legacy', Body::form(['a' => 'b']));            // form body
$user->put('lists/123', ['name' => 'New']);
$user->delete('tweets/123');
$user->delete('media/subtitles', body: ['id' => '1', 'media_category' => 'TweetVideo', 'language_code' => 'en']);  // DELETE with JSON body (F-6.7)
$user->request('GET', 'users/me', query: ['user.fields' => 'created_at']);
```

**Signatures:**

```php
get(string $path, array $query = []): Response
post(string $path, array|Body|null $body = null, array $query = []): Response
put(string $path, array|Body|null $body = null, array $query = []): Response
delete(string $path, array $query = [], array|Body|null $body = null): Response   // query first, like get()
request(string $method, string $path, array $query = [], array|Body|null $body = null, array $headers = []): Response
```

**Paths.** As in abraham, paths are relative to `https://api.x.com/2/`, so `'users/me'` and `'/2/users/me'` are equivalent. An absolute `https://api.x.com/...` URL is also accepted. Any other host is rejected, so tokens never leak to arbitrary hosts.

**No `patch()`.** X has no PATCH endpoint (F-6.7). It can be added in a minor version without a breaking change.

### 3.7 Migrating from abraham

There is no compatibility layer and no OAuth 1.0a signing. Migrating means two steps, both before 31 Jan 2027:

```php
// 1. Exchange each user's stored OAuth 1.0a token once (no user interaction)
$token = $x->oauth2()->exchangeOAuth1Token($oauthToken, $oauthTokenSecret);   // AccessToken with a refresh token
$db->saveToken($userId, $token->toArray());

// 2. Replace calls
// before: $c = new TwitterOAuth($ck, $cs, $t, $s); $r = $c->post('tweets', ['text' => 'hi']); $c->getLastHttpCode();
$r = $x->withToken($token)->post('tweets', ['text' => 'hi']);
$r->status();
```

`exchangeOAuth1Token()` is marked `@deprecated` from day one and will be removed after that date, in a release that allows breaking changes, because X switches the exchange off on 31 Jan 2027.

## 4. The HTTP core

- **One PSR-18 client per `XOAuth`.** `withToken()` returns a shallow clone that shares the client, the factories and the options; only the `Authenticator` changes. That costs one object allocation and nothing else.
- **The `Authenticator` interface is the only auth seam:**
  ```php
  interface Authenticator { public function authenticate(RequestInterface $request): RequestInterface; }
  ```
  In 1.0 the only implementation is `BearerToken`, which adds `Authorization: Bearer …`. The interface stays public so applications can plug in their own.
- **Lazy responses.** `Response` keeps the PSR-7 response. JSON is decoded once, on first access, with `JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR`. Rate-limit headers are parsed lazily too, so the hot path does no parsing that the caller didn't ask for.
- **Logging** goes through PSR-3 at debug level. Each entry records the method, scheme, host and path (no query string), status, duration and `x-request-id`. Headers and bodies are never logged. All `__debugInfo()` output masks tokens and secrets.
- **No retries in 1.0.** Callers can wrap the PSR-18 client in their own retry plugin, for example `php-http/client-common`'s `RetryPlugin`. `RateLimitException` exposes `retryAfter` and the window. This keeps a library-level retry from silently consuming single-use resources.

## 5. Tokens and refresh

- `AccessToken` is a readonly class with these members:
  - `accessToken`, `?refreshToken`, `?expiresAt` (computed from `expires_in` and the PSR-20 clock), `scopes` (a list of strings) and `tokenType`
  - `isExpired(int $leewaySeconds = 0)`, `hasScope(Scope|string)`, `toArray()` and `fromArray()`
  - `json_encode()`, `var_dump()` and `print_r()` show a redacted view (`jsonSerialize()` and `__debugInfo()`), so a token never ends up in a log or an API response by accident. The redacted JSON can't be read back. Persisting it is an explicit `toArray()`.
- **No auto-refresh, no locking, no storage.** The package offers `refresh()`; the application decides when to call it. The refresh guide will recommend one of three serialization patterns:
  - a per-user mutex (Redis `SET NX PX` or a DB advisory lock) around "reload token → refresh if still expired → save"
  - a single refresh worker per user
  - optimistic compare-and-swap on the stored refresh token

  All three re-read the stored token after acquiring the lock. The guide will also warn that a new login or a new exchange invalidates the old pair (F-1.9).
- **Refresh failures (Q1).** `InvalidGrantException` is thrown for `invalid_grant` on any grant, and for `invalid_request` on a `refresh_token` grant. The raw `error` and `error_description` stay available on the exception.

## 6. Exceptions

```
XOAuthException (interface)
├── TransportException           PSR-18 ClientExceptionInterface wrapped; no response
├── InvalidArgumentException     local misuse (bad path host, unreadable media, …)
├── ConfigurationException       e.g. a flow that needs the Client ID when none was given
├── OAuthException               token/revoke endpoint errors: error, errorDescription, status, response, isTemporary()
│   └── InvalidGrantException    refresh/exchange/code rejected; user must re-authorize
├── MediaProcessingException      processing state "failed", or waitUntilProcessed timeout
└── ApiException                 any non-2xx API response: response(), problem() (type/title/detail/raw), status()
    ├── BadRequestException            400 (invalid-request, validation)
    ├── AuthenticationException        401
    ├── ForbiddenException             403; type(), missingScopes(), supportedAuthTypes()
    ├── NotFoundException              404
    ├── ConflictException              409
    ├── PaymentRequiredException       402 credits-depleted; billingUrl()
    ├── RateLimitException             429 rate-limit; retryAfter, resetAt, window (1s/15m/24h), scope (app/user)
    │   └── UsageCapExceededException  429 usage-capped; used, cap
    └── ServerException                5xx
```

- **Typing.** Exceptions are typed by HTTP status and refined by problem `type`, matched on the path suffix (F-6.4).
- **`throwOnError: false`** turns off throwing for `ApiException` only. Responses come back as-is for `$res->status()` checks. Transport errors, OAuth endpoint errors and local errors still throw, because there is no response to return.

## 7. Media details

- **`upload()` picks the strategy.**
  - One-shot multipart `POST /2/media/upload` for `TweetImage`, `DmImage` and `Subtitles` up to 5 MB.
  - Chunked for everything else, including GIFs, following F-5.2.
  - `uploadSimple()` and `uploadChunked()` force one strategy.
- **Chunked upload** sends initialize as JSON, then append as **multipart with raw bytes**. There is no base64, unlike abraham; that saves 33 % of the bandwidth and allows larger segments. Chunks default to **4 MiB** (configurable, up to 8 MB).
- **Memory.** The source is read one chunk at a time, so peak memory is a few times the chunk size regardless of file size.
- **Status** sends `GET /2/media/upload?media_id=…&command=STATUS`. A response with no `processing_info` means the media is ready (F-5.5).
- **`MediaSource` and size.** `total_bytes` must be known up front. `fromPath()` uses `filesize()` and `fromStream()` uses `getSize()`. If the size is unknown, as with non-seekable remote streams, it must be passed explicitly, or the stream is spooled to `php://temp` (opt-in, so memory use is never a surprise).
- **Auth.** Media requests use whatever auth the client has. App-only bearer tokens get a clear `ForbiddenException` from X (F-5.7). There is no client-side pre-check, so X stays the source of truth.

## 8. Quality

- **Tests:** Pest 4 with `php-http/mock-client` and JSON fixtures copied from X's documented examples. No live calls run in CI. The coverage target is ≥ 95 % lines.
- **Static analysis and style:** PHPStan level max and Pint.
- **CI:** a GitHub Actions matrix over PHP 8.3, 8.4 and 8.5, with `--prefer-lowest` and `--prefer-stable`.
- **Release:** SemVer and a CHANGELOG (Keep a Changelog). The backward-compatibility promise covers everything not marked `@internal`; deprecated methods are removed only in a major version.

## 9. Decisions (2026-12-04)

| # | Question | Decision |
|---|---|---|
| Q1 | Refresh-failure mapping | `InvalidGrantException` for `invalid_grant`, and for `invalid_request` on a refresh. The raw error stays on the exception. To be checked against a real response. |
| Q2 | "Last request/response" | No `getLast*()`. Everything comes from the returned `Response` (and from the exception). |
| Q3 | Auto-refresh | Not in the package. Only `refresh()` is offered; applications implement the rest. |
| Q4 | abraham compat shim | No. |
| Q5 | OAuth 1.0a | Dropped entirely: no signing and no 1.0a login. Only `exchangeOAuth1Token()` stays (an OAuth 2.0 call), `@deprecated`. |
| Q6 | App-only for new apps | New apps get a consumer key/secret and OAuth 2.0 credentials. `requestAppOnlyToken($consumerKey, $consumerSecret)` takes them explicitly. |
| Q7 | Main class name | `XOAuth`. |
| Q8 | Response bodies | No global option. `Response::json()` returns an array, `Response::object()` returns stdClass. |
| Q9 | Tests | Pest. |
| Q10 | Minimum PHP | 8.3 for 1.x (abraham 9 needs 8.3; 8.3 has security support until 2027-12-31). A PHP version is dropped in a minor release once its security support ends. CI covers 8.3–8.6. |
| Q11 | `#[\Deprecated]` on `exchangeOAuth1Token()` | No: on PHP 8.4+ it emits a runtime deprecation on every call, and the method is meant to be called once per user during migration. The `@deprecated` docblock alone flags it in IDEs and PHPStan. |
| Q12 | `delete()` argument order | `delete($path, $query, $body)`, so query comes first as in `get()`. abraham's `delete($path, $params)` puts params in the query; with body first, migrated calls would silently send a JSON body instead. A DELETE body needs the named argument `body:`. |
| Q13 | Media API (as built) | `media()->upload()` chooses one request for images/subtitles ≤ 5 MB, chunked otherwise; `uploadSimple()`, `uploadChunked()`, `initialize()`, `append()`, `finalize()`, `status()`, `setAltText()`, `addSubtitles()`, `deleteSubtitles()`, `waitUntilProcessed()` (opt-in, blocking; `maxWaitSeconds` counts time slept between polls). Chunks are 4 MiB of raw bytes in multipart. `MediaSource` is read once. `Body::raw($contentType, $content)` is public, so callers can send any body. |

## 10. Implementation order (after approval)

1. **OAuth 2.0:** the skeleton (composer, CI, Pint, PHPStan), then `Pkce`, `AuthorizationRequest`, `AccessToken`, `Scope` and `OAuth2Client` (code, refresh, revoke, OAuth 1.0a exchange, app-only), with their tests.
2. **HTTP core and errors:** `XOAuth` request methods, `Body`, `ApiException` mapping and `throwOnError`, with their tests. (`Response`, `RateLimit` and the transport land in step 1, because the OAuth endpoints already need them.)
3. **Media:** `MediaSource`, simple and chunked upload, status, alt text, subtitles and `waitUntilProcessed`, with their tests.
4. **Docs:** README, guides (auth, refresh, media, migrating from abraham), examples, SECURITY.md, CONTRIBUTING.md, issue templates and CHANGELOG.
