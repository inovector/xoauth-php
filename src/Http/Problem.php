<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Http;

/**
 * X's error payload: RFC 7807 Problem Details ("type", "title", "detail", "status") plus any
 * extension fields X adds, such as "missing_scopes", "billing_url" or "retry_after".
 */
final readonly class Problem
{
    /**
     * @param array<array-key, mixed> $raw    the whole decoded error body
     * @param array<array-key, mixed> $fields the entry the problem was read from: the body itself, or
     *                                        its first "errors" entry
     */
    public function __construct(
        public ?string $type,
        public ?string $title,
        public ?string $detail,
        public ?int $status,
        public array $raw,
        public array $fields = [],
    ) {}

    /**
     * Reads the error from a response body, or null when the body carries no recognizable error.
     *
     * Handles a top-level problem, and an "errors" array whose first entry describes the failure.
     */
    public static function fromResponse(Response $response): ?self
    {
        $json = $response->tryJson();
        if ($json === null) {
            return null;
        }

        if (self::hasProblemFields($json)) {
            return self::fromArray($json, $json);
        }

        $errors = $json['errors'] ?? null;
        if (is_array($errors) && isset($errors[0]) && is_array($errors[0])) {
            $first = $errors[0];
            if (self::hasProblemFields($first)) {
                return self::fromArray($first, $json);
            }
            if (isset($first['message']) && is_string($first['message'])) {
                return self::fromArray(['detail' => $first['message']] + $first, $json);
            }
        }

        return null;
    }

    /**
     * The last segment of a ".../2/problems/<name>" type, e.g. "missing-scopes", whatever the host.
     * Null for "about:blank" and other types.
     */
    public function name(): ?string
    {
        if ($this->type === null) {
            return null;
        }

        $position = strrpos($this->type, '/problems/');

        return $position === false ? null : substr($this->type, $position + strlen('/problems/'));
    }

    /**
     * An extension field of the error, e.g. get('billing_url'). Looks in the entry the problem was
     * read from first, then at the top level of the body.
     */
    public function get(string $key): mixed
    {
        return $this->fields[$key] ?? $this->raw[$key] ?? null;
    }

    /**
     * @param array<array-key, mixed> $json
     */
    private static function hasProblemFields(array $json): bool
    {
        foreach (['type', 'title', 'detail'] as $key) {
            if (isset($json[$key]) && is_string($json[$key])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $fields
     * @param array<array-key, mixed> $raw
     */
    private static function fromArray(array $fields, array $raw): self
    {
        $string = static fn(string $key): ?string => isset($fields[$key]) && is_string($fields[$key]) ? $fields[$key] : null;

        return new self(
            type: $string('type'),
            title: $string('title'),
            detail: $string('detail'),
            status: isset($fields['status']) && is_int($fields['status']) ? $fields['status'] : null,
            raw: $raw,
            fields: $fields,
        );
    }
}
