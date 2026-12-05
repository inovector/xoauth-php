<?php

declare(strict_types=1);

/*
 * Exchanges stored OAuth 1.0a user tokens for OAuth 2.0 tokens, without the users signing in again.
 * X turns this off on 31 January 2027.
 *
 *   php examples/exchange-oauth1-tokens.php tokens.csv [--dry-run] [--limit=N]
 *
 * tokens.csv has no header: user_id,oauth_token,oauth_token_secret
 * Results go to tokens.csv.results.jsonl, one line per user, and the script resumes where it
 * stopped. In your application, read from and write to your database instead, and never run two
 * exchange jobs over the same users at once.
 */

use Inovector\XOAuth\Exception\InvalidGrantException;
use Inovector\XOAuth\Exception\OAuthException;
use Inovector\XOAuth\Exception\TransportException;

require __DIR__ . '/bootstrap.php';

$file = $argv[1] ?? null;
if ($file === null || ! is_readable($file)) {
    fwrite(STDERR, "Usage: php examples/exchange-oauth1-tokens.php tokens.csv [--dry-run] [--limit=N]\n");
    exit(1);
}
$dryRun = in_array('--dry-run', $argv, true);
$limit = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--limit=')) {
        $limit = (int) substr($arg, 8);
    }
}

$resultsFile = $file . '.results.jsonl';
$done = [];
if (is_file($resultsFile)) {
    foreach (file($resultsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $done[json_decode($line, true)['user_id']] = true;
    }
}

$x = client();
$counts = ['migrated' => 0, 'needs_reauth' => 0, 'failed' => 0, 'skipped' => 0];
$out = fopen($resultsFile, 'ab');
$in = fopen($file, 'rb');
$processed = 0;

// X allows 10,000 exchanges per 15 minutes per app per source IP: stay just under.
$minInterval = 900 / 9_500;

while (($row = fgetcsv($in, escape: '\\')) !== false) {
    [$userId, $oauthToken, $oauthSecret] = $row + [null, null, null];
    if ($userId === null || isset($done[$userId])) {
        $counts['skipped']++;
        continue;
    }
    if ($limit !== null && $processed >= $limit) {
        break;
    }
    $processed++;

    if ($dryRun) {
        echo "would exchange user {$userId}\n";
        continue;
    }

    $started = microtime(true);
    $attempt = 0;

    while (true) {
        try {
            $token = $x->oauth2()->exchangeOAuth1Token($oauthToken, $oauthSecret);
            // In production: store $token->toArray() encrypted, against the user.
            fwrite($out, json_encode(['user_id' => $userId, 'status' => 'migrated', 'token' => $token->toArray()]) . "\n");
            $counts['migrated']++;
            break;
        } catch (InvalidGrantException) {
            // Revoked, invalidated or issued to another app: don't retry.
            fwrite($out, json_encode(['user_id' => $userId, 'status' => 'needs_reauth']) . "\n");
            $counts['needs_reauth']++;
            break;
        } catch (OAuthException|TransportException $e) {
            $temporary = $e instanceof TransportException || $e->isTemporary();
            if (! $temporary || ++$attempt > 5) {
                fwrite(STDERR, "user {$userId}: {$e->getMessage()}\n");
                $counts['failed']++;
                break;   // not recorded: retried on the next run
            }
            sleep(min(60, 2 ** $attempt));   // exponential backoff on 429 / 5xx / network errors
        }
    }

    $elapsed = microtime(true) - $started;
    if ($elapsed < $minInterval) {
        usleep((int) (($minInterval - $elapsed) * 1_000_000));
    }
}

fclose($in);
fclose($out);

echo json_encode($counts, JSON_PRETTY_PRINT) . "\n";
