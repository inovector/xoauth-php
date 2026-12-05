<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Media;

/**
 * X's processing_info for media that is processed asynchronously (videos, GIFs).
 */
final readonly class ProcessingInfo
{
    /**
     * @param array<array-key, mixed>|null $error X's error details when processing failed, if it sent any
     */
    public function __construct(
        public ProcessingState $state,
        public ?int $checkAfterSecs = null,
        public ?int $progressPercent = null,
        public ?array $error = null,
    ) {}
}
