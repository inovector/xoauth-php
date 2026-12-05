<?php

declare(strict_types=1);

use Inovector\XOAuth\Exception\UnexpectedResponseException;
use Inovector\XOAuth\Http\Response;
use Inovector\XOAuth\Media\ProcessingState;
use Inovector\XOAuth\Media\UploadedMedia;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response as PsrResponse;

function mediaFrom(string $body): UploadedMedia
{
    return UploadedMedia::fromResponse(new Response(new Request('POST', 'https://api.x.com/2/media/upload'), new PsrResponse(200, [], $body)));
}

it('reads a finalize response', function () {
    $media = mediaFrom(loadFixture('media/finalize-pending.json'));

    expect($media->id)->toBe('1880028106020515840')
        ->and($media->mediaKey)->toBe('13_1880028106020515840')
        ->and($media->size)->toBe(1048576)
        ->and($media->expiresAfterSecs)->toBe(86400)
        ->and($media->processing?->state)->toBe(ProcessingState::Pending)
        ->and($media->processing?->checkAfterSecs)->toBe(1)
        ->and($media->processing?->progressPercent)->toBeNull()
        ->and($media->isProcessing())->toBeTrue()
        ->and($media->isReady())->toBeFalse()
        ->and($media->isFailed())->toBeFalse();
});

it('is ready without processing_info or once processing succeeded', function (string $fixture) {
    expect(mediaFrom(loadFixture($fixture))->isReady())->toBeTrue();
})->with(['media/upload-image.json', 'media/status-succeeded.json']);

it('reports a failure with X error details', function () {
    $media = mediaFrom(loadFixture('media/status-failed.json'));

    expect($media->isFailed())->toBeTrue()
        ->and($media->isProcessing())->toBeFalse()
        ->and($media->isReady())->toBeFalse()
        ->and($media->processing?->error)->toMatchArray(['message' => 'Unsupported video format']);
});

it('rejects a response without a media id', function (string $body, string $message) {
    mediaFrom($body);
})->with([
    'only errors' => ['{"errors":[{"detail":"Media type unrecognized."}]}', 'X returned no media id: Media type unrecognized.'],
    'empty' => ['{}', 'X returned no media id.'],
    'id not a string' => ['{"data":{"id":123}}', 'X returned no media id.'],
])->throws(UnexpectedResponseException::class);

it('rejects an unknown processing state', function () {
    mediaFrom('{"data":{"id":"1","processing_info":{"state":"exploded"}}}');
})->throws(UnexpectedResponseException::class, 'unknown media processing state');
