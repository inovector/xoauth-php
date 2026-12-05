<?php

declare(strict_types=1);

use Http\Client\Exception\NetworkException;
use Http\Mock\Client as MockClient;
use Inovector\XOAuth\ClientOptions;
use Inovector\XOAuth\Exception\ConfigurationException;
use Inovector\XOAuth\Exception\InvalidArgumentException;
use Inovector\XOAuth\Exception\InvalidGrantException;
use Inovector\XOAuth\Exception\OAuthException;
use Inovector\XOAuth\Exception\TransportException;
use Inovector\XOAuth\Exception\UnexpectedResponseException;
use Inovector\XOAuth\OAuth2\AccessToken;
use Inovector\XOAuth\OAuth2\Scope;
use Inovector\XOAuth\Tests\Support\ArrayLogger;
use Inovector\XOAuth\Tests\Support\FrozenClock;
use Nyholm\Psr7\Request;

beforeEach(function () {
    $this->http = new MockClient();
});

function expectConfidentialTokenRequest(Psr\Http\Message\RequestInterface $request, string $path = '/2/oauth2/token'): void
{
    expect($request->getMethod())->toBe('POST')
        ->and((string) $request->getUri())->toBe('https://api.x.com' . $path)
        ->and($request->getHeaderLine('Content-Type'))->toBe('application/x-www-form-urlencoded')
        ->and($request->getHeaderLine('Authorization'))->toBe('Basic ' . base64_encode('client-id:client-secret'))
        ->and($request->getHeaderLine('Accept'))->toBe('application/json')
        ->and($request->getHeaderLine('User-Agent'))->toStartWith('inovector-xoauth/')
        ->and(formParams($request))->not->toHaveKey('client_id');
}

describe('exchangeCode', function () {
    it('exchanges the code as a confidential client', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('oauth2/token.json')));

        $token = xoauth($this->http)->oauth2()->exchangeCode('the-code', str_repeat('v', 43), 'https://app.test/cb');

        $request = lastRequest($this->http);
        expectConfidentialTokenRequest($request);
        expect(formParams($request))->toBe([
            'grant_type' => 'authorization_code',
            'code' => 'the-code',
            'redirect_uri' => 'https://app.test/cb',
            'code_verifier' => str_repeat('v', 43),
        ])
            ->and($token->accessToken)->toStartWith('bWRWa3gzdnk3')
            ->and($token->expiresAt?->format(DATE_ATOM))->toBe('2026-12-04T14:00:00+00:00');
    });

    it('sends client_id in the body and no Authorization header as a public client', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('oauth2/token.json')));

        xoauth($this->http, clientSecret: null)->oauth2()->exchangeCode('the-code', str_repeat('v', 43), 'https://app.test/cb');

        $request = lastRequest($this->http);
        expect($request->hasHeader('Authorization'))->toBeFalse()
            ->and(formParams($request)['client_id'])->toBe('client-id');
    });

    it('URL-encodes Basic credentials as RFC 6749 requires', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('oauth2/token.json')));

        xoauth($this->http, clientId: 'id:with space', clientSecret: 's/é')->oauth2()->exchangeCode('c', str_repeat('v', 43), 'r');

        expect(lastRequest($this->http)->getHeaderLine('Authorization'))
            ->toBe('Basic ' . base64_encode('id%3Awith%20space:s%2F%C3%A9'));
    });

    it('maps invalid_grant to InvalidGrantException', function () {
        $this->http->addResponse(jsonResponse(400, loadFixture('oauth2/error-invalid-grant.json')));

        try {
            xoauth($this->http)->oauth2()->exchangeCode('used-code', str_repeat('v', 43), 'r');
            $this->fail('Expected an exception.');
        } catch (InvalidGrantException $e) {
            expect($e->error())->toBe('invalid_grant')
                ->and($e->errorDescription())->toBeNull()
                ->and($e->status())->toBe(400)
                ->and($e->isTemporary())->toBeFalse()
                ->and($e->getMessage())->toBe('X OAuth error (HTTP 400) invalid_grant');
        }
    });

    it('does not treat invalid_request on a code exchange as an invalid grant', function () {
        $this->http->addResponse(jsonResponse(400, loadFixture('oauth2/error-invalid-request-token.json')));

        try {
            xoauth($this->http)->oauth2()->exchangeCode('code', str_repeat('v', 43), 'r');
            $this->fail('Expected an exception.');
        } catch (OAuthException $e) {
            expect($e)->not->toBeInstanceOf(InvalidGrantException::class)
                ->and($e->error())->toBe('invalid_request')
                ->and($e->errorDescription())->toBe('Value passed for the token was invalid.');
        }
    });

    it('rejects an empty code', function () {
        xoauth($this->http)->oauth2()->exchangeCode('', str_repeat('v', 43), 'r');
    })->throws(InvalidArgumentException::class);
});

