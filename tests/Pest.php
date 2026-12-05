<?php

declare(strict_types=1);

use Http\Mock\Client as MockClient;
use Inovector\XOAuth\ClientOptions;
use Inovector\XOAuth\Tests\Support\FrozenClock;
use Inovector\XOAuth\XOAuth;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

const TEST_NOW = '2026-12-04T12:00:00+00:00';

function loadFixture(string $path): string
{
    $contents = file_get_contents(__DIR__ . '/Fixtures/' . $path);
    if ($contents === false) {
        throw new RuntimeException("Missing fixture {$path}");
    }

    return $contents;
}

/**
 * @param array<string, string|list<string>> $headers
 */
function jsonResponse(int $status, string $body, array $headers = []): ResponseInterface
{
    return new Response($status, ['Content-Type' => 'application/json'] + $headers, $body);
}

function xoauth(
    MockClient $http,
    ?string $clientId = 'client-id',
    ?string $clientSecret = 'client-secret',
    ?ClientOptions $options = null,
): XOAuth {
    $factory = new Psr17Factory();

    return new XOAuth(
        clientId: $clientId,
        clientSecret: $clientSecret,
        options: $options ?? new ClientOptions(clock: FrozenClock::at(TEST_NOW)),
        httpClient: $http,
        requestFactory: $factory,
        streamFactory: $factory,
    );
}

/**
 * @return array<string, string>
 */
function formParams(RequestInterface $request): array
{
    parse_str((string) $request->getBody(), $params);

    /** @var array<string, string> $params */
    return $params;
}

function lastRequest(MockClient $http): RequestInterface
{
    $request = $http->getLastRequest();
    if (! $request instanceof RequestInterface) {
        throw new RuntimeException('No request was sent.');
    }

    return $request;
}

/**
 * @return array<string, array{value: string, filename: string|null, type: string|null}>
 */
function multipartParts(RequestInterface $request): array
{
    if (preg_match('/boundary=(.+)$/', $request->getHeaderLine('Content-Type'), $m) !== 1) {
        throw new RuntimeException('Not a multipart request.');
    }

    $parts = [];
    foreach (explode('--' . $m[1], (string) $request->getBody()) as $chunk) {
        if ($chunk === '' || str_starts_with($chunk, '--')) {
            continue;
        }
        [$head, $value] = explode("\r\n\r\n", substr($chunk, 2), 2);
        preg_match('/name="([^"]+)"/', $head, $name);
        preg_match('/filename="([^"]*)"/', $head, $filename);
        preg_match('/Content-Type: (\S+)/', $head, $type);
        $parts[$name[1]] = [
            'value' => substr($value, 0, -2),
            'filename' => $filename[1] ?? null,
            'type' => $type[1] ?? null,
        ];
    }

    return $parts;
}

function tempFile(string $contents, string $extension = 'bin'): string
{
    $path = sys_get_temp_dir() . '/xoauth-test-' . bin2hex(random_bytes(6)) . '.' . $extension;
    file_put_contents($path, $contents);
    register_shutdown_function(static fn() => @unlink($path));

    return $path;
}

/**
 * A 1x1 transparent PNG.
 */
function pngBytes(): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
}
