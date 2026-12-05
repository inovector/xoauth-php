<?php

declare(strict_types=1);

namespace Inovector\XOAuth\OAuth2;

use Inovector\XOAuth\ClientOptions;
use Inovector\XOAuth\Exception\ConfigurationException;
use Inovector\XOAuth\Exception\InvalidArgumentException;
use Inovector\XOAuth\Exception\InvalidGrantException;
use Inovector\XOAuth\Exception\OAuthException;
use Inovector\XOAuth\Exception\TransportException;
use Inovector\XOAuth\Exception\UnexpectedResponseException;
use Inovector\XOAuth\Http\Response;
use Inovector\XOAuth\Http\Transport;
use SensitiveParameter;

/**
 * OAuth 2.0 flows against X: Authorization Code with PKCE, refresh, revoke, the one-time
 * OAuth 1.0a token exchange and app-only (client credentials) tokens.
 *
 * Get it from XOAuth::oauth2(). It never stores, caches or locks tokens: persisting the
 * tokens it returns, and serializing refreshes per user, is the application's job.
 */
final class OAuth2Client
{
    private const string TOKEN_PATH = '/2/oauth2/token';

    private const string REVOKE_PATH = '/2/oauth2/revoke';

    private const string APP_ONLY_TOKEN_PATH = '/oauth2/token';

    private const string APP_ONLY_INVALIDATE_PATH = '/oauth2/invalidate_token';

    private const string TOKEN_EXCHANGE_GRANT = 'urn:ietf:params:oauth:grant-type:token-exchange';

    private const string OAUTH1_TOKEN_TYPE = 'urn:x:params:oauth:token-type:oauth1_token';

    /**
     * @internal use XOAuth::oauth2()
     */
    public function __construct(
        private readonly Transport $transport,
        private readonly ClientOptions $options,
        private readonly ?string $clientId,
        #[SensitiveParameter]
        private readonly ?string $clientSecret,
    ) {
        if ($clientId === '') {
            throw new InvalidArgumentException('The OAuth 2.0 Client ID must not be an empty string.');
        }
        if ($clientSecret === '') {
            throw new InvalidArgumentException('The OAuth 2.0 Client Secret must not be an empty string; pass null for a public client.');
        }
    }

    /**
     * Starts an authorization: builds the URL to redirect the user to, with a fresh state and
     * an S256 PKCE challenge. Store the returned request server-side for the callback.
     *
     * Include Scope::OfflineAccess to receive a refresh token.
     *
     * @param iterable<Scope|string> $scopes
     * @param string|null            $state        defaults to a random 256-bit value
     * @param string|null            $codeVerifier defaults to a random 64-character verifier
     */
    public function authorizationRequest(
        string $redirectUri,
        iterable $scopes,
        ?string $state = null,
        #[SensitiveParameter]
        ?string $codeVerifier = null,
    ): AuthorizationRequest {
        $clientId = $this->requireClientId();

        if ($redirectUri === '') {
            throw new InvalidArgumentException('The redirect URI must not be empty.');
        }

        $scopes = Scope::normalize($scopes);
        if ($scopes === []) {
            throw new InvalidArgumentException('At least one scope is required.');
        }

        if ($state === '') {
            throw new InvalidArgumentException('The state must not be empty; pass null to generate one.');
        }

        $state ??= Pkce::generateState();
        $codeVerifier ??= Pkce::generateVerifier();

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'scope' => implode(' ', $scopes),
            'state' => $state,
            'code_challenge' => Pkce::challenge($codeVerifier),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);

        $separator = str_contains($this->options->authorizeUri, '?') ? '&' : '?';

