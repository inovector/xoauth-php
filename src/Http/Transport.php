<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Http;

use Inovector\XOAuth\ClientOptions;
use Inovector\XOAuth\Exception\TransportException;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends requests through the PSR-18 client, logs them without secrets and wraps the result.
 *
 * @internal
 */
final class Transport
{
    public function __construct(
        private readonly ClientInterface $client,
        private readonly RequestFactoryInterface $requestFactory,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly string $userAgent,
        private readonly ClockInterface $clock,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    public static function fromOptions(
        ClientInterface $client,
        RequestFactoryInterface $requestFactory,
        StreamFactoryInterface $streamFactory,
        ClientOptions $options,
        ClockInterface $clock,
    ): self {
        return new self($client, $requestFactory, $streamFactory, $options->userAgent, $clock, $options->logger);
    }

    public function clock(): ClockInterface
    {
        return $this->clock;
    }

    public function createRequest(string $method, string $uri): RequestInterface
    {
        return $this->requestFactory
            ->createRequest($method, $uri)
            ->withHeader('User-Agent', $this->userAgent)
            ->withHeader('Accept', 'application/json');
    }

    /**
     * @param array<string, string> $params
     */
    public function createFormRequest(string $method, string $uri, array $params): RequestInterface
    {
        return $this->createRequest($method, $uri)
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($this->streamFactory->createStream(http_build_query($params, '', '&', PHP_QUERY_RFC1738)));
    }

    public function withBody(RequestInterface $request, string $contentType, string $body): RequestInterface
    {
        return $request
            ->withHeader('Content-Type', $contentType)
            ->withBody($this->streamFactory->createStream($body));
    }

    /**
     * @param bool $sensitive the request carries client credentials or tokens in its headers or body
     *                        (OAuth endpoints): the Response and any exception keep a copy without them
     *
     * @throws TransportException
     */
    public function send(RequestInterface $request, bool $sensitive = false): Response
    {
        $started = hrtime(true);

        try {
            $psrResponse = $this->client->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            $this->logger?->warning('X API request failed', [
                'method' => $request->getMethod(),
                'url' => self::safeUrl($request),
                'error' => self::redact($e->getMessage()),
            ]);

            throw new TransportException($sensitive ? $this->redacted($request) : $request, $e);
        }

        $this->logger?->debug('X API request', [
            'method' => $request->getMethod(),
            'url' => self::safeUrl($request),
            'status' => $psrResponse->getStatusCode(),
            'duration_ms' => intdiv(hrtime(true) - $started, 1_000_000),
            'request_id' => $psrResponse->getHeaderLine('x-request-id'),
        ]);

        return new Response($sensitive ? $this->redacted($request) : $request, $psrResponse);
    }

    /**
     * Removes query strings and user info from URLs inside a message, e.g. a PSR-18 client's error.
     */
    public static function redact(string $message): string
    {
        return (string) preg_replace(
            ['#(\b[a-z][a-z0-9+.\-]*://)[^/\s@]*@#i', '#(\b[a-z][a-z0-9+.\-]*://[^\s?\#]*)\?[^\s\#]*#i'],
            ['$1', '$1'],
            $message,
        );
    }

    private function redacted(RequestInterface $request): RequestInterface
    {
        return $request
            ->withoutHeader('Authorization')
            ->withBody($this->streamFactory->createStream(''));
    }

    /**
     * Scheme, host and path only: query strings can carry tokens, so they are never logged.
     */
    private static function safeUrl(RequestInterface $request): string
    {
        return (string) $request->getUri()->withQuery('')->withFragment('')->withUserInfo('');
    }
}
