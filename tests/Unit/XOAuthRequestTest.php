<?php

declare(strict_types=1);

use Http\Client\Exception\NetworkException;
use Http\Mock\Client as MockClient;
use Inovector\XOAuth\Auth\Authenticator;
use Inovector\XOAuth\Auth\BearerToken;
use Inovector\XOAuth\Body;
use Inovector\XOAuth\ClientOptions;
use Inovector\XOAuth\Exception\ConfigurationException;
use Inovector\XOAuth\Exception\InvalidArgumentException;
use Inovector\XOAuth\Exception\NotFoundException;
use Inovector\XOAuth\Exception\TransportException;
use Inovector\XOAuth\OAuth2\AccessToken;
use Inovector\XOAuth\Tests\Support\ArrayLogger;
use Nyholm\Psr7\Request;
use Psr\Http\Message\RequestInterface;

beforeEach(function () {
    $this->http = new MockClient();
    $this->x = xoauth($this->http)->withToken('user-access-token');
});

it('sends a GET with the bearer token and query parameters', function () {
    $this->http->addResponse(jsonResponse(200, loadFixture('api/users-me.json')));

    $response = $this->x->get('users/me', ['user.fields' => ['created_at', 'verified']]);

    $request = lastRequest($this->http);
    expect($request->getMethod())->toBe('GET')
        ->and((string) $request->getUri())->toBe('https://api.x.com/2/users/me?user.fields=created_at%2Cverified')
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer user-access-token')
        ->and($request->getHeaderLine('Accept'))->toBe('application/json')
        ->and($request->hasHeader('Content-Type'))->toBeFalse()
        ->and((string) $request->getBody())->toBe('')
        ->and($response->json('data.username'))->toBe('XDevelopers')
        ->and($response->request())->toBe($request);
});

it('POSTs an array as JSON', function () {
    $this->http->addResponse(jsonResponse(201, loadFixture('api/post-created.json')));

    $response = $this->x->post('tweets', ['text' => 'Hello world!', 'media' => ['media_ids' => ['1455952740635586573']]]);

    $request = lastRequest($this->http);
    expect($request->getMethod())->toBe('POST')
        ->and((string) $request->getUri())->toBe('https://api.x.com/2/tweets')
        ->and($request->getHeaderLine('Content-Type'))->toBe('application/json')
        ->and((string) $request->getBody())->toBe('{"text":"Hello world!","media":{"media_ids":["1455952740635586573"]}}')
        ->and($response->status())->toBe(201)
        ->and($response->data())->toMatchArray(['id' => '1445880548472328192']);
});

it('POSTs a form body', function () {
    $this->http->addResponse(jsonResponse(200, '{}'));

    $this->x->post('some/endpoint', Body::form(['a' => 'b c']), ['q' => '1']);

    $request = lastRequest($this->http);
    expect((string) $request->getUri())->toBe('https://api.x.com/2/some/endpoint?q=1')
        ->and($request->getHeaderLine('Content-Type'))->toBe('application/x-www-form-urlencoded')
        ->and((string) $request->getBody())->toBe('a=b+c');
});

it('POSTs without a body', function () {
    $this->http->addResponse(jsonResponse(200, '{"data":{"liked":true}}'));

    $this->x->post('users/1/likes/2');

    expect(lastRequest($this->http)->hasHeader('Content-Type'))->toBeFalse()
        ->and((string) lastRequest($this->http)->getBody())->toBe('');
});

it('PUTs JSON', function () {
    $this->http->addResponse(jsonResponse(200, '{"data":{"hidden":true}}'));

    $this->x->put('tweets/1/hidden', ['hidden' => true]);

    expect(lastRequest($this->http)->getMethod())->toBe('PUT')
        ->and((string) lastRequest($this->http)->getBody())->toBe('{"hidden":true}');
});

