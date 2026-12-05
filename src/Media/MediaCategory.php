<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Media;

/**
 * Where uploaded media will be used. Size and duration limits depend on it.
 *
 * @see https://docs.x.com/x-api/media/quickstart/best-practices
 */
enum MediaCategory: string
{
    case TweetImage = 'tweet_image';
    case TweetGif = 'tweet_gif';
    case TweetVideo = 'tweet_video';
    case AmplifyVideo = 'amplify_video';
    case DmImage = 'dm_image';
    case DmGif = 'dm_gif';
    case DmVideo = 'dm_video';
    case Subtitles = 'subtitles';

    /**
     * Categories that X accepts in a single request (POST /2/media/upload).
     */
    public function supportsSimpleUpload(): bool
    {
        return in_array($this, [self::TweetImage, self::DmImage, self::Subtitles], true);
    }
}
