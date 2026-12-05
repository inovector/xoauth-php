<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Auth;

use Inovector\XOAuth\Exception\InvalidArgumentException;
use Inovector\XOAuth\OAuth2\AccessToken;
use Psr\Http\Message\RequestInterface;
use SensitiveParameter;

/**
 * "Authorization: Bearer <token>" for an OAuth 2.0 user access token or an app-only Bearer token.
 */
final readonly class BearerToken implements Authenticator
{
    private string $header;

    public function __construct(#[SensitiveParameter] AccessToken|string $token)
    {
        $value = $token instanceof AccessToken ? $token->accessToken : $token;

        if ($value === '' || preg_match('/[\x00-\x20\x7F]/', $value) === 1) {
            throw new InvalidArgumentException('The bearer token must be non-empty and contain no whitespace or control characters.');
        }

        $this->header = 'Bearer ' . $value;
    }

    public function authenticate(RequestInterface $request): RequestInterface
    {
        return $request->withHeader('Authorization', $this->header);
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['token' => '[redacted]'];
    }
}