it('DELETEs with query parameters, and with a JSON body when asked', function () {
    $this->http->addResponse(jsonResponse(200, '{"data":{"deleted":true}}'));
    $this->http->addResponse(jsonResponse(200, '{"data":{"deleted":true}}'));

    $this->x->delete('tweets/1', ['a' => 'b']);
    $first = lastRequest($this->http);

    $this->x->delete('media/subtitles', body: ['id' => '1', 'media_category' => 'TweetVideo', 'language_code' => 'en']);
    $second = lastRequest($this->http);

    expect($first->getMethod())->toBe('DELETE')
        ->and((string) $first->getUri())->toBe('https://api.x.com/2/tweets/1?a=b')
        ->and((string) $first->getBody())->toBe('')
        ->and((string) $second->getUri())->toBe('https://api.x.com/2/media/subtitles')
        ->and($second->getHeaderLine('Content-Type'))->toBe('application/json')
        ->and((string) $second->getBody())->toBe('{"id":"1","media_category":"TweetVideo","language_code":"en"}');
});

it('sends any method with extra headers through request()', function () {
    $this->http->addResponse(jsonResponse(200, '{}'));

    $this->x->request('patch', '/2/whatever', ['a' => 1], ['k' => 'v'], ['X-Custom' => 'yes', 'Authorization' => 'Bearer spoofed']);

    $request = lastRequest($this->http);
    expect($request->getMethod())->toBe('PATCH')
        ->and($request->getHeaderLine('X-Custom'))->toBe('yes')
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer user-access-token');
});

it('rejects a body on GET and an invalid method', function (string $method, ?array $body) {
    $this->x->request($method, 'users/me', [], $body);
})->with([
    ['GET', ['a' => 1]],
    ['HEAD', []],
    ['GE T', null],
    ['', null],
])->throws(InvalidArgumentException::class);

it('accepts an AccessToken', function () {
    $this->http->addResponse(jsonResponse(200, '{}'));

    xoauth($this->http)->withToken(new AccessToken('from-object'))->get('users/me');

    expect(lastRequest($this->http)->getHeaderLine('Authorization'))->toBe('Bearer from-object');
});

it('accepts a custom authenticator', function () {
    $this->http->addResponse(jsonResponse(200, '{}'));
    $authenticator = new class implements Authenticator {
        public function authenticate(RequestInterface $request): RequestInterface
        {
            return $request->withHeader('Authorization', 'Custom abc');
        }
    };

    xoauth($this->http)->withAuthenticator($authenticator)->get('users/me');

    expect(lastRequest($this->http)->getHeaderLine('Authorization'))->toBe('Custom abc');
});

it('refuses to call the API without credentials', function () {
    xoauth($this->http)->get('users/me');
})->throws(ConfigurationException::class, 'withToken()');

it('rejects malformed bearer tokens', function (string $token) {
    new BearerToken($token);
})->with(['', 'has space', "line\nbreak", "tab\t"])->throws(InvalidArgumentException::class);

it('derives clients without changing the original', function () {
    $base = xoauth($this->http);
    $alice = $base->withToken('alice');
    $bob = $base->withToken('bob');
    $this->http->addResponse(jsonResponse(200, '{}'));
    $this->http->addResponse(jsonResponse(200, '{}'));

    $alice->get('users/me');
    $aliceAuth = lastRequest($this->http)->getHeaderLine('Authorization');
    $bob->get('users/me');

    expect($alice)->not->toBe($base)
        ->and($aliceAuth)->toBe('Bearer alice')
        ->and(lastRequest($this->http)->getHeaderLine('Authorization'))->toBe('Bearer bob')
        ->and($alice->oauth2())->toBe($base->oauth2())
        ->and($alice->options())->toBe($base->options())
        ->and(fn() => $base->get('users/me'))->toThrow(ConfigurationException::class);
});

