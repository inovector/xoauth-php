<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Media;

use finfo;
use Inovector\XOAuth\Exception\InvalidArgumentException;
use Inovector\XOAuth\Exception\MediaReadException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/**
 * Media to upload: a local file, a PHP stream resource or a PSR-7 stream.
 *
 * The content is read in chunks, so a large video never sits in memory whole. X needs the total
 * size up front: it is detected for files and seekable streams, and must be passed otherwise
 * (or use spool() to copy the stream to a temporary file first).
 *
 * A source is read once. Create a new one to upload the same content again.
 */
final class MediaSource
{
    /** @var resource|null */
    private $resource;

    private bool $consumed = false;

    /** True when the stream was opened by spool() and is closed with the source. */
    private bool $ownsStream = false;

    /**
     * @param resource|StreamInterface|null $stream null for a file path, opened on first read
     */
    private function __construct(
        private readonly mixed $stream,
        public readonly int $size,
        public readonly string $mimeType,
        private readonly ?string $path = null,
    ) {
        if ($size < 1) {
            throw new InvalidArgumentException('Media must not be empty.');
        }
        if (preg_match('#^[\w.+-]+/[\w.+-]+$#D', $mimeType) !== 1) {
            throw new InvalidArgumentException(sprintf('"%s" is not a valid MIME type.', $mimeType));
        }
    }

