<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Exception;

use Inovector\XOAuth\Http\Problem;
use Inovector\XOAuth\Http\Response;
use RuntimeException;

/**
 * X answered an API request with a non-2xx status.
 *
 * Catch a subclass for a specific case, or this class for all of them. The full response,
 * including the request that produced it, is always available.
 */
class ApiException extends RuntimeException implements XOAuthException
{
    final public function __construct(private readonly Response $response)
    {
        $problem = $response->problem();
        $request = $response->request();

        parent::__construct(sprintf(
            'X API error (HTTP %d%s) on %s %s%s',
            $response->status(),
            ($label = $problem?->name() ?? $problem?->title) !== null ? ' ' . $label : '',
            $request->getMethod(),
            $request->getUri()->getPath(),
            ($detail = $problem?->detail) !== null && $detail !== '' ? ': ' . $detail : '',
        ), $response->status());
    }

    /**
     * Picks the exception class for a failed response.
     */
    public static function fromResponse(Response $response): self
    {
        $status = $response->status();

        return match (true) {
            $status === 429 && $response->problem()?->name() === 'usage-capped' => new UsageCapExceededException($response),
            $status === 429 => new RateLimitException($response),
            $status === 400 => new BadRequestException($response),
            $status === 401 => new AuthenticationException($response),
            $status === 402 => new PaymentRequiredException($response),
            $status === 403 => new ForbiddenException($response),
            $status === 404 => new NotFoundException($response),
            $status === 409 => new ConflictException($response),
            $status >= 500 => new ServerException($response),
            default => new self($response),
        };
    }

    public function response(): Response
    {
        return $this->response;
    }

    public function status(): int
    {
        return $this->response->status();
    }

    /**
     * X's error payload, or null when the body held none (e.g. an HTML error page from a proxy).
     */
    public function problem(): ?Problem
    {
        return $this->response->problem();
    }

    /**
     * Shortcut for problem()->name(), e.g. "missing-scopes" or "client-forbidden".
     */
    public function problemType(): ?string
    {
        return $this->problem()?->name();
    }

    /**
     * X's x-request-id, to quote when contacting X support.
     */
    public function requestId(): ?string
    {
        return $this->response->requestId();
    }

    /**
     * @return list<string>
     */
    protected function stringList(string $key): array
    {
        $value = $this->problem()?->get($key);

        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    protected function int(string $key): ?int
    {
        $value = $this->problem()?->get($key);

        return is_int($value) ? $value : null;
    }

    protected function string(string $key): ?string
    {
        $value = $this->problem()?->get($key);

        return is_string($value) ? $value : null;
    }
}
