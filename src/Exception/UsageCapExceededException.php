<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Exception;

/**
 * HTTP 429 "usage-capped": the monthly usage cap is reached. Waiting minutes will not help;
 * the cap resets with the billing period.
 */
final class UsageCapExceededException extends RateLimitException
{
    public function used(): ?int
    {
        return $this->int('used');
    }

    public function cap(): ?int
    {
        return $this->int('cap');
    }
}
