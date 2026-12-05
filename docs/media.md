# Media upload

Uploading media requires a **user token with the `media.write` scope**. App-only Bearer tokens can't upload.

```php
use Inovector\XOAuth\Media\MediaCategory;
use Inovector\XOAuth\Media\MediaSource;

$media = $x->withToken($token)->media();

$image = $media->upload(MediaSource::fromPath('/tmp/photo.jpg'), MediaCategory::TweetImage);

$x->withToken($token)->post('tweets', [
    'text' => 'Look',
    'media' => ['media_ids' => [$image->id]],
]);
```

A Post can carry up to 4 images, or 1 GIF, or 1 video.

## Sources

`MediaSource` reads the content in chunks, so a large video never sits in memory whole.

| Source | How | Notes |
|---|---|---|
| Local file | `MediaSource::fromPath($path, ?$mimeType)` | The MIME type is detected with `ext-fileinfo` when omitted. `.srt` maps to `text/srt` and `.vtt` to `text/vtt`. |
| PHP stream | `MediaSource::fromResource($resource, $mimeType, ?$size)` | `fopen()`, a Flysystem `readStream()`, an S3 stream wrapper. Read from its current position and **not closed** by the package. |
| PSR-7 stream | `MediaSource::fromStream($stream, $mimeType, ?$size)` | An HTTP response body, for example. Read from its current position. |
| Stream of unknown size | `MediaSource::spool($resourceOrStream, $mimeType)` | Copies to `php://temp` (memory up to 2 MB, then a temporary file) to learn the size. |

X needs the total size before the upload starts:
- For files and seekable streams, it is detected.
- For non-seekable streams, pass `size:` yourself, for example from your storage's metadata, or use `spool()`.

If the stream ends before `size` bytes, the upload stops with `MediaReadException`. If it is longer, only the first `size` bytes are uploaded.

A stream that has no data yet, such as a non-blocking pipe or a slow network stream, is waited for, up to PHP's `default_socket_timeout`. If it stays silent longer, the upload stops with `MediaReadException`.

A `MediaSource` is read once. To upload the same content again, create a new one.

### From remote storage (S3, Flysystem)

```php
$stream = $filesystem->readStream('videos/launch.mp4');
$size = $filesystem->fileSize('videos/launch.mp4');

$video = $media->upload(MediaSource::fromResource($stream, 'video/mp4', size: $size), MediaCategory::TweetVideo);
fclose($stream);
```

## Categories and limits

| Category | Use | Default limit |
|---|---|---|
| `TweetImage` | Image on a Post (JPG, PNG, GIF, WEBP) | 5 MB |
| `TweetGif` | Animated GIF on a Post | 15 MB |
| `TweetVideo` | Video on a Post | 8 GB, 20 minutes |
| `AmplifyVideo` | Amplify video | as for video |
| `DmImage`, `DmGif`, `DmVideo` | Direct Messages | 5 MB, 15 MB, 512 MB |
| `Subtitles` | SRT or VTT subtitle file | |

Limits are higher for X Premium users. They depend on the **authenticated user**, not on your API plan. X enforces them; the package doesn't duplicate the checks.

## How `upload()` sends the file

- **Images and subtitles up to 5 MB** go in one multipart request to `POST /2/media/upload`.
- **Everything else** goes as a chunked upload:
  1. `initialize` (JSON)
  2. one `append` per chunk, as raw bytes in multipart (no base64)
  3. `finalize`

  Chunks are 4 MiB by default. Peak memory stays at a few times the chunk size, whatever the file size.

To pick the strategy yourself:

```php
$media->uploadSimple($source, MediaCategory::TweetImage);          // whole file in one request
$media->uploadChunked($source, MediaCategory::TweetVideo, chunkSize: 8_000_000, shared: false);
```

Both `upload()` and `uploadChunked()` accept `additionalOwners`: a list of user IDs that may also attach this media.

## Processing (videos and GIFs)

After the upload, X processes videos and GIFs asynchronously. `upload()` returns as soon as X has the file and **never blocks** waiting for processing:

```php
$video = $media->upload($source, MediaCategory::TweetVideo);

$video->isReady();        // true when there is nothing to wait for
$video->isProcessing();   // pending or in_progress
$video->isFailed();
$video->processing?->checkAfterSecs;   // when X suggests checking again
$video->processing?->progressPercent;
```

Attach the media to a Post only once `isReady()` is true. To check again later:

```php
$video = $media->status($video->id);
```

### In a queue worker (recommended)

Don't sleep in a worker. Schedule the next check instead:

```php
final class PublishVideoPost
{
    public function handle(): void
    {
        $video = $this->media->status($this->mediaId);

        if ($video->isFailed()) {
            $this->fail('X could not process the video');
            return;
        }

        if ($video->isProcessing()) {
            $this->release($video->processing?->checkAfterSecs ?? 5);   // re-queue with a delay
            return;
        }

        $this->x->withToken($this->token)->post('tweets', ['text' => $this->text, 'media' => ['media_ids' => [$video->id]]]);
    }
}
```

### Blocking (scripts and CLI)

`waitUntilProcessed()` is an explicit opt-in that polls and **sleeps** until processing finishes:

```php
use Inovector\XOAuth\Exception\MediaProcessingException;

try {
    $video = $media->waitUntilProcessed($video, maxWaitSeconds: 600);
} catch (MediaProcessingException $e) {
    $e->timedOut();   // true: still processing after 600 s of waiting; false: X reported a failure
    $e->media();      // last known state
}
```

It sleeps for `check_after_secs` between polls. `maxWaitSeconds` caps the total time spent sleeping: when X suggests waiting longer than what is left, it waits what is left and checks one last time.

## Alt text

```php
$media->setAltText($image->id, 'Two cats sharing one sunbeam');
```

X allows up to 1000 characters.

## Subtitles

```php
$subs = $media->upload(MediaSource::fromPath('/tmp/en.srt'), MediaCategory::Subtitles);
$media->addSubtitles($video->id, $subs->id, languageCode: 'EN', displayName: 'English');

$media->deleteSubtitles($video->id, languageCode: 'EN');
```

Pass `amplifyVideo: true` if the video was uploaded as `AmplifyVideo`.

## Resumable uploads across jobs

The individual steps are public, so you can spread a long upload over several jobs:

```php
$session = $media->initialize(totalBytes: $size, mimeType: 'video/mp4', category: MediaCategory::TweetVideo);
// store $session->id; the session expires after $session->expiresAfterSecs

$media->append($session->id, segmentIndex: 0, chunk: $firstChunk);
$media->append($session->id, segmentIndex: 1, chunk: $secondChunk);
// ...

$result = $media->finalize($session->id);
```

Segments are numbered from 0. X accepts up to 10,000 segments of up to 8 MB each.

## Errors

- `ApiException` subclasses for HTTP errors. Typical cases:
  - `ForbiddenException` with `missingScopes()` containing `media.write`
  - `ForbiddenException` with type `unsupported-authentication`, for an app-only token
  - `BadRequestException` for an unsupported format
- `MediaReadException` when the source can't be read or is shorter than its size
- `MediaProcessingException` from `waitUntilProcessed()`
- `UnexpectedResponseException` if X answers without a media ID
