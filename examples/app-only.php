<?php

declare(strict_types=1);

/*
 * X_CONSUMER_KEY=... X_CONSUMER_SECRET=... php examples/app-only.php "search query"
 * or, with a Bearer token from the console:
 * X_BEARER_TOKEN=... php examples/app-only.php "search query"
 */

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Inovector\XOAuth\Exception\RateLimitException;
use Inovector\XOAuth\XOAuth;

require __DIR__ . '/../vendor/autoload.php';

$query = $argv[1] ?? 'from:XDevelopers';
$factory = new HttpFactory();
$x = new XOAuth(   // no Client ID needed for app-only requests
    httpClient: new Client(['timeout' => 30, 'connect_timeout' => 5]),
    requestFactory: $factory,
    streamFactory: $factory,
);

$bearer = getenv('X_BEARER_TOKEN') ?: $x->oauth2()->requestAppOnlyToken(
    (string) getenv('X_CONSUMER_KEY'),
    (string) getenv('X_CONSUMER_SECRET'),
);

try {
    $response = $x->withToken($bearer)->get('tweets/search/recent', [
        'query' => $query,
        'max_results' => 10,
        'tweet.fields' => ['created_at', 'author_id'],
    ]);
} catch (RateLimitException $e) {
    fwrite(STDERR, "Rate limited ({$e->window()}), retry in {$e->retryAfter()}s\n");
    exit(1);
}

foreach ($response->json('data', []) as $post) {
    printf("[%s] %s\n", $post['created_at'], str_replace("\n", ' ', $post['text']));
}

printf("\n%d results, %s requests left in this window\n", $response->json('meta.result_count', 0), $response->rateLimit()->remaining ?? '?');
