<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Exception;

/**
 * HTTP 400 Bad Request: an invalid or missing parameter. problem()->detail says which.
 */
final class BadRequestException extends ApiException {}
