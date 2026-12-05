<?php

declare(strict_types=1);

namespace Inovector\XOAuth;

use Inovector\XOAuth\Exception\InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Immutable settings for an XOAuth client. Every argument has a production-ready default.
 */
final readonly class ClientOptions
{
    public const string DEFAULT_BASE_URI = 'https://api.x.com';

    public const string DEFAULT_AUTHORIZE_URI = 'https://x.com/i/oauth2/authorize';

    public string $baseUri;

    public string $userAgent;

    /**
     * @param string               $baseUri       API host, without a trailing path. Override only for proxies or tests.
     * @param string               $authorizeUri  Where users are sent to authorize your app.
     * @param bool                 $throwOnError  Throw a typed exception for non-2xx API responses. When false, the
     *                                            Response is returned and you check $response->status() yourself.
     * @param string|null          $userAgent     Defaults to "inovector-xoauth/<version>".
     * @param LoggerInterface|null $logger        Receives one debug entry per request: method, URL without query,
     *                                            status, duration and x-request-id. Never headers, bodies or tokens.
     * @param ClockInterface|null  $clock         Used to compute token expiry. Defaults to the system clock (UTC).
     */
    public function __construct(
        string $baseUri = self::DEFAULT_BASE_URI,
        public string $authorizeUri = self::DEFAULT_AUTHORIZE_URI,
        public bool $throwOnError = true,
        ?string $userAgent = null,
        public ?LoggerInterface $logger = null,
        public ?ClockInterface $clock = null,
    ) {
        foreach (['baseUri' => $baseUri, 'authorizeUri' => $authorizeUri] as $name => $uri) {
            $scheme = parse_url($uri, PHP_URL_SCHEME);
            if (! is_string($scheme) || ! in_array(strtolower($scheme), ['https', 'http'], true) || parse_url($uri, PHP_URL_HOST) === null) {
                throw new InvalidArgumentException(sprintf('%s must be an absolute http(s) URL, got "%s".', $name, $uri));
            }
        }

        if (parse_url($baseUri, PHP_URL_QUERY) !== null || parse_url($baseUri, PHP_URL_FRAGMENT) !== null) {
            throw new InvalidArgumentException(sprintf('baseUri must not have a query or fragment, got "%s".', $baseUri));
        }
        if (preg_match('#/2/?$#', (string) parse_url($baseUri, PHP_URL_PATH)) === 1) {
            throw new InvalidArgumentException(sprintf('baseUri is the host only, without "/2": paths already start with it. Got "%s".', $baseUri));
        }

        $this->baseUri = rtrim($baseUri, '/');
        $this->userAgent = $userAgent ?? 'inovector-xoauth/' . XOAuth::VERSION;
    }
}
