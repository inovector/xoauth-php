<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Http;

use Inovector\XOAuth\Exception\UnexpectedResponseException;
use JsonException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use stdClass;

/**
 * A response from X, together with the request that produced it.
 *
 * The body is decoded lazily, once, on first access. Large integers (IDs) are kept as strings.
 */
final class Response
{
    /** @var array<array-key, mixed>|null */
    private ?array $json = null;

    private ?RateLimit $rateLimit = null;

    private bool $problemParsed = false;

    private ?Problem $problem = null;

    private ?string $body = null;

    public function __construct(
        private readonly RequestInterface $request,
        private readonly ResponseInterface $response,
    ) {}

    public function status(): int
    {
        return $this->response->getStatusCode();
    }

    public function isSuccessful(): bool
    {
        return $this->status() >= 200 && $this->status() < 300;
    }

    /**
     * @return array<string, list<string>> header name => values, as the PSR-7 response holds them
     */
    public function headers(): array
    {
        /** @var array<string, list<string>> */
        return $this->response->getHeaders();
    }

    /**
     * The header's value (multiple values joined with ", "), or null when it is absent.
     */
    public function header(string $name): ?string
    {
        return $this->response->hasHeader($name) ? $this->response->getHeaderLine($name) : null;
    }

    /**
     * The raw body. Read once and kept, so a non-seekable stream can be read again.
     */
    public function body(): string
    {
        return $this->body ??= (string) $this->response->getBody();
    }

    /**
     * The decoded JSON body as an array, or one value from it by dot path ("data.id", "errors.0.title").
     *
     * An empty body decodes to []. A missing path returns $default.
     *
     * @throws UnexpectedResponseException when the body is not valid JSON
     */
    public function json(?string $path = null, mixed $default = null): mixed
    {
        $json = $this->json ??= $this->decode();

        if ($path === null) {
            return $json;
        }

        $value = $json;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * The decoded JSON body as objects. An empty body decodes to an empty object.
     *
     * @throws UnexpectedResponseException when the body is not valid JSON or is not a JSON object
     */
    public function object(): stdClass
    {
        $body = $this->body();
        if (trim($body) === '') {
            return new stdClass();
        }

        try {
            $decoded = json_decode($body, false, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new UnexpectedResponseException('X returned a body that is not valid JSON.', $this, $e);
        }

        if (! $decoded instanceof stdClass) {
            throw new UnexpectedResponseException('X returned JSON that is not an object.', $this);
        }

        return $decoded;
    }

    /**
     * Shortcut for json('data'): the primary payload of an X API v2 response.
     */
    public function data(): mixed
    {
        return $this->json('data');
    }

    /**
     * The "errors" array X includes for partial failures, also on HTTP 200. Empty when there are none.
     *
     * @return list<array<array-key, mixed>>
     */
    public function errors(): array
    {
        $errors = $this->json('errors', []);
        if (! is_array($errors)) {
            return [];
        }

        return array_values(array_filter($errors, is_array(...)));
    }

    /**
     * X's error payload (Problem Details), or null when the body holds no error.
     * Useful with throwOnError: false; exceptions expose the same object.
     */
    public function problem(): ?Problem
    {
        if (! $this->problemParsed) {
            $this->problem = $this->isSuccessful() ? null : Problem::fromResponse($this);
            $this->problemParsed = true;
        }

        return $this->problem;
    }

    public function rateLimit(): RateLimit
    {
        return $this->rateLimit ??= RateLimit::fromResponse($this->response);
    }

    /**
     * X's x-request-id, worth logging and quoting in support requests.
     */
    public function requestId(): ?string
    {
        return $this->header('x-request-id');
    }

    public function request(): RequestInterface
    {
        return $this->request;
    }

    public function psrResponse(): ResponseInterface
    {
        return $this->response;
    }

    /**
     * Keeps credentials out of var_dump() and print_r(): the request carries the Authorization header.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'request' => $this->request->getMethod() . ' ' . (string) $this->request->getUri()->withQuery('')->withUserInfo(''),
            'status' => $this->status(),
            'requestId' => $this->requestId(),
        ];
    }

    /**
     * Decodes the body without throwing: null when it is not a JSON object or array.
     *
     * @internal used where a failed response must not raise a second error
     *
     * @return array<array-key, mixed>|null
     */
    public function tryJson(): ?array
    {
        try {
            $json = $this->json();
        } catch (UnexpectedResponseException) {
            return null;
        }

        return is_array($json) ? $json : null;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decode(): array
    {
        $body = $this->body();
        if (trim($body) === '') {
            return [];
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new UnexpectedResponseException('X returned a body that is not valid JSON.', $this, $e);
        }

        if (! is_array($decoded)) {
            throw new UnexpectedResponseException('X returned JSON that is not an object or an array.', $this);
        }

        return $decoded;
    }
}
