<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Inovector\XOAuth\OAuth2\AccessToken;
use Inovector\XOAuth\XOAuth;

require __DIR__ . '/../vendor/autoload.php';

const TOKEN_FILE = __DIR__ . '/.token.json';

function env(string $name, bool $required = true): ?string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        if ($required) {
            fwrite(STDERR, "Set the {$name} environment variable.\n");
            exit(1);
        }

        return null;
    }

    return $value;
}

function client(): XOAuth
{
    $factory = new HttpFactory();

    return new XOAuth(
        clientId: env('X_CLIENT_ID'),
        clientSecret: env('X_CLIENT_SECRET', required: false),
        httpClient: new Client(['timeout' => 30, 'connect_timeout' => 5]),
        requestFactory: $factory,
        streamFactory: $factory,
    );
}

function saveToken(AccessToken $token): void
{
    file_put_contents(TOKEN_FILE, json_encode($token->toArray(), JSON_PRETTY_PRINT));
    chmod(TOKEN_FILE, 0600);
}

/**
 * Loads the saved token and refreshes it first when it expires within five minutes.
 * A real application must serialize this per user: see docs/refreshing-tokens.md.
 */
function freshToken(XOAuth $x): AccessToken
{
    if (! is_file(TOKEN_FILE)) {
        fwrite(STDERR, "No token yet: run `php -S 127.0.0.1:8080 examples/login.php` and sign in.\n");
        exit(1);
    }

    $token = AccessToken::fromArray(json_decode((string) file_get_contents(TOKEN_FILE), true, flags: JSON_THROW_ON_ERROR));

    if ($token->isExpired(leewaySeconds: 300) && $token->hasRefreshToken()) {
        $token = $x->oauth2()->refresh($token);
        saveToken($token);   // single-use refresh tokens: save before use
        echo "Token refreshed.\n";
    }

    return $token;
}
