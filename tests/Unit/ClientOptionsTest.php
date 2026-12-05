<?php

declare(strict_types=1);

use Http\Discovery\Psr18ClientDiscovery;
use Http\Discovery\Strategy\MockClientStrategy;
use Http\Mock\Client as MockClient;
use Inovector\XOAuth\ClientOptions;
use Inovector\XOAuth\Exception\ConfigurationException;
use Inovector\XOAuth\Exception\InvalidArgumentException;
use Inovector\XOAuth\Support\HttpDiscovery;
use Inovector\XOAuth\XOAuth;
use Nyholm\Psr7\Factory\Psr17Factory;

it('has production defaults', function () {
    $options = new ClientOptions();

    expect($options->baseUri)->toBe('https://api.x.com')
        ->and($options->authorizeUri)->toBe('https://x.com/i/oauth2/authorize')
        ->and($options->throwOnError)->toBeTrue()
        ->and($options->userAgent)->toBe('inovector-xoauth/' . XOAuth::VERSION)
        ->and($options->logger)->toBeNull()
        ->and($options->clock)->toBeNull();
});

it('trims a trailing slash from the base URI and keeps a custom user agent', function () {
    $options = new ClientOptions(baseUri: 'https://proxy.test/x/', userAgent: 'my-app/2.0');

    expect($options->baseUri)->toBe('https://proxy.test/x')
        ->and($options->userAgent)->toBe('my-app/2.0');
});

it('rejects URIs that are not absolute http(s) URLs', function (string $baseUri, string $authorizeUri) {
    new ClientOptions(baseUri: $baseUri, authorizeUri: $authorizeUri);
})->with([
    ['api.x.com', 'https://x.com/i/oauth2/authorize'],
    ['ftp://api.x.com', 'https://x.com/i/oauth2/authorize'],
    ['https://api.x.com', '/i/oauth2/authorize'],
    ['https://', 'https://x.com/i/oauth2/authorize'],
])->throws(InvalidArgumentException::class);

it('sends the user agent on every request', function () {
    $http = new MockClient();
    $http->addResponse(jsonResponse(200, loadFixture('oauth2/revoke.json')));

    xoauth($http, options: new ClientOptions(userAgent: 'my-app/2.0'))->oauth2()->revoke('t');

    expect(lastRequest($http)->getHeaderLine('User-Agent'))->toBe('my-app/2.0');
});

describe('HTTP client discovery', function () {
    afterEach(function () {
        HttpDiscovery::fakeInstalled(null);
        Psr18ClientDiscovery::clearCache();
    });

    it('discovers a PSR-18 client and PSR-17 factories when none are given', function () {
        Psr18ClientDiscovery::prependStrategy(MockClientStrategy::class);

        expect(HttpDiscovery::isInstalled())->toBeTrue()
            ->and((new XOAuth('id'))->options())->toBeInstanceOf(ClientOptions::class);
    });

    it('discovers only what was not passed', function () {
        $http = new MockClient();
        $http->addResponse(jsonResponse(200, loadFixture('oauth2/revoke.json')));

        (new XOAuth('id', httpClient: $http))->oauth2()->revoke('t');

        expect(lastRequest($http)->getUri()->getPath())->toBe('/2/oauth2/revoke');
    });

    it('works without php-http/discovery when everything is passed', function () {
        HttpDiscovery::fakeInstalled(false);
        $http = new MockClient();
        $http->addResponse(jsonResponse(200, loadFixture('oauth2/revoke.json')));
        $factory = new Psr17Factory();

        (new XOAuth('id', httpClient: $http, requestFactory: $factory, streamFactory: $factory))->oauth2()->revoke('t');

        expect($http->getRequests())->toHaveCount(1);
    });

    it('explains both ways out when something is missing and php-http/discovery is not installed', function (string $missing) {
        HttpDiscovery::fakeInstalled(false);
        $factory = new Psr17Factory();
        $arguments = ['httpClient' => new MockClient(), 'requestFactory' => $factory, 'streamFactory' => $factory];
        unset($arguments[$missing]);

        try {
            new XOAuth('id', ...$arguments);
            $this->fail('expected ConfigurationException');
        } catch (ConfigurationException $e) {
            expect($e->getMessage())->toContain("No {$missing} was passed")
                ->and($e->getMessage())->toContain('Pass httpClient, requestFactory and streamFactory')
                ->and($e->getMessage())->toContain('composer require php-http/discovery');
        }
    })->with(['httpClient', 'requestFactory', 'streamFactory']);

    it('reports when php-http/discovery finds no implementation', function () {
        $strategies = Psr18ClientDiscovery::getStrategies();
        Psr18ClientDiscovery::setStrategies([]);
        $factory = new Psr17Factory();

        try {
            new XOAuth('id', requestFactory: $factory, streamFactory: $factory);
            $this->fail('expected ConfigurationException');
        } catch (ConfigurationException $e) {
            expect($e->getMessage())->toContain('php-http/discovery found no PSR-18 HTTP client')
                ->and($e->getPrevious())->toBeInstanceOf(Http\Discovery\Exception::class);
        } finally {
            Psr18ClientDiscovery::setStrategies($strategies);
        }
    });
});

it('uses the system clock in UTC by default', function () {
    $http = new MockClient();
    $http->addResponse(jsonResponse(200, loadFixture('oauth2/token.json')));
    $factory = new Nyholm\Psr7\Factory\Psr17Factory();

    $token = (new XOAuth('id', 'secret', httpClient: $http, requestFactory: $factory, streamFactory: $factory))
        ->oauth2()->refresh('r');

    expect($token->expiresAt?->getTimezone()->getName())->toBe('UTC')
        ->and($token->expiresAt?->getTimestamp())->toBeGreaterThan(time() + 7100);
});

it('rejects a base URI with a query, a fragment or the /2 version path', function (string $baseUri) {
    new ClientOptions(baseUri: $baseUri);
})->throws(InvalidArgumentException::class)->with([
    'query' => ['https://api.x.com?a=1'],
    'fragment' => ['https://api.x.com#f'],
    'version path' => ['https://api.x.com/2'],
    'version path with slash' => ['https://proxy.test/x/2/'],
]);
