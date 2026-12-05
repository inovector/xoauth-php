# Migrating from abraham/twitteroauth

This guide moves an application from [`abraham/twitteroauth`](https://github.com/abraham/twitteroauth) (9.x) to `inovector/xoauth`. It covers two changes that you can make together or one after the other:

1. **Authentication: OAuth 1.0a → OAuth 2.0.** This one is mandatory, with a deadline.
2. **Code: `TwitterOAuth` → `XOAuth`.** The method-by-method mapping is below.

## Why now: the OAuth 1.0a timeline

X's own documentation sets these dates:

| When | What |
|---|---|
| Since late 2026 | Newly created X apps don't get OAuth 1.0a. They have OAuth 2.0 only: Client ID and Client Secret, plus a consumer key for app-only tokens. |
| **31 January 2027** | OAuth 1.0a is retired. Requests signed with OAuth 1.0a stop working, **and the OAuth 1.0a → 2.0 token exchange is no longer available.** |

twitteroauth signs user requests with OAuth 1.0a and has no OAuth 2.0 user flow. Every user token it stores stops working on 31 January 2027. X offers a one-time **token exchange**: you can turn each stored OAuth 1.0a token into an OAuth 2.0 token pair without the user signing in again, but only until the retirement date. Users you haven't exchanged by then must sign in again.

## What changes conceptually

| twitteroauth | xoauth |
|---|---|
| One mutable `TwitterOAuth` object; `setOauthToken()` changes it | One immutable `XOAuth`; `withToken($token)` returns a client per user |
| User tokens: OAuth 1.0a token + secret, never expire | OAuth 2.0 access token (2 hours) + single-use refresh token (~6 months) |
| `get()`/`post()` return the decoded body; status via `getLastHttpCode()` | `get()`/`post()` return a `Response` with `status()`, `json()`, `object()`, `headers()`, `rateLimit()` |
| HTTP 4xx/5xx don't throw | They throw typed exceptions by default. `throwOnError: false` restores the old behaviour. |
| Calls curl directly; you configure it with `setTimeouts()`, `setProxy()` | Any PSR-18 client; configure timeouts and proxies on that client |
| Media: local file path only, base64 JSON chunks of 250 KB | File, PHP stream or PSR-7 stream; raw multipart chunks of 4 MiB |

Paths are the same: relative to `https://api.x.com/2/`, e.g. `'users/me'`, `'tweets'`.

## Step 1: Set up OAuth 2.0 for your app

In the [Developer Console](https://console.x.com), for the **same app** that issued your users' OAuth 1.0a tokens:

1. Enable OAuth 2.0 (User authentication settings) and set the app type:
   - **Web App / Automated App** gives a confidential client, with a Client Secret.
   - **Native App / Single page App** gives a public client, without one.
2. Register your callback URL.
3. Copy the **OAuth 2.0 Client ID** and **Client Secret**. They are not the consumer key and secret.

```bash
composer require inovector/xoauth guzzlehttp/guzzle
```

twitteroauth called curl itself. xoauth sends requests through a PSR-18 client, which you pass in, together with PSR-17 factories. Guzzle's `HttpFactory` implements both factories:

```php
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Inovector\XOAuth\XOAuth;

$factory = new HttpFactory();

$x = new XOAuth(
    clientId: getenv('X_CLIENT_ID'),
    clientSecret: getenv('X_CLIENT_SECRET'),
    httpClient: new Client(['connect_timeout' => 10, 'timeout' => 30]),
    requestFactory: $factory,
    streamFactory: $factory,
);
```

If you'd rather not pass them, `composer require php-http/discovery`: `XOAuth` then finds the installed client and factories by itself. It is optional because it is a Composer plugin, which Composer asks every project to trust in `allow-plugins`. The other snippets in this guide leave the three arguments out for brevity.

## Step 2: Exchange OAuth 1.0a tokens for OAuth 2.0 tokens

Run this once per stored user, **before 31 January 2027**. The user doesn't need to do anything.

```php
use Inovector\XOAuth\Exception\InvalidGrantException;
use Inovector\XOAuth\Exception\OAuthException;

try {
    $token = $x->oauth2()->exchangeOAuth1Token($user->oauth_token, $user->oauth_token_secret);

    $user->x_oauth2_token = json_encode($token->toArray());   // encrypt at rest
    $user->x_migrated_at = time();
    $user->save();
} catch (InvalidGrantException) {
    // The user revoked your app, the token was invalidated, or it belongs to another app.
    // Don't retry: mark the user as needing to sign in with OAuth 2.0.
    $user->x_needs_reauth = true;
    $user->save();
} catch (OAuthException $e) {
    if ($e->isTemporary()) {      // 429 or 5xx: retry later with backoff
        throw $e;
    }
    // invalid_scope, invalid_client, ...: a configuration problem. Fix it before continuing.
    throw $e;
}
```

What the exchange gives you:

- **Always a refresh token.** `offline.access` is always included, so the result is a normal OAuth 2.0 token set. Refresh it like any other; see [Refreshing tokens](refreshing-tokens.md).
- **Scopes that follow your app's OAuth 1.0a permission level.**

  | Permission level | Scopes |
  |---|---|
  | Read | `tweet.read`, `users.read`, `follows.read`, `mute.read`, `block.read`, `list.read`, `like.read`, `timeline.read`, `broadcast.read` |
  | Read and write | adds the `*.write` scopes, including `media.write` |
  | Direct Messages | adds `dm.read`, `dm.write` |

  To narrow the scopes, pass them: `exchangeOAuth1Token($t, $s, [Scope::TweetRead, Scope::UsersRead])`. You can't ask for more than the original grant; that fails with `invalid_scope`. Scopes outside this mapping, such as `bookmark.read` or `space.read`, need a normal OAuth 2.0 sign-in.
- **The OAuth 1.0a token keeps working until the retirement.** The exchange is non-destructive, so you can migrate gradually.
- **Re-running is safe but rotates.** Exchanging the same OAuth 1.0a token again returns a **new** pair and invalidates the previous one. Always store the latest.

X sets these limits on the exchange:

- **Only the issuing app can exchange.** Use the Client ID and Secret of the app that issued the OAuth 1.0a tokens. Another app gets `invalid_grant`.
- **Rate limit: 10,000 requests per 15 minutes per app per source IP.** That's roughly one million users per day per worker IP. Throttle parallel workers and back off on 429.
- **One job at a time.** Never run two exchange jobs over the same users at the same time.

`exchangeOAuth1Token()` is marked `@deprecated` because X switches the exchange off on 31 January 2027. It will be removed after that date, in a release that allows breaking changes. It doesn't emit runtime deprecation notices, so a large migration job won't flood your logs.

A complete batch script is in [`examples/exchange-oauth1-tokens.php`](../examples/exchange-oauth1-tokens.php).

### New sign-ins

Replace the OAuth 1.0a sign-in flow, which used `oauth/request_token`, `oauth/authorize` and `oauth/access_token`, with OAuth 2.0 Authorization Code with PKCE. See [Authentication](authentication.md):

```php
// before
$requestToken = $connection->oauth('oauth/request_token', ['oauth_callback' => $callback]);
$url = $connection->url('oauth/authorize', ['oauth_token' => $requestToken['oauth_token']]);
// ... callback
$access = $connection->oauth('oauth/access_token', ['oauth_verifier' => $_GET['oauth_verifier']]);

// after
$auth = $x->oauth2()->authorizationRequest($callback, [Scope::TweetRead, Scope::TweetWrite, Scope::UsersRead, Scope::OfflineAccess]);
$_SESSION['x_auth'] = $auth->toArray();
header('Location: ' . $auth->url);
// ... callback
$pending = AuthorizationRequest::fromArray($_SESSION['x_auth']);
if (! $pending->stateMatches($_GET['state'] ?? null)) { /* reject */ }
$token = $x->oauth2()->exchangeCode($_GET['code'], $pending->codeVerifier, $pending->redirectUri);
```

Don't forget the new requirement: OAuth 2.0 access tokens expire after two hours, so you must refresh them. OAuth 1.0a tokens never expired.

## Step 3: Replace the calls

### Constructor and tokens

| twitteroauth | xoauth |
|---|---|
| `new TwitterOAuth($consumerKey, $consumerSecret, $token, $tokenSecret)` | `$x = new XOAuth($clientId, $clientSecret)` once, then `$x->withToken($accessToken)` per user. Exchange the 1.0a token first (step 2). |
| `new TwitterOAuth($ck, $cs, null, $bearer)` | `$x->withToken($bearer)` |
| `$c->setOauthToken($token, $secret)` | `$user = $x->withToken($accessToken)`. This returns a new client and doesn't change `$x`. |
| `$c->setBearer($bearer)` | `$app = $x->withToken($bearer)` |
| `new TwitterOAuth(..., $httpClient)` (curl options) | `new XOAuth(..., httpClient: $psr18Client)` |

### Requests

| twitteroauth | xoauth | Notes |
|---|---|---|
| `$c->get($path, $params)` | `$user->get($path, $query)` | Lists are joined with commas for you: `['tweet.fields' => ['created_at', 'lang']]` |
| `$c->post($path, $params)` | `$user->post($path, $body)` | JSON, as in twitteroauth |
| `$c->post($path, $params, ['jsonPayload' => false])` | `$user->post($path, Body::form($params))` | Form-encoded body |
| `$c->put($path, $params)` | `$user->put($path, $body)` | twitteroauth also copied the parameters into the query string. If an endpoint needs query parameters, pass them as the third argument: `put($path, $body, $query)`. |
| `$c->delete($path, $params)` | `$user->delete($path, $query)` | Same: parameters in the query |
| `$c->delete($path, $params, ['jsonPayload' => true])` | `$user->delete($path, body: $params)` | DELETE with a JSON body, e.g. `media/subtitles` |

### Responses

twitteroauth returned the body and kept the rest on the connection. xoauth returns everything in the `Response`:

| twitteroauth | xoauth |
|---|---|
| `$body = $c->get(...)` (stdClass) | `$c->get(...)->object()` |
| `$c->setDecodeJsonAsArray(true)` then `$c->get(...)` | `$c->get(...)->json()`, which returns an array; or `->json('data.id')` for one value |
| `$c->getLastHttpCode()` | `$response->status()` |
| `$c->getLastBody()` | `$response->object()` / `$response->json()` / `$response->body()` (raw) |
| `$c->getLastXHeaders()['x_rate_limit_remaining']` | `$response->rateLimit()->remaining`, or `$response->header('x-rate-limit-remaining')` |
| `$c->getLastApiPath()` | `$response->request()->getUri()` |
| `$c->resetLastResponse()` | Not needed |

### Error handling

twitteroauth never threw on HTTP errors. You checked `getLastHttpCode()`:

```php
// before
$result = $c->post('tweets', ['text' => 'Hi']);
if ($c->getLastHttpCode() !== 201) {
    log($result->detail ?? 'failed');
}
```

xoauth throws typed exceptions by default:

```php
// after, idiomatic
try {
    $response = $user->post('tweets', ['text' => 'Hi']);
} catch (ApiException $e) {
    log($e->getMessage(), ['request_id' => $e->requestId()]);
}
```

To keep the old style while you migrate, turn throwing off:

```php
$x = new XOAuth($id, $secret, options: new ClientOptions(throwOnError: false));

$response = $x->withToken($token)->post('tweets', ['text' => 'Hi']);
if ($response->status() !== 201) {
    log($response->problem()?->detail ?? 'failed');
}
```

`TwitterOAuthException` was thrown for curl errors and for failed `oauth()` calls. Its replacements are:
- `TransportException`, for network errors
- `OAuthException`, for the OAuth endpoints

All exceptions implement `XOAuthException`. See [Errors](errors.md).

### Media

| twitteroauth | xoauth |
|---|---|
| `$c->upload('media/upload', ['media' => $path, 'media_category' => 'tweet_image'])` | `$user->media()->upload(MediaSource::fromPath($path), MediaCategory::TweetImage)` |
| `$c->upload('media/upload', [...], ['chunkedUpload' => true])` | Automatic for videos, GIFs and large images; or `->media()->uploadChunked(...)` |
| `$c->setChunkSize($bytes)` | `->media()->uploadChunked($source, $category, chunkSize: $bytes)` |
| `$c->mediaStatus($id)` | `->media()->status($id)`, which returns `UploadedMedia` with `isReady()`, `isProcessing()`, `processing->checkAfterSecs` |
| Only local paths | Also `MediaSource::fromResource($stream, $mime, size: $n)` and `MediaSource::fromStream($psr7, $mime)` |
| Alt text via `post('media/metadata', ...)` | `->media()->setAltText($id, $text)` |
| `$c->directMessageMedia($url)` | Not in 1.0; on the roadmap |

The upload response is an `UploadedMedia`, so you read `$media->id` instead of `$result->data->id`.

### App-only (Bearer) tokens

| twitteroauth | xoauth |
|---|---|
| `$c->oauth2('oauth2/token', ['grant_type' => 'client_credentials'])` | `$x->oauth2()->requestAppOnlyToken($consumerKey, $consumerSecret)`, which returns the token string |
| `$c->oauth2('oauth2/invalidate_token', ['access_token' => $t])` | `$x->oauth2()->invalidateAppOnlyToken($consumerKey, $consumerSecret, $t)` |

### Configuration

| twitteroauth | xoauth |
|---|---|
| `setTimeouts($connect, $timeout)` | Configure your PSR-18 client, e.g. `new GuzzleHttp\Client(['connect_timeout' => 5, 'timeout' => 30])` |
| `setProxy([...])` | Same: `['proxy' => 'http://user:pass@proxy:8080']` with Guzzle |
| `setRetries($max, $delay)` | No built-in retries. Use your client's retry middleware or your queue; `RateLimitException::retryAfter()` gives the delay. |
| `setGzipEncoding(true)` | Your PSR-18 client's setting (Guzzle: `'decode_content' => true`, the default) |
| `setUserAgent($ua)` | `new ClientOptions(userAgent: $ua)` |
| `setApiVersion('2')` | Not needed: v2 only |
| `setDecodeJsonAsArray(true)` | Use `->json()` instead of `->object()` |

## A complete before/after

```php
// before: twitteroauth 9
use Abraham\TwitterOAuth\TwitterOAuth;

$c = new TwitterOAuth($consumerKey, $consumerSecret, $user->oauth_token, $user->oauth_token_secret);
$c->setTimeouts(10, 30);

$media = $c->upload('media/upload', ['media' => '/tmp/cat.jpg', 'media_category' => 'tweet_image']);
$post = $c->post('tweets', ['text' => 'Hello', 'media' => ['media_ids' => [$media->data->id]]]);

if ($c->getLastHttpCode() === 201) {
    echo $post->data->id;
}
```

```php
// after: xoauth
use Inovector\XOAuth\Media\{MediaCategory, MediaSource};
use Inovector\XOAuth\OAuth2\AccessToken;
use Inovector\XOAuth\XOAuth;

$factory = new GuzzleHttp\Psr7\HttpFactory();
$x = new XOAuth(
    $clientId,
    $clientSecret,
    httpClient: new GuzzleHttp\Client(['connect_timeout' => 10, 'timeout' => 30]),
    requestFactory: $factory,
    streamFactory: $factory,
);

$token = AccessToken::fromArray(json_decode($user->x_oauth2_token, true));
if ($token->isExpired(leewaySeconds: 300)) {
    $token = $x->oauth2()->refresh($token);            // single-use: save before use
    $user->x_oauth2_token = json_encode($token->toArray());
    $user->save();
}

$client = $x->withToken($token);
$media = $client->media()->upload(MediaSource::fromPath('/tmp/cat.jpg'), MediaCategory::TweetImage);
$post = $client->post('tweets', ['text' => 'Hello', 'media' => ['media_ids' => [$media->id]]]);

echo $post->json('data.id');
```

## Checklist

- [ ] OAuth 2.0 enabled on the **same** app; Client ID and Secret configured
- [ ] Exchange job written, tested with a dry run, and run for all users before **31 January 2027**
- [ ] Users that fail with `InvalidGrantException` flagged to sign in again
- [ ] OAuth 1.0a sign-in replaced with OAuth 2.0 + PKCE, including `offline.access`
- [ ] Token storage holds the full `AccessToken::toArray()`, encrypted
- [ ] Refresh before expiry, **serialized per user**, saving the new set before using it ([guide](refreshing-tokens.md))
- [ ] `getLastHttpCode()` checks replaced with exceptions, or `throwOnError: false`
- [ ] Media uploads use `MediaSource`; video posts wait for `isReady()`
- [ ] Timeouts and proxies moved to the PSR-18 client
