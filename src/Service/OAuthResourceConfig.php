<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Service\OAuth\OAuthException;

/**
 * Splits the authorization server from the protected resource (api-community#1144). Empty by default: the API
 * issues and accepts only its own `<issuer>/mcp` tokens.
 *
 * - authorization server: $externalResources (OAUTH_EXTERNAL_RESOURCES, comma separated) are the other services
 *   it may issue tokens for, e.g. https://mcp.controleonline.com;
 * - resource server: $authorizationServer (OAUTH_AUTHORIZATION_SERVER) issues the tokens and $ownResource
 *   (OAUTH_RESOURCE) is the only audience accepted. Both or none.
 *
 * Only whole https origins are valid, so an audience is always one exact, configured service.
 */
final class OAuthResourceConfig
{
    /** @var list<string> */
    public readonly array $externalResources;
    public readonly ?string $authorizationServer;
    public readonly ?string $ownResource;

    public function __construct(
        ?string $externalResources = null,
        ?string $authorizationServer = null,
        ?string $ownResource = null,
    ) {
        $origins = array_map(self::origin(...), explode(',', (string) $externalResources));
        $this->externalResources = array_values(array_unique(array_filter($origins)));
        $this->authorizationServer = self::origin((string) $authorizationServer);
        $this->ownResource = self::origin((string) $ownResource);

        // Half or malformed configuration must not silently fall back to trusting itself.
        if (trim($authorizationServer . $ownResource) !== ''
            && ($this->authorizationServer === null || $this->ownResource === null)) {
            throw new \LogicException('OAUTH_AUTHORIZATION_SERVER and OAUTH_RESOURCE must both be https origins');
        }
    }

    /** Canonical audience when the requested resource is a configured external one, null otherwise. */
    public function audience(mixed $resource): ?string
    {
        $origin = is_string($resource) ? self::origin($resource) : null;

        return $origin !== null && in_array($origin, $this->externalResources, true) ? $origin : null;
    }

    /**
     * Audience of a code or refresh token. A grant can neither move to another resource nor outlive the
     * removal of its resource from the configuration.
     */
    public function grantedAudience(mixed $granted, mixed $requested): ?string
    {
        $audience = $this->audience($granted);
        if ($audience !== $granted) {
            throw new OAuthException('invalid_grant', 'Invalid protected resource');
        }
        if ($requested !== null && $requested !== '' && $this->audience($requested) !== $audience) {
            throw new OAuthException('invalid_grant', 'Grant is bound to another resource');
        }

        return $audience;
    }

    /** "https://Host/" and "https://host" are the same resource; paths, queries and credentials are refused. */
    private static function origin(string $uri): ?string
    {
        return preg_match('#^https://([a-z0-9.-]+(?::[0-9]{1,5})?)/?$#iD', trim($uri), $matches) === 1
            ? 'https://' . strtolower($matches[1])
            : null;
    }
}
