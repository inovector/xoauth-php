<?php

declare(strict_types=1);

namespace Inovector\XOAuth\OAuth2;

use Inovector\XOAuth\Exception\InvalidArgumentException;

/**
 * PKCE (RFC 7636) and state helpers. Randomness comes from random_bytes(), a CSPRNG.
 */
final class Pkce
{
    public const int DEFAULT_VERIFIER_LENGTH = 64;

    public const int MIN_VERIFIER_LENGTH = 43;

    public const int MAX_VERIFIER_LENGTH = 128;

    private function __construct() {}

    /**
     * A code verifier of $length characters from the base64url alphabet, which is a subset of
     * RFC 7636's unreserved characters [A-Z a-z 0-9 - . _ ~]. 64 characters carry 384 bits of entropy.
     */
    public static function generateVerifier(int $length = self::DEFAULT_VERIFIER_LENGTH): string
    {
        if ($length < self::MIN_VERIFIER_LENGTH || $length > self::MAX_VERIFIER_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'A PKCE code verifier must be %d to %d characters long, %d requested.',
                self::MIN_VERIFIER_LENGTH,
                self::MAX_VERIFIER_LENGTH,
                $length,
            ));
        }

        return substr(self::base64Url(random_bytes((int) ceil($length * 3 / 4))), 0, $length);
    }

    /**
     * The S256 code challenge: BASE64URL(SHA256(verifier)), without padding.
     */
    public static function challenge(string $verifier): string
    {
        if (! self::isValidVerifier($verifier)) {
            throw new InvalidArgumentException(
                'A PKCE code verifier must be 43 to 128 characters from [A-Z a-z 0-9 - . _ ~].',
            );
        }

        return self::base64Url(hash('sha256', $verifier, true));
    }

    public static function isValidVerifier(string $verifier): bool
    {
        return preg_match('/^[A-Za-z0-9\-._~]{43,128}$/D', $verifier) === 1;
    }

    /**
     * An unguessable value for the OAuth "state" parameter (256 bits, base64url).
     */
    public static function generateState(): string
    {
        return self::base64Url(random_bytes(32));
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
