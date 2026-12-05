# Research findings (2026-12-04)

Sources: docs.x.com (live pages and the `.md` variants), X's OpenAPI spec `https://docs.x.com/openapi.json` (version 2.175), the docs repo `github.com/xdevplatform/docs`, and the `abraham/twitteroauth` source at tag 9.1.0.

devcommunity.x.com blocked automated fetches (HTTP 403), so claims sourced only from forum threads are marked **unverified**.

Legend: ✅ verified (URL), ⚠️ unverified, ❌ contradicted by the docs.

## 1. OAuth 1.0a retirement and the 1.0a → 2.0 token exchange

| # | Claim | Status |
|---|---|---|
| 1.1 | OAuth 1.0a is disabled for newly created apps. | ✅ https://docs.x.com/fundamentals/developer-apps: "OAuth 1.0a is disabled for newly created apps and is scheduled to be retired on January 31, 2027." |
| 1.2 | The cutoff date for new apps is **1 December 2026**. | ⚠️ No X doc or changelog entry gives this date. The only source is a third-party GitHub issue (postiz-app #2525) that quotes console text: "not available for apps created on or after December 1, 2026". |
| 1.3 | OAuth 1.0a is retired on **31 January 2027**, after which 1.0a-signed requests stop working. | ✅ https://docs.x.com/fundamentals/authentication/oauth-2-0/oauth-1-0a-token-exchange. The date moved from 1 Jan to 31 Jan 2027 in docs PR xdevplatform/docs#538, so some third-party posts still say 1 January. |
| 1.4 | There is an official exchange of 1.0a user tokens for OAuth 2.0 tokens that needs no user consent. | ✅ Same page, plus changelog entry of 2026-09-21. |
| 1.5 | Exchange request: `POST https://api.x.com/2/oauth2/token`, form-encoded, with `grant_type=urn:ietf:params:oauth:grant-type:token-exchange`, `subject_token=<1.0a token>`, `subject_token_type=urn:x:params:oauth:token-type:oauth1_token` and `oauth_token_secret=<1.0a secret>`. `scope` is optional; asking for more than the original grant returns `invalid_scope`. The request is **not** 1.0a-signed: confidential clients use Basic `client_id:client_secret`, public clients send `client_id` in the body. | ✅ Same page |
| 1.6 | The exchange only works for the app that issued the 1.0a tokens; another app gets `invalid_grant`. The 1.0a token stays valid afterwards. Re-exchanging returns a new pair and invalidates the previous pair. Rate limit: 10,000 requests per 15 min per app per source IP. The exchange is unavailable after 31 Jan 2027. | ✅ Same page |
| 1.7 | Exchange scopes follow the 1.0a permission level and always include `offline.access`. They include `timeline.read`, `ads.read` and `ads.write`, which the main scope list does not have. | ✅ Same page. ❌ Inconsistent with the scope list in 2.6. |
| 1.8 | Exchange errors: 400 `invalid_request` / `invalid_grant` / `invalid_scope` / `unauthorized_client` / `invalid_client`, 429 `rate_limited`, 503 `temporarily_unavailable`. "`invalid_grant` is deliberately generic." | ✅ Same page |
| 1.9 | X keeps **one live OAuth 2.0 grant per user per app**. A new sign-in or a new exchange invalidates the previous token pair. | ✅ Same page |

## 2. OAuth 2.0 Authorization Code + PKCE

| # | Claim | Status |
|---|---|---|
| 2.1 | The endpoints are authorize `https://x.com/i/oauth2/authorize`, token `https://api.x.com/2/oauth2/token` and revoke `https://api.x.com/2/oauth2/revoke`. | ✅ https://docs.x.com/fundamentals/authentication/oauth-2-0/user-access-token |
| 2.2 | `code_challenge_method` accepts both `S256` and `plain`; X's own examples use `plain`. | ✅ https://docs.x.com/fundamentals/authentication/oauth-2-0/authorization-code. We will only send S256. |
| 2.3 | Token request parameters: code exchange sends `code`, `grant_type=authorization_code`, `redirect_uri` and `code_verifier`. Refresh sends `refresh_token` and `grant_type=refresh_token`. Revoke sends `token`. Public clients also send `client_id` in all three. Content-Type is `application/x-www-form-urlencoded`. | ✅ user-access-token page |
| 2.4 | Confidential clients authenticate with `Authorization: Basic base64(client_id:client_secret)`. Web apps and bots are confidential; native apps and SPAs are public. | ✅ authorization-code page |
| 2.5 | Revoke takes a `token_type_hint` parameter. | ⚠️ It appears nowhere in X's docs. We won't send it. |
| 2.6 | Scopes: `tweet.read tweet.write tweet.moderate.write users.email users.read follows.read follows.write offline.access space.read mute.read mute.write like.read like.write list.read list.write block.read block.write bookmark.read bookmark.write dm.read dm.write media.write broadcast.read broadcast.write`. | ✅ authorization-code page. `media.write` is real. ❌ X's own authorize example uses a non-existent `account.follows.read`. |
| 2.7 | Token response shape: `{token_type:"bearer", expires_in:7200, access_token, refresh_token, scope:"space separated"}`. | ✅ Shown on the token-exchange page. The PKCE pages show no response example. |

## 3. Tokens and refresh

| # | Claim | Status |
|---|---|---|
| 3.1 | Access tokens last 2 hours. | ✅ authorization-code page and token-exchange page ("`expires_in` is in seconds") |
| 3.2 | A refresh token is only issued when `offline.access` is granted. | ✅ authorization-code page |
| 3.3 | Refresh tokens are **single-use**: "Each refresh returns a new refresh token, and the one you sent stops working. Save the new one before you use the new access token." X also says to "allow only one refresh per user at a time". | ✅ token-exchange page |
| 3.4 | Refresh tokens last about 6 months. | ✅ token-exchange page |
| 3.5 | The error body for a used, revoked or expired refresh token. | ⚠️ **Not documented.** The docs only say "If a refresh fails with HTTP 400 …". Forum reports (unopened) consistently show `400 {"error":"invalid_request","error_description":"Value passed for the token was invalid."}`, **not** `invalid_grant`. See open question Q1. |

## 4. App-only auth

| # | Claim | Status |
|---|---|---|
| 4.1 | App-only tokens come from `POST https://api.x.com/oauth2/token` (no `/2/`) with `grant_type=client_credentials`, using Basic auth with the **consumer key and secret**. The same token is returned until it is invalidated. Invalidation is `POST /oauth2/invalidate_token`. | ✅ https://docs.x.com/fundamentals/authentication/oauth-2-0/application-only |
| 4.2 | New apps can run `client_credentials` with the OAuth 2.0 Client ID and Secret. | ⚠️ / ❌ This is a docs gap. The getting-access page marks the API Key and Secret "(existing apps only)", and new apps are told to copy a Bearer Token from the console. Nothing confirms that Client ID and Secret work for this grant. See Q6. |
| 4.3 | X supports grace-period rotation for app-only bearer tokens and client secrets. | ✅ changelog, 2026-12-01 |

## 5. Media upload (v2)

| # | Claim | Status |
|---|---|---|
| 5.1 | The current chunked protocol uses dedicated endpoints: `POST /2/media/upload/initialize`, `POST /2/media/upload/{id}/append` and `POST /2/media/upload/{id}/finalize`. Status is `GET /2/media/upload?media_id=…&command=STATUS`, where `command` "can be left out". The `command=INIT/APPEND/FINALIZE` style is the previous protocol, and the docs say not to send it. | ✅ https://docs.x.com/x-api/media/quickstart/media-upload-chunked and the spec. The old style's removal date (≈2025-05-30) is ⚠️, known only from a search snippet. |
| 5.2 | One-shot upload is `POST /2/media/upload`, JSON (base64 `media`) or multipart (raw bytes), with `media_category` required. It is meant for images (up to 5 MB) and subtitles; videos must use initialize. | ✅ spec |
| 5.3 | Initialize is **JSON only**. Fields: `media_type`, `total_bytes`, `media_category`, `additional_owners` (an **array**; the one-shot endpoint takes a comma-separated string instead) and `shared`. It returns `data.id`, `data.media_key` and `data.expires_after_secs`. | ✅ spec and chunked quickstart |
| 5.4 | Append accepts JSON or multipart with `media` and `segment_index` (0–9999). A segment can be up to **8 MB** raw, 4 MB if sent in JSON (base64). The quickstart recommends ≤ 5 MB. | ✅ spec and quickstart |
| 5.5 | Finalize and status return `data.processing_info{state, check_after_secs, progress_percent}`. States are `pending`, `in_progress`, `failed`, `succeeded`. "A result without processing_info is ready to use." | ✅ spec. `processing_info.error` ⚠️ is not in the schema. |
| 5.6 | Alt text is set with `POST /2/media/metadata`, body `{id, metadata:{alt_text:{text}}}`, maximum 1000 characters. Subtitles use `POST /2/media/subtitles` and `DELETE /2/media/subtitles` (a DELETE with a JSON body). | ✅ spec |
| 5.7 | Every upload, metadata and subtitle endpoint accepts **OAuth 2.0 user context with `media.write`** or **OAuth 1.0a user context only**. App-only bearer tokens cannot upload. | ✅ spec `security` (I re-checked this one myself) |
| 5.8 | Default size limits: image 5 MB, GIF 15 MB, Post video 8 GB / 20 min (16 GB for Premium), DM video 512 MB. Limits follow the authenticated user's account, not the developer API plan. | ✅ https://docs.x.com/x-api/media/quickstart/best-practices. ❌ The brief's "tweet_video 512 MB" figure is outdated. |
| 5.9 | Categories: `tweet_image tweet_video tweet_gif amplify_video dm_image dm_video dm_gif subtitles`. | ✅ best-practices page |
| 5.10 | `POST /2/tweets` takes `{"media":{"media_ids":[...]}}`, and a Post holds up to 4 photos, 1 GIF or 1 video. | ✅ spec and best-practices page |

## 6. Responses, errors and rate limits

| # | Claim | Status |
|---|---|---|
| 6.1 | Rate-limit headers: `x-rate-limit-limit/remaining/reset` (reset is epoch seconds), plus `x-app-limit-24hour-*` and `x-user-limit-24hour-*` when they apply, and `retry-after` (delta seconds) on 429. A 429 body includes `limit_scope`, `limit_window` (1s/15m/24h), `limit`, `remaining`, `reset` and `retry_after`. | ✅ https://docs.x.com/x-api/fundamentals/rate-limits |
| 6.2 | Every response carries `x-request-id`. | ✅ https://docs.x.com/x-api/fundamentals/response-codes-and-errors |
| 6.3 | Errors use problem+json (`type`, `title`, `detail`, `status`). A 200 response can carry both `data` and `errors` (partial errors). | ✅ same page |
| 6.4 | Problem type URIs live under `https://api.x.com/2/problems/…`, though a few spec entries still use `api.twitter.com`. Match on the path suffix, not the host. | ✅ spec |
| 6.5 | 402 `credits-depleted` (with `billing_url`) and 429 `usage-capped` (with `used` and `cap`). 403 errors carry `missing-scopes` (`missing_scopes`), `unsupported-authentication` (`provided_auth_type`, `supported_auth_types`) and `client-forbidden`. | ✅ response-codes page and changelog 2026-12-02 |
| 6.6 | X uses pay-per-use credit pricing, live since 2026-02-06. | ✅ https://docs.x.com/x-api/getting-started/pricing |
| 6.7 | The API uses **no PATCH** anywhere: 132 GET, 85 POST, 39 DELETE, 19 PUT. Some DELETEs require a JSON body (`/2/media/subtitles`, `/2/connections`, …). | ✅ spec (I counted these myself) |

## 7. abraham/twitteroauth (9.1.0, 2026-11-22)

- **Requirements and HTTP layer.** It needs PHP ^8.3 and makes HTTP requests with **curl directly**, not PSR-18. The README says: "TwitterOAuth is in maintenance mode, no new feature development is planned." Version 9.0 dropped v1.1 and PHP 8.2; paths are relative to `https://api.x.com/2/`.
- **Constructor.** It is `new TwitterOAuth($consumerKey, $consumerSecret, ?$oauthToken, ?$oauthTokenSecret, ?HttpClientInterface)`. For a bearer token, you pass `null` as the token and the bearer as the 4th argument, or call `setBearer()`.
- **Public methods:**
  - Requests: `get`, `post`, `put`, `delete`, `upload`, `mediaStatus`, `directMessageMedia`
  - Auth: `oauth`, `oauth2`, `url`, `setOauthToken`, `setBearer`
  - Last response: `getLastHttpCode`, `getLastBody`, `getLastXHeaders`, `getLastApiPath`, `resetLastResponse`
  - Config: `setApiVersion`, `setTimeouts`, `setRetries`, `setDecodeJsonAsArray`, `setUserAgent`, `setProxy`, `setGzipEncoding`, `setChunkSize`
- **OAuth 2.0.** There is no OAuth 2.0 user flow: no PKCE and no refresh.
- **Errors.** HTTP 4xx and 5xx **never throw**; callers check `getLastHttpCode()`. It throws only on curl errors, a non-200 from `oauth()`, and a few local errors. The exception is `TwitterOAuthException` with `parsedMessage()`.
- **Request bodies:**
  - `post` and `put` send JSON by default, and `['jsonPayload' => false]` switches to form encoding.
  - `put` also puts the parameters in the query string.
  - `delete` uses the query string by default and takes a JSON body if asked.
- **Responses.** Bodies decode to `stdClass` by default, or to arrays after `setDecodeJsonAsArray(true)`, with `JSON_BIGINT_AS_STRING`. `getLastXHeaders()` returns headers starting with `x`, with keys like `x_rate_limit_remaining`.
- **Media.** It uses the v2 dedicated endpoints. `media` must be a **local file path**, and remote streams are rejected. Every chunk is **base64-encoded into JSON**, with a default chunk size of 250,000 bytes. It does no `processing_info` handling and doesn't check append errors.
- **Defaults.** 5 s connect and request timeouts, retries only on HTTP 5xx (0 by default) using `sleep()`, gzip on, the composer/ca-bundle CA bundle.
