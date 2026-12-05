<?php

declare(strict_types=1);

use Inovector\XOAuth\Exception\InvalidArgumentException;
use Inovector\XOAuth\Exception\MediaReadException;
use Inovector\XOAuth\Media\MediaSource;
use Nyholm\Psr7\Stream;

function nonSeekable(string $contents)
{
    $handle = popen('printf %s ' . escapeshellarg($contents), 'r');
    if ($handle === false) {
        throw new RuntimeException('popen failed');
    }

    return $handle;
}

it('reads a file and detects its MIME type', function () {
    $source = MediaSource::fromPath(tempFile(pngBytes(), 'png'));

    expect($source->size)->toBe(strlen(pngBytes()))
        ->and($source->mimeType)->toBe('image/png')
        ->and($source->filename())->toEndWith('.png')
        ->and($source->contents())->toBe(pngBytes());
});

it('maps subtitle files to the MIME types X expects', function (string $extension, string $mime) {
    expect(MediaSource::fromPath(tempFile("1\n00:00:01,000 --> 00:00:02,000\nHello\n", $extension))->mimeType)->toBe($mime);
})->with([['srt', 'text/srt'], ['vtt', 'text/vtt']]);

it('accepts an explicit MIME type', function () {
    expect(MediaSource::fromPath(tempFile('data'), 'video/mp4')->mimeType)->toBe('video/mp4');
});

it('cannot detect the MIME type of unknown binary data', function () {
    MediaSource::fromPath(tempFile("\x00\x01\x02\x03"));
})->throws(InvalidArgumentException::class, 'pass $mimeType');

it('rejects missing files, directories, empty files and bad MIME types', function (Closure $make) {
    $make();
})->with([
    'missing' => [fn() => MediaSource::fromPath('/nonexistent/file.png', 'image/png')],
    'directory' => [fn() => MediaSource::fromPath(sys_get_temp_dir(), 'image/png')],
    'empty' => [fn() => MediaSource::fromPath(tempFile(''), 'image/png')],
    'bad mime' => [fn() => MediaSource::fromPath(tempFile('x'), 'not a mime')],
])->throws(InvalidArgumentException::class);

it('reads in chunks of the requested size', function () {
    $source = MediaSource::fromPath(tempFile('abcdefghij'), 'video/mp4');

    expect($source->read(4, 0))->toBe('abcd')
        ->and($source->read(4, 4))->toBe('efgh')
        ->and($source->read(4, 8))->toBe('ij')
        ->and($source->read(4, 10))->toBe('');
});

it('reads a seekable resource from its current position', function () {
    $handle = fopen('php://temp', 'w+b');
    fwrite($handle, 'skip-these-bytes');
    fseek($handle, 5);

    $source = MediaSource::fromResource($handle, 'video/mp4');

    expect($source->size)->toBe(11)
        ->and($source->contents())->toBe('these-bytes');

    $source->close();
    expect(is_resource($handle))->toBeTrue();
});

it('needs the size of a non-seekable resource', function () {
    MediaSource::fromResource(nonSeekable('abc'), 'video/mp4');
})->throws(InvalidArgumentException::class, 'MediaSource::spool()');

it('reads a non-seekable resource with a given size, across short reads', function () {
    $source = MediaSource::fromResource(nonSeekable('hello world'), 'video/mp4', 11);

    expect($source->read(6, 0) . $source->read(6, 6))->toBe('hello world');
});

it('fails when the content is shorter than declared', function () {
    $source = MediaSource::fromResource(nonSeekable('short'), 'video/mp4', 10);

    $source->read(10, 0);
})->throws(MediaReadException::class, 'ended after 5 of 10 bytes');

it('rejects things that are not readable streams', function (mixed $resource) {
    MediaSource::fromResource($resource, 'video/mp4', 1);
})->with([
    'string' => ['/tmp/file'],
    'write-only' => [fn() => fopen('php://output', 'w')],
])->throws(InvalidArgumentException::class);

it('reads a PSR-7 stream from its position', function () {
    $stream = Stream::create('0123456789');
    $stream->seek(2);

    $source = MediaSource::fromStream($stream, 'video/mp4');

    expect($source->size)->toBe(8)
        ->and($source->read(5, 0))->toBe('23456')
        ->and($source->read(5, 5))->toBe('789');
});

it('needs the size of a PSR-7 stream of unknown size', function () {
    MediaSource::fromStream(Stream::create(nonSeekable('abc')), 'video/mp4');
})->throws(InvalidArgumentException::class, 'MediaSource::spool()');

