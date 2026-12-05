<?php

declare(strict_types=1);

namespace Inovector\XOAuth;

use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Inovector\XOAuth\Http\Transport;
use Inovector\XOAuth\OAuth2\OAuth2Client;
use Inovector\XOAuth\Support\SystemClock;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use SensitiveParameter;

/**
 * Entry point of the package. Configure it once and share it: it holds no per-user state.
 *
 * PSR-18 and PSR-17 implementations are discovered when not given (php-http/discovery).
 */
final class XOAuth
{
    public const string VERSION = '1.0.0-dev';

    private readonly ClientOptions $options;

    private readonly Transport $transport;

    private readonly OAuth2Client $oauth2;

    /**
     * @param string|null $clientId     OAuth 2.0 Client ID. Needed for the user authorization flows.
     * @param string|null $clientSecret OAuth 2.0 Client Secret. Leave null for a public client
     *                                  (native or single-page app): client_id is then sent in the body.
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
            $httpClient ?? Psr18ClientDiscovery::find(),
            $requestFactory ?? Psr17FactoryDiscovery::findRequestFactory(),
            $streamFactory ?? Psr17FactoryDiscovery::findStreamFactory(),
            $this->options,
            $this->options->clock ?? new SystemClock(),
        );

        $this->oauth2 = new OAuth2Client($this->transport, $this->options, $clientId, $clientSecret);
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
        return ['options' => $this->options, 'oauth2' => $this->oauth2];
    }
}
