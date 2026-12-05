<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Exception;

/**
 * HTTP 402 Payment Required: the Pay-Per-Use credit balance is depleted ("credits-depleted").
 * Requests stay blocked until credits are added at billingUrl().
 */
final class PaymentRequiredException extends ApiException
{
    public function billingUrl(): ?string
    {
        return $this->string('billing_url');
    }
}
