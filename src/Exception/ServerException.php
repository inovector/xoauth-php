<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Exception;

/**
 * HTTP 5xx: an error on X's side. Usually safe to retry later with backoff.
 */
final class ServerException extends ApiException {}
