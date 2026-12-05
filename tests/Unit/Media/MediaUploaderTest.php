<?php

declare(strict_types=1);

use Http\Mock\Client as MockClient;
use Inovector\XOAuth\Exception\BadRequestException;
use Inovector\XOAuth\Exception\ForbiddenException;
use Inovector\XOAuth\Exception\InvalidArgumentException;
use Inovector\XOAuth\Exception\MediaProcessingException;
use Inovector\XOAuth\Media\MediaCategory;
use Inovector\XOAuth\Media\MediaSource;
use Inovector\XOAuth\Media\MediaUploader;
use Inovector\XOAuth\Media\ProcessingState;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

beforeEach(function () {
    $this->http = new MockClient();
    $this->media = xoauth($this->http)->withToken('user-token')->media();
});

function requests(MockClient $http): array
{
    return $http->getRequests();
}

describe('upload', function () {
    it('uploads a small image in one multipart request', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('media/upload-image.json')));

        $media = $this->media->upload(MediaSource::fromPath(tempFile(pngBytes(), 'png')), MediaCategory::TweetImage, ['2244994945']);

        $request = lastRequest($this->http);
        $parts = multipartParts($request);
        expect(requests($this->http))->toHaveCount(1)
            ->and((string) $request->getUri())->toBe('https://api.x.com/2/media/upload')
            ->and($request->getHeaderLine('Authorization'))->toBe('Bearer user-token')
            ->and($request->getHeaderLine('Content-Type'))->toStartWith('multipart/form-data; boundary=xoauth-')
            ->and($parts['media_category']['value'])->toBe('tweet_image')
            ->and($parts['additional_owners']['value'])->toBe('2244994945')
            ->and($parts['media']['value'])->toBe(pngBytes())
            ->and($parts['media']['type'])->toBe('image/png')
            ->and($parts['media']['filename'])->toEndWith('.png')
            ->and($media->id)->toBe('1880028106020515841')
            ->and($media->isReady())->toBeTrue();
    });

    it('uses chunked upload for GIFs, videos and large images', function (MediaCategory $category, int $size) {
        $this->http->addResponse(jsonResponse(200, loadFixture('media/initialize.json')));
        foreach (range(1, (int) ceil($size / MediaUploader::DEFAULT_CHUNK_SIZE)) as $_) {
            $this->http->addResponse(jsonResponse(200, loadFixture('media/append.json')));
        }
        $this->http->addResponse(jsonResponse(200, loadFixture('media/finalize-pending.json')));

        $this->media->upload(MediaSource::fromPath(tempFile(str_repeat('x', $size)), 'image/gif'), $category);

        expect((string) requests($this->http)[0]->getUri())->toBe('https://api.x.com/2/media/upload/initialize')
            ->and((string) requests($this->http)[count(requests($this->http)) - 1]->getUri())->toEndWith('/finalize');
    })->with([
        'gif' => [MediaCategory::TweetGif, 10],
        'video' => [MediaCategory::TweetVideo, 10],
        'image over 5 MB' => [MediaCategory::TweetImage, MediaUploader::SIMPLE_UPLOAD_MAX_BYTES + 1],
    ]);

    it('uploads in one request for subtitles', function () {
        $this->http->addResponse(jsonResponse(200, '{"data":{"id":"1880028106020515842"}}'));

        $this->media->upload(MediaSource::fromPath(tempFile("1\n00:00:01,000 --> 00:00:02,000\nHi\n", 'srt')), MediaCategory::Subtitles);

        expect(multipartParts(lastRequest($this->http))['media']['type'])->toBe('text/srt');
    });

    it('rejects additional owners that are not user IDs', function (array $owners) {
        $this->media->upload(MediaSource::fromPath(tempFile('x'), 'image/png'), MediaCategory::TweetImage, $owners);
    })->with([[['@someone']], [[123]], [['']]])->throws(InvalidArgumentException::class);
});