    /**
     * A local file. The MIME type is detected with ext-fileinfo when not given.
     */
    public static function fromPath(string $path, ?string $mimeType = null): self
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException(sprintf('"%s" is not a readable file.', $path));
        }

        $size = filesize($path);
        if ($size === false) {
            throw new InvalidArgumentException(sprintf('Cannot read the size of "%s".', $path));
        }

        return new self(null, $size, $mimeType ?? self::detectMimeType($path), $path);
    }

    /**
     * A PHP stream resource (fopen(), a Flysystem readStream(), php://temp...). It is read from its
     * current position and is not closed. $size defaults to the remaining bytes of a seekable stream.
     *
     * @param resource $resource
     */
    public static function fromResource(mixed $resource, string $mimeType, ?int $size = null): self
    {
        if (! is_resource($resource) || get_resource_type($resource) !== 'stream') {
            throw new InvalidArgumentException('Expected an open stream resource.');
        }

        $meta = stream_get_meta_data($resource);
        if (! str_contains($meta['mode'], 'r') && ! str_contains($meta['mode'], '+')) {
            throw new InvalidArgumentException('The stream resource is not readable.');
        }

        if ($size === null) {
            $stat = fstat($resource);
            $position = ftell($resource);
            if (! $meta['seekable'] || $stat === false || $position === false || ! isset($stat['size'])) {
                throw new InvalidArgumentException('The stream size is unknown: pass $size, or use MediaSource::spool().');
            }
            $size = $stat['size'] - $position;
            if ($size < 0) {
                throw new InvalidArgumentException('The stream is positioned past its end.');
            }
        }

        return new self($resource, $size, $mimeType);
    }

    /**
     * A PSR-7 stream. It is read from its current position and is not closed.
     */
    public static function fromStream(StreamInterface $stream, string $mimeType, ?int $size = null): self
    {
        if (! $stream->isReadable()) {
            throw new InvalidArgumentException('The stream is not readable.');
        }

        if ($size === null) {
            $total = $stream->getSize();
            if ($total === null || ($total === 0 && ! $stream->isSeekable())) {
                throw new InvalidArgumentException('The stream size is unknown: pass $size, or use MediaSource::spool().');
            }
            $size = $total - $stream->tell();
        }

        return new self($stream, $size, $mimeType);
    }

    /**
     * Copies a stream of unknown size to php://temp (memory up to 2 MB, then a temporary file) to
     * learn its size. Use it only when the size cannot be known otherwise.
     *
     * @param resource|StreamInterface $stream
     */
    public static function spool(mixed $stream, string $mimeType): self
    {
        $temp = fopen('php://temp', 'w+b');
        if ($temp === false) {
            throw new MediaReadException('Cannot open a temporary stream.');
        }

        if (! $stream instanceof StreamInterface && ! is_resource($stream)) {
            fclose($temp);
            throw new InvalidArgumentException('Expected a stream resource or a PSR-7 stream.');
        }

        try {
            while (($chunk = self::readFrom($stream, 1024 * 1024)) !== '') {
                if (fwrite($temp, $chunk) !== strlen($chunk)) {
                    throw new MediaReadException('Cannot write to the temporary stream: is the disk full?');
                }
            }
            rewind($temp);

            $source = self::fromResource($temp, $mimeType);
        } catch (Throwable $e) {
            fclose($temp);
            throw $e;
        }
        $source->ownsStream = true;

        return $source;
    }

    /**
     * Reads the next chunk: exactly $length bytes, fewer only for the last chunk, '' at the end.
     *
     * @internal
     *
     * @throws MediaReadException when the content ends before $size bytes or cannot be read
     */
    public function read(int $length, int $offset): string
    {
        $remaining = $this->size - $offset;
        if ($remaining <= 0) {
            return '';
        }

        $length = min($length, $remaining);
        $buffer = '';

        while (strlen($buffer) < $length) {
            $chunk = $this->readRaw($length - strlen($buffer));
            if ($chunk === '') {
                throw new MediaReadException(sprintf(
                    'The media ended after %d of %d bytes.',
                    $offset + strlen($buffer),
                    $this->size,
                ));
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    /**
     * Reads the whole content. Used for single-request uploads of small files only.
     *
     * @internal
     */
    public function contents(): string
    {
        return $this->read($this->size, 0);
    }

    /**
     * @internal
     */
    public function markConsumed(): void
    {
        if ($this->consumed) {
            throw new InvalidArgumentException('This media source was already uploaded; create a new one.');
        }
        $this->consumed = true;
    }

    /**
     * @internal
     */
    public function close(): void
    {
        if ($this->resource !== null) {
            fclose($this->resource);
            $this->resource = null;
        }
        if ($this->ownsStream && is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    public function filename(): string
    {
        return $this->path !== null ? basename($this->path) : 'media';
    }

    private function readRaw(int $length): string
    {
        return self::readFrom($this->stream ?? $this->open(), $length);
    }

    /**
     * Reads up to $length bytes, '' only at the end of the stream. A stream with no data yet
     * (non-blocking, or a slow network) is waited for, up to default_socket_timeout seconds.
     *
     * @param resource|StreamInterface $stream
     *
     * @throws MediaReadException when the stream cannot be read or stays silent too long
     */
    private static function readFrom(mixed $stream, int $length): string
    {
        $length = max(1, $length);
        $deadline = null;

        while (true) {
            [$chunk, $ended] = $stream instanceof StreamInterface
                ? self::readFromStream($stream, $length)
                : self::readFromResource($stream, $length);

            if ($chunk !== '' || $ended) {
                return $chunk;
            }

            // No data yet, but not the end either: wait for more.
            $deadline ??= microtime(true) + max(1, (int) ini_get('default_socket_timeout'));
            if (microtime(true) >= $deadline) {
                throw new MediaReadException('Timed out waiting for the media stream to send data.');
            }
            usleep(10_000);
        }
    }

    /**
     * @return array{0: string, 1: bool} the bytes read, and whether the stream has ended
     */
    private static function readFromStream(StreamInterface $stream, int $length): array
    {
        try {
            $chunk = $stream->read($length);

            return [$chunk, $chunk === '' && $stream->eof()];
        } catch (RuntimeException $e) {
            throw new MediaReadException("Cannot read the media: {$e->getMessage()}", 0, $e);
        }
    }

    /**
     * @param resource      $stream
     * @param int<1, max>   $length
     *
     * @return array{0: string, 1: bool} the bytes read, and whether the stream has ended
     */
    private static function readFromResource(mixed $stream, int $length): array
    {
        if (! is_resource($stream)) {
            throw new MediaReadException('Cannot read the media: the stream was closed.');
        }

        if (feof($stream)) {
            return ['', true];
        }

        $chunk = fread($stream, $length);

        if ($chunk === false) {
            throw new MediaReadException('Cannot read the media.');
        }

        if ($chunk === '' && stream_get_meta_data($stream)['timed_out']) {
            throw new MediaReadException('Timed out reading the media.');
        }

        return [$chunk, $chunk === '' && feof($stream)];
    }

    /**
     * @return resource
     */
    private function open()
    {
        if ($this->resource === null) {
            $handle = $this->path !== null && is_file($this->path) && is_readable($this->path) ? fopen($this->path, 'rb') : false;
            if ($handle === false) {
                throw new MediaReadException(sprintf('Cannot open "%s".', (string) $this->path));
            }
            $this->resource = $handle;
        }

        return $this->resource;
    }

    private static function detectMimeType(string $path): string
    {
        // finfo reports subtitles as text/plain or application/x-subrip; X expects these.
        $byExtension = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'srt' => 'text/srt',
            'vtt' => 'text/vtt',
            default => null,
        };
        if ($byExtension !== null) {
            return $byExtension;
        }

        if (! function_exists('finfo_open')) {
            throw new InvalidArgumentException('Pass $mimeType: ext-fileinfo is not available to detect it.');
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        if (! is_string($mime) || $mime === '' || $mime === 'application/octet-stream') {
            throw new InvalidArgumentException(sprintf('Cannot detect the MIME type of "%s"; pass $mimeType.', $path));
        }

        return $mime;
    }

    public function __destruct()
    {
        $this->close();
    }
}
