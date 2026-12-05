<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Http;

use Inovector\XOAuth\Exception\InvalidArgumentException;

/**
 * Turns the path given to get()/post()/... into an absolute URL on the API host.
 *
 * - "users/me", "/users/me", "2/users/me" and "/2/users/me" all resolve to {base}/2/users/me
 * - an absolute URL is accepted only on the configured API host, so credentials are never sent elsewhere
 * - a query string already in the path is kept; $query is appended to it
 *
 * @internal
 */
final class UriResolver
{
    private function __construct() {}

    /**
     * @param array<array-key, mixed> $query
     */
    public static function resolve(string $baseUri, string $path, array $query): string
    {
        $path = trim($path);
        if ($path === '') {
            throw new InvalidArgumentException('The API path must not be empty.');
        }

        $fragment = strpos($path, '#');
        if ($fragment !== false) {
            $path = substr($path, 0, $fragment);
        }

        [$path, $existingQuery] = array_pad(explode('?', $path, 2), 2, '');

        $url = self::url($baseUri, $path);

        $queryString = http_build_query(Params::encode($query), '', '&', PHP_QUERY_RFC3986);
        $queryString = implode('&', array_filter([$existingQuery, $queryString], static fn(string $part): bool => $part !== ''));

        return $queryString === '' ? $url : "{$url}?{$queryString}";
    }

    private static function url(string $baseUri, string $path): string
    {
        if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $path) === 1) {
            self::assertSameApi($baseUri, $path);

            return $path;
        }

        $relative = ltrim($path, '/');

        if ($relative === '2' || str_starts_with($relative, '2/')) {
            return "{$baseUri}/{$relative}";
        }

        return "{$baseUri}/2/{$relative}";
    }

    /**
     * @param array<string, int|string> $parts from parse_url()
     */
    private static function port(array $parts): ?int
    {
        $port = $parts['port'] ?? null;
        $default = match (strtolower((string) ($parts['scheme'] ?? ''))) {
            'https' => 443,
            'http' => 80,
            default => null,
        };

        return $port === null || $port === $default ? null : (int) $port;
    }

    private static function assertSameApi(string $baseUri, string $url): void
    {
        $base = parse_url($baseUri);
        $target = parse_url($url);

        $same = is_array($base) && is_array($target)
            && strtolower($base['scheme'] ?? '') === strtolower($target['scheme'] ?? '')
            && strtolower($base['host'] ?? '') === strtolower($target['host'] ?? '')
            && self::port($base) === self::port($target)
            && ! isset($target['user'])
            && str_starts_with($target['path'] ?? '/', rtrim($base['path'] ?? '', '/') . '/')
            && ! in_array('..', explode('/', rawurldecode($target['path'] ?? '')), true);

        if (! $same) {
            throw new InvalidArgumentException(sprintf(
                'Absolute URLs must point at the configured API (%s); refusing to send credentials to "%s".',
                $baseUri,
                preg_replace('/\?.*$/s', '', $url),
            ));
        }
    }
}
