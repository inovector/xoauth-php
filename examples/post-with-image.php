<?php

declare(strict_types=1);

/*
 * php examples/post-with-image.php path/to/image.jpg "Post text" ["Alt text"]
 */

use Inovector\XOAuth\Exception\ApiException;
use Inovector\XOAuth\Media\MediaCategory;
use Inovector\XOAuth\Media\MediaSource;

require __DIR__ . '/bootstrap.php';

[, $imagePath, $text, $altText] = $argv + [null, null, 'Posted with inovector/xoauth', null];
if ($imagePath === null) {
    fwrite(STDERR, "Usage: php examples/post-with-image.php path/to/image.jpg \"Post text\" [\"Alt text\"]\n");
    exit(1);
}

$x = client();
$user = $x->withToken(freshToken($x));

try {
    $image = $user->media()->upload(MediaSource::fromPath($imagePath), MediaCategory::TweetImage);
    echo "Uploaded media {$image->id}\n";

    if ($altText !== null) {
        $user->media()->setAltText($image->id, $altText);
    }

    $post = $user->post('tweets', ['text' => $text, 'media' => ['media_ids' => [$image->id]]]);

    echo 'Posted: https://x.com/i/web/status/' . $post->json('data.id') . "\n";
    echo 'Rate limit remaining: ' . ($post->rateLimit()->remaining ?? 'n/a') . "\n";
} catch (ApiException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    fwrite(STDERR, 'x-request-id: ' . ($e->requestId() ?? 'n/a') . "\n");
    exit(1);
}
