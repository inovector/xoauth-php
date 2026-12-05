<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Exception;

use DateTimeImmutable;
use DateTimeZone;

/**
 * HTTP 429: a rate limit was hit. Wait retryAfter() seconds before retrying.
 *
 * window() and scope() say which limit blocked the request: "1s", "15m" or "24h", per "app" or "user".
 */
class RateLimitException extends ApiException
{
    /**
     * Seconds to wait: the retry-after header, or the body's retry_after.
     */
    public function retryAfter(): ?int
    {
        return $this->response()->rateLimit()->retryAfter ?? $this->int('retry_after');
    }

    /**
     * When the blocking window resets: the body's reset, or the x-rate-limit-reset header.
     */
    public function resetAt(): ?DateTimeImmutable
    {
        $reset = $this->int('reset');

        return $reset !== null
            ? (new DateTimeImmutable('@' . $reset))->setTimezone(new DateTimeZone('UTC'))
            : $this->response()->rateLimit()->resetAt;
    }

    /**
     * "1s", "15m" or "24h", when X says.
     */
    public function window(): ?string
    {
        return $this->string('limit_window');
    }

    /**
     * "app" or "user", when X says.
     */
    public function scope(): ?string
    {
        return $this->string('limit_scope');
    }
}
