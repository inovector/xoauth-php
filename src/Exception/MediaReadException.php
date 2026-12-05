<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Exception;

use RuntimeException;

/**
 * The media content could not be read, or ended before its declared size.
 */
final class MediaReadException extends RuntimeException implements XOAuthException {}
