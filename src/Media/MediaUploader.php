<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Media;

use Closure;
use Inovector\XOAuth\Exception\ApiException;
use Inovector\XOAuth\Exception\InvalidArgumentException;
use Inovector\XOAuth\Exception\MediaProcessingException;
use Inovector\XOAuth\Exception\MediaReadException;
use Inovector\XOAuth\Exception\TransportException;
use Inovector\XOAuth\Exception\UnexpectedResponseException;
use Inovector\XOAuth\Http\Multipart;
use Inovector\XOAuth\Http\Response;
use Inovector\XOAuth\XOAuth;

/**
 * Media upload through X API v2. Get it from XOAuth::withToken(...)->media().
 *
 * Uploading needs a user token: OAuth 2.0 with the media.write scope. App-only tokens are
 * rejected by X.
 *
 * Nothing here blocks on processing except the explicit waitUntilProcessed(): upload() returns
 * as soon as X has the file; check isReady() / isProcessing() and poll with status().
 */
final class MediaUploader
{
    /** Default size of each appended segment: 4 MiB of raw bytes (no base64). */
    public const int DEFAULT_CHUNK_SIZE = 4 * 1024 * 1024;

    /** X accepts segments of up to 8 MB. */
    public const int MAX_CHUNK_SIZE = 8_000_000;

    /** X's limit for images sent in a single request. */
    public const int SIMPLE_UPLOAD_MAX_BYTES = 5 * 1024 * 1024;

    private const int MAX_SEGMENTS = 10_000;

    /**
     * @internal use XOAuth::media()
     */
    public function __construct(private readonly XOAuth $client) {}

    /**
     * Uploads media and returns as soon as X has it.
     *
     * Images and subtitles up to 5 MB go in one request; everything else, including GIFs and
     * videos, is uploaded in chunks. Videos and GIFs are then processed by X: check isReady(),
     * and poll status() after $media->processing->checkAfterSecs seconds until it is.
     *
     * @param list<string> $additionalOwners user IDs that may also use this media
     *
     * @throws ApiException
     * @throws TransportException
     * @throws MediaReadException
     * @throws UnexpectedResponseException
     */
    public function upload(MediaSource $source, MediaCategory $category, array $additionalOwners = []): UploadedMedia
    {
        if ($category->supportsSimpleUpload() && $source->size <= self::SIMPLE_UPLOAD_MAX_BYTES) {
            return $this->uploadSimple($source, $category, $additionalOwners);
        }

        return $this->uploadChunked($source, $category, $additionalOwners);
    }

    /**
     * Uploads in a single multipart request (POST /2/media/upload). The whole file is read into
     * memory, so keep it for images and subtitles.
     *
     * @param list<string> $additionalOwners
     */
    public function uploadSimple(MediaSource $source, MediaCategory $category, array $additionalOwners = []): UploadedMedia
    {
        $source->markConsumed();

        try {
            $fields = ['media_category' => $category->value];
            if ($additionalOwners !== []) {
                $fields['additional_owners'] = implode(',', self::owners($additionalOwners));
            }

            $response = $this->client->post(
                'media/upload',
                Multipart::body($fields, 'media', $source->contents(), $source->filename(), $source->mimeType),
            );
        } finally {
            $source->close();
        }

        return UploadedMedia::fromResponse($response);
    }

    /**
     * Uploads with initialize, append (one multipart request per chunk) and finalize. Memory use
     * stays at a few times the chunk size, whatever the file size.
     *
     * @param list<string> $additionalOwners
     * @param int          $chunkSize        bytes per segment, up to 8 MB
     */
    public function uploadChunked(
        MediaSource $source,
        MediaCategory $category,
        array $additionalOwners = [],
        int $chunkSize = self::DEFAULT_CHUNK_SIZE,
        ?bool $shared = null,
    ): UploadedMedia {
        if ($chunkSize < 1 || $chunkSize > self::MAX_CHUNK_SIZE) {
            throw new InvalidArgumentException(sprintf('The chunk size must be between 1 and %d bytes.', self::MAX_CHUNK_SIZE));
        }
        if (intdiv($source->size + $chunkSize - 1, $chunkSize) > self::MAX_SEGMENTS) {
            throw new InvalidArgumentException(sprintf('X accepts at most %d segments; use a larger chunk size.', self::MAX_SEGMENTS));
        }

        $source->markConsumed();

        try {
            $media = $this->initialize($source->size, $source->mimeType, $category, $additionalOwners, $shared);

            $offset = 0;
            for ($segment = 0; $offset < $source->size; $segment++) {
                $chunk = $source->read($chunkSize, $offset);
                $this->append($media->id, $segment, $chunk);
                $offset += strlen($chunk);
            }
        } finally {
            $source->close();
        }

        return $this->finalize($media->id);
    }

    /**
     * Starts a chunked upload (POST /2/media/upload/initialize). The upload session expires after
     * $media->expiresAfterSecs.
     *
     * @param list<string> $additionalOwners
     */
    public function initialize(
        int $totalBytes,
        string $mimeType,
        MediaCategory $category,
        array $additionalOwners = [],
        ?bool $shared = null,
    ): UploadedMedia {
        if ($totalBytes < 1) {
            throw new InvalidArgumentException('The total size must be at least 1 byte.');
        }

        $body = [
            'total_bytes' => $totalBytes,
            'media_type' => $mimeType,
            'media_category' => $category->value,
        ];
        if ($additionalOwners !== []) {
            $body['additional_owners'] = self::owners($additionalOwners);
        }
        if ($shared !== null) {
            $body['shared'] = $shared;
        }

        return UploadedMedia::fromResponse($this->client->post('media/upload/initialize', $body));
    }