describe('refresh', function () {
    it('returns the full rotated token set', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('oauth2/token-refreshed.json')));
        $old = new AccessToken('old-access', 'old-refresh', new DateTimeImmutable('2026-12-04T11:00:00Z'));

        $new = xoauth($this->http)->oauth2()->refresh($old);

        expectConfidentialTokenRequest(lastRequest($this->http));
        expect(formParams(lastRequest($this->http)))->toBe(['grant_type' => 'refresh_token', 'refresh_token' => 'old-refresh'])
            ->and($new->accessToken)->toStartWith('TmV3QWNjZXNz')
            ->and($new->refreshToken)->toStartWith('Um90YXRlZFJl')
            ->and($new->refreshToken)->not->toBe($old->refreshToken)
            ->and($new->expiresAt?->format(DATE_ATOM))->toBe('2026-12-04T14:00:00+00:00')
            ->and($new->scopes)->toContain('offline.access');
    });

    it('accepts a bare refresh token string', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('oauth2/token-refreshed.json')));

        xoauth($this->http)->oauth2()->refresh('plain-refresh');

        expect(formParams(lastRequest($this->http))['refresh_token'])->toBe('plain-refresh');
    });

    it('maps a reused refresh token to InvalidGrantException', function (string $fixture, string $error) {
        $this->http->addResponse(jsonResponse(400, loadFixture('oauth2/' . $fixture)));

        try {
            xoauth($this->http)->oauth2()->refresh('used-refresh');
            $this->fail('Expected an exception.');
        } catch (InvalidGrantException $e) {
            expect($e->error())->toBe($error)
                ->and($e->response()->status())->toBe(400);
        }
    })->with([
        'invalid_request (what X sends today)' => ['error-invalid-request-token.json', 'invalid_request'],
        'invalid_grant (RFC 6749)' => ['error-invalid-grant.json', 'invalid_grant'],
    ]);

    it('keeps server errors distinct from invalid grants', function () {
        $this->http->addResponse(jsonResponse(503, '{"error":"temporarily_unavailable"}'));

        try {
            xoauth($this->http)->oauth2()->refresh('r');
            $this->fail('Expected an exception.');
        } catch (OAuthException $e) {
            expect($e)->not->toBeInstanceOf(InvalidGrantException::class)
                ->and($e->isTemporary())->toBeTrue()
                ->and($e->error())->toBe('temporarily_unavailable');
        }
    });

    it('describes a non-JSON error body', function (int $status, string $error) {
        $this->http->addResponse(new Nyholm\Psr7\Response($status, [], '<html>Bad gateway</html>'));

        try {
            xoauth($this->http)->oauth2()->refresh('r');
            $this->fail('Expected an exception.');
        } catch (OAuthException $e) {
            expect($e->error())->toBe($error)->and($e->response()->body())->toContain('Bad gateway');
        }
    })->with([[502, 'server_error'], [400, 'unknown_error']]);

    it('requires a refresh token', function () {
        xoauth($this->http)->oauth2()->refresh(new AccessToken('access-only'));
    })->throws(InvalidArgumentException::class, 'offline.access');

    it('rejects an empty refresh token', function () {
        xoauth($this->http)->oauth2()->refresh('');
    })->throws(InvalidArgumentException::class);

    it('wraps transport failures without leaking tokens', function () {
        $this->http->addException(new NetworkException('Connection refused', new Request('POST', 'https://api.x.com/2/oauth2/token')));

        try {
            xoauth($this->http)->oauth2()->refresh('secret-refresh-token');
            $this->fail('Expected an exception.');
        } catch (TransportException $e) {
            expect($e->getMessage())->toBe('POST https://api.x.com/2/oauth2/token failed: Connection refused')
                ->and($e->getMessage())->not->toContain('secret-refresh-token')
                ->and($e->request()->getMethod())->toBe('POST')
                ->and($e->getPrevious())->toBeInstanceOf(NetworkException::class);
        }
    });

    it('rejects a success response that is not a token', function (string $body) {
        $this->http->addResponse(jsonResponse(200, $body));

        xoauth($this->http)->oauth2()->refresh('r');
    })->with(['{}', '"string"', 'not json', ''])->throws(UnexpectedResponseException::class);
});

