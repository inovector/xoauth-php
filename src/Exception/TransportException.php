<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Exception;

use Inovector\XOAuth\Http\Transport;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * The HTTP client could not complete the request (DNS, connection, TLS, timeout...).
 * No response from X is available.
 */
final class TransportException extends RuntimeException implements XOAuthException
{
    public function __construct(
        private readonly RequestInterface $request,
        ClientExceptionInterface $previous,
    ) {
        parent::__construct(
            sprintf(
                '%s %s failed: %s',
                $request->getMethod(),
                (string) $request->getUri()->withQuery('')->withFragment('')->withUserInfo(''),
                Transport::redact($previous->getMessage()),
            ),
            0,
            $previous,
        );
    }

    /**
     * The request that failed. For OAuth endpoints, a copy without the Authorization header and body.
     */
    public function request(): RequestInterface
    {
        return $this->request;
    }
}
