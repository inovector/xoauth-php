<?php

declare(strict_types=1);

namespace Inovector\XOAuth\OAuth2;

use Inovector\XOAuth\Exception\InvalidArgumentException;

/**
 * OAuth 2.0 scopes documented by X.
 *
 * Methods that take scopes also accept plain strings, so a scope X adds later works without
 * waiting for a release of this package.
 *
 * @see https://docs.x.com/fundamentals/authentication/oauth-2-0/authorization-code
 */
enum Scope: string
{
    case TweetRead = 'tweet.read';
    case TweetWrite = 'tweet.write';
    case TweetModerateWrite = 'tweet.moderate.write';
    case UsersEmail = 'users.email';
    case UsersRead = 'users.read';
    case FollowsRead = 'follows.read';
    case FollowsWrite = 'follows.write';
    case OfflineAccess = 'offline.access';
    case SpaceRead = 'space.read';
    case MuteRead = 'mute.read';
    case MuteWrite = 'mute.write';
    case LikeRead = 'like.read';
    case LikeWrite = 'like.write';
    case ListRead = 'list.read';
    case ListWrite = 'list.write';
    case BlockRead = 'block.read';
    case BlockWrite = 'block.write';
    case BookmarkRead = 'bookmark.read';
    case BookmarkWrite = 'bookmark.write';
    case DmRead = 'dm.read';
    case DmWrite = 'dm.write';
    case MediaWrite = 'media.write';
    case BroadcastRead = 'broadcast.read';
    case BroadcastWrite = 'broadcast.write';

    /** Granted by the OAuth 1.0a token exchange to apps with read permission. */
    case TimelineRead = 'timeline.read';

    /** Granted by the OAuth 1.0a token exchange to apps with Ads API access. */
    case AdsRead = 'ads.read';

    /** Granted by the OAuth 1.0a token exchange to apps with Ads API access. */
    case AdsWrite = 'ads.write';

    /**
     * @param iterable<mixed> $scopes Scope cases or strings; a string may hold several space-separated scopes
     *
     * @return list<string> unique, non-empty scope strings in the order given
     *
     * @throws InvalidArgumentException for a value that is neither a Scope nor a string
     */
    public static function normalize(iterable $scopes): array
    {
        $result = [];
        foreach ($scopes as $scope) {
            if (! $scope instanceof self && ! is_string($scope)) {
                throw new InvalidArgumentException(sprintf('A scope must be a Scope or a string, got %s.', get_debug_type($scope)));
            }

            $values = $scope instanceof self ? [$scope->value] : preg_split('/\s+/', $scope, -1, PREG_SPLIT_NO_EMPTY);
            foreach ($values ?: [] as $value) {
                if (! in_array($value, $result, true)) {
                    $result[] = $value;
                }
            }
        }

        return $result;
    }
}
