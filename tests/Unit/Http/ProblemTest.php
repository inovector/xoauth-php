<?php

declare(strict_types=1);

use Inovector\XOAuth\Http\Problem;
use Inovector\XOAuth\Http\Response;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response as PsrResponse;

function problemOf(string $body, int $status = 400): ?Problem
{
    return (new Response(new Request('GET', 'https://api.x.com/2/x'), new PsrResponse($status, [], $body)))->problem();
}

it('reads a top-level problem', function () {
    $problem = problemOf(loadFixture('api/error-404.json'), 404);

    expect($problem?->type)->toBe('https://api.x.com/2/problems/resource-not-found')
        ->and($problem?->name())->toBe('resource-not-found')
        ->and($problem?->title)->toBe('Not Found Error')
        ->and($problem?->detail)->toBe('Could not find tweet with id: [1].')
        ->and($problem?->status)->toBeNull()
        ->and($problem?->get('resource_id'))->toBe('1')
        ->and($problem?->get('missing'))->toBeNull();
});

it('matches the problem name whatever the host', function (string $type, ?string $name) {
    expect(problemOf(json_encode(['type' => $type]))?->name())->toBe($name);
})->with([
    ['https://api.x.com/2/problems/client-forbidden', 'client-forbidden'],
    ['https://api.twitter.com/2/problems/invalid-rules', 'invalid-rules'],
    ['about:blank', null],
    ['https://example.test/other', null],
]);

it('reads the first entry of an errors array', function () {
    $problem = problemOf('{"errors":[{"type":"https://api.x.com/2/problems/resource-not-found","title":"Not Found Error","detail":"gone","status":404},{"title":"second"}]}');

    expect($problem?->name())->toBe('resource-not-found')
        ->and($problem?->detail)->toBe('gone')
        ->and($problem?->status)->toBe(404)
        ->and($problem?->raw['errors'])->toHaveCount(2);
});

it('reads the legacy errors format', function () {
    $problem = problemOf('{"errors":[{"message":"Invalid or expired token","code":89}]}', 401);

    expect($problem?->detail)->toBe('Invalid or expired token')
        ->and($problem?->type)->toBeNull()
        ->and($problem?->name())->toBeNull();
});

it('returns null when there is no error payload', function (string $body, int $status) {
    expect(problemOf($body, $status))->toBeNull();
})->with([
    'empty body' => ['', 500],
    'html' => ['<html></html>', 502],
    'unrelated json' => ['{"foo":"bar"}', 400],
    'errors not a list of objects' => ['{"errors":["x"]}', 400],
    'errors entry without message' => ['{"errors":[{"code":1}]}', 400],
    'success response' => ['{"title":"x"}', 200],
]);

it('parses once', function () {
    $response = new Response(new Request('GET', 'https://api.x.com/2/x'), new PsrResponse(400, [], '{"title":"x"}'));

    expect($response->problem())->toBe($response->problem());
});

it('reads extension fields from the errors entry the problem came from', function () {
    $problem = problemOf('{"errors":[{"type":"https://api.x.com/2/problems/missing-scopes","title":"Forbidden","missing_scopes":["media.write"]}],"top":"level"}', 403);

    expect($problem?->name())->toBe('missing-scopes')
        ->and($problem?->get('missing_scopes'))->toBe(['media.write'])
        ->and($problem?->get('top'))->toBe('level');
});

it('keeps the extension fields of an errors entry that only has a message', function () {
    $problem = problemOf('{"errors":[{"message":"Too many","code":88}]}', 429);

    expect($problem?->detail)->toBe('Too many')
        ->and($problem?->get('code'))->toBe(88);
});
