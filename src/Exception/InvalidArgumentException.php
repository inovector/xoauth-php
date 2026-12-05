<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Exception;

/**
 * A method was called with an argument it cannot use. Nothing was sent to X.
 */
final class InvalidArgumentException extends \InvalidArgumentException implements XOAuthException {}
