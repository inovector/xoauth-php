<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Support;

use Closure;
use Http\Discovery\Exception as DiscoveryException;
use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Inovector\XOAuth\Exception\ConfigurationException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Finds a PSR-18 client and PSR-17 factories with php-http/discovery, when it is installed.
 *
 * php-http/discovery is optional: it is a Composer plugin, so requiring it would make every
 * project that installs this package confirm it in allow-plugins.
 *
 * @internal
 */
final class HttpDiscovery
{
    /** Replaces the "is discovery installed?" check in tests. */
    private static ?bool $fakeInstalled = null;

    private function __construct() {}

    /**
     * @throws ConfigurationException
     */
    public static function client(): ClientInterface
    {
        return self::find('httpClient', 'PSR-18 HTTP client', static fn(): ClientInterface => Psr18ClientDiscovery::find());
    }

    /**
     * @throws ConfigurationException
     */
    public static function requestFactory(): RequestFactoryInterface
    {
        return self::find('requestFactory', 'PSR-17 request factory', static fn(): RequestFactoryInterface => Psr17FactoryDiscovery::findRequestFactory());
    }

    /**
     * @throws ConfigurationException
     */
    public static function streamFactory(): StreamFactoryInterface
    {
        return self::find('streamFactory', 'PSR-17 stream factory', static fn(): StreamFactoryInterface => Psr17FactoryDiscovery::findStreamFactory());
    }

    /**
     * Test seam: pretend php-http/discovery is installed (true) or not (false); null restores the real check.
     */
    public static function fakeInstalled(?bool $installed): void
    {
        self::$fakeInstalled = $installed;
    }

    public static function isInstalled(): bool
    {
        return self::$fakeInstalled ?? class_exists(Psr18ClientDiscovery::class);
    }

    /**
     * @template T of object
     *
     * @param Closure(): T $discover
     *
     * @return T
     *
     * @throws ConfigurationException
     */
    private static function find(string $parameter, string $what, Closure $discover): object
    {
        if (! self::isInstalled()) {
            throw new ConfigurationException(sprintf(
                'No %s was passed, and php-http/discovery is not installed to find one. '
                . 'Pass httpClient, requestFactory and streamFactory to the XOAuth constructor, '
                . 'or run "composer require php-http/discovery".',
                $parameter,
            ));
        }

        try {
            return $discover();
        } catch (DiscoveryException $e) {
            throw new ConfigurationException(sprintf(
                'php-http/discovery found no %s. Install one (for example guzzlehttp/guzzle), '
                . 'or pass httpClient, requestFactory and streamFactory to the XOAuth constructor.',
                $what,
            ), 0, $e);
        }
    }
}