describe('uploadChunked', function () {
    it('initializes, appends raw chunks in order and finalizes', function () {
        $content = random_bytes(10);
        $this->http->addResponse(jsonResponse(200, loadFixture('media/initialize.json')));
        foreach (range(1, 3) as $_) {
            $this->http->addResponse(jsonResponse(200, loadFixture('media/append.json')));
        }
        $this->http->addResponse(jsonResponse(200, loadFixture('media/finalize-pending.json')));

        $media = $this->media->uploadChunked(
            MediaSource::fromPath(tempFile($content), 'video/mp4'),
            MediaCategory::TweetVideo,
            additionalOwners: ['2244994945'],
            chunkSize: 4,
            shared: true,
        );

        [$init, $a0, $a1, $a2, $finalize] = requests($this->http);

        expect((string) $init->getUri())->toBe('https://api.x.com/2/media/upload/initialize')
            ->and($init->getHeaderLine('Content-Type'))->toBe('application/json')
            ->and(json_decode((string) $init->getBody(), true))->toBe([
                'total_bytes' => 10,
                'media_type' => 'video/mp4',
                'media_category' => 'tweet_video',
                'additional_owners' => ['2244994945'],
                'shared' => true,
            ]);

        foreach ([$a0, $a1, $a2] as $index => $append) {
            $parts = multipartParts($append);
            expect((string) $append->getUri())->toBe('https://api.x.com/2/media/upload/1880028106020515840/append')
                ->and($parts['segment_index']['value'])->toBe((string) $index)
                ->and($parts['media']['value'])->toBe(substr($content, $index * 4, 4))
                ->and($parts['media']['type'])->toBe('application/octet-stream');
        }

        expect((string) $finalize->getUri())->toBe('https://api.x.com/2/media/upload/1880028106020515840/finalize')
            ->and($finalize->getMethod())->toBe('POST')
            ->and((string) $finalize->getBody())->toBe('')
            ->and($media->isProcessing())->toBeTrue()
            ->and($media->processing?->checkAfterSecs)->toBe(1);
    });

    it('omits optional initialize fields', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('media/initialize.json')));
        $this->http->addResponse(jsonResponse(200, loadFixture('media/append.json')));
        $this->http->addResponse(jsonResponse(200, loadFixture('media/status-succeeded.json')));

        $this->media->uploadChunked(MediaSource::fromPath(tempFile('abc'), 'video/mp4'), MediaCategory::DmVideo);

        expect(json_decode((string) requests($this->http)[0]->getBody(), true))
            ->toBe(['total_bytes' => 3, 'media_type' => 'video/mp4', 'media_category' => 'dm_video']);
    });

    it('stops and closes the source when an append fails', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('media/initialize.json')));
        $this->http->addResponse(jsonResponse(400, '{"title":"Invalid Request","detail":"Segment too large","type":"https://api.x.com/2/problems/invalid-request"}'));
        $source = MediaSource::fromPath(tempFile('abcdefgh'), 'video/mp4');

        expect(fn() => $this->media->uploadChunked($source, MediaCategory::TweetVideo, chunkSize: 4))
            ->toThrow(BadRequestException::class, 'Segment too large')
            ->and(requests($this->http))->toHaveCount(2);
    });

    it('surfaces an initialize error from X', function () {
        $this->http->addResponse(jsonResponse(403, '{"title":"Forbidden","detail":"This user is not allowed to post a video longer than 20 minutes.","type":"about:blank","status":403}'));

        $this->media->uploadChunked(MediaSource::fromPath(tempFile('abc'), 'video/mp4'), MediaCategory::TweetVideo);
    })->throws(ForbiddenException::class, 'longer than 20 minutes');

    it('validates the chunk size and the segment count', function (int $size, int $chunkSize) {
        $this->media->uploadChunked(MediaSource::fromPath(tempFile(str_repeat('x', $size)), 'video/mp4'), MediaCategory::TweetVideo, chunkSize: $chunkSize);
    })->with([
        'zero' => [10, 0],
        'over 8 MB' => [10, MediaUploader::MAX_CHUNK_SIZE + 1],
        'over 10000 segments' => [10_001, 1],
    ])->throws(InvalidArgumentException::class);

    it('keeps memory near one chunk for large files', function () {
        $path = tempFile('');
        $handle = fopen($path, 'wb');
        for ($i = 0; $i < 24; $i++) {
            fwrite($handle, str_repeat(chr(65 + $i), 1024 * 1024));
        }
        fclose($handle);

        $factory = new Psr17Factory();
        $http = new class ($factory) implements ClientInterface {
            public int $appended = 0;

            public function __construct(private readonly Psr17Factory $factory) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $path = $request->getUri()->getPath();
                if (str_ends_with($path, '/append')) {
                    $this->appended += $request->getBody()->getSize() ?? 0;

                    return new Response(200, [], loadFixture('media/append.json'));
                }

                return new Response(200, [], loadFixture(str_ends_with($path, '/initialize') ? 'media/initialize.json' : 'media/status-succeeded.json'));
            }
        };

        $x = new Inovector\XOAuth\XOAuth(httpClient: $http, requestFactory: $factory, streamFactory: $factory);
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $x->withToken('t')->media()->uploadChunked(MediaSource::fromPath($path, 'video/mp4'), MediaCategory::TweetVideo);

        expect($http->appended)->toBeGreaterThan(24 * 1024 * 1024)
            ->and(memory_get_peak_usage() - $before)->toBeLessThan(16 * 1024 * 1024);
    });
});

