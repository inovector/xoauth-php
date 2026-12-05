<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Exception;

use Inovector\XOAuth\Http\Response;
use RuntimeException;

/**
 * An OAuth endpoint (token, revoke, app-only token) rejected the request.
 *
 * error() holds X's machine-readable error code, such as "invalid_request", "invalid_scope" or
 * "rate_limited". errorDescription() holds the human-readable text when X sends one.
 */
class OAuthException extends RuntimeException implements XOAuthException
{
    final public function __construct(
        private readonly string $error,
        private readonly ?string $errorDescription,
        private readonly Response $response,
    ) {
        parent::__construct(sprintf(
            'X OAuth error (HTTP %d) %s%s',
            $response->status(),
            $error,
            $errorDescription !== null && $errorDescription !== '' ? ': ' . $errorDescription : '',
        ), $response->status());
    }

    public function error(): string
    {
        return $this->error;
    }

    public function errorDescription(): ?string
    {
        return $this->errorDescription;
    }

    public function status(): int
    {
        return $this->response->status();
    }

    public function response(): Response
    {
        return $this->response;
    }

    /**
     * True when retrying the same request later can succeed: HTTP 429 or 5xx.
     */
    public function isTemporary(): bool
    {
        return $this->status() === 429 || $this->status() >= 500;
    }
}
