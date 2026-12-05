<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Media;

use Inovector\XOAuth\Exception\UnexpectedResponseException;
use Inovector\XOAuth\Http\Response;

/**
 * Media known to X: the result of an upload, finalize or status call.
 *
 * Use $id in POST /2/tweets: ['media' => ['media_ids' => [$media->id]]], once isReady() is true.
 */
final readonly class UploadedMedia
{
    public function __construct(
        public string $id,
        public ?string $mediaKey = null,
        public ?int $size = null,
        public ?int $expiresAfterSecs = null,
        public ?ProcessingInfo $processing = null,
    ) {}

    /**
     * @internal
     *
     * @throws UnexpectedResponseException when the response has no media id
     */
    public static function fromResponse(Response $response): self
    {
        $data = $response->json('data');
        $id = is_array($data) ? ($data['id'] ?? null) : null;

        if (! is_array($data) || ! is_string($id) || $id === '') {
            $detail = $response->json('errors.0.detail');

            throw new UnexpectedResponseException(
                'X returned no media id' . (is_string($detail) ? ': ' . $detail : '.'),
                $response,
            );
        }

        $processing = null;
        if (is_array($data['processing_info'] ?? null)) {
            $info = $data['processing_info'];
            $state = is_string($info['state'] ?? null) ? ProcessingState::tryFrom($info['state']) : null;
            if ($state === null) {
                throw new UnexpectedResponseException('X returned an unknown media processing state.', $response);
            }

            $processing = new ProcessingInfo(
                state: $state,
                checkAfterSecs: self::int($info['check_after_secs'] ?? null),
                progressPercent: self::int($info['progress_percent'] ?? null),
                error: is_array($info['error'] ?? null) ? $info['error'] : null,
            );
        }

        return new self(
            id: $id,
            mediaKey: is_string($data['media_key'] ?? null) ? $data['media_key'] : null,
            size: self::int($data['size'] ?? null),
            expiresAfterSecs: self::int($data['expires_after_secs'] ?? null),
            processing: $processing,
        );
    }

    /**
     * True when the media can be attached: X sent no processing_info, or processing succeeded.
     */
    public function isReady(): bool
    {
        return $this->processing === null || $this->processing->state === ProcessingState::Succeeded;
    }

    /**
     * True while X is still processing: ask again after $processing->checkAfterSecs seconds.
     */
    public function isProcessing(): bool
    {
        return in_array($this->processing?->state, [ProcessingState::Pending, ProcessingState::InProgress], true);
    }

    public function isFailed(): bool
    {
        return $this->processing?->state === ProcessingState::Failed;
    }

    private static function int(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }
}
