<?php

declare(strict_types=1);

/*
 * OAuth 2.0 Authorization Code with PKCE, in PHP's built-in web server:
 *
 *   php -S 127.0.0.1:8080 examples/login.php
 *
 * Register X_REDIRECT_URI (default http://127.0.0.1:8080/callback) as a callback URL of your app.
 */

use Inovector\XOAuth\Exception\OAuthException;
use Inovector\XOAuth\OAuth2\AuthorizationRequest;
use Inovector\XOAuth\OAuth2\Scope;

require __DIR__ . '/bootstrap.php';

session_start();

$x = client();
$redirectUri = getenv('X_REDIRECT_URI') ?: 'http://127.0.0.1:8080/callback';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path === '/') {
    $auth = $x->oauth2()->authorizationRequest(
        redirectUri: $redirectUri,
        scopes: [Scope::TweetRead, Scope::TweetWrite, Scope::UsersRead, Scope::MediaWrite, Scope::OfflineAccess],
    );

    $_SESSION['x_auth'] = $auth->toArray();

    header('Location: ' . $auth->url, true, 302);
    exit;
}

if ($path === '/callback') {
    if (isset($_GET['error'])) {
        exit('Authorization was not granted: ' . htmlspecialchars((string) $_GET['error']));
    }

    if (! isset($_SESSION['x_auth'])) {
        http_response_code(400);
        exit('No authorization in progress. <a href="/">Start again</a>.');
    }

    $pending = AuthorizationRequest::fromArray($_SESSION['x_auth']);
    unset($_SESSION['x_auth']);

    if (! $pending->stateMatches($_GET['state'] ?? null)) {
        http_response_code(400);
        exit('State mismatch. <a href="/">Start again</a>.');
    }

    try {
        $token = $x->oauth2()->exchangeCode((string) ($_GET['code'] ?? ''), $pending->codeVerifier, $pending->redirectUri);
    } catch (OAuthException $e) {
        http_response_code(400);
        exit('X refused the code: ' . htmlspecialchars($e->getMessage()));
    }

    saveToken($token);

    $me = $x->withToken($token)->get('users/me')->json('data');

    echo '<p>Signed in as @' . htmlspecialchars((string) ($me['username'] ?? '?')) . '.</p>';
    echo '<p>Scopes: ' . htmlspecialchars(implode(', ', $token->scopes)) . '</p>';
    echo '<p>Token saved to examples/.token.json. You can now run the other examples.</p>';
    exit;
}

http_response_code(404);
