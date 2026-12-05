<?php

declare(strict_types=1);

use Http\Mock\Client as MockClient;
use Inovector\XOAuth\ClientOptions;
use Inovector\XOAuth\Exception\ConfigurationException;
use Inovector\XOAuth\Exception\InvalidArgumentException;
use Inovector\XOAuth\OAuth2\AuthorizationRequest;
use Inovector\XOAuth\OAuth2\Pkce;
use Inovector\XOAuth\OAuth2\Scope;

function queryOf(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

it('builds the X authorize URL with S256 PKCE', function () {
    $auth = xoauth(new MockClient())->oauth2()->authorizationRequest(
        redirectUri: 'https://app.test/x/callback',
        scopes: [Scope::TweetRead, 'users.read', Scope::OfflineAccess],
    );

    expect($auth->url)->toStartWith('https://x.com/i/oauth2/authorize?')
        ->and(queryOf($auth->url))->toBe([
            'response_type' => 'code',
            'client_id' => 'client-id',
            'redirect_uri' => 'https://app.test/x/callback',
            'scope' => 'tweet.read users.read offline.access',
            'state' => $auth->state,
            'code_challenge' => Pkce::challenge($auth->codeVerifier),
            'code_challenge_method' => 'S256',
        ])
        ->and($auth->redirectUri)->toBe('https://app.test/x/callback')
        ->and($auth->scopes)->toBe(['tweet.read', 'users.read', 'offline.access'])
        ->and(Pkce::isValidVerifier($auth->codeVerifier))->toBeTrue();
});

it('encodes the scope separator as %20', function () {
    $auth = xoauth(new MockClient())->oauth2()->authorizationRequest('https://app.test/cb', [Scope::TweetRead, Scope::UsersRead]);

    expect($auth->url)->toContain('scope=tweet.read%20users.read');
});

it('removes duplicate and blank scopes', function () {
    $auth = xoauth(new MockClient())->oauth2()->authorizationRequest('https://app.test/cb', [Scope::TweetRead, 'tweet.read', ' ', 'users.read']);

    expect($auth->scopes)->toBe(['tweet.read', 'users.read']);
});

it('uses a given state and verifier', function () {
    $verifier = str_repeat('v', 50);
    $auth = xoauth(new MockClient())->oauth2()->authorizationRequest('https://app.test/cb', [Scope::TweetRead], 'my-state', $verifier);

    expect($auth->state)->toBe('my-state')
        ->and($auth->codeVerifier)->toBe($verifier)
        ->and(queryOf($auth->url)['code_challenge'])->toBe(Pkce::challenge($verifier));
});

it('generates a fresh state and verifier on every call', function () {
    $oauth2 = xoauth(new MockClient())->oauth2();
    $a = $oauth2->authorizationRequest('https://app.test/cb', [Scope::TweetRead]);
    $b = $oauth2->authorizationRequest('https://app.test/cb', [Scope::TweetRead]);

    expect($a->state)->not->toBe($b->state)
        ->and($a->codeVerifier)->not->toBe($b->codeVerifier);
});

it('honours a custom authorize URI', function () {
    $options = new ClientOptions(authorizeUri: 'https://auth.example.test/authorize?tenant=1');
    $auth = xoauth(new MockClient(), options: $options)->oauth2()->authorizationRequest('https://app.test/cb', [Scope::TweetRead]);

    expect($auth->url)->toStartWith('https://auth.example.test/authorize?tenant=1&response_type=code');
});

it('rejects invalid arguments', function (string $redirectUri, array $scopes, ?string $state, ?string $verifier) {
    xoauth(new MockClient())->oauth2()->authorizationRequest($redirectUri, $scopes, $state, $verifier);
})->with([
    'empty redirect' => ['', [Scope::TweetRead], null, null],
    'no scopes' => ['https://app.test/cb', [], null, null],
    'only blank scopes' => ['https://app.test/cb', [' '], null, null],
    'empty state' => ['https://app.test/cb', [Scope::TweetRead], '', null],
    'bad verifier' => ['https://app.test/cb', [Scope::TweetRead], null, 'short'],
])->throws(InvalidArgumentException::class);

it('needs the client id', function () {
    xoauth(new MockClient(), clientId: null, clientSecret: null)->oauth2()->authorizationRequest('https://app.test/cb', [Scope::TweetRead]);
})->throws(ConfigurationException::class);

it('matches the state in constant time and rejects anything else', function () {
    $auth = new AuthorizationRequest('https://x.com/i/oauth2/authorize?x', 'expected-state', str_repeat('v', 43), 'https://app.test/cb', []);

    expect($auth->stateMatches('expected-state'))->toBeTrue()
        ->and($auth->stateMatches('other'))->toBeFalse()
        ->and($auth->stateMatches(''))->toBeFalse()
        ->and($auth->stateMatches(null))->toBeFalse()
        ->and($auth->stateMatches(['expected-state']))->toBeFalse();
});

it('round-trips through an array for session storage', function () {
    $auth = xoauth(new MockClient())->oauth2()->authorizationRequest('https://app.test/cb', [Scope::TweetRead, Scope::OfflineAccess]);

    expect(AuthorizationRequest::fromArray($auth->toArray()))->toEqual($auth);
});

it('rejects incomplete stored data', function (array $data) {
    AuthorizationRequest::fromArray($data);
})->with([
    'missing verifier' => [['url' => 'u', 'state' => 's', 'redirect_uri' => 'r']],
    'empty state' => [['url' => 'u', 'state' => '', 'code_verifier' => 'v', 'redirect_uri' => 'r']],
    'scopes not a list' => [['url' => 'u', 'state' => 's', 'code_verifier' => 'v', 'redirect_uri' => 'r', 'scopes' => 'tweet.read']],
])->throws(InvalidArgumentException::class);

it('keeps the code verifier out of debug output', function () {
    $auth = new AuthorizationRequest('u', 's', 'secret-verifier-value-that-should-not-leak-0000', 'r', []);

    expect(print_r($auth, true))->not->toContain('secret-verifier-value');
});