it('returns non-2xx responses when throwOnError is false', function () {
    $this->http->addResponse(jsonResponse(404, loadFixture('api/error-404.json')));
    $x = xoauth($this->http, options: new ClientOptions(throwOnError: false))->withToken('t');

    $response = $x->get('tweets/1');

    expect($response->status())->toBe(404)
        ->and($response->isSuccessful())->toBeFalse()
        ->and($response->problem()?->name())->toBe('resource-not-found')
        ->and($response->problem()?->detail)->toBe('Could not find tweet with id: [1].');
});

it('throws a typed exception by default', function () {
    $this->http->addResponse(jsonResponse(404, loadFixture('api/error-404.json')));

    $this->x->get('tweets/1');
})->throws(NotFoundException::class, 'X API error (HTTP 404 resource-not-found) on GET /2/tweets/1: Could not find tweet with id: [1].');

it('does not throw for partial errors in a 200 response', function () {
    $this->http->addResponse(jsonResponse(200, loadFixture('api/partial-errors.json')));

    $response = $this->x->get('tweets', ['ids' => ['123', '456']]);

    expect($response->data())->toHaveCount(1)
        ->and($response->errors()[0]['resource_id'])->toBe('456')
        ->and($response->problem())->toBeNull();
});

it('still throws transport errors when throwOnError is false', function () {
    $this->http->addException(new NetworkException('timeout', new Request('GET', 'https://api.x.com/2/users/me')));

    xoauth($this->http, options: new ClientOptions(throwOnError: false))->withToken('t')->get('users/me');
})->throws(TransportException::class);

it('logs the request without the query string or token', function () {
    $logger = new ArrayLogger();
    $this->http->addResponse(jsonResponse(200, '{}', ['x-request-id' => 'f00dfeedf00dfeed']));

    xoauth($this->http, options: new ClientOptions(logger: $logger))
        ->withToken('secret-token')
        ->get('users/by', ['usernames' => 'private-handle']);

    expect($logger->records[0]['context'])->toMatchArray([
        'method' => 'GET',
        'url' => 'https://api.x.com/2/users/by',
        'request_id' => 'f00dfeedf00dfeed',
    ])
        ->and($logger->dump())->not->toContain('secret-token')
        ->and($logger->dump())->not->toContain('private-handle');
});

it('keeps the token out of debug output', function () {
    expect(print_r($this->x, true))->not->toContain('user-access-token');
});

it('keeps query strings and user info out of transport errors and logs', function () {
    $logger = new ArrayLogger();
    $this->http->addException(new NetworkException(
        'cURL error 28: timed out for https://api.x.com/2/users/by?usernames=private-handle',
        new Request('GET', 'https://api.x.com/2/users/by?usernames=private-handle'),
    ));

    try {
        xoauth($this->http, options: new ClientOptions(baseUri: 'https://user:proxy-pass@api.x.com', logger: $logger))
            ->withToken('t')
            ->get('users/by', ['usernames' => 'private-handle']);
        $this->fail('expected TransportException');
    } catch (TransportException $e) {
        expect($e->getMessage())->toContain('timed out')
            ->and($e->getMessage())->not->toContain('private-handle')
            ->and($e->getMessage())->not->toContain('proxy-pass')
            ->and($logger->dump())->not->toContain('private-handle')
            ->and($logger->dump())->not->toContain('proxy-pass');
    }
});

it('reports invalid headers as the package InvalidArgumentException', function (array $headers) {
    $this->x->request('GET', 'users/me', headers: $headers);
})->throws(InvalidArgumentException::class, 'Invalid request header')->with([
    'name with a space' => [['Bad Name' => 'v']],
    'value with CRLF' => [['X-Test' => "a\r\nInjected: 1"]],
]);

it('reports an invalid raw Content-Type as the package InvalidArgumentException', function () {
    $this->x->post('tweets', Body::raw("text/plain\r\nX-Injected: 1", 'x'));
})->throws(InvalidArgumentException::class);
