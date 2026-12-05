<?php

declare(strict_types=1);

namespace Inovector\XOAuth\OAuth2;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Inovector\XOAuth\Exception\InvalidArgumentException;
use SensitiveParameter;

/**
 * An OAuth 2.0 user token set, as returned by the code exchange, a refresh or the OAuth 1.0a exchange.
 *
 * X refresh tokens are single-use: after refresh() the old refresh token stops working, so persist
 * the new AccessToken before using it.
 *
 * This class deliberately does not implement JsonSerializable, so a token never ends up in a log
 * or an API response by accident. Persist it with toArray() / fromArray().
 */
final readonly class AccessToken
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        #[SensitiveParameter]
        public string $accessToken,
        #[SensitiveParameter]
        public ?string $refreshToken = null,
        public ?DateTimeImmutable $expiresAt = null,
        public array $scopes = [],
        public string $tokenType = 'bearer',
    ) {
        if ($accessToken === '') {
            throw new InvalidArgumentException('The access token must not be empty.');
        }
    }

    /**
     * Builds a token from the JSON of X's token endpoint.
     *
     * @param array<array-key, mixed> $payload
     *
     * @throws InvalidArgumentException when the payload has no access_token
     */
    public static function fromTokenResponse(array $payload, DateTimeInterface $now): self
    {
        $accessToken = $payload['access_token'] ?? null;
        if (! is_string($accessToken) || $accessToken === '') {
            throw new InvalidArgumentException('The token response has no access_token.');
        }

        $expiresIn = $payload['expires_in'] ?? null;
        $expiresIn = is_int($expiresIn) || (is_string($expiresIn) && ctype_digit($expiresIn)) ? (int) $expiresIn : null;

        $refreshToken = $payload['refresh_token'] ?? null;
        $scope = $payload['scope'] ?? '';
        $tokenType = $payload['token_type'] ?? 'bearer';

        return new self(
            accessToken: $accessToken,
            refreshToken: is_string($refreshToken) && $refreshToken !== '' ? $refreshToken : null,
            expiresAt: $expiresIn === null ? null : self::utc($now)->setTimestamp($now->getTimestamp() + $expiresIn),
            scopes: is_string($scope) ? Scope::normalize(explode(' ', $scope)) : [],
            tokenType: is_string($tokenType) && $tokenType !== '' ? $tokenType : 'bearer',
        );
    }

    /**
     * True when the token has expired, or will within $leewaySeconds.
     * A token without a known expiry is never reported as expired.
     */
    public function isExpired(int $leewaySeconds = 0, ?DateTimeInterface $now = null): bool
    {
        if ($this->expiresAt === null) {
            return false;
        }

        $now = $now === null ? new DateTimeImmutable('now', new DateTimeZone('UTC')) : self::utc($now);

        return $now->getTimestamp() + $leewaySeconds >= $this->expiresAt->getTimestamp();
    }

    public function hasRefreshToken(): bool
    {
        return $this->refreshToken !== null;
    }

    public function hasScope(Scope|string $scope): bool
    {
        return in_array($scope instanceof Scope ? $scope->value : $scope, $this->scopes, true);
    }

    /**
     * A plain array for storage. Contains secrets: store it encrypted.
     *
     * @return array{access_token: string, refresh_token: string|null, expires_at: int|null, scope: string, token_type: string}
     */
    public function toArray(): array
    {
        return [
            'access_token' => $this->accessToken,
            'refresh_token' => $this->refreshToken,
            'expires_at' => $this->expiresAt?->getTimestamp(),
            'scope' => implode(' ', $this->scopes),
            'token_type' => $this->tokenType,
        ];
    }

    /**
     * @param array<array-key, mixed> $data as produced by toArray()
     */
    public static function fromArray(array $data): self
    {
        $accessToken = $data['access_token'] ?? null;
        if (! is_string($accessToken) || $accessToken === '') {
            throw new InvalidArgumentException('Token data has no access_token.');
        }

        $refreshToken = $data['refresh_token'] ?? null;
        $expiresAt = $data['expires_at'] ?? null;
        $scope = $data['scope'] ?? '';
        $tokenType = $data['token_type'] ?? 'bearer';

        if ($expiresAt !== null && ! is_int($expiresAt)) {
            throw new InvalidArgumentException('Token data "expires_at" must be a Unix timestamp or null.');
        }

        return new self(
            accessToken: $accessToken,
            refreshToken: is_string($refreshToken) && $refreshToken !== '' ? $refreshToken : null,
            expiresAt: $expiresAt === null ? null : (new DateTimeImmutable('@' . $expiresAt))->setTimezone(new DateTimeZone('UTC')),
            scopes: is_string($scope) ? Scope::normalize(explode(' ', $scope)) : [],
            tokenType: is_string($tokenType) && $tokenType !== '' ? $tokenType : 'bearer',
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'accessToken' => '[redacted]',
            'refreshToken' => $this->refreshToken === null ? null : '[redacted]',
            'expiresAt' => $this->expiresAt?->format(DateTimeInterface::ATOM),
            'scopes' => $this->scopes,
            'tokenType' => $this->tokenType,
        ];
    }

    private static function utc(DateTimeInterface $time): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($time)->setTimezone(new DateTimeZone('UTC'));
    }
}
