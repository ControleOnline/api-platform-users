<?php

declare(strict_types=1);

namespace ControleOnline\Service\OAuth;

use ControleOnline\Service\DomainService;
use ControleOnline\Service\OAuthResourceConfig;

/**
 * Issuer and protected resource (RFC 8707 / RFC 9728) resolution: maps
 * `<issuer>/mcp[/<tenant>]` to the tenant domain a grant is bound to.
 * Extracted from OAuthService (api-platform-mcp#230).
 */
final class OAuthProtectedResource
{
    public function __construct(
        private readonly DomainService $domainService,
        private readonly string $configuredIssuer,
        private readonly OAuthResourceConfig $resources = new OAuthResourceConfig(),
    ) {
    }

    /**
     * RFC 9728 metadata path for a protected resource path: `/mcp[/<tenant>]`
     * keeps its suffix, anything else maps to the bare well-known document.
     * Shared by every 401/403 `WWW-Authenticate` header (api-platform-users#78).
     */
    public static function metadataPath(string $resourcePath): string
    {
        $metadataPath = '/.well-known/oauth-protected-resource';
        if (preg_match('#^/mcp(?:/[^/]+)?/?$#', $resourcePath) === 1) {
            $metadataPath .= rtrim($resourcePath, '/');
        }

        return $metadataPath;
    }

    /**
     * True for `<issuer>/mcp/<tenant>`: the MCP locks that endpoint to the
     * tenant company, so consent may only offer that company (ui-login#85).
     * Call it only on a resource already accepted by resolveTenant().
     */
    public static function isTenantResource(string $resource): bool
    {
        $path = parse_url(trim($resource), PHP_URL_PATH);

        return is_string($path) && preg_match('#^/mcp/[^/]+$#', $path) === 1;
    }

    /** Where clients authenticate: another host when this service is only a resource server. */
    public function getAuthorizationServer(): string
    {
        return $this->resources->authorizationServer ?? $this->getIssuer();
    }

    /** Configured service on another host; it has neither a frontend nor a login of its own. */
    public function isExternal(string $resource): bool
    {
        return $this->resources->audience($resource) !== null;
    }

    public function hasExternalResources(): bool
    {
        return $this->resources->externalResources !== [];
    }

    public function metadataUri(string $resourcePath): string
    {
        return $this->resources->ownResource !== null
            ? $this->resources->ownResource . self::metadataPath('/')
            : $this->getIssuer() . self::metadataPath($resourcePath);
    }

    public function getIssuer(): string
    {
        // API host from DomainService (request / main domain); configured issuer is fallback only.
        try {
            $main = trim((string) $this->domainService->getMainDomain());
            if ($main !== '') {
                $main = preg_replace('#^https?://#i', '', $main) ?? $main;
                $main = rtrim($main, '/');
                if ($main !== '') {
                    return preg_match('#^https?://#i', $main) === 1 ? $main : 'https://' . $main;
                }
            }
        } catch (\Throwable) {
        }

        return $this->configuredIssuer;
    }

    /**
     * @throws \InvalidArgumentException when the resource is not this server's MCP endpoint
     */
    public function resolveTenant(?string $resource): string
    {
        $mainDomain = (string) $this->domainService->getMainDomain();
        if ($resource === null || trim($resource) === '') {
            return $this->normalizeTenantDomain($mainDomain);
        }

        $external = $this->resources->audience($resource);
        if ($external !== null) {
            return $this->normalizeTenantDomain(substr($external, strlen('https://')));
        }

        $resourceParts = parse_url(trim($resource));
        $issuerParts = parse_url($this->getIssuer());
        if (!is_array($resourceParts)
            || !is_array($issuerParts)
            || strtolower((string) ($resourceParts['scheme'] ?? '')) !== strtolower((string) ($issuerParts['scheme'] ?? ''))
            || strtolower((string) ($resourceParts['host'] ?? '')) !== strtolower((string) ($issuerParts['host'] ?? ''))
            || ($resourceParts['port'] ?? null) !== ($issuerParts['port'] ?? null)
            || isset($resourceParts['user'])
            || isset($resourceParts['pass'])
            || isset($resourceParts['query'])
            || isset($resourceParts['fragment'])) {
            throw new \InvalidArgumentException('Invalid protected resource');
        }

        $path = (string) ($resourceParts['path'] ?? '');
        if (preg_match('#^/mcp(?:/([^/]+))?$#', $path, $matches) !== 1) {
            throw new \InvalidArgumentException('Invalid protected resource');
        }

        $tenantDomain = isset($matches[1]) ? rawurldecode($matches[1]) : $mainDomain;

        return $this->normalizeTenantDomain($tenantDomain);
    }

    public function identifier(?string $tenantDomain = null): string
    {
        if ($this->resources->ownResource !== null) {
            return $this->resources->ownResource;
        }

        if ($tenantDomain === null || trim($tenantDomain) === '') {
            return $this->getIssuer() . '/mcp';
        }

        $tenantDomain = $this->normalizeTenantDomain(rawurldecode($tenantDomain));

        return $this->getIssuer() . '/mcp/' . rawurlencode($tenantDomain);
    }

    public function normalizeTenantDomain(string $domain): string
    {
        $domain = trim($domain);
        if (preg_match('/^[a-z0-9.-]+(?::[0-9]{1,5})?$/iD', $domain) !== 1) {
            throw new \InvalidArgumentException('Invalid protected resource');
        }

        $host = preg_replace('/:[0-9]{1,5}$/', '', $domain);
        if (!is_string($host) || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            throw new \InvalidArgumentException('Invalid protected resource');
        }

        return strtolower($domain);
    }
}
