<?php

declare(strict_types=1);

namespace Inovector\XOAuth;

use Inovector\XOAuth\Exception\InvalidArgumentException;
use Inovector\XOAuth\Http\Params;
use JsonException;

/**
 * A request body. Passing a plain array to post(), put() or delete() is the same as Body::json().
 */
final readonly class Body
{
    /**
     * @param array<array-key, mixed> $data
     */
    private function __construct(
        public string $contentType,
        public array $data,
        private ?string $content = null,
    ) {}

    /**
     * A JSON body. An empty array is sent as {}.
     *
     * @param array<array-key, mixed> $data
     */
    public static function json(array $data): self
    {
        return new self('application/json', $data);
    }

    /**
     * An application/x-www-form-urlencoded body. Values follow the query rules: booleans become
     * "true"/"false", lists are joined with commas and null values are left out.
     *
     * @param array<string, mixed> $data
     */
    public static function form(array $data): self
    {
        return new self('application/x-www-form-urlencoded', $data);
    }

    /**
     * A body sent exactly as given, with your own Content-Type (e.g. a multipart body you built).
     */
    public static function raw(string $contentType, string $content): self
    {
        if (trim($contentType) === '') {
            throw new InvalidArgumentException('A raw body needs a Content-Type.');
        }

        return new self($contentType, [], $content);
    }

    /**
     * The bytes sent on the wire.
     */
    public function encode(): string
    {
        if ($this->content !== null) {
            return $this->content;
        }

        if ($this->contentType === 'application/x-www-form-urlencoded') {
            return http_build_query(Params::encode($this->data, 'body'), '', '&', PHP_QUERY_RFC1738);
        }

        if ($this->data === []) {
            return '{}';
        }

        try {
            return json_encode(
                $this->data,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (JsonException $e) {
            throw new InvalidArgumentException('The request body cannot be encoded as JSON: ' . $e->getMessage(), 0, $e);
        }
    }
}
