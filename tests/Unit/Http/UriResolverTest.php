<?php

declare(strict_types=1);

use Inovector\XOAuth\Exception\InvalidArgumentException;
use Inovector\XOAuth\Http\UriResolver;

it('resolves paths relative to /2/', function (string $path) {
    expect(UriResolver::resolve('https://api.x.com', $path, []))->toBe('https://api.x.com/2/users/me');
})->with(['users/me', '/users/me', '2/users/me', '/2/users/me', ' users/me ']);

it('keeps a base path', function () {
    expect(UriResolver::resolve('https://proxy.test/x', 'users/me', []))->toBe('https://proxy.test/x/2/users/me');
});

it('encodes query parameters the way X expects', function () {
    expect(UriResolver::resolve('https://api.x.com', 'tweets/search/recent', [
        'query' => 'from:XDevelopers -is:retweet',
        'tweet.fields' => ['created_at', 'author_id'],
        'max_results' => 10,
        'exclude_replies' => true,
        'skip' => null,
    ]))->toBe('https://api.x.com/2/tweets/search/recent?query=from%3AXDevelopers%20-is%3Aretweet&tweet.fields=created_at%2Cauthor_id&max_results=10&exclude_replies=true');
});

it('keeps a query string given in the path and appends the query parameters', function () {
    expect(UriResolver::resolve('https://api.x.com', 'users/me?user.fields=id#frag', ['expansions' => 'pinned_tweet_id']))
        ->toBe('https://api.x.com/2/users/me?user.fields=id&expansions=pinned_tweet_id')
        ->and(UriResolver::resolve('https://api.x.com', 'users/me?user.fields=id', []))
        ->toBe('https://api.x.com/2/users/me?user.fields=id');
});

it('accepts absolute URLs on the API host', function (string $url, string $expected) {
    expect(UriResolver::resolve('https://api.x.com', $url, ['a' => 1]))->toBe($expected);
})->with([
    ['https://api.x.com/2/users/me', 'https://api.x.com/2/users/me?a=1'],
    ['HTTPS://API.X.COM/2/users/me', 'HTTPS://API.X.COM/2/users/me?a=1'],
    ['https://api.x.com/2/users/me?b=2', 'https://api.x.com/2/users/me?b=2&a=1'],
]);

it('refuses to send credentials to another host', function (string $baseUri, string $url) {
    UriResolver::resolve($baseUri, $url, []);
})->with([
    'other host' => ['https://api.x.com', 'https://evil.test/2/users/me'],
    'lookalike host' => ['https://api.x.com', 'https://api.x.com.evil.test/2/users/me'],
    'plain http' => ['https://api.x.com', 'http://api.x.com/2/users/me'],
    'other port' => ['https://api.x.com', 'https://api.x.com:8443/2/users/me'],
    'userinfo' => ['https://api.x.com', 'https://user@api.x.com/2/users/me'],
    'outside base path' => ['https://proxy.test/x', 'https://proxy.test/other/2/users/me'],
    'base path prefix trick' => ['https://proxy.test/x', 'https://proxy.test/xy/2/users/me'],
    'dot segment out of base path' => ['https://proxy.test/x', 'https://proxy.test/x/../admin'],
    'encoded dot segment' => ['https://proxy.test/x', 'https://proxy.test/x/%2e%2e/admin'],
])->throws(InvalidArgumentException::class, 'refusing to send credentials');

it('does not echo the query string of a refused URL', function () {
    try {
        UriResolver::resolve('https://api.x.com', 'https://evil.test/x?token=secret', []);
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->not->toContain('secret');
    }
});

it('rejects an empty path', function (string $path) {
    UriResolver::resolve('https://api.x.com', $path, []);
})->with(['', '   '])->throws(InvalidArgumentException::class);

it('treats an explicit default port as the same host', function () {
    expect(UriResolver::resolve('https://api.x.com', 'https://api.x.com:443/2/users/me', []))
        ->toBe('https://api.x.com:443/2/users/me');
});

it('leaves out empty lists', function () {
    expect(UriResolver::resolve('https://api.x.com', 'tweets', ['ids' => [], 'expansions' => ['author_id']]))
        ->toBe('https://api.x.com/2/tweets?expansions=author_id');
});
