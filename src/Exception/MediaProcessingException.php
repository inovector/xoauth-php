<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Exception;

use Inovector\XOAuth\Media\UploadedMedia;
use RuntimeException;

/**
 * X failed to process uploaded media, or waitUntilProcessed() gave up waiting.
 */
final class MediaProcessingException extends RuntimeException implements XOAuthException
{
    public function __construct(
        string $message,
        private readonly UploadedMedia $media,
        private readonly bool $timedOut = false,
    ) {
        parent::__construct($message);
    }

    /**
     * The last known state of the media.
     */
    public function media(): UploadedMedia
    {
        return $this->media;
    }

    /**
     * True when waitUntilProcessed() ran out of time; X may still finish processing.
     */
    public function timedOut(): bool
    {
        return $this->timedOut;
    }
}
