<?php

declare(strict_types=1);

use Inovector\XOAuth\Exception\InvalidArgumentException;
use Inovector\XOAuth\OAuth2\AccessToken;
use Inovector\XOAuth\OAuth2\Scope;

function tokenFixture(string $name = 'token.json'): array
{
    return json_decode(loadFixture('oauth2/' . $name), true, flags: JSON_THROW_ON_ERROR);
}

it('builds from a token response', function () {
    $token = AccessToken::fromTokenResponse(tokenFixture(), new DateTimeImmutable(TEST_NOW));

    expect($token->accessToken)->toStartWith('bWRWa3gzdnk3')
        ->and($token->refreshToken)->toStartWith('Y3JSN2txRjFa')
        ->and($token->expiresAt?->format(DATE_ATOM))->toBe('2026-12-04T14:00:00+00:00')
        ->and($token->scopes)->toBe(['tweet.read', 'users.read', 'media.write', 'offline.access'])
        ->and($token->tokenType)->toBe('bearer')
        ->and($token->hasRefreshToken())->toBeTrue()
        ->and($token->hasScope(Scope::MediaWrite))->toBeTrue()
        ->and($token->hasScope('dm.read'))->toBeFalse();
});

it('computes expiry in UTC whatever the clock timezone', function () {
    $token = AccessToken::fromTokenResponse(tokenFixture(), new DateTimeImmutable('2026-12-04T14:00:00+02:00'));

    expect($token->expiresAt?->format(DATE_ATOM))->toBe('2026-12-04T14:00:00+00:00');
});

it('has no refresh token without offline.access', function () {
    $token = AccessToken::fromTokenResponse(tokenFixture('token-no-refresh.json'), new DateTimeImmutable(TEST_NOW));

    expect($token->refreshToken)->toBeNull()->and($token->hasRefreshToken())->toBeFalse();
});

it('accepts expires_in as a numeric string and tolerates missing optional fields', function () {
    $token = AccessToken::fromTokenResponse(['access_token' => 'a', 'expires_in' => '60', 'token_type' => ''], new DateTimeImmutable(TEST_NOW));

    expect($token->expiresAt?->format(DATE_ATOM))->toBe('2026-12-04T12:01:00+00:00')
        ->and($token->scopes)->toBe([])
        ->and($token->tokenType)->toBe('bearer');

    $noExpiry = AccessToken::fromTokenResponse(['access_token' => 'a', 'expires_in' => 'soon'], new DateTimeImmutable(TEST_NOW));
    expect($noExpiry->expiresAt)->toBeNull();
});

it('rejects a token response without an access token', function (array $payload) {
    AccessToken::fromTokenResponse($payload, new DateTimeImmutable(TEST_NOW));
})->with([[[]], [['access_token' => '']], [['access_token' => 123]]])->throws(InvalidArgumentException::class);

it('reports expiry with leeway', function () {
    $token = new AccessToken('a', 'r', new DateTimeImmutable('2026-12-04T14:00:00+00:00'));

    expect($token->isExpired(now: new DateTimeImmutable('2026-12-04T13:59:59+00:00')))->toBeFalse()
        ->and($token->isExpired(now: new DateTimeImmutable('2026-12-04T14:00:00+00:00')))->toBeTrue()
        ->and($token->isExpired(60, new DateTimeImmutable('2026-12-04T13:58:59+00:00')))->toBeFalse()
        ->and($token->isExpired(60, new DateTimeImmutable('2026-12-04T13:59:00+00:00')))->toBeTrue()
        ->and($token->isExpired(0, new DateTimeImmutable('2026-12-04T15:59:00+02:00')))->toBeFalse();
});

it('uses the current time when none is given', function () {
    expect((new AccessToken('a', expiresAt: new DateTimeImmutable('-1 second')))->isExpired())->toBeTrue()
        ->and((new AccessToken('a', expiresAt: new DateTimeImmutable('+1 hour')))->isExpired())->toBeFalse();
});

it('never reports a token without expiry as expired', function () {
    expect((new AccessToken('a'))->isExpired(PHP_INT_MAX >> 1))->toBeFalse();
});

it('round-trips through an array for storage', function () {
    $token = AccessToken::fromTokenResponse(tokenFixture(), new DateTimeImmutable(TEST_NOW));

    expect($token->toArray())->toBe([
        'access_token' => $token->accessToken,
        'refresh_token' => $token->refreshToken,
        'expires_at' => 1796392800,
        'scope' => 'tweet.read users.read media.write offline.access',
        'token_type' => 'bearer',
    ])->and(AccessToken::fromArray($token->toArray()))->toEqual($token);

    $minimal = new AccessToken('a');
    expect(AccessToken::fromArray($minimal->toArray()))->toEqual($minimal);
});

it('rejects invalid stored data', function (array $data) {
    AccessToken::fromArray($data);
})->with([
    'no access token' => [['refresh_token' => 'r']],
    'expires_at as string' => [['access_token' => 'a', 'expires_at' => '2026-12-04']],
])->throws(InvalidArgumentException::class);

it('rejects an empty access token', function () {
    new AccessToken('');
})->throws(InvalidArgumentException::class);

it('keeps secrets out of debug output and JSON', function () {
    $token = new AccessToken('access-secret-value', 'refresh-secret-value', new DateTimeImmutable(TEST_NOW), ['tweet.read']);

    $dump = print_r($token, true);
    ob_start();
    var_dump($token);
    $dump .= ob_get_clean();

    expect($dump)->not->toContain('access-secret-value')
        ->and($dump)->not->toContain('refresh-secret-value')
        ->and($dump)->toContain('tweet.read');

    $json = json_encode($token, JSON_THROW_ON_ERROR);
    expect($json)->not->toContain('access-secret-value')
        ->and($json)->not->toContain('refresh-secret-value')
        ->and($json)->toContain('tweet.read')
        ->and(fn() => AccessToken::fromArray(json_decode($json, true)))->toThrow(InvalidArgumentException::class);
});

it('treats an absurd or non-integer expires_in as unknown instead of failing', function (mixed $expiresIn) {
    $token = AccessToken::fromTokenResponse(['access_token' => 'a', 'expires_in' => $expiresIn], new DateTimeImmutable(TEST_NOW));

    expect($token->expiresAt)->toBeNull();
})->with([
    'PHP_INT_MAX' => [PHP_INT_MAX],
    'huge digit string' => ['99999999999999999999'],
    'negative' => [-5],
    'fraction' => [7200.5],
    'text' => ['soon'],
]);

it('accepts an integral float expires_in', function () {
    $token = AccessToken::fromTokenResponse(['access_token' => 'a', 'expires_in' => 7200.0], new DateTimeImmutable(TEST_NOW));

    expect($token->expiresAt?->getTimestamp())->toBe((new DateTimeImmutable(TEST_NOW))->getTimestamp() + 7200);
});

it('rejects stored token data with wrongly typed fields', function (string $key, mixed $value) {
    AccessToken::fromArray(['access_token' => 'a', $key => $value]);
})->throws(InvalidArgumentException::class)->with([
    ['refresh_token', 123],
    ['scope', ['tweet.read']],
    ['token_type', false],
]);
