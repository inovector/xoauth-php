<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Exception;

/**
 * HTTP 401 Unauthorized: the token is missing, invalid, expired or revoked.
 */
final class AuthenticationException extends ApiException {}
