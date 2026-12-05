<?php

declare(strict_types=1);

use Inovector\XOAuth\Http\RateLimit;
use Nyholm\Psr7\Response;

it('parses the 15-minute window headers', function () {
    $limit = RateLimit::fromResponse(new Response(200, [
        'x-rate-limit-limit' => '900',
        'x-rate-limit-remaining' => '899',
        'x-rate-limit-reset' => '1796392800',
    ]));

    expect($limit->limit)->toBe(900)
        ->and($limit->remaining)->toBe(899)
        ->and($limit->resetAt?->format(DATE_ATOM))->toBe('2026-12-04T14:00:00+00:00')
        ->and($limit->retryAfter)->toBeNull()
        ->and($limit->app24h)->toBeNull()
        ->and($limit->user24h)->toBeNull()
        ->and($limit->isEmpty())->toBeFalse();
});

it('parses the 24-hour windows and retry-after', function () {
    $limit = RateLimit::fromResponse(new Response(429, [
        'retry-after' => '120',
        'x-app-limit-24hour-limit' => '50000',
        'x-app-limit-24hour-remaining' => '0',
        'x-app-limit-24hour-reset' => '1796392800',
        'x-user-limit-24hour-remaining' => '12',
    ]));

    expect($limit->retryAfter)->toBe(120)
        ->and($limit->app24h?->limit)->toBe(50000)
        ->and($limit->app24h?->remaining)->toBe(0)
        ->and($limit->app24h?->isExhausted())->toBeTrue()
        ->and($limit->app24h?->resetAt?->getTimestamp())->toBe(1796392800)
        ->and($limit->user24h?->limit)->toBeNull()
        ->and($limit->user24h?->remaining)->toBe(12)
        ->and($limit->user24h?->isExhausted())->toBeFalse();
});

it('is empty when X sends no rate-limit headers', function () {
    $limit = RateLimit::fromResponse(new Response(200));

    expect($limit->isEmpty())->toBeTrue()
        ->and($limit->remaining)->toBeNull();
});

it('ignores malformed values', function () {
    $limit = RateLimit::fromResponse(new Response(200, [
        'x-rate-limit-limit' => 'lots',
        'x-rate-limit-remaining' => '-1',
        'x-rate-limit-reset' => '',
        'retry-after' => 'Wed, 21 Oct 2026 07:28:00 GMT',
    ]));

    expect($limit->isEmpty())->toBeTrue();
});

it('ignores values too large to be real', function () {
    $limit = RateLimit::fromResponse(new Nyholm\Psr7\Response(429, [
        'x-rate-limit-limit' => '99999999999999999999',
        'x-rate-limit-reset' => '99999999999999999999',
        'retry-after' => '1234567890123456',
    ]));

    expect($limit->limit)->toBeNull()
        ->and($limit->resetAt)->toBeNull()
        ->and($limit->retryAfter)->toBeNull();
});
