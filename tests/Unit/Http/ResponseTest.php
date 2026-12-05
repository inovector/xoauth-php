<?php

declare(strict_types=1);

use Inovector\XOAuth\Exception\UnexpectedResponseException;
use Inovector\XOAuth\Http\Response;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response as PsrResponse;

function makeResponse(int $status, string $body, array $headers = []): Response
{
    return new Response(new Request('GET', 'https://api.x.com/2/users/me'), new PsrResponse($status, $headers, $body));
}

it('exposes status, headers, body and the request', function () {
    $response = makeResponse(200, '{"data":{"id":"1"}}', ['Content-Type' => 'application/json', 'x-request-id' => 'a1b2c3d4e5f60718']);

    expect($response->status())->toBe(200)
        ->and($response->isSuccessful())->toBeTrue()
        ->and($response->header('content-type'))->toBe('application/json')
        ->and($response->header('missing'))->toBeNull()
        ->and($response->headers())->toHaveKey('Content-Type')
        ->and($response->body())->toBe('{"data":{"id":"1"}}')
        ->and($response->requestId())->toBe('a1b2c3d4e5f60718')
        ->and((string) $response->request()->getUri())->toBe('https://api.x.com/2/users/me')
        ->and($response->psrResponse()->getStatusCode())->toBe(200);
});

it('classifies success by 2xx status', function (int $status, bool $successful) {
    expect(makeResponse($status, '')->isSuccessful())->toBe($successful);
})->with([[199, false], [200, true], [201, true], [204, true], [299, true], [300, false], [400, false], [503, false]]);

it('decodes JSON as arrays and keeps integers beyond PHP_INT_MAX as strings', function () {
    $response = makeResponse(200, '{"data":{"id":"1460323737035677698","big":92233720368547758070,"text":"hi"}}');

    expect($response->json())->toBe(['data' => ['id' => '1460323737035677698', 'big' => '92233720368547758070', 'text' => 'hi']])
        ->and($response->data())->toBe(['id' => '1460323737035677698', 'big' => '92233720368547758070', 'text' => 'hi']);
});

it('reads values by dot path', function () {
    $response = makeResponse(200, '{"data":{"id":"1","list":[{"a":1}],"nil":null}}');

    expect($response->json('data.id'))->toBe('1')
        ->and($response->json('data.list.0.a'))->toBe(1)
        ->and($response->json('data.nil', 'default'))->toBeNull()
        ->and($response->json('data.missing', 'default'))->toBe('default')
        ->and($response->json('data.id.deeper'))->toBeNull();
});

it('decodes JSON as objects', function () {
    $object = makeResponse(200, '{"data":{"id":"1460323737035677698","big":92233720368547758070}}')->object();

    expect($object->data->id)->toBe('1460323737035677698')
        ->and($object->data->big)->toBe('92233720368547758070');
});

it('treats an empty body as empty JSON', function () {
    $response = makeResponse(204, '');

    expect($response->json())->toBe([])
        ->and($response->object())->toEqual(new stdClass())
        ->and($response->data())->toBeNull()
        ->and($response->errors())->toBe([]);
});

it('returns partial errors from a 200 response', function () {
    $response = makeResponse(200, json_encode([
        'data' => [['id' => '1']],
        'errors' => [['value' => '2', 'detail' => 'Could not find tweet with ids: [2].', 'title' => 'Not Found Error', 'type' => 'https://api.x.com/2/problems/resource-not-found'], 'junk'],
    ]));

    expect($response->errors())->toHaveCount(1)
        ->and($response->errors()[0]['type'])->toBe('https://api.x.com/2/problems/resource-not-found');
});

it('ignores a malformed errors key', function () {
    expect(makeResponse(200, '{"errors":"oops"}')->errors())->toBe([]);
});

it('throws on invalid JSON but tryJson does not', function (string $method) {
    $response = makeResponse(502, '<html>Bad gateway</html>');

    expect($response->tryJson())->toBeNull();
    $response->{$method}();
})->with(['json', 'object'])->throws(UnexpectedResponseException::class, 'not valid JSON');

it('rejects JSON scalars', function (string $method) {
    $response = makeResponse(200, '"just a string"');

    expect($response->tryJson())->toBeNull();
    $response->{$method}();
})->with(['json', 'object'])->throws(UnexpectedResponseException::class);

it('rejects a top-level list when objects are requested', function () {
    $response = makeResponse(200, '[1,2]');

    expect($response->json())->toBe([1, 2]);
    $response->object();
})->throws(UnexpectedResponseException::class, 'not an object');

it('keeps the response on the exception', function () {
    try {
        makeResponse(500, 'oops')->json();
    } catch (UnexpectedResponseException $e) {
        expect($e->response()->body())->toBe('oops')
            ->and($e->getPrevious())->toBeInstanceOf(JsonException::class);
    }
});

it('parses the rate limit once', function () {
    $response = makeResponse(200, '{}', ['x-rate-limit-remaining' => '5']);

    expect($response->rateLimit())->toBe($response->rateLimit())
        ->and($response->rateLimit()->remaining)->toBe(5);
});

it('reads a non-seekable body once and keeps it', function () {
    $stream = Nyholm\Psr7\Stream::create(fopen('php://memory', 'r+'));
    $stream->write('{"title":"Bad"}');
    $stream->rewind();
    $nonSeekable = new class ($stream) implements Psr\Http\Message\StreamInterface {
        public function __construct(private Psr\Http\Message\StreamInterface $inner) {}
        public function __toString(): string
        {
            return $this->inner->getContents();
        }
        public function close(): void
        {
            $this->inner->close();
        }
        public function detach()
        {
            return $this->inner->detach();
        }
        public function getSize(): ?int
        {
            return null;
        }
        public function tell(): int
        {
            return $this->inner->tell();
        }
        public function eof(): bool
        {
            return $this->inner->eof();
        }
        public function isSeekable(): bool
        {
            return false;
        }
        public function seek(int $offset, int $whence = SEEK_SET): void
        {
            throw new RuntimeException('not seekable');
        }
        public function rewind(): void
        {
            throw new RuntimeException('not seekable');
        }
        public function isWritable(): bool
        {
            return false;
        }
        public function write(string $string): int
        {
            throw new RuntimeException('read-only');
        }
        public function isReadable(): bool
        {
            return true;
        }
        public function read(int $length): string
        {
            return $this->inner->read($length);
        }
        public function getContents(): string
        {
            return $this->inner->getContents();
        }
        public function getMetadata(?string $key = null)
        {
            return $this->inner->getMetadata($key);
        }
    };
    $response = new Response(new Request('GET', 'https://api.x.com/2/x'), (new PsrResponse(400))->withBody($nonSeekable));

    expect($response->json('title'))->toBe('Bad')
        ->and($response->body())->toBe('{"title":"Bad"}')
        ->and($response->object()->title)->toBe('Bad');
});

it('keeps the Authorization header out of debug output', function () {
    $response = new Response(
        new Request('GET', 'https://api.x.com/2/users/me?secret=1', ['Authorization' => 'Bearer bearer-secret-value']),
        new PsrResponse(200, ['x-request-id' => 'abc'], '{}'),
    );

    $dump = print_r($response, true);
    expect($dump)->not->toContain('bearer-secret-value')
        ->and($dump)->not->toContain('secret=1')
        ->and($dump)->toContain('GET https://api.x.com/2/users/me')
        ->and($dump)->toContain('abc');
});
