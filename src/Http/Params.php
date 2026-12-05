<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Http;

use BackedEnum;
use Inovector\XOAuth\Exception\InvalidArgumentException;
use Stringable;

/**
 * Encodes query and form parameters the way X expects them.
 *
 * @internal
 */
final class Params
{
    private function __construct() {}

    /**
     * - null values and empty lists are left out
     * - booleans become "true" / "false"
     * - lists of scalars are joined with commas ("tweet.fields" => ["created_at", "author_id"])
     * - backed enums use their value, Stringable objects their string
     *
     * @param array<array-key, mixed> $params
     *
     * @return array<string, string>
     */
    public static function encode(array $params, string $context = 'query'): array
    {
        $encoded = [];

        foreach ($params as $name => $value) {
            if ($value === null || $value === []) {
                continue;
            }

            if (is_array($value)) {
                if (! array_is_list($value)) {
                    throw new InvalidArgumentException(sprintf('The %s parameter "%s" must be a scalar or a list of scalars.', $context, $name));
                }
                $encoded[(string) $name] = implode(',', array_map(
                    static fn(mixed $item): string => self::scalar($item, (string) $name, $context),
                    $value,
                ));

                continue;
            }

            $encoded[(string) $name] = self::scalar($value, (string) $name, $context);
        }

        return $encoded;
    }

    private static function scalar(mixed $value, string $name, string $context): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_string($value), is_int($value), is_float($value) => (string) $value,
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof Stringable => (string) $value,
            default => throw new InvalidArgumentException(sprintf('The %s parameter "%s" has an unsupported value of type %s.', $context, $name, get_debug_type($value))),
        };
    }
}
