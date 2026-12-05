<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Http;

use DateTimeImmutable;

/**
 * One rate-limit window as reported by X's headers. Any field X did not send is null.
 */
final readonly class RateLimitWindow
{
    public function __construct(
        public ?int $limit,
        public ?int $remaining,
        public ?DateTimeImmutable $resetAt,
    ) {}

    public function isExhausted(): bool
    {
        return $this->remaining === 0;
    }
}
