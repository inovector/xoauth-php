# Authentication

X API v2 accepts two kinds of credentials:

| Credential | Acts as | How to get it | Use for |
|---|---|---|---|
| **OAuth 2.0 user access token** | A specific user | Authorization Code with PKCE, or the OAuth 1.0a token exchange | Posting, media upload, DMs, anything done on behalf of a user |
| **App-only Bearer token** | Your app | Developer Console, or `requestAppOnlyToken()` | Public reads (search, lookups) |

Either way, you get a client for it with `withToken()`:

```php
$user = $x->withToken($accessToken); // AccessToken or string
$app  = $x->withToken($bearerToken); // string
```

`withToken()` returns a new client that shares the HTTP client and settings. The original `$x` is not changed, so you can derive one client per user from a single shared instance.

> Media upload requires a user token with the `media.write` scope. X rejects app-only tokens there with a `ForbiddenException` of type `unsupported-authentication`.

## OAuth 2.0 Authorization Code with PKCE

### Confidential or public client

| Your app | Client type | Constructor |
|---|---|---|
| Web app with a server, bot, automated app | Confidential | `new XOAuth($clientId, $clientSecret)` |
| Mobile or desktop app, single-page app | Public | `new XOAuth($clientId)` |

The two client types authenticate to X's token endpoint differently:
- **Confidential clients** use HTTP Basic with the Client ID and Secret.
- **Public clients** have no secret. They send `client_id` in the request body and rely on PKCE.

The package handles both, based on whether you pass a secret.

### 1. Start the authorization

```php
use Inovector\XOAuth\OAuth2\Scope;

$auth = $x->oauth2()->authorizationRequest(
    redirectUri: 'https://example.com/x/callback',   // must match the callback URL registered for your app
    scopes: [Scope::TweetRead, Scope::UsersRead, Scope::OfflineAccess],
);
```

The returned `AuthorizationRequest` holds:

| Property | Meaning |
|---|---|
| `url` | Where to redirect the user (`https://x.com/i/oauth2/authorize?...`) |
| `state` | A random 256-bit value that protects the callback against CSRF |
| `codeVerifier` | The PKCE secret, 64 characters from a CSPRNG. The URL carries only its S256 challenge. |
| `redirectUri`, `scopes` | What you asked for |

Store it server-side, for example in the session, with `toArray()`. Then redirect:

```php
$_SESSION['x_auth'] = $auth->toArray();
header('Location: ' . $auth->url);
```

Never put the code verifier in a URL, in a cookie the browser can read, or in logs.

You can pass your own `state` (for example to encode where to send the user afterwards) and your own `codeVerifier`. Both default to fresh random values on every call.

### 2. Handle the callback

X redirects to your callback with `code` and `state`, or with `error` if the user declined.

```php
use Inovector\XOAuth\OAuth2\AuthorizationRequest;

if (isset($_GET['error'])) {
    // e.g. access_denied: the user cancelled
}

$pending = AuthorizationRequest::fromArray($_SESSION['x_auth'] ?? []);
unset($_SESSION['x_auth']);          // a request is used once

if (! $pending->stateMatches($_GET['state'] ?? null)) {
    http_response_code(400);         // possible CSRF: stop here
    exit;
}

$token = $x->oauth2()->exchangeCode($_GET['code'], $pending->codeVerifier, $pending->redirectUri);
```

`stateMatches()` compares in constant time and rejects empty or non-string values.

`exchangeCode()` returns an `AccessToken`, with these properties:

| Property | Meaning |
|---|---|
| `accessToken` | The bearer token, valid for two hours |
| `refreshToken` | Present only when `offline.access` was granted |
| `expiresAt` | `DateTimeImmutable` in UTC |
| `scopes` | What the user actually granted |
| `tokenType` | `bearer` |

If the code is invalid, expired or already used, it throws `InvalidGrantException`.

### 3. Store the token

`json_encode()`, `var_dump()` and `print_r()` show an `AccessToken` with its secrets redacted, so it can't leak into a log or an API response by accident. That output can't be read back. Persist the token explicitly with `toArray()`, and encrypt it at rest:

```php
$db->save($userId, json_encode($token->toArray()));
// later
$token = AccessToken::fromArray(json_decode($db->load($userId), true));
```

`toArray()` returns `access_token`, `refresh_token`, `expires_at` (Unix timestamp), `scope` and `token_type`.

