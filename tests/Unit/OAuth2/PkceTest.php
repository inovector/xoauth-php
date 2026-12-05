<?php

declare(strict_types=1);

use Inovector\XOAuth\Exception\InvalidArgumentException;
use Inovector\XOAuth\OAuth2\Pkce;

it('computes the S256 challenge from RFC 7636 appendix B', function () {
    expect(Pkce::challenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'))
        ->toBe('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM');
});

it('generates verifiers of the requested length from the unreserved charset', function (int $length) {
    $verifier = Pkce::generateVerifier($length);

    expect($verifier)->toHaveLength($length)
        ->and($verifier)->toMatch('/^[A-Za-z0-9\-._~]+$/')
        ->and(Pkce::isValidVerifier($verifier))->toBeTrue();
})->with([43, 44, 64, 127, 128]);

it('defaults to a 64 character verifier', function () {
    expect(Pkce::generateVerifier())->toHaveLength(64);
});

it('never repeats a verifier or a state', function () {
    $verifiers = array_map(fn() => Pkce::generateVerifier(), range(1, 200));
    $states = array_map(fn() => Pkce::generateState(), range(1, 200));

    expect(array_unique($verifiers))->toHaveCount(200)
        ->and(array_unique($states))->toHaveCount(200);
});

it('generates a url-safe 256-bit state', function () {
    expect(Pkce::generateState())->toMatch('/^[A-Za-z0-9\-_]{43}$/');
});

it('rejects verifier lengths outside RFC 7636', function (int $length) {
    Pkce::generateVerifier($length);
})->with([0, 42, 129])->throws(InvalidArgumentException::class);

it('rejects invalid verifiers when computing a challenge', function (string $verifier) {
    Pkce::challenge($verifier);
})->with([
    'too short' => str_repeat('a', 42),
    'too long' => str_repeat('a', 129),
    'reserved char' => str_repeat('a', 42) . '+',
    'space' => str_repeat('a', 42) . ' ',
    'trailing newline' => str_repeat('a', 43) . "\n",
])->throws(InvalidArgumentException::class);
