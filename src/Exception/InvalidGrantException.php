<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Exception;

/**
 * X rejected the grant itself: the authorization code, refresh token or OAuth 1.0a token is
 * invalid, already used, revoked or expired, or was issued to another app.
 *
 * Retrying will not help. The user has to authorize your app again.
 *
 * Thrown for the OAuth "invalid_grant" error on any grant, and for "invalid_request" on a
 * refresh, because X reports a reused or revoked refresh token that way.
 */
final class InvalidGrantException extends OAuthException {}
