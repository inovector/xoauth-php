# Refreshing tokens

OAuth 2.0 user access tokens from X expire after **two hours**. To keep acting for a user without asking them to sign in again, request the `offline.access` scope. You then get a refresh token, which lasts about six months.

The package gives you the building blocks:

- `AccessToken::isExpired(int $leewaySeconds = 0)`
- `$x->oauth2()->refresh($token)`, which returns the **complete new token set**
- `InvalidGrantException`, thrown when the refresh token can't be used anymore

It deliberately **does not** refresh automatically, store tokens or lock anything. Those decisions depend on your storage, your queue and your deployment, and getting them wrong loses users' tokens. This guide shows how to do it safely.

## The rules X imposes

1. **Refresh tokens are single-use.** Every refresh returns a new refresh token, and the one you sent stops working immediately.
2. **One live grant per user per app.** A new sign-in, or a new OAuth 1.0a token exchange, invalidates the previous token pair.
3. **Access tokens last two hours** (`expires_in: 7200`).

Rule 1 has two consequences:

- **Save the new token set before you use it.** If you refresh, use the new access token and crash before saving, the stored refresh token is already dead. The user has to sign in again.
- **Never refresh the same user twice concurrently.** Two workers that read the same refresh token and both call `refresh()` race. The first one wins. The second gets `InvalidGrantException`, and if it then overwrites the stored token with nothing, or with the stale one, the user is locked out.

## A basic refresh

```php
use Inovector\XOAuth\Exception\InvalidGrantException;
use Inovector\XOAuth\OAuth2\AccessToken;

$token = AccessToken::fromArray($store->load($userId));

if ($token->isExpired(leewaySeconds: 300)) {
    try {
        $token = $x->oauth2()->refresh($token);
        $store->save($userId, $token->toArray());   // 1. save
    } catch (InvalidGrantException) {
        $store->markNeedsReauth($userId);           // used, revoked or expired: sign in again
        return;
    }
}

$x->withToken($token)->post('tweets', ['text' => 'Hi']);  // 2. then use
```

The leeway refreshes a few minutes early, so a token doesn't expire between the check and the request, or during a long job.

`refresh()` returns these fields:

| Field | Meaning |
|---|---|
| `accessToken` | New access token |
| `refreshToken` | New refresh token. Store it: the old one is dead. |
| `expiresAt` | Two hours from now, in UTC, computed from `expires_in` with the client's clock |
| `scopes` | The scopes still granted |

## Serializing refreshes per user

Pick the pattern that matches your infrastructure. All of them follow the same shape:

1. Take a per-user lock.
2. **Re-read** the stored token: another process may have refreshed it while you waited.
3. Refresh only if it's still expired.
4. Save, then release the lock.

### With a database row lock

This works with any SQL database that supports `SELECT ... FOR UPDATE` (MySQL/InnoDB, PostgreSQL):

```php
function freshToken(PDO $db, XOAuth $x, int $userId): AccessToken
{
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('SELECT token FROM x_tokens WHERE user_id = ? FOR UPDATE');
        $stmt->execute([$userId]);
        $token = AccessToken::fromArray(json_decode($stmt->fetchColumn(), true));

        if ($token->isExpired(leewaySeconds: 300)) {
            $token = $x->oauth2()->refresh($token);
            $db->prepare('UPDATE x_tokens SET token = ? WHERE user_id = ?')
               ->execute([json_encode($token->toArray()), $userId]);
        }

        $db->commit();

        return $token;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}
```

Other workers that need the same user block on `FOR UPDATE` until the first one commits. They then read the already-refreshed token and skip the refresh.

### With a distributed lock (Redis)

```php
$lockKey = "x-refresh:{$userId}";
$owner = bin2hex(random_bytes(16));

if (! $redis->set($lockKey, $owner, ['nx', 'px' => 30_000])) {
    // Another worker is refreshing. Wait briefly and re-read, or re-queue the job.
    throw new RetryLater();
}

try {
    $token = AccessToken::fromArray($store->load($userId));   // re-read inside the lock
    if ($token->isExpired(leewaySeconds: 300)) {
        $token = $x->oauth2()->refresh($token);
        $store->save($userId, $token->toArray());
    }
} finally {
    // release only if we still own the lock
    $redis->eval(
        "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) end return 0",
        [$lockKey, $owner],
        1,
    );
}
```

If your framework has a lock abstraction, use it instead, for example Laravel's `Cache::lock()` or Symfony's Lock component. The shape stays the same.

### With compare-and-swap

If you can't lock, make the write conditional on the refresh token you started from:

```sql
UPDATE x_tokens SET token = :new WHERE user_id = :id AND refresh_token = :old
```

If no row was updated, another process won the race. Re-read the stored token and use that. If your refresh got `InvalidGrantException` in that same race, the stored token written by the winner is still valid, so re-read it before you mark the user for re-authorization.

### With a dedicated worker

Alternatively, route every refresh for a given user to one queue partition, or one worker, so refreshes for that user never run in parallel.

## Failure modes

| What happened | What you see | What to do |
|---|---|---|
| Refresh token already used, revoked by the user, or older than ~6 months | `InvalidGrantException` | Mark the user as needing to sign in again. Retrying won't help. |
| The user revoked your app | `InvalidGrantException` on refresh, `AuthenticationException` on API calls | Same as above |
| X is unavailable or rate-limits the token endpoint | `OAuthException` with `isTemporary() === true` (HTTP 429 or 5xx) | Retry later. The stored refresh token is still valid. |
| Network error before X answered | `TransportException` | Retry with the same stored token. See the next section. |
| Your process died after X answered | Nothing | See the next section. |

### When the response is lost

If the connection drops after X processed the refresh but before you received the response, X has already rotated the token. The refresh token you still hold is dead, and the next attempt fails with `InvalidGrantException`. No client can avoid this, because the new token only ever existed in the lost response.

You have these options:
- Ask the user to sign in again.
- Until 31 January 2027, if you still hold the user's OAuth 1.0a token, exchange it again. That issues a fresh OAuth 2.0 pair; see the [migration guide](migrating-from-twitteroauth.md).

To make this rare, refresh with leeway and well before the token is needed, give the HTTP client a reasonable timeout, and save the result immediately.

## How `InvalidGrantException` is chosen

When a refresh fails, X answers with HTTP 400 and an OAuth error code. The package throws `InvalidGrantException` for:

- `invalid_grant`, the standard OAuth 2.0 error, on any grant
- `invalid_request` on a refresh. X reports a reused or revoked refresh token this way, with the description "Value passed for the token was invalid.", and the package builds the request itself, so the request can't be what's wrong.

The original code is still available: `$e->error()`, `$e->errorDescription()`, `$e->status()` and `$e->response()`. Any other failure is a plain `OAuthException`.
