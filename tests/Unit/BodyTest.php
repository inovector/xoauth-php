<?php

declare(strict_types=1);

use Inovector\XOAuth\Body;
use Inovector\XOAuth\Exception\InvalidArgumentException;
use Inovector\XOAuth\Http\Params;
use Inovector\XOAuth\OAuth2\Scope;

it('encodes JSON bodies without escaping slashes or unicode', function () {
    $body = Body::json(['text' => 'Ce faci? 👋 https://x.com/a', 'reply' => ['in_reply_to_tweet_id' => '1'], 'ratio' => 1.0]);

    expect($body->contentType)->toBe('application/json')
        ->and($body->encode())->toBe('{"text":"Ce faci? 👋 https://x.com/a","reply":{"in_reply_to_tweet_id":"1"},"ratio":1.0}');
});

it('sends an empty JSON body as an object', function () {
    expect(Body::json([])->encode())->toBe('{}');
});

it('rejects data that cannot be JSON encoded', function () {
    Body::json(['bad' => "\xB1\x31"])->encode();
})->throws(InvalidArgumentException::class, 'cannot be encoded as JSON');

it('encodes form bodies with the query rules', function () {
    $body = Body::form(['status' => 'a b&c', 'flag' => false, 'ids' => [1, 2], 'skip' => null]);

    expect($body->contentType)->toBe('application/x-www-form-urlencoded')
        ->and($body->encode())->toBe('status=a+b%26c&flag=false&ids=1%2C2');
});

it('encodes parameter values', function () {
    $stringable = new class {
        public function __toString(): string
        {
            return 'str';
        }
    };

    expect(Params::encode([
        'b' => true, 'f' => false, 'i' => 7, 'fl' => 1.5, 's' => 'x',
        'enum' => Scope::TweetRead, 'obj' => $stringable, 'list' => ['a', 1, true], 'null' => null, 0 => 'numeric key',
    ]))->toBe([
        'b' => 'true', 'f' => 'false', 'i' => '7', 'fl' => '1.5', 's' => 'x',
        'enum' => 'tweet.read', 'obj' => 'str', 'list' => 'a,1,true', '0' => 'numeric key',
    ]);
});

it('rejects values X cannot take as a parameter', function (mixed $value, string $message) {
    Params::encode(['p' => $value], 'query');
})->with([
    'nested map' => [['a' => 1], 'must be a scalar or a list of scalars'],
    'object' => [new stdClass(), 'unsupported value of type stdClass'],
    'nested list' => [[[1]], 'unsupported value of type array'],
])->throws(InvalidArgumentException::class);

it('sends a raw body as given', function () {
    $body = Body::raw('text/plain; charset=utf-8', 'exact bytes');

    expect($body->contentType)->toBe('text/plain; charset=utf-8')
        ->and($body->encode())->toBe('exact bytes')
        ->and(Body::raw('application/octet-stream', '')->encode())->toBe('');
});

it('needs a content type for a raw body', function () {
    Body::raw(' ', 'x');
})->throws(InvalidArgumentException::class);
