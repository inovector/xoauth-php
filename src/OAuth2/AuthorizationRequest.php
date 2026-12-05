<?php

declare(strict_types=1);

namespace Inovector\XOAuth\OAuth2;

use Inovector\XOAuth\Exception\InvalidArgumentException;
use SensitiveParameter;

/**
 * A started authorization: the URL to send the user to, plus what the callback needs to finish.
 *
 * Store it server-side (e.g. in the session) with toArray() and restore it with fromArray().
 * The code verifier is a secret: never put it in the URL, a cookie the browser can read or logs.
 */
final readonly class AuthorizationRequest
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public string $url,
        public string $state,
        #[SensitiveParameter]
        public string $codeVerifier,
        public string $redirectUri,
        public array $scopes,
    ) {}

    /**
     * Compares the "state" query parameter X sent back to the callback, in constant time.
     */
    public function stateMatches(mixed $state): bool
    {
        return is_string($state) && $state !== '' && hash_equals($this->state, $state);
    }

    /**
     * @return array{url: string, state: string, code_verifier: string, redirect_uri: string, scopes: list<string>}
     */
    public function toArray(): array
    {
        return [
            'url' => $this->url,
            'state' => $this->state,
            'code_verifier' => $this->codeVerifier,
            'redirect_uri' => $this->redirectUri,
            'scopes' => $this->scopes,
        ];
    }

    /**
     * @param array<array-key, mixed> $data as produced by toArray()
     */
    public static function fromArray(array $data): self
    {
        foreach (['url', 'state', 'code_verifier', 'redirect_uri'] as $key) {
            if (! isset($data[$key]) || ! is_string($data[$key]) || $data[$key] === '') {
                throw new InvalidArgumentException(sprintf('Authorization request data is missing "%s".', $key));
            }
        }

        $scopes = $data['scopes'] ?? [];
        if (! is_array($scopes)) {
            throw new InvalidArgumentException('Authorization request "scopes" must be a list of strings.');
        }

        /** @var string $url */
        $url = $data['url'];
        /** @var string $state */
        $state = $data['state'];
        /** @var string $verifier */
        $verifier = $data['code_verifier'];
        /** @var string $redirectUri */
        $redirectUri = $data['redirect_uri'];

        return new self($url, $state, $verifier, $redirectUri, Scope::normalize(array_filter($scopes, is_string(...))));
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'url' => $this->url,
            'state' => $this->state,
            'codeVerifier' => '[redacted]',
            'redirectUri' => $this->redirectUri,
            'scopes' => $this->scopes,
        ];
    }
}