describe('low-level calls', function () {
    it('appends a single segment', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('media/append.json')));

        $response = $this->media->append('1880028106020515840', 7, 'bytes');

        expect(multipartParts(lastRequest($this->http))['segment_index']['value'])->toBe('7')
            ->and($response->json('data.expires_at'))->toBe(1796479200);
    });

    it('validates media IDs, segment indexes and chunks', function (Closure $call) {
        $call($this->media);
    })->with([
        'non-numeric id' => [fn(MediaUploader $m) => $m->status('abc')],
        'path injection' => [fn(MediaUploader $m) => $m->finalize('1/../../users')],
        'negative segment' => [fn(MediaUploader $m) => $m->append('1', -1, 'x')],
        'segment too high' => [fn(MediaUploader $m) => $m->append('1', 10_000, 'x')],
        'empty chunk' => [fn(MediaUploader $m) => $m->append('1', 0, '')],
        'empty total' => [fn(MediaUploader $m) => $m->initialize(0, 'video/mp4', MediaCategory::TweetVideo)],
        'empty alt text' => [fn(MediaUploader $m) => $m->setAltText('1', '  ')],
    ])->throws(InvalidArgumentException::class);

    it('checks the processing status', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('media/status-in-progress.json')));

        $media = $this->media->status('1880028106020515840');

        expect((string) lastRequest($this->http)->getUri())->toBe('https://api.x.com/2/media/upload?command=STATUS&media_id=1880028106020515840')
            ->and(lastRequest($this->http)->getMethod())->toBe('GET')
            ->and($media->processing?->state)->toBe(ProcessingState::InProgress)
            ->and($media->processing?->progressPercent)->toBe(42)
            ->and($media->processing?->checkAfterSecs)->toBe(5);
    });

    it('sets alt text', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('media/metadata.json')));

        $this->media->setAltText('1880028106020515841', 'A cat on a keyboard');

        expect((string) lastRequest($this->http)->getUri())->toBe('https://api.x.com/2/media/metadata')
            ->and((string) lastRequest($this->http)->getBody())->toBe('{"id":"1880028106020515841","metadata":{"alt_text":{"text":"A cat on a keyboard"}}}');
    });

    it('adds and deletes subtitles', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('media/subtitles.json')));
        $this->http->addResponse(jsonResponse(200, '{"data":{"deleted":true}}'));

        $this->media->addSubtitles('1880028106020515840', '1880028106020515842', 'en', 'English');
        $add = lastRequest($this->http);
        $this->media->deleteSubtitles('1880028106020515840', 'en', amplifyVideo: true);
        $delete = lastRequest($this->http);

        expect(json_decode((string) $add->getBody(), true))->toBe([
            'id' => '1880028106020515840',
            'media_category' => 'TweetVideo',
            'subtitles' => ['id' => '1880028106020515842', 'language_code' => 'EN', 'display_name' => 'English'],
        ])
            ->and($delete->getMethod())->toBe('DELETE')
            ->and((string) $delete->getUri())->toBe('https://api.x.com/2/media/subtitles')
            ->and(json_decode((string) $delete->getBody(), true))->toBe([
                'id' => '1880028106020515840',
                'media_category' => 'AmplifyVideo',
                'language_code' => 'EN',
            ]);
    });
});

