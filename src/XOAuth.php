<?php

declare(strict_types=1);

namespace Inovector\XOAuth;

use Inovector\XOAuth\Auth\Authenticator;
use Inovector\XOAuth\Auth\BearerToken;
use Inovector\XOAuth\Exception\ApiException;
use Inovector\XOAuth\Exception\ConfigurationException;
use Inovector\XOAuth\Exception\InvalidArgumentException;
use Inovector\XOAuth\Exception\TransportException;
use Inovector\XOAuth\Http\Response;
use Inovector\XOAuth\Http\Transport;
use Inovector\XOAuth\Http\UriResolver;
use Inovector\XOAuth\Media\MediaUploader;
use Inovector\XOAuth\OAuth2\AccessToken;
use Inovector\XOAuth\OAuth2\OAuth2Client;
use Inovector\XOAuth\Support\HttpDiscovery;
use Inovector\XOAuth\Support\SystemClock;
use InvalidArgumentException as SplInvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use SensitiveParameter;

/**
 * Entry point of the package.
 *
 * Configure it once and share it. withToken() derives a client for one user or app token; the
 * derived client shares the HTTP client and settings, and the original is never modified.
 *
 * Pass a PSR-18 client and PSR-17 factories. When one is not passed, it is found with
 * php-http/discovery if that is installed; otherwise the constructor throws ConfigurationException.
 */
final class XOAuth
{
    public const string VERSION = '0.2.0';

    private readonly ClientOptions $options;

    private readonly Transport $transport;

    private readonly OAuth2Client $oauth2;

    private ?Authenticator $authenticator = null;

    /**
     * @param string|null $clientId     OAuth 2.0 Client ID. Needed for the user authorization flows.
     * @param string|null $clientSecret OAuth 2.0 Client Secret. Leave null for a public client
     *                                  (native or single-page app): client_id is then sent in the body.
     *
     * @throws ConfigurationException when an HTTP client or factory is not passed and cannot be discovered
     */
    public function __construct(
        ?string $clientId = null,
        #[SensitiveParameter]
        ?string $clientSecret = null,
        ?ClientOptions $options = null,
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
    ) {
        $this->options = $options ?? new ClientOptions();

        $this->transport = Transport::fromOptions(
            $httpClient ?? HttpDiscovery::client(),
            $requestFactory ?? HttpDiscovery::requestFactory(),
            $streamFactory ?? HttpDiscovery::streamFactory(),
            $this->options,
            $this->options->clock ?? new SystemClock(),
        );

        $this->oauth2 = new OAuth2Client($this->transport, $this->options, $clientId, $clientSecret);
    }

    /**
     * A client that sends "Authorization: Bearer <token>": an OAuth 2.0 user access token
     * (AccessToken or its string) or an app-only Bearer token.
     *
     * Refreshing is up to you: check $token->isExpired() and call oauth2()->refresh() first.
     */
    public function withToken(#[SensitiveParameter] AccessToken|string $token): self
    {
        return $this->withAuthenticator(new BearerToken($token));
    }

    /**
     * A client that authenticates requests with your own Authenticator.
     */
    public function withAuthenticator(Authenticator $authenticator): self
    {
        $clone = clone $this;
        $clone->authenticator = $authenticator;

        return $clone;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @throws ApiException       for a non-2xx response, unless throwOnError is false
     * @throws TransportException
     */
    public function get(string $path, array $query = []): Response
    {
        return $this->request('GET', $path, $query);
    }

    /**
     * @param array<array-key, mixed>|Body|null $body  an array is sent as JSON
     * @param array<string, mixed>              $query
     *
     * @throws ApiException       for a non-2xx response, unless throwOnError is false
     * @throws TransportException
     */
    public function post(string $path, array|Body|null $body = null, array $query = []): Response
    {
        return $this->request('POST', $path, $query, $body);
    }

    /**
     * @param array<array-key, mixed>|Body|null $body  an array is sent as JSON
     * @param array<string, mixed>              $query
     *
     * @throws ApiException       for a non-2xx response, unless throwOnError is false
     * @throws TransportException
     */
    public function put(string $path, array|Body|null $body = null, array $query = []): Response
    {
        return $this->request('PUT', $path, $query, $body);
    }

    /**
     * Query parameters come second, as with get(). The few X endpoints that take a DELETE body
     * (e.g. media/subtitles) need the named argument: delete('media/subtitles', body: [...]).
     *
     * @param array<string, mixed>              $query
     * @param array<array-key, mixed>|Body|null $body  an array is sent as JSON
     *
     * @throws ApiException       for a non-2xx response, unless throwOnError is false
     * @throws TransportException
     */
    public function delete(string $path, array $query = [], array|Body|null $body = null): Response
    {
        return $this->request('DELETE', $path, $query, $body);
    }

    /**
     * Sends any request to the X API.
     *
     * $path is relative to {baseUri}/2/ ("users/me" and "/2/users/me" are the same). An absolute
     * URL is accepted only on the configured API host.
     *
     * @param array<string, mixed>              $query   null values are left out, booleans become
     *                                                   "true"/"false", lists are joined with commas
     * @param array<array-key, mixed>|Body|null $body    an array is sent as JSON
     * @param array<string, string>             $headers extra headers; Authorization is always set
     *                                                   by the authenticator
     *
     * @throws ApiException             for a non-2xx response, unless throwOnError is false
     * @throws TransportException
     * @throws ConfigurationException   when no token was set with withToken()
     * @throws InvalidArgumentException
     */
    public function request(
        string $method,
        string $path,
        array $query = [],
        array|Body|null $body = null,
        array $headers = [],
    ): Response {
        $authenticator = $this->authenticator
            ?? throw new ConfigurationException('No credentials: call withToken() (or withAuthenticator()) to get a client that can call the API.');

        $method = strtoupper($method);
        if (preg_match('/^[A-Z]+$/', $method) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid HTTP method "%s".', $method));
        }
        if ($body !== null && in_array($method, ['GET', 'HEAD'], true)) {
            throw new InvalidArgumentException(sprintf('A %s request cannot have a body; use the query parameters.', $method));
        }

        $request = $this->transport->createRequest($method, UriResolver::resolve($this->options->baseUri, $path, $query));

        try {
            foreach ($headers as $name => $value) {
                $request = $request->withHeader((string) $name, $value);
            }

            if ($body !== null) {
                $body = is_array($body) ? Body::json($body) : $body;
                $request = $this->transport->withBody($request, $body->contentType, $body->encode());
            }
        } catch (SplInvalidArgumentException $e) {
            throw $e instanceof InvalidArgumentException ? $e : new InvalidArgumentException('Invalid request header: ' . $e->getMessage(), 0, $e);
        }

        $response = $this->transport->send($authenticator->authenticate($request));

        if ($this->options->throwOnError && ! $response->isSuccessful()) {
            throw ApiException::fromResponse($response);
        }

        return $response;
    }

    /**
     * Media upload, processing status, alt text and subtitles, with this client's token.
     */
    public function media(): MediaUploader
    {
        return new MediaUploader($this);
    }

    /**
     * OAuth 2.0 flows: authorization URL, code exchange, refresh, revoke, app-only tokens.
     */
    public function oauth2(): OAuth2Client
    {
        return $this->oauth2;
    }

    public function options(): ClientOptions
    {
        return $this->options;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['options' => $this->options, 'oauth2' => $this->oauth2, 'authenticator' => $this->authenticator];
    }
}
