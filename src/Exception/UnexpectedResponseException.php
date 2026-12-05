<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Exception;

use Inovector\XOAuth\Http\Response;
use RuntimeException;
use Throwable;

/**
 * X answered, but not in a shape this package understands (invalid JSON, a missing required field...).
 */
final class UnexpectedResponseException extends RuntimeException implements XOAuthException
{
    public function __construct(
        string $message,
        private readonly Response $response,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function response(): Response
    {
        return $this->response;
    }
}