        return new AuthorizationRequest(
            url: $this->options->authorizeUri . $separator . $query,
            state: $state,
            codeVerifier: $codeVerifier,
            redirectUri: $redirectUri,
            scopes: $scopes,
        );
    }

    /**
     * Exchanges the authorization code from the callback for a token set.
     *
     * Check AuthorizationRequest::stateMatches() before calling this.
     *
     * @throws InvalidGrantException       the code is invalid, expired or already used
     * @throws OAuthException              any other rejection by X
     * @throws TransportException
     * @throws UnexpectedResponseException
     */
    public function exchangeCode(string $code, #[SensitiveParameter] string $codeVerifier, string $redirectUri): AccessToken
    {
        if ($code === '') {
            throw new InvalidArgumentException('The authorization code must not be empty.');
        }

        return $this->requestToken([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $codeVerifier,
        ]);
    }

    /**
     * Exchanges a refresh token for a new token set.
     *
     * X refresh tokens are single-use: the returned token carries a NEW refresh token and the one
     * you sent stops working. Persist the result before using it, and never refresh the same user
     * twice concurrently.
     *
     * @throws InvalidGrantException       the refresh token was already used, revoked or expired:
     *                                     the user must authorize again
     * @throws OAuthException              any other rejection by X
     * @throws TransportException
     * @throws UnexpectedResponseException
     */
    public function refresh(#[SensitiveParameter] AccessToken|string $refreshToken): AccessToken
    {
        if ($refreshToken instanceof AccessToken) {
            if ($refreshToken->refreshToken === null) {
                throw new InvalidArgumentException('This token has no refresh token. Request the offline.access scope to get one.');
            }
            $refreshToken = $refreshToken->refreshToken;
        }

        if ($refreshToken === '') {
            throw new InvalidArgumentException('The refresh token must not be empty.');
        }

        return $this->requestToken([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);
    }

    /**
     * Revokes an access token or a refresh token.
     *
     * @throws OAuthException
     * @throws TransportException
     */
    public function revoke(#[SensitiveParameter] string $token): void
    {
        if ($token === '') {
            throw new InvalidArgumentException('The token to revoke must not be empty.');
        }

        $response = $this->sendClientRequest(self::REVOKE_PATH, ['token' => $token]);

        if (! $response->isSuccessful()) {
            throw $this->oauthException($response, null);
        }
    }

    /**
     * Exchanges a user's OAuth 1.0a access token and secret for an OAuth 2.0 token set, without
     * the user signing in again. The result always includes a refresh token.
     *
     * Only the app that issued the OAuth 1.0a token can exchange it. Exchanging again returns a
     * new pair and invalidates the previous one. X limits this to 10,000 requests per 15 minutes
     * per app per source IP, and switches it off when OAuth 1.0a is retired on 31 January 2027.
     *
     * @deprecated X retires OAuth 1.0a, and this exchange, on 31 January 2027. Will be removed after that date, in a release that allows breaking changes.
     *
     * @param iterable<Scope|string>|null $scopes narrow the granted scopes; null keeps everything the
     *                                            OAuth 1.0a permission level maps to
     *
     * @throws InvalidGrantException       the OAuth 1.0a token was revoked, invalidated or belongs to another app
     * @throws OAuthException              any other rejection; isTemporary() is true for 429 and 5xx
     * @throws TransportException
     * @throws UnexpectedResponseException
     *
     * @see https://docs.x.com/fundamentals/authentication/oauth-2-0/oauth-1-0a-token-exchange
     */
    public function exchangeOAuth1Token(
        #[SensitiveParameter]
        string $oauthToken,
        #[SensitiveParameter]
        string $oauthTokenSecret,
        ?iterable $scopes = null,
    ): AccessToken {
        if ($oauthToken === '' || $oauthTokenSecret === '') {
            throw new InvalidArgumentException('The OAuth 1.0a token and token secret must not be empty.');
        }

        $params = [
            'grant_type' => self::TOKEN_EXCHANGE_GRANT,
            'subject_token' => $oauthToken,
            'subject_token_type' => self::OAUTH1_TOKEN_TYPE,
            'oauth_token_secret' => $oauthTokenSecret,
        ];

        if ($scopes !== null) {
            $scopes = Scope::normalize($scopes);
            if ($scopes === []) {
                throw new InvalidArgumentException('Pass null instead of an empty scope list to keep all scopes.');
            }
            $params['scope'] = implode(' ', $scopes);
        }

        return $this->requestToken($params);
    }

    /**
     * Requests an app-only Bearer token (OAuth 2.0 client credentials) with your app's
     * consumer key and secret. X returns the same token until it is invalidated, so cache it.
     *
     * @throws OAuthException
     * @throws TransportException
     * @throws UnexpectedResponseException
     */
    public function requestAppOnlyToken(string $consumerKey, #[SensitiveParameter] string $consumerSecret): string
    {
        $response = $this->transport->send(
            $this->transport
                ->createFormRequest('POST', $this->options->baseUri . self::APP_ONLY_TOKEN_PATH, ['grant_type' => 'client_credentials'])
                ->withHeader('Authorization', self::basic($consumerKey, $consumerSecret)),
            sensitive: true,
        );

        if (! $response->isSuccessful()) {
            throw $this->oauthException($response, null);
        }

        $token = $response->json('access_token');
        if (! is_string($token) || $token === '') {
            throw new UnexpectedResponseException('The app-only token response has no access_token.', $response);
        }

        return $token;
    }

    /**
     * Invalidates an app-only Bearer token. The next requestAppOnlyToken() returns a new one.
     *
     * @throws OAuthException
     * @throws TransportException
     */
    public function invalidateAppOnlyToken(
        string $consumerKey,
        #[SensitiveParameter]
        string $consumerSecret,
        #[SensitiveParameter]
        string $bearerToken,
    ): void {
        $response = $this->transport->send(
            $this->transport
                ->createFormRequest('POST', $this->options->baseUri . self::APP_ONLY_INVALIDATE_PATH, ['access_token' => $bearerToken])
                ->withHeader('Authorization', self::basic($consumerKey, $consumerSecret)),
            sensitive: true,
        );

        if (! $response->isSuccessful()) {
            throw $this->oauthException($response, null);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'clientId' => $this->clientId,
            'clientSecret' => $this->clientSecret === null ? null : '[redacted]',
            'type' => $this->clientSecret === null ? 'public' : 'confidential',
        ];
    }

    /**
     * @param array<string, string> $params
     */
    private function requestToken(#[SensitiveParameter] array $params): AccessToken
    {
        $grantType = $params['grant_type'];
        $response = $this->sendClientRequest(self::TOKEN_PATH, $params);

        if (! $response->isSuccessful()) {
            throw $this->oauthException($response, $grantType);
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            throw new UnexpectedResponseException('The token response is not a JSON object.', $response);
        }

        try {
            return AccessToken::fromTokenResponse($payload, $this->transport->clock()->now());
        } catch (InvalidArgumentException $e) {
            throw new UnexpectedResponseException($e->getMessage(), $response, $e);
        }
    }

    /**
     * POSTs to an OAuth endpoint, authenticating as a confidential client (HTTP Basic) or a
     * public client (client_id in the body).
     *
     * @param array<string, string> $params
     */
    private function sendClientRequest(string $path, #[SensitiveParameter] array $params): Response
    {
        $clientId = $this->requireClientId();

        if ($this->clientSecret === null) {
            $params['client_id'] = $clientId;
        }

        $request = $this->transport->createFormRequest('POST', $this->options->baseUri . $path, $params);

        if ($this->clientSecret !== null) {
            $request = $request->withHeader('Authorization', self::basic($clientId, $this->clientSecret));
        }

        return $this->transport->send($request, sensitive: true);
    }

    private function oauthException(Response $response, ?string $grantType): OAuthException
    {
        [$error, $description] = self::parseError($response);

        $invalidGrant = $error === 'invalid_grant'
            || ($grantType === 'refresh_token' && $error === 'invalid_request' && $response->status() === 400);

        return $invalidGrant
            ? new InvalidGrantException($error, $description, $response)
            : new OAuthException($error, $description, $response);
    }

    /**
     * Reads the RFC 6749 shape {"error", "error_description"} and, for the app-only endpoints,
     * the older {"errors": [{"code", "message", "label"}]} shape.
     *
     * @return array{0: string, 1: string|null}
     */
    private static function parseError(Response $response): array
    {
        $json = $response->tryJson() ?? [];

        $error = $json['error'] ?? null;
        if (is_string($error) && $error !== '') {
            $description = $json['error_description'] ?? null;

            return [$error, is_string($description) ? $description : null];
        }

        $first = is_array($json['errors'] ?? null) ? ($json['errors'][0] ?? null) : null;
        if (is_array($first)) {
            $label = $first['label'] ?? $first['code'] ?? null;
            $message = $first['message'] ?? null;

            return [
                is_string($label) || is_int($label) ? (string) $label : 'unknown_error',
                is_string($message) ? $message : null,
            ];
        }

        return [$response->status() >= 500 ? 'server_error' : 'unknown_error', null];
    }

    private function requireClientId(): string
    {
        if ($this->clientId === null) {
            throw new ConfigurationException('This needs the OAuth 2.0 Client ID: pass clientId to the XOAuth constructor.');
        }

        return $this->clientId;
    }

    private static function basic(string $username, #[SensitiveParameter] string $password): string
    {
        return 'Basic ' . base64_encode(rawurlencode($username) . ':' . rawurlencode($password));
    }
}
