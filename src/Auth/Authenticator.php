<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Auth;

use Psr\Http\Message\RequestInterface;

/**
 * Adds credentials to an outgoing API request.
 *
 * The package ships BearerToken. Implement this interface to plug in another scheme; the request
 * is fully built (URI, headers, body) when authenticate() is called, and is sent as returned.
 */
interface Authenticator
{
    public function authenticate(RequestInterface $request): RequestInterface;
}