describe('revoke', function () {
    it('revokes a token as a confidential client', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('oauth2/revoke.json')));

        xoauth($this->http)->oauth2()->revoke('token-to-revoke');

        expectConfidentialTokenRequest(lastRequest($this->http), '/2/oauth2/revoke');
        expect(formParams(lastRequest($this->http)))->toBe(['token' => 'token-to-revoke']);
    });

    it('revokes a token as a public client', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('oauth2/revoke.json')));

        xoauth($this->http, clientSecret: null)->oauth2()->revoke('t');

        expect(formParams(lastRequest($this->http)))->toBe(['token' => 't', 'client_id' => 'client-id']);
    });

    it('throws when X rejects the revocation', function () {
        $this->http->addResponse(jsonResponse(400, '{"error":"invalid_request"}'));

        xoauth($this->http)->oauth2()->revoke('t');
    })->throws(OAuthException::class, 'invalid_request');

    it('rejects an empty token', function () {
        xoauth($this->http)->oauth2()->revoke('');
    })->throws(InvalidArgumentException::class);
});

describe('exchangeOAuth1Token', function () {
    it('exchanges an OAuth 1.0a token for an OAuth 2.0 token set', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('oauth2/token-exchange.json')));

        $token = xoauth($this->http)->oauth2()->exchangeOAuth1Token('1.0a-token', '1.0a-secret');

        expectConfidentialTokenRequest(lastRequest($this->http));
        expect(formParams(lastRequest($this->http)))->toBe([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:token-exchange',
            'subject_token' => '1.0a-token',
            'subject_token_type' => 'urn:x:params:oauth:token-type:oauth1_token',
            'oauth_token_secret' => '1.0a-secret',
        ])
            ->and($token->hasRefreshToken())->toBeTrue()
            ->and($token->hasScope(Scope::TimelineRead))->toBeTrue()
            ->and($token->hasScope(Scope::OfflineAccess))->toBeTrue();
    });

    it('narrows scopes when asked', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('oauth2/token-exchange.json')));

        xoauth($this->http, clientSecret: null)->oauth2()->exchangeOAuth1Token('t', 's', [Scope::TweetRead, 'users.read']);

        expect(formParams(lastRequest($this->http)))
            ->toMatchArray(['scope' => 'tweet.read users.read', 'client_id' => 'client-id']);
    });

    it('maps the documented errors', function (int $status, string $fixture, string $class, bool $temporary) {
        $this->http->addResponse(jsonResponse($status, loadFixture('oauth2/' . $fixture)));

        try {
            xoauth($this->http)->oauth2()->exchangeOAuth1Token('t', 's');
            $this->fail('Expected an exception.');
        } catch (OAuthException $e) {
            expect($e)->toBeInstanceOf($class)
                ->and($e->isTemporary())->toBe($temporary);
        }
    })->with([
        'revoked or foreign token' => [400, 'error-invalid-grant.json', InvalidGrantException::class, false],
        'scope beyond the grant' => [400, 'error-invalid-scope.json', OAuthException::class, false],
        'rate limited' => [429, 'error-rate-limited.json', OAuthException::class, true],
    ]);

    it('does not map invalid_request to an invalid grant', function () {
        $this->http->addResponse(jsonResponse(400, '{"error":"invalid_request"}'));

        try {
            xoauth($this->http)->oauth2()->exchangeOAuth1Token('t', 's');
            $this->fail('Expected an exception.');
        } catch (OAuthException $e) {
            expect($e)->not->toBeInstanceOf(InvalidGrantException::class);
        }
    });

    it('rejects empty credentials and an empty scope list', function (string $token, string $secret, ?array $scopes) {
        xoauth($this->http)->oauth2()->exchangeOAuth1Token($token, $secret, $scopes);
    })->with([
        ['', 's', null],
        ['t', '', null],
        ['t', 's', []],
    ])->throws(InvalidArgumentException::class);
});