it('accepts an explicit size for a PSR-7 stream of unknown size', function () {
    $source = MediaSource::fromStream(Stream::create(nonSeekable('abcdef')), 'video/mp4', 6);

    expect($source->contents())->toBe('abcdef');
});

it('rejects an unreadable PSR-7 stream', function () {
    $stream = Stream::create(fopen('php://output', 'w'));

    MediaSource::fromStream($stream, 'video/mp4', 1);
})->throws(InvalidArgumentException::class, 'not readable');

it('spools streams of unknown size', function (Closure $stream) {
    $source = MediaSource::spool($stream(), 'video/mp4');

    expect($source->size)->toBe(11)
        ->and($source->contents())->toBe('hello world');
})->with([
    'resource' => [fn() => nonSeekable('hello world')],
    'psr-7' => [fn() => Stream::create(nonSeekable('hello world'))],
]);

it('rejects spooling something that is not a stream', function () {
    MediaSource::spool('hello', 'video/mp4');
})->throws(InvalidArgumentException::class);

it('can be uploaded only once', function () {
    $source = MediaSource::fromPath(tempFile('x'), 'image/png');
    $source->markConsumed();

    $source->markConsumed();
})->throws(InvalidArgumentException::class, 'already uploaded');

it('reports a file that disappears before it is read', function () {
    $path = tempFile('data');
    $source = MediaSource::fromPath($path, 'image/png');
    unlink($path);

    $source->contents();
})->throws(MediaReadException::class, 'Cannot open');

/**
 * A non-blocking pipe that sends "abc", pauses, then sends "def".
 *
 * @return array{0: resource, 1: resource} the pipe and the process
 */
function slowNonBlockingPipe(): array
{
    $process = proc_open(
        [PHP_BINARY, '-r', 'echo "abc"; flush(); usleep(300000); echo "def";'],
        [1 => ['pipe', 'w']],
        $pipes,
    );
    if (! is_resource($process)) {
        throw new RuntimeException('Cannot start the helper process.');
    }
    stream_set_blocking($pipes[1], false);

    return [$pipes[1], $process];
}

it('waits for a non-blocking stream instead of treating a pause as the end', function () {
    [$pipe, $process] = slowNonBlockingPipe();

    $source = MediaSource::fromResource($pipe, 'video/mp4', size: 6);

    expect($source->read(6, 0))->toBe('abcdef');
    proc_close($process);
});

it('spools a non-blocking stream completely', function () {
    [$pipe, $process] = slowNonBlockingPipe();

    $source = MediaSource::spool($pipe, 'video/mp4');

    expect($source->size)->toBe(6)
        ->and($source->contents())->toBe('abcdef');
    proc_close($process);
});

it('reports a stream that stays silent past the socket timeout', function () {
    $process = proc_open([PHP_BINARY, '-r', 'sleep(3);'], [1 => ['pipe', 'w']], $pipes);
    stream_set_blocking($pipes[1], false);
    $previous = ini_set('default_socket_timeout', '1');

    try {
        MediaSource::fromResource($pipes[1], 'video/mp4', size: 6)->read(6, 0);
    } finally {
        ini_set('default_socket_timeout', (string) $previous);
        proc_terminate($process);
        proc_close($process);
    }
})->throws(MediaReadException::class, 'Timed out');

it('closes the temporary stream of a spooled source', function () {
    $source = MediaSource::spool(Stream::create('hello'), 'video/mp4');
    $temp = (fn() => $this->stream)->call($source);

    $source->close();

    expect(is_resource($temp))->toBeFalse();
});

it('rejects a MIME type with a trailing newline', function () {
    MediaSource::fromPath(tempFile('x'), "image/png\n");
})->throws(InvalidArgumentException::class, 'not a valid MIME type');

it('reports a resource closed before it is read', function () {
    $handle = fopen('php://memory', 'r+');
    fwrite($handle, 'hello');
    rewind($handle);
    $source = MediaSource::fromResource($handle, 'video/mp4');
    fclose($handle);

    $source->read(5, 0);
})->throws(MediaReadException::class, 'the stream was closed');

it('reports a PSR-7 stream that fails to read', function () {
    $stream = Stream::create('hello');
    $source = MediaSource::fromStream($stream, 'video/mp4');
    $stream->detach();

    $source->read(5, 0);
})->throws(MediaReadException::class, 'Cannot read the media');

it('rejects a resource positioned past its end', function () {
    $handle = fopen('php://memory', 'r+');
    fwrite($handle, 'hello');
    fseek($handle, 10);

    MediaSource::fromResource($handle, 'video/mp4');
})->throws(InvalidArgumentException::class, 'past its end');
