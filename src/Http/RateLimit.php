<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Http;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;

/**
 * Rate-limit information parsed from the response headers.
 *
 * - limit, remaining, resetAt: the endpoint's 15-minute window (x-rate-limit-*)
 * - app24h / user24h: the 24-hour windows (x-app-limit-24hour-*, x-user-limit-24hour-*), when sent
 * - retryAfter: seconds to wait, from the retry-after header X sends with 429
 */
final readonly class RateLimit
{
    public function __construct(
        public ?int $limit = null,
        public ?int $remaining = null,
        public ?DateTimeImmutable $resetAt = null,
        public ?int $retryAfter = null,
        public ?RateLimitWindow $app24h = null,
        public ?RateLimitWindow $user24h = null,
    ) {}

    public static function fromResponse(ResponseInterface $response): self
    {
        return new self(
            limit: self::int($response, 'x-rate-limit-limit'),
            remaining: self::int($response, 'x-rate-limit-remaining'),
            resetAt: self::time($response, 'x-rate-limit-reset'),
            retryAfter: self::int($response, 'retry-after'),
            app24h: self::window($response, 'x-app-limit-24hour-'),
            user24h: self::window($response, 'x-user-limit-24hour-'),
        );
    }

    /**
     * True when X sent no rate-limit headers at all.
     */
    public function isEmpty(): bool
    {
        return $this->limit === null
            && $this->remaining === null
            && $this->resetAt === null
            && $this->retryAfter === null
            && $this->app24h === null
            && $this->user24h === null;
    }

    private static function window(ResponseInterface $response, string $prefix): ?RateLimitWindow
    {
        $limit = self::int($response, $prefix . 'limit');
        $remaining = self::int($response, $prefix . 'remaining');
        $reset = self::time($response, $prefix . 'reset');

        if ($limit === null && $remaining === null && $reset === null) {
            return null;
        }

        return new RateLimitWindow($limit, $remaining, $reset);
    }

    private static function int(ResponseInterface $response, string $header): ?int
    {
        $value = trim($response->getHeaderLine($header));

        // up to 15 digits: anything longer is not a real count or timestamp, and would not fit an int
        return ctype_digit($value) && strlen($value) <= 15 ? (int) $value : null;
    }

    private static function time(ResponseInterface $response, string $header): ?DateTimeImmutable
    {
        $epoch = self::int($response, $header);

        return $epoch === null
            ? null
            : (new DateTimeImmutable('@' . $epoch))->setTimezone(new DateTimeZone('UTC'));
    }
}