describe('app-only tokens', function () {
    it('requests a bearer token with the consumer key and secret', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('oauth2/app-only-token.json')));

        $bearer = xoauth($this->http, clientId: null, clientSecret: null)->oauth2()->requestAppOnlyToken('consumer key', 'consumer/secret');

        $request = lastRequest($this->http);
        expect((string) $request->getUri())->toBe('https://api.x.com/oauth2/token')
            ->and($request->getHeaderLine('Authorization'))->toBe('Basic ' . base64_encode('consumer%20key:consumer%2Fsecret'))
            ->and(formParams($request))->toBe(['grant_type' => 'client_credentials'])
            ->and($bearer)->toStartWith('AAAAAAAA');
    });

    it('maps the legacy error format', function () {
        $this->http->addResponse(jsonResponse(403, loadFixture('oauth2/app-only-error.json')));

        try {
            xoauth($this->http)->oauth2()->requestAppOnlyToken('k', 's');
            $this->fail('Expected an exception.');
        } catch (OAuthException $e) {
            expect($e->error())->toBe('authenticity_token_error')
                ->and($e->errorDescription())->toBe('Unable to verify your credentials')
                ->and($e->status())->toBe(403);
        }
    });

    it('falls back to the numeric code when there is no label', function () {
        $this->http->addResponse(jsonResponse(401, '{"errors":[{"message":"Invalid or expired token","code":89}]}'));

        try {
            xoauth($this->http)->oauth2()->requestAppOnlyToken('k', 's');
            $this->fail('Expected an exception.');
        } catch (OAuthException $e) {
            expect($e->error())->toBe('89');
        }
    });

    it('rejects a success response without a token', function () {
        $this->http->addResponse(jsonResponse(200, '{"token_type":"bearer"}'));

        xoauth($this->http)->oauth2()->requestAppOnlyToken('k', 's');
    })->throws(UnexpectedResponseException::class);

    it('invalidates a bearer token', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('oauth2/app-only-invalidate.json')));

        xoauth($this->http)->oauth2()->invalidateAppOnlyToken('k', 's', 'AAAA%2FBBBB');

        $request = lastRequest($this->http);
        expect((string) $request->getUri())->toBe('https://api.x.com/oauth2/invalidate_token')
            ->and(formParams($request))->toBe(['access_token' => 'AAAA%2FBBBB'])
            ->and($request->getHeaderLine('Authorization'))->toBe('Basic ' . base64_encode('k:s'));
    });

    it('throws when invalidation fails', function () {
        $this->http->addResponse(jsonResponse(401, '{"errors":[{"message":"Invalid or expired token","code":89}]}'));

        xoauth($this->http)->oauth2()->invalidateAppOnlyToken('k', 's', 't');
    })->throws(OAuthException::class);
});

describe('configuration', function () {
    it('needs the client id for token requests', function () {
        xoauth($this->http, clientId: null, clientSecret: null)->oauth2()->refresh('r');
    })->throws(ConfigurationException::class);

    it('rejects empty credentials', function (?string $id, ?string $secret) {
        xoauth($this->http, clientId: $id, clientSecret: $secret);
    })->with([['', null], ['id', '']])->throws(InvalidArgumentException::class);

    it('uses a custom base URI', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('oauth2/token.json')));
        $options = new ClientOptions(baseUri: 'https://proxy.test/x/', clock: FrozenClock::at(TEST_NOW));

        xoauth($this->http, options: $options)->oauth2()->refresh('r');

        expect((string) lastRequest($this->http)->getUri())->toBe('https://proxy.test/x/2/oauth2/token');
    });

    it('never logs tokens, secrets or bodies', function () {
        $logger = new ArrayLogger();
        $this->http->addResponse(jsonResponse(200, loadFixture('oauth2/token-refreshed.json'), ['x-request-id' => 'abc123']));
        $options = new ClientOptions(logger: $logger, clock: FrozenClock::at(TEST_NOW));

        xoauth($this->http, clientSecret: 'super-secret', options: $options)->oauth2()->refresh('refresh-secret');

        expect($logger->records)->toHaveCount(1)
            ->and($logger->records[0]['context'])->toMatchArray([
                'method' => 'POST',
                'url' => 'https://api.x.com/2/oauth2/token',
                'status' => 200,
                'request_id' => 'abc123',
            ])
            ->and($logger->dump())->not->toContain('refresh-secret')
            ->and($logger->dump())->not->toContain('super-secret')
            ->and($logger->dump())->not->toContain('TmV3QWNjZXNz');
    });

    it('logs transport failures as warnings', function () {
        $logger = new ArrayLogger();
        $this->http->addException(new NetworkException('timeout', new Request('POST', 'https://api.x.com/2/oauth2/token')));

        try {
            xoauth($this->http, options: new ClientOptions(logger: $logger))->oauth2()->refresh('r');
        } catch (TransportException) {
        }

        expect($logger->records[0]['level'])->toBe('warning')
            ->and($logger->records[0]['context']['error'])->toBe('timeout');
    });

    it('keeps the client secret out of debug output', function () {
        $x = xoauth($this->http, clientSecret: 'super-secret-value');

        expect(print_r($x, true))->not->toContain('super-secret-value')
            ->and(print_r($x->oauth2(), true))->toContain('confidential');
    });
});

