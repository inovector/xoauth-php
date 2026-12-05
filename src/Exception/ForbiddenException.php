<?php

declare(strict_types=1);

namespace Inovector\XOAuth\Exception;

/**
 * HTTP 403 Forbidden. problemType() tells why, for example:
 *
 * - "missing-scopes": the user token lacks scopes; missingScopes() lists them
 * - "unsupported-authentication": the endpoint does not accept this kind of token;
 *   providedAuthType() and supportedAuthTypes() say what was sent and what is accepted
 * - "client-forbidden", "not-authorized-for-resource", "dm-safety-rejected", ...
 */
final class ForbiddenException extends ApiException
{
    /**
     * @return list<string>
     */
    public function missingScopes(): array
    {
        return $this->stringList('missing_scopes');
    }

    public function providedAuthType(): ?string
    {
        return $this->string('provided_auth_type');
    }

    /**
     * @return list<string>
     */
    public function supportedAuthTypes(): array
    {
        return $this->stringList('supported_auth_types');
    }
}
