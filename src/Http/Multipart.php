<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Http;

use Inovector\XOAuth\Body;

/**
 * Builds a multipart/form-data body with text fields and one file part.
 *
 * @internal
 */
final class Multipart
{
    private function __construct() {}

    /**
     * @param array<string, string> $fields
     */
    public static function body(array $fields, string $fileField, string $fileContents, string $filename, string $mimeType): Body
    {
        $boundary = 'xoauth-' . bin2hex(random_bytes(16));
        $parts = '';

        foreach ($fields as $name => $value) {
            $parts .= "--{$boundary}\r\n"
                . 'Content-Disposition: form-data; name="' . self::quote($name) . "\"\r\n\r\n"
                . $value . "\r\n";
        }

        $parts .= "--{$boundary}\r\n"
            . 'Content-Disposition: form-data; name="' . self::quote($fileField) . '"; filename="' . self::quote($filename) . "\"\r\n"
            . "Content-Type: {$mimeType}\r\n\r\n"
            . $fileContents . "\r\n"
            . "--{$boundary}--\r\n";

        return Body::raw('multipart/form-data; boundary=' . $boundary, $parts);
    }

    private static function quote(string $value): string
    {
        return str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], $value);
    }
}