/**
 * The arguments of the package's own stack frames, as an error tracker would collect them.
 */
function packageTraceArgs(Throwable $e): string
{
    $frames = array_filter($e->getTrace(), static fn(array $frame): bool => str_starts_with($frame['class'] ?? '', 'Inovector\\XOAuth\\'));

    return print_r(array_map(static fn(array $frame): array => $frame['args'] ?? [], $frames), true);
}

it('rejects scopes that are not strings or Scope cases', function () {
    xoauth($this->http)->oauth2()->authorizationRequest('https://example.com/cb', [Scope::TweetRead, null]);
})->throws(InvalidArgumentException::class, 'A scope must be a Scope or a string, got null.');

it('splits a space-separated scope string', function () {
    $auth = xoauth($this->http)->oauth2()->authorizationRequest('https://example.com/cb', ['tweet.read  users.read', Scope::UsersRead]);

    expect($auth->scopes)->toBe(['tweet.read', 'users.read']);
});

it('keeps client credentials and tokens out of OAuth exceptions', function () {
    $this->http->addResponse(jsonResponse(400, '{"error":"invalid_request","error_description":"Value passed for the token was invalid."}'));

    try {
        xoauth($this->http)->oauth2()->refresh('refresh-secret-value');
        $this->fail('expected InvalidGrantException');
    } catch (InvalidGrantException $e) {
        $request = $e->response()->request();
        expect($request->hasHeader('Authorization'))->toBeFalse()
            ->and((string) $request->getBody())->toBe('')
            ->and((string) $request->getUri())->toBe('https://api.x.com/2/oauth2/token')
            ->and(packageTraceArgs($e))->not->toContain('refresh-secret-value')
            ->and(packageTraceArgs($e))->not->toContain('client-secret')
            ->and(print_r($e->response(), true))->not->toContain(base64_encode('client-id:client-secret'));
    }

    // what was sent still carried them
    expect(lastRequest($this->http)->getHeaderLine('Authorization'))->toStartWith('Basic ')
        ->and(formParams(lastRequest($this->http))['refresh_token'])->toBe('refresh-secret-value');
});

it('keeps the OAuth 1.0a secret out of exception traces', function () {
    $previous = ini_set('zend.exception_ignore_args', '0');
    $this->http->addResponse(jsonResponse(400, '{"error":"invalid_grant"}'));

    try {
        xoauth($this->http)->oauth2()->exchangeOAuth1Token('oauth1-token', 'oauth1-secret-value');
        $this->fail('expected InvalidGrantException');
    } catch (InvalidGrantException $e) {
        expect(packageTraceArgs($e))->not->toContain('oauth1-secret-value')
            ->and(packageTraceArgs($e))->toContain('SensitiveParameterValue');
    } finally {
        ini_set('zend.exception_ignore_args', (string) $previous);
    }
});

it('keeps credentials out of transport exceptions from OAuth endpoints', function () {
    $this->http->addException(new NetworkException('timeout', new Request('POST', 'https://api.x.com/2/oauth2/token')));

    try {
        xoauth($this->http)->oauth2()->exchangeCode('code', str_repeat('v', 43), 'https://example.com/cb');
        $this->fail('expected TransportException');
    } catch (TransportException $e) {
        expect($e->request()->hasHeader('Authorization'))->toBeFalse()
            ->and((string) $e->request()->getBody())->toBe('');
    }
});