describe('waitUntilProcessed', function () {
    it('polls after check_after_secs until processing succeeds', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('media/status-in-progress.json')));
        $this->http->addResponse(jsonResponse(200, loadFixture('media/status-succeeded.json')));
        $slept = [];

        $pending = mediaFrom(loadFixture('media/finalize-pending.json'));
        $media = $this->media->waitUntilProcessed($pending, sleep: function (int $s) use (&$slept) {
            $slept[] = $s;
        });

        expect($slept)->toBe([1, 5])
            ->and($media->isReady())->toBeTrue()
            ->and(requests($this->http))->toHaveCount(2);
    });

    it('starts from a media id', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('media/status-succeeded.json')));

        $media = $this->media->waitUntilProcessed('1880028106020515840', sleep: fn() => null);

        expect($media->isReady())->toBeTrue();
    });

    it('returns ready media without polling', function () {
        $media = $this->media->waitUntilProcessed(mediaFrom(loadFixture('media/upload-image.json')), sleep: fn() => throw new LogicException('slept'));

        expect($media->id)->toBe('1880028106020515841')
            ->and(requests($this->http))->toBe([]);
    });

    it('throws when processing fails', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('media/status-failed.json')));

        try {
            $this->media->waitUntilProcessed(mediaFrom(loadFixture('media/finalize-pending.json')), sleep: fn() => null);
            $this->fail('Expected an exception.');
        } catch (MediaProcessingException $e) {
            expect($e->timedOut())->toBeFalse()
                ->and($e->media()->isFailed())->toBeTrue()
                ->and($e->getMessage())->toBe('X failed to process media 1880028106020515840.');
        }
    });

    it('gives up after the wait budget, polling once more with the time left', function () {
        foreach (range(1, 4) as $_) {
            $this->http->addResponse(jsonResponse(200, loadFixture('media/status-in-progress.json')));
        }

        try {
            $this->media->waitUntilProcessed(mediaFrom(loadFixture('media/finalize-pending.json')), maxWaitSeconds: 12, sleep: fn() => null);
            $this->fail('Expected an exception.');
        } catch (MediaProcessingException $e) {
            expect($e->timedOut())->toBeTrue()
                ->and($e->media()->isProcessing())->toBeTrue()
                ->and($e->getMessage())->toContain('after waiting 12 seconds')
                ->and(requests($this->http))->toHaveCount(4);
        }
    });

    it('sleeps with sleep() by default', function () {
        $this->http->addResponse(jsonResponse(200, loadFixture('media/status-succeeded.json')));
        $started = microtime(true);

        $this->media->waitUntilProcessed(mediaFrom('{"data":{"id":"1","processing_info":{"state":"pending","check_after_secs":0}}}'));

        expect(microtime(true) - $started)->toBeGreaterThanOrEqual(0.9);
    });
});

it('uses the remaining budget when X suggests waiting longer', function () {
    $this->http->addResponse(jsonResponse(200, loadFixture('media/status-succeeded.json')));
    $slept = [];

    $media = $this->media->waitUntilProcessed(
        mediaFrom('{"data":{"id":"1","processing_info":{"state":"pending","check_after_secs":900}}}'),
        maxWaitSeconds: 600,
        sleep: function (int $seconds) use (&$slept) {
            $slept[] = $seconds;
        },
    );

    expect($media->isReady())->toBeTrue()->and($slept)->toBe([600]);
});

it('rejects a negative wait budget', function () {
    $this->media->waitUntilProcessed(mediaFrom(loadFixture('media/finalize-pending.json')), maxWaitSeconds: -1);
})->throws(InvalidArgumentException::class);

it('rejects a segment larger than X accepts', function () {
    $this->media->append('1', 0, str_repeat('x', MediaUploader::MAX_CHUNK_SIZE + 1));
})->throws(InvalidArgumentException::class, 'at most');