### 4. Use and refresh it

```php
if ($token->isExpired(leewaySeconds: 300)) {
    $token = $x->oauth2()->refresh($token);
    $db->save($userId, json_encode($token->toArray()));
}

$me = $x->withToken($token)->get('users/me');
```

**Refresh tokens are single-use.** Read [Refreshing tokens](refreshing-tokens.md) before you put this in production.

> X keeps **one live OAuth 2.0 grant per user per app**. When the same user signs in again, or their OAuth 1.0a token is exchanged again, the previous access and refresh tokens stop working. Always store the most recent token set.

### Scopes

`Scope` lists the scopes X documents:

| Area | Scopes |
|---|---|
| Posts | `TweetRead`, `TweetWrite`, `TweetModerateWrite` |
| Users | `UsersRead`, `UsersEmail` |
| Follows | `FollowsRead`, `FollowsWrite` |
| Mutes and blocks | `MuteRead`, `MuteWrite`, `BlockRead`, `BlockWrite` |
| Likes | `LikeRead`, `LikeWrite` |
| Lists | `ListRead`, `ListWrite` |
| Bookmarks | `BookmarkRead`, `BookmarkWrite` |
| Direct Messages | `DmRead`, `DmWrite` |
| Media | `MediaWrite` |
| Spaces and broadcasts | `SpaceRead`, `BroadcastRead`, `BroadcastWrite` |
| Refresh tokens | `OfflineAccess` |
| From the OAuth 1.0a token exchange | `TimelineRead`, `AdsRead`, `AdsWrite` |

Every method that takes scopes also accepts plain strings, so a scope X adds later works without a new release:

```php
$x->oauth2()->authorizationRequest($redirectUri, [Scope::TweetRead, 'some.new_scope']);
$token->hasScope(Scope::MediaWrite);
```

Request only what you need: users see the list on the consent screen. If a token lacks a scope an endpoint needs, the call throws `ForbiddenException`, and `missingScopes()` lists what is missing.

### Revoking a token

To sign a user out of X from your app:

```php
$x->oauth2()->revoke($token->accessToken);
$x->oauth2()->revoke($token->refreshToken);
```

Users can also revoke your app at any time from their X settings (Connected apps). After that, API calls throw `AuthenticationException` and refreshes throw `InvalidGrantException`.

## App-only Bearer tokens

For requests that don't act as a user, use your app's Bearer token. You can copy it from the Developer Console:

```php
$app = $x->withToken(getenv('X_BEARER_TOKEN'));
$results = $app->get('tweets/search/recent', ['query' => 'php']);
```

You can also request it with your app's **consumer key and secret** (API Key and Secret, from Keys and tokens in the console):

```php
$bearer = $x->oauth2()->requestAppOnlyToken($consumerKey, $consumerSecret);
```

X returns the same token until you invalidate it, so request it once and cache it. To rotate it:

```php
$x->oauth2()->invalidateAppOnlyToken($consumerKey, $consumerSecret, $bearer);
```

These two calls don't need the OAuth 2.0 Client ID. You can make them on an `XOAuth` created without one.

## Your own authenticator

`withToken()` is shorthand for `withAuthenticator(new BearerToken($token))`. If you need a different scheme, for example a token fetched from a vault for every request, implement `Inovector\XOAuth\Auth\Authenticator`:

```php
use Inovector\XOAuth\Auth\Authenticator;
use Psr\Http\Message\RequestInterface;

final class VaultBearer implements Authenticator
{
    public function __construct(private Vault $vault, private string $userId) {}

    public function authenticate(RequestInterface $request): RequestInterface
    {
        return $request->withHeader('Authorization', 'Bearer ' . $this->vault->tokenFor($this->userId));
    }
}

$client = $x->withAuthenticator(new VaultBearer($vault, $userId));
```

## OAuth 1.0a

This package does not sign requests with OAuth 1.0a and does not implement the OAuth 1.0a sign-in flow:
- X has disabled OAuth 1.0a for newly created apps.
- X retires it on **31 January 2027**.

If you have users with OAuth 1.0a tokens, exchange them for OAuth 2.0 tokens before that date. See [Migrating from abraham/twitteroauth](migrating-from-twitteroauth.md#step-2-exchange-oauth-10a-tokens-for-oauth-20-tokens).
