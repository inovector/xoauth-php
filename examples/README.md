# Examples

Plain PHP scripts. Run them from the repository root after `composer install`. They pass Guzzle to `XOAuth` as the PSR-18 client and PSR-17 factories (see `bootstrap.php`); the dev dependencies don't include it, so install it first:

```bash
composer require --dev guzzlehttp/guzzle
```

Set your app's credentials (from the X Developer Console):

```bash
export X_CLIENT_ID=...
export X_CLIENT_SECRET=...            # leave unset for a public client
export X_REDIRECT_URI=http://127.0.0.1:8080/callback
```

| Script | What it does |
|---|---|
| `login.php` | OAuth 2.0 + PKCE sign-in in the built-in web server. Saves the token to `examples/.token.json`. |
| `post-with-image.php` | Refreshes the token if needed, uploads an image with alt text, posts it |
| `upload-video.php` | Chunked video upload, polling the processing status without `waitUntilProcessed()` |
| `refresh.php` | Refreshes the saved token and shows the rotation |
| `app-only.php` | App-only Bearer token: requests one, then runs a recent search |
| `exchange-oauth1-tokens.php` | Batch job that exchanges stored OAuth 1.0a tokens for OAuth 2.0 tokens |

```bash
php -S 127.0.0.1:8080 examples/login.php      # then open http://127.0.0.1:8080
php examples/post-with-image.php path/to/image.jpg "Hello from xoauth"
php examples/upload-video.php path/to/video.mp4 "A video"
php examples/refresh.php
X_CONSUMER_KEY=... X_CONSUMER_SECRET=... php examples/app-only.php "php lang:en"
php examples/exchange-oauth1-tokens.php tokens.csv --dry-run
```

`.token.json` holds real credentials. It is git-ignored; delete it when you're done.
