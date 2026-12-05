<?php

declare(strict_types=1);

use Http\Mock\Client as MockClient;
use Inovector\XOAuth\Exception\ApiException;
use Inovector\XOAuth\Exception\AuthenticationException;
use Inovector\XOAuth\Exception\BadRequestException;
use Inovector\XOAuth\Exception\ConflictException;
use Inovector\XOAuth\Exception\ForbiddenException;
use Inovector\XOAuth\Exception\NotFoundException;
use Inovector\XOAuth\Exception\PaymentRequiredException;
use Inovector\XOAuth\Exception\RateLimitException;
use Inovector\XOAuth\Exception\ServerException;
use Inovector\XOAuth\Exception\UsageCapExceededException;
use Inovector\XOAuth\Exception\XOAuthException;

function apiError(int $status, string $body, array $headers = []): ApiException
{
    $http = new MockClient();
    $http->addResponse(jsonResponse($status, $body, $headers));

    try {
        xoauth($http)->withToken('t')->get('tweets/1');
    } catch (ApiException $e) {
        return $e;
    }

    throw new RuntimeException('Expected an ApiException.');
}

it('maps statuses and problem types to exception classes', function (int $status, string $body, string $class) {
    $e = apiError($status, $body);

    expect($e)->toBeInstanceOf($class)
        ->and($e)->toBeInstanceOf(XOAuthException::class)
        ->and($e->status())->toBe($status)
        ->and($e->getCode())->toBe($status)
        ->and($e->response()->status())->toBe($status);
})->with([
    'invalid request' => [400, loadFixture('api/error-400-invalid-request.json'), BadRequestException::class],
    'unauthorized' => [401, loadFixture('api/error-401.json'), AuthenticationException::class],
    'credits depleted' => [402, loadFixture('api/error-402-credits-depleted.json'), PaymentRequiredException::class],
    'missing scopes' => [403, loadFixture('api/error-403-missing-scopes.json'), ForbiddenException::class],
    'not found' => [404, loadFixture('api/error-404.json'), NotFoundException::class],
    'conflict' => [409, '{"title":"Conflict","type":"about:blank","detail":"Stream has no rules"}', ConflictException::class],
    'rate limit' => [429, loadFixture('api/error-429-rate-limit.json'), RateLimitException::class],
    'usage capped' => [429, loadFixture('api/error-429-usage-capped.json'), UsageCapExceededException::class],
    'server error' => [500, '{"title":"Internal Server Error","type":"about:blank"}', ServerException::class],
    'service unavailable html' => [503, '<html>down</html>', ServerException::class],
    'unmapped status' => [418, '{}', ApiException::class],
]);

it('builds a readable message without secrets', function () {
    expect(apiError(400, loadFixture('api/error-400-invalid-request.json'))->getMessage())
        ->toBe("X API error (HTTP 400 invalid-request) on GET /2/tweets/1: The 'query' parameter is required.")
        ->and(apiError(401, loadFixture('api/error-401.json'))->getMessage())
        ->toBe('X API error (HTTP 401 Unauthorized) on GET /2/tweets/1: Unauthorized')
        ->and(apiError(502, '<html>Bad gateway</html>')->getMessage())
        ->toBe('X API error (HTTP 502) on GET /2/tweets/1');
});

it('exposes the problem and request id', function () {
    $e = apiError(400, loadFixture('api/error-400-invalid-request.json'), ['x-request-id' => '0123456789abcdef']);

    expect($e->problemType())->toBe('invalid-request')
        ->and($e->problem()?->title)->toBe('Invalid Request')
        ->and($e->requestId())->toBe('0123456789abcdef');
});

it('has no problem for a non-JSON body', function () {
    $e = apiError(502, '<html>Bad gateway</html>');

    expect($e->problem())->toBeNull()
        ->and($e->problemType())->toBeNull()
        ->and($e->response()->body())->toContain('Bad gateway');
});

it('lists missing scopes', function () {
    $e = apiError(403, loadFixture('api/error-403-missing-scopes.json'));

    expect($e)->toBeInstanceOf(ForbiddenException::class)
        ->and($e->problemType())->toBe('missing-scopes')
        ->and($e->missingScopes())->toBe(['media.write'])
        ->and($e->supportedAuthTypes())->toBe([])
        ->and($e->providedAuthType())->toBeNull();
});

it('describes unsupported authentication', function () {
    $e = apiError(403, loadFixture('api/error-403-unsupported-auth.json'));

    expect($e->problemType())->toBe('unsupported-authentication')
        ->and($e->providedAuthType())->toBe('OAuth 2.0 Application-Only')
        ->and($e->supportedAuthTypes())->toBe(['OAuth 1.0a User Context', 'OAuth 2.0 User Context'])
        ->and($e->missingScopes())->toBe([]);
});

it('gives the billing URL when credits are depleted', function () {
    $e = apiError(402, loadFixture('api/error-402-credits-depleted.json'));

    expect($e->billingUrl())->toBe('https://console.x.com')
        ->and($e->problemType())->toBe('credits-depleted');
});

it('describes the rate limit that blocked the request', function () {
    $e = apiError(429, loadFixture('api/error-429-rate-limit.json'), ['retry-after' => '42', 'x-rate-limit-reset' => '1796174999']);

    expect($e->retryAfter())->toBe(42)
        ->and($e->resetAt()?->getTimestamp())->toBe(1796174100)
        ->and($e->window())->toBe('15m')
        ->and($e->scope())->toBe('app')
        ->and($e->problemType())->toBeNull()
        ->and($e->getMessage())->toStartWith('X API error (HTTP 429 Too Many Requests)');
});

it('falls back between headers and body for rate-limit timing', function () {
    $fromBody = apiError(429, '{"title":"Too Many Requests","retry_after":7}');
    $fromHeaders = apiError(429, '{"title":"Too Many Requests"}', ['retry-after' => '9', 'x-rate-limit-reset' => '1796174999']);
    $none = apiError(429, '');

    expect($fromBody->retryAfter())->toBe(7)
        ->and($fromBody->resetAt())->toBeNull()
        ->and($fromHeaders->retryAfter())->toBe(9)
        ->and($fromHeaders->resetAt()?->getTimestamp())->toBe(1796174999)
        ->and($none->retryAfter())->toBeNull()
        ->and($none->window())->toBeNull();
});

it('reports usage cap counts', function () {
    $e = apiError(429, loadFixture('api/error-429-usage-capped.json'));

    expect($e)->toBeInstanceOf(UsageCapExceededException::class)
        ->and($e)->toBeInstanceOf(RateLimitException::class)
        ->and($e->used())->toBe(3000000)
        ->and($e->cap())->toBe(3000000);
});

it('ignores extension fields of the wrong type', function () {
    $e = apiError(403, '{"type":"https://api.x.com/2/problems/missing-scopes","missing_scopes":"media.write","provided_auth_type":5}');

    expect($e->missingScopes())->toBe([])
        ->and($e->providedAuthType())->toBeNull();
});
