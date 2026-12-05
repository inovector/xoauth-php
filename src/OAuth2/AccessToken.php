<?php

declare(strict_types=1);

namespace Inovector\XOAuth\OAuth2;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Inovector\XOAuth\Exception\InvalidArgumentException;
use JsonSerializable;
use SensitiveParameter;

/**
 * An OAuth 2.0 user token set, as returned by the code exchange, a refresh or the OAuth 1.0a exchange.
 *
 * X refresh tokens are single-use: after refresh() the old refresh token stops working, so persist
 * the new AccessToken before using it.
 *
 * json_encode(), var_dump() and print_r() show the token with its secrets redacted, so a token never
 * ends up in a log or an API response by accident. Persist it with toArray() / fromArray().
 */
final readonly class AccessToken implements JsonSerializable
{
    /** Longest accepted lifetime, ten years. Larger values from a token response are treated as unknown. */
    private const int MAX_EXPIRES_IN = 315_360_000;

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

        $expiresIn = self::seconds($payload['expires_in'] ?? null);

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
        foreach (['refresh_token' => $refreshToken, 'scope' => $scope, 'token_type' => $tokenType] as $key => $value) {
            if ($value !== null && ! is_string($value)) {
                throw new InvalidArgumentException(sprintf('Token data "%s" must be a string or null, got %s.', $key, get_debug_type($value)));
            }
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
     * The redacted view, for logs and debugging. It cannot be read back: store toArray() instead.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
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

    /**
     * expires_in as whole seconds: an int, an integral float or a digit string, within MAX_EXPIRES_IN.
     */
    private static function seconds(mixed $value): ?int
    {
        if (is_string($value) && ctype_digit($value) && strlen($value) <= 12) {
            $value = (int) $value;
        }

        if (is_float($value) && $value >= 0 && $value <= self::MAX_EXPIRES_IN && floor($value) === $value) {
            $value = (int) $value;
        }

        if (! is_int($value)) {
            return null;
        }

        if ($value < 0 || $value > self::MAX_EXPIRES_IN) {
            return null;
        }

        return $value;
    }

    private static function utc(DateTimeInterface $time): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($time)->setTimezone(new DateTimeZone('UTC'));
    }
}
