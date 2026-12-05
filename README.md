# XOAuth: a modern PHP client for the X API

[![CI](https://github.com/inovector/xoauth-php/actions/workflows/ci.yml/badge.svg)](https://github.com/inovector/xoauth-php/actions/workflows/ci.yml)
[![Latest version](https://img.shields.io/packagist/v/inovector/xoauth.svg)](https://packagist.org/packages/inovector/xoauth)
[![License](https://img.shields.io/packagist/l/inovector/xoauth.svg)](LICENSE)

A thin, framework-agnostic PHP client for the X API v2 (formerly Twitter). It provides:

- OAuth 2.0 with PKCE, token refresh and revocation
- the one-time OAuth 1.0a → OAuth 2.0 token exchange
- app-only Bearer tokens
- streamed media upload
- generic `get` / `post` / `put` / `delete` calls on any endpoint

It is a modern alternative to [`abraham/twitteroauth`](https://github.com/abraham/twitteroauth), which is in maintenance mode and supports neither OAuth 2.0 user authentication nor token refresh. If you use it today, read [Migrating from abraham/twitteroauth](docs/migrating-from-twitteroauth.md).

> [!IMPORTANT]
> **X retires OAuth 1.0a on 31 January 2027.** After that date, OAuth 1.0a user tokens stop working and can no longer be exchanged for OAuth 2.0 tokens. Apps created since late 2026 cannot use OAuth 1.0a at all. [Migrate before the deadline](docs/migrating-from-twitteroauth.md).

> [!NOTE]
> This is an **unofficial**, community-maintained package. It is not affiliated with, endorsed by or sponsored by X Corp., nor by the twitteroauth project. "X" and "Twitter" are trademarks of X Corp.
>
> The name has nothing to do with **XOAUTH2**, the SASL mechanism that IMAP and SMTP servers use for OAuth 2.0 email login. If you came here for email authentication, this is not the package you need.

## Features

- **OAuth 2.0 Authorization Code with PKCE (S256)** for confidential and public clients.
  - Authorization URL with a CSPRNG `state` and code verifier.
  - Code exchange, refresh and revoke.
- **Explicit token refresh.**
  - `refresh()` returns the full rotated token set.
  - `AccessToken::isExpired($leeway)` tells you when to call it.
  - A dedicated `InvalidGrantException` means the user must sign in again.
  - The package never stores, caches or locks tokens: that is your application's job.
- **OAuth 1.0a → 2.0 token exchange**, so existing users migrate without signing in again.
- **App-only Bearer tokens**, and any existing token used as is.
- **Any endpoint, by path:**
  - `get`, `post`, `put`, `delete` and `request()`
  - query parameters, JSON bodies, form bodies, raw bodies
- **Media upload (v2).**
  - Simple and chunked uploads, raw bytes in multipart (no base64).
  - Sources: a file path, a PHP stream or a PSR-7 stream. The file is streamed in chunks, never loaded whole.
  - Non-blocking processing status, alt text and subtitles.
- **Responses you can inspect.**
  - JSON as arrays or objects, status, headers and `x-request-id`.
  - Parsed rate limits.
  - The request that produced each response.
- **Typed exceptions** for 400, 401, 402, 403 (with missing scopes), 404, 409, 429 (with retry time and window), usage caps, 5xx and transport errors. You can also turn throwing off and check status codes yourself.
- **Standards only:** PSR-18, PSR-17, PSR-7, optional PSR-3 logging, PSR-20 clock. No hard dependency on Guzzle or Symfony.
- **Secrets stay out of logs and dumps.** PHP 8.3+, strict types, PHPStan at max level.

What it deliberately does not do: per-endpoint methods, generated SDK classes, response DTOs, token storage, locking, automatic retries or automatic refresh. You call any X API v2 endpoint by its path, as you would with twitteroauth.

## Installation

```bash
composer require inovector/xoauth
```

The package sends requests through a PSR-18 HTTP client and builds them with PSR-17 factories. You pass all three to the constructor (see the quickstart). If your project has none, install one:

```bash
composer require guzzlehttp/guzzle
# or
composer require symfony/http-client nyholm/psr7
```

**Discovery is optional.** If you install [`php-http/discovery`](https://github.com/php-http/discovery), `XOAuth` finds an installed client and factories by itself, and you can leave the three arguments out:

```bash
composer require php-http/discovery
```

It is not a dependency of this package because it is a Composer plugin: Composer would ask every project that installs `inovector/xoauth` to trust it in `allow-plugins`. Without it, a missing argument throws `ConfigurationException`.

Requirements: PHP 8.3 or later. `ext-fileinfo` is recommended, to detect the MIME type of uploaded files.

## Five-minute quickstart

You need an app in the [X Developer Console](https://console.x.com) with OAuth 2.0 enabled and a callback URL registered. Copy its **Client ID** and **Client Secret**.

### 1. Create the client once

```php
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Inovector\XOAuth\XOAuth;

$factory = new HttpFactory();   // implements both PSR-17 factories

$x = new XOAuth(
    clientId: getenv('X_CLIENT_ID'),
    clientSecret: getenv('X_CLIENT_SECRET'), // null for a public client (mobile app, SPA)
    httpClient: new Client(['timeout' => 30, 'connect_timeout' => 5]),
    requestFactory: $factory,
    streamFactory: $factory,
);
```

The other snippets in this README and in the docs leave out `httpClient`, `requestFactory` and `streamFactory` for brevity. Pass them as above, unless `php-http/discovery` is installed.

Create `XOAuth` once and reuse it, for example as a singleton in your container. It never changes after creation: `withToken()` returns a new client for that token and leaves the original untouched, so one shared instance is safe across users and jobs.

### 2. Send the user to X

```php
use Inovector\XOAuth\OAuth2\Scope;

$auth = $x->oauth2()->authorizationRequest(
    redirectUri: 'https://example.com/x/callback',
    scopes: [Scope::TweetRead, Scope::TweetWrite, Scope::UsersRead, Scope::MediaWrite, Scope::OfflineAccess],
);

$_SESSION['x_auth'] = $auth->toArray(); // state + PKCE verifier: keep server-side
header('Location: ' . $auth->url);
exit;
```

Include `Scope::OfflineAccess` to get a refresh token. Access tokens last two hours.

### 3. Handle the callback

```php
use Inovector\XOAuth\OAuth2\AuthorizationRequest;

$pending = AuthorizationRequest::fromArray($_SESSION['x_auth']);
unset($_SESSION['x_auth']);

if (! $pending->stateMatches($_GET['state'] ?? null)) { // constant-time comparison
    http_response_code(400);
    exit('Invalid state');
}

$token = $x->oauth2()->exchangeCode($_GET['code'], $pending->codeVerifier, $pending->redirectUri);

saveToken($userId, $token->toArray()); // your storage; encrypt it, it contains secrets
```

### 4. Post with an image

```php
use Inovector\XOAuth\Media\MediaCategory;
use Inovector\XOAuth\Media\MediaSource;
use Inovector\XOAuth\OAuth2\AccessToken;

$token = AccessToken::fromArray(loadToken($userId));

if ($token->isExpired(leewaySeconds: 300)) {
    $token = $x->oauth2()->refresh($token);  // refresh tokens are single-use:
    saveToken($userId, $token->toArray());   // save the new set before using it
}

$user = $x->withToken($token);

$image = $user->media()->upload(MediaSource::fromPath('/path/to/cat.jpg'), MediaCategory::TweetImage);
$user->media()->setAltText($image->id, 'A cat asleep on a keyboard');

$post = $user->post('tweets', [
    'text' => 'Hello from PHP',
    'media' => ['media_ids' => [$image->id]],
]);

echo $post->json('data.id');
```

That's it. Every other X API v2 endpoint works the same way, by path.

## Calling the API

Paths are relative to `https://api.x.com/2/`, so `'users/me'` and `'/2/users/me'` are the same.

```php
use Inovector\XOAuth\Body;

$user = $x->withToken($token);

$me = $user->get('users/me', ['user.fields' => ['created_at', 'public_metrics']]);

$user->post('tweets', ['text' => 'Hi']);                  // an array is sent as JSON
$user->put('tweets/123/hidden', ['hidden' => true]);
$user->delete('tweets/123');                              // query parameters come second, as with get()
$user->delete('media/subtitles', body: ['id' => '1', 'media_category' => 'TweetVideo', 'language_code' => 'EN']);
$user->post('some/endpoint', Body::form(['a' => 'b']));   // form body
$user->request('GET', 'tweets/search/recent', query: ['query' => 'php']);
```

Query and form parameters are encoded the way X expects:

- lists are joined with commas
- booleans become `true` / `false`
- `null` values are left out

An absolute URL is accepted only on the configured API host, so your tokens are never sent anywhere else.

### Responses

```php
$response = $user->get('tweets/search/recent', ['query' => 'php', 'max_results' => 10]);

$response->status();                 // 200
$response->json();                   // the decoded body as an array
$response->json('meta.result_count');// one value, by dot path
$response->data();                   // shortcut for json('data')
$response->object();                 // the decoded body as stdClass, if you prefer ->
$response->errors();                 // partial errors X returns alongside data on a 200
$response->header('content-type');
$response->requestId();              // x-request-id, quote it to X support
$response->request();                // the PSR-7 request that was sent
$response->psrResponse();            // the PSR-7 response

$limit = $response->rateLimit();
$limit->remaining;                   // x-rate-limit-remaining
$limit->resetAt;                     // DateTimeImmutable (UTC)
$limit->user24h?->remaining;         // x-user-limit-24hour-* when X sends them
```

Numbers larger than PHP's integer range are returned as strings. X v2 already sends IDs as strings.

### Errors

Every exception implements `Inovector\XOAuth\Exception\XOAuthException`. Non-2xx API responses throw a subclass of `ApiException`:

```php
use Inovector\XOAuth\Exception\{ForbiddenException, RateLimitException, AuthenticationException};

try {
    $user->post('tweets', ['text' => 'Hi']);
} catch (RateLimitException $e) {
    $retryIn = $e->retryAfter();     // seconds; also resetAt(), window() "15m"/"24h", scope() "app"/"user"
} catch (ForbiddenException $e) {
    $e->missingScopes();             // e.g. ['tweet.write'] when the token lacks a scope
} catch (AuthenticationException $e) {
    // token revoked or expired: refresh, or ask the user to sign in again
}
```

To check status codes yourself instead, as with twitteroauth, turn throwing off:

```php
use Inovector\XOAuth\ClientOptions;

$x = new XOAuth($id, $secret, options: new ClientOptions(throwOnError: false));
$response = $x->withToken($token)->post('tweets', ['text' => 'Hi']);
if ($response->status() !== 201) {
    $problem = $response->problem(); // type, title, detail and X's extra fields
}
```

See [Errors](docs/errors.md) for the full list.

## Documentation

- [Authentication](docs/authentication.md): OAuth 2.0 with PKCE, public and confidential clients, scopes, revoke, app-only Bearer tokens.
- [Refreshing tokens](docs/refreshing-tokens.md): single-use refresh tokens, and how to store and serialize refreshes.
- [Media upload](docs/media.md): images, GIFs, videos, streams, processing status, alt text, subtitles.
- [Errors](docs/errors.md): exception hierarchy, X's problem types, rate limits, `throwOnError`.
- [Migrating from abraham/twitteroauth](docs/migrating-from-twitteroauth.md): method mapping and the OAuth 1.0a token exchange.
- [Examples](examples/): runnable plain-PHP scripts.

## Configuration

```php
use Inovector\XOAuth\ClientOptions;

$x = new XOAuth(
    clientId: $id,
    clientSecret: $secret,
    options: new ClientOptions(
        throwOnError: true,        // default
        userAgent: 'my-app/1.0',   // default: inovector-xoauth/<version>
        logger: $psr3Logger,       // one debug line per request; never tokens, bodies or query strings
        clock: $psr20Clock,        // used for token expiry; defaults to the system clock (UTC)
    ),
    httpClient: $psr18Client,      // required unless php-http/discovery is installed
    requestFactory: $psr17RequestFactory,
    streamFactory: $psr17StreamFactory,
);
```

Configure timeouts, proxies and retries on your PSR-18 client. For example, with Guzzle:

```php
$factory = new GuzzleHttp\Psr7\HttpFactory();

$x = new XOAuth(
    $id,
    $secret,
    httpClient: new GuzzleHttp\Client(['timeout' => 30, 'connect_timeout' => 5]),
    requestFactory: $factory,
    streamFactory: $factory,
);
```

With `php-http/discovery` installed, any of the three can be left out; only the missing ones are discovered.

## Versioning and backward compatibility

This package follows [Semantic Versioning](https://semver.org).

> **Pre-1.0.** While the version is `0.x`, a minor release (`0.1` → `0.2`) may contain breaking changes, listed in the [CHANGELOG](CHANGELOG.md). Patch releases (`0.1.0` → `0.1.1`) never do. Require the current minor, such as `^0.2`: Composer then installs `0.2.*` only. From `1.0` on, the rules below apply in full.

- **What the promise covers:** every class, method and constant not marked `@internal` is public API. It does not change incompatibly within a major version.
- **Deprecations:** deprecated methods, such as `exchangeOAuth1Token()` after X retires OAuth 1.0a, are removed only in a release that allows breaking changes.
- **Not part of the promise:** exception messages, log messages and the exact bytes of request bodies.
- **PHP versions:** a PHP version is dropped in a minor release once it no longer receives security support from the PHP project. Composer will not install such a release on the older PHP.

See the [CHANGELOG](CHANGELOG.md).

## Contributing and security

- **Contributing:** see [CONTRIBUTING.md](CONTRIBUTING.md).
- **Security issues:** report them privately, as described in [SECURITY.md](SECURITY.md), not in public issues.

## License

MIT. See [LICENSE](LICENSE).
