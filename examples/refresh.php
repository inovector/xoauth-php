<?php

declare(strict_types=1);

/*
 * php examples/refresh.php
 *
 * Refreshes the saved token now, whatever its expiry, and shows that the refresh token rotated.
 */

use Inovector\XOAuth\Exception\InvalidGrantException;
use Inovector\XOAuth\OAuth2\AccessToken;

require __DIR__ . '/bootstrap.php';

if (! is_file(TOKEN_FILE)) {
    fwrite(STDERR, "No token yet: run the login example first.\n");
    exit(1);
}

$x = client();
$old = AccessToken::fromArray(json_decode((string) file_get_contents(TOKEN_FILE), true, flags: JSON_THROW_ON_ERROR));

try {
    $new = $x->oauth2()->refresh($old);
} catch (InvalidGrantException $e) {
    fwrite(STDERR, "The refresh token is no longer valid ({$e->error()}). Sign in again.\n");
    exit(1);
}

saveToken($new);

printf("Expires at:        %s\n", $new->expiresAt?->format(DATE_ATOM) ?? 'unknown');
printf("Refresh rotated:   %s\n", $new->refreshToken !== $old->refreshToken ? 'yes' : 'no');
printf("Scopes:            %s\n", implode(' ', $new->scopes));

try {
    $x->oauth2()->refresh($old);
} catch (InvalidGrantException) {
    echo "Reusing the old refresh token fails, as expected: refresh tokens are single-use.\n";
}
