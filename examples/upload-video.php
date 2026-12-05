<?php

declare(strict_types=1);

/*
 * php examples/upload-video.php path/to/video.mp4 "Post text"
 *
 * Uploads in chunks, then polls the processing status the non-blocking way: each check returns
 * immediately and the caller decides when to check again. In a real application each check would
 * be a delayed queue job instead of this loop.
 */

use Inovector\XOAuth\Media\MediaCategory;
use Inovector\XOAuth\Media\MediaSource;

require __DIR__ . '/bootstrap.php';

[, $videoPath, $text] = $argv + [null, null, 'Video posted with inovector/xoauth'];
if ($videoPath === null) {
    fwrite(STDERR, "Usage: php examples/upload-video.php path/to/video.mp4 \"Post text\"\n");
    exit(1);
}

$x = client();
$user = $x->withToken(freshToken($x));

$stream = fopen($videoPath, 'rb');   // any readable stream works: S3, Flysystem, php://temp...
$video = $user->media()->upload(MediaSource::fromResource($stream, 'video/mp4'), MediaCategory::TweetVideo);
fclose($stream);

echo "Uploaded media {$video->id}\n";

while ($video->isProcessing()) {
    $wait = $video->processing?->checkAfterSecs ?? 5;
    echo "Processing ({$video->processing?->progressPercent}%), checking again in {$wait}s\n";
    sleep($wait);
    $video = $user->media()->status($video->id);
}

if ($video->isFailed()) {
    fwrite(STDERR, "X could not process the video.\n");
    exit(1);
}

$post = $user->post('tweets', ['text' => $text, 'media' => ['media_ids' => [$video->id]]]);
echo 'Posted: https://x.com/i/web/status/' . $post->json('data.id') . "\n";