    /**
     * Sends one segment (POST /2/media/upload/{id}/append) as raw bytes in a multipart body.
     * Segments are numbered from 0.
     */
    public function append(string $mediaId, int $segmentIndex, string $chunk): Response
    {
        if ($segmentIndex < 0 || $segmentIndex >= self::MAX_SEGMENTS) {
            throw new InvalidArgumentException(sprintf('The segment index must be between 0 and %d.', self::MAX_SEGMENTS - 1));
        }
        if ($chunk === '') {
            throw new InvalidArgumentException('A segment must not be empty.');
        }
        if (strlen($chunk) > self::MAX_CHUNK_SIZE) {
            throw new InvalidArgumentException(sprintf('A segment must be at most %d bytes.', self::MAX_CHUNK_SIZE));
        }

        $mediaId = self::id($mediaId);

        return $this->client->post(
            "media/upload/{$mediaId}/append",
            Multipart::body(['segment_index' => (string) $segmentIndex], 'media', $chunk, 'chunk', 'application/octet-stream'),
        );
    }

    /**
     * Completes a chunked upload (POST /2/media/upload/{id}/finalize).
     */
    public function finalize(string $mediaId): UploadedMedia
    {
        $mediaId = self::id($mediaId);

        return UploadedMedia::fromResponse($this->client->post("media/upload/{$mediaId}/finalize"));
    }

    /**
     * The current processing state (GET /2/media/upload?command=STATUS). Non-blocking.
     */
    public function status(string $mediaId): UploadedMedia
    {
        return UploadedMedia::fromResponse(
            $this->client->get('media/upload', ['command' => 'STATUS', 'media_id' => self::id($mediaId)]),
        );
    }

    /**
     * Sets the alt text, read by screen readers (POST /2/media/metadata). X allows up to 1000 characters.
     */
    public function setAltText(string $mediaId, string $altText): Response
    {
        if (trim($altText) === '') {
            throw new InvalidArgumentException('The alt text must not be empty.');
        }

        return $this->client->post('media/metadata', [
            'id' => self::id($mediaId),
            'metadata' => ['alt_text' => ['text' => $altText]],
        ]);
    }

    /**
     * Attaches uploaded subtitles (media category "subtitles") to a video (POST /2/media/subtitles).
     *
     * @param string $languageCode     two-letter code, e.g. "EN"
     * @param bool   $amplifyVideo     true when the video was uploaded as amplify_video
     */
    public function addSubtitles(
        string $videoMediaId,
        string $subtitlesMediaId,
        string $languageCode,
        string $displayName,
        bool $amplifyVideo = false,
    ): Response {
        return $this->client->post('media/subtitles', [
            'id' => self::id($videoMediaId),
            'media_category' => $amplifyVideo ? 'AmplifyVideo' : 'TweetVideo',
            'subtitles' => [
                'id' => self::id($subtitlesMediaId),
                'language_code' => strtoupper($languageCode),
                'display_name' => $displayName,
            ],
        ]);
    }

    /**
     * Removes a subtitle track from a video (DELETE /2/media/subtitles).
     */
    public function deleteSubtitles(string $videoMediaId, string $languageCode, bool $amplifyVideo = false): Response
    {
        return $this->client->delete('media/subtitles', body: [
            'id' => self::id($videoMediaId),
            'media_category' => $amplifyVideo ? 'AmplifyVideo' : 'TweetVideo',
            'language_code' => strtoupper($languageCode),
        ]);
    }

    /**
     * BLOCKING. Polls status() until the media is ready, sleeping check_after_secs between polls.
     *
     * Prefer scheduling the next status() call yourself (e.g. a delayed queue job) in workers
     * and web requests; use this in scripts and CLI commands.
     *
     * @param int                $maxWaitSeconds total seconds to spend sleeping between polls
     * @param Closure(int): void $sleep          how to wait; defaults to sleep()
     *
     * @throws MediaProcessingException when processing fails or the wait budget is exhausted
     */
    public function waitUntilProcessed(UploadedMedia|string $media, int $maxWaitSeconds = 600, ?Closure $sleep = null): UploadedMedia
    {
        if ($maxWaitSeconds < 0) {
            throw new InvalidArgumentException('maxWaitSeconds must not be negative.');
        }

        $media = is_string($media) ? $this->status($media) : $media;
        $sleep ??= static function (int $seconds): void {
            sleep($seconds);
        };
        $waited = 0;

        while (true) {
            if ($media->isFailed()) {
                throw new MediaProcessingException(sprintf('X failed to process media %s.', $media->id), $media);
            }
            if ($media->isReady()) {
                return $media;
            }

            $remaining = $maxWaitSeconds - $waited;
            if ($remaining <= 0) {
                throw new MediaProcessingException(
                    sprintf('Media %s was still processing after waiting %d seconds.', $media->id, $waited),
                    $media,
                    timedOut: true,
                );
            }

            // X's suggestion, but never past the budget: check once more before giving up
            $delay = min(max(1, $media->processing->checkAfterSecs ?? 1), $remaining);
            $sleep($delay);
            $waited += $delay;
            $media = $this->status($media->id);
        }
    }

    private static function id(string $mediaId): string
    {
        if (preg_match('/^\d{1,19}$/D', $mediaId) !== 1) {
            throw new InvalidArgumentException(sprintf('"%s" is not a valid media id.', $mediaId));
        }

        return $mediaId;
    }

    /**
     * @param array<array-key, mixed> $owners
     *
     * @return list<string>
     */
    private static function owners(array $owners): array
    {
        $result = [];
        foreach ($owners as $owner) {
            if (! is_string($owner) || preg_match('/^\d{1,19}$/D', $owner) !== 1) {
                throw new InvalidArgumentException('Additional owners must be numeric user ID strings.');
            }
            $result[] = $owner;
        }

        return $result;
    }
}
