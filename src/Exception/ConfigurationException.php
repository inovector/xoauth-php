<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Exception;

use LogicException;

/**
 * The client is missing configuration that the called method needs, such as the OAuth 2.0 Client ID.
 */
final class ConfigurationException extends LogicException implements XOAuthException {}
