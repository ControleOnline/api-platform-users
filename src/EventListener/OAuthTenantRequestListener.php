<?php

declare(strict_types=1);

namespace ControleOnline\EventListener;

use ControleOnline\Security\OAuthAccessTokenAuthenticator;
use ControleOnline\Service\OAuth\OAuthCompanySelection;
use ControleOnline\Service\OAuthService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Resolves OAuth resource tenants before multi-tenancy's priority-512
 * DatabaseSwitchListener selects a tenant database.
 */
final class OAuthTenantRequestListener
{
    public function __construct(
        private readonly OAuthService $oauthService,
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $path = $request->getPathInfo();

        // Public OAuth endpoints are served by the API host itself. Browser-based MCP clients send
        // their own Origin (claude.ai, agent.meta.ai, ...), which DomainService would otherwise pick
        // as tenant and the database switch would answer 404 "Tenant not found" (users#87).
        if ($this->isApiHostOAuthEndpoint($request)) {
            $this->pinApiHostUnlessTenantGiven($request);

            return;
        }

        $isConsentCompanies = $path === '/oauth/authorize/companies' && $request->isMethod('GET');
        if ($isConsentCompanies || ($path === '/oauth/authorize' && in_array($request->getMethod(), ['GET', 'POST'], true))) {
            $params = $request->isMethod('GET') ? $request->query->all() : $request->getPayload()->all();
            $resource = $params['resource'] ?? null;
            try {
                if ($resource !== null && !is_string($resource)) {
                    throw new \InvalidArgumentException('Invalid protected resource');
                }
                $tenant = $this->oauthService->resolveTenantFromResource($resource);
            } catch (\InvalidArgumentException) {
                $event->stopPropagation();
                // Browser GET with a verified client + redirect_uri: send the error back to
                // the client (RFC 6749 §4.1.2.1 / RFC 8707 invalid_target). Otherwise plain 400.
                $redirect = $request->isMethod('GET') && !$isConsentCompanies
                    ? $this->oauthService->authorizationErrorRedirectFor($params, 'invalid_target', 'Invalid protected resource')
                    : null;
                $event->setResponse($redirect !== null
                    ? new RedirectResponse($redirect, 302, ['Cache-Control' => 'no-store'])
                    : new JsonResponse(['error' => 'invalid_resource'], 400));

                return;
            }

            // The selected resource determines the tenant before login or consent.
            $request->headers->set('app-domain', $tenant);
            $request->attributes->set('app-domain', $tenant);

            return;
        }

        if ($path === '/oauth/token' && $request->isMethod('POST')) {
            $payload = $request->getPayload()->all();
            $isRefresh = ($payload['grant_type'] ?? null) === 'refresh_token';
            $grant = $isRefresh ? ($payload['refresh_token'] ?? '') : ($payload['code'] ?? '');
            $grant = is_string($grant) ? $grant : '';
            if ($grant === '') {
                $event->stopPropagation();
                $event->setResponse(new JsonResponse(['error' => 'invalid_grant'], 400));

                return;
            }

            try {
                // Never let the client choose a tenant while exchanging a code or refresh token:
                // the tenant comes from the signed grant, and selects the database to look it up in.
                $tenant = $isRefresh
                    ? $this->oauthService->resolveTenantFromRefreshToken($grant)
                    : $this->oauthService->resolveTenantFromAuthorizationCode($grant);
            } catch (\InvalidArgumentException) {
                $event->stopPropagation();
                $event->setResponse(new JsonResponse(['error' => 'invalid_grant'], 400));

                return;
            }

            $request->headers->set('app-domain', $tenant);
            $request->attributes->set('app-domain', $tenant);

            return;
        }

        if ($path === '/oauth/revoke' && $request->isMethod('POST')) {
            $token = $request->getPayload()->all()['token'] ?? null;
            // Revocation always answers 200 for unknown tokens; only signed tenants switch the database.
            $tenant = is_string($token) ? $this->oauthService->resolveTenantFromRevocableToken($token) : null;
            if ($tenant !== null) {
                $request->headers->set('app-domain', $tenant);
                $request->attributes->set('app-domain', $tenant);
            } else {
                $this->pinApiHostUnlessTenantGiven($request);
            }

            return;
        }

        if (preg_match('#^/mcp/?$#', $path) !== 1 && $this->acceptDelegatedToken($request)) {
            return;
        }

        // JSON-RPC MCP only: /mcp or /mcp/{tenant.domain} — never /mcp/chat (api-token UI chat)
        if (preg_match('#^/mcp/?$#', $path) === 1) {
            // root MCP endpoint
        } elseif (preg_match('#^/mcp/((?=.*\.)[^/]+)/?$#', $path) === 1) {
            // tenant-scoped MCP JSON-RPC
        } else {
            return;
        }

        // Preflight requests carry no bearer token and never switch tenant databases.
        if ($request->isMethod('OPTIONS')) {
            return;
        }

        try {
            $authorization = trim((string) $request->headers->get('Authorization', ''));
            if (!preg_match('/^Bearer\\s+(.+)$/i', $authorization, $matches)) {
                throw new \InvalidArgumentException('Bearer token required');
            }

            $claims = $this->oauthService->resolveAccessToken(trim($matches[1]));
            try {
                $requestedTenant = $this->oauthService->resolveTenantFromResource(
                    $this->oauthService->getIssuer() . $path
                );
            } catch (\InvalidArgumentException) {
                $event->stopPropagation();
                $event->setResponse(new JsonResponse(['error' => 'invalid_resource'], 400));

                return;
            }

            if (!in_array('mcp:read', preg_split('/\\s+/', (string) ($claims['scope'] ?? '')) ?: [], true)) {
                $event->stopPropagation();
                $event->setResponse(new JsonResponse(
                    ['error' => 'insufficient_scope'],
                    403,
                    ['WWW-Authenticate' => 'Bearer error="insufficient_scope", resource_metadata="' . $this->resourceMetadataUri($path) . '"']
                ));

                return;
            }

            if (strcasecmp($requestedTenant, (string) $claims['tenant']) !== 0) {
                $event->stopPropagation();
                $event->setResponse(new JsonResponse(['error' => 'tenant_mismatch'], 403));

                return;
            }

            // A signed OAuth tenant claim outranks client-controlled tenant headers.
            $request->headers->set('app-domain', (string) $claims['tenant']);
            $request->attributes->set('app-domain', (string) $claims['tenant']);
            $request->attributes->set('oauth_user_id', (int) $claims['sub']);
            $request->attributes->set('oauth_scopes', (string) $claims['scope']);
            // Consent selection (ui-login#85); legacy tokens have none. Malformed claims fall in the 401 below.
            $companyIds = OAuthCompanySelection::fromClaims($claims);
            if ($companyIds !== null) {
                $request->attributes->set(OAuthAccessTokenAuthenticator::COMPANY_IDS_ATTRIBUTE, $companyIds);
            }
        } catch (\InvalidArgumentException) {
            $event->stopPropagation();
            $event->setResponse(new JsonResponse(
                ['error' => 'invalid_token'],
                401,
                ['WWW-Authenticate' => 'Bearer error="invalid_token", resource_metadata="' . $this->resourceMetadataUri($path) . '"']
            ));
        } catch (\Throwable) {
            // A valid token must never be reported as invalid because of a transient
            // cache/storage failure: 401 makes MCP clients drop the connector (#224).
            $event->stopPropagation();
            $event->setResponse(new JsonResponse(
                ['error' => 'temporarily_unavailable'],
                503,
                ['Retry-After' => '5', 'Cache-Control' => 'no-store']
            ));
        }
    }

    /**
     * Token issued for a configured external service (OAUTH_EXTERNAL_RESOURCES) calling the API on behalf of its
     * user. OAuthDelegatedAccessListener limits what it reaches. Any other bearer token is left to its own
     * authenticator.
     */
    private function acceptDelegatedToken(Request $request): bool
    {
        if (!$this->oauthService->protectedResource->hasExternalResources()
            || preg_match('/^Bearer\\s+(\\S+)$/i', trim((string) $request->headers->get('Authorization', '')), $matches) !== 1) {
            return false;
        }

        try {
            $claims = $this->oauthService->resolveDelegatedToken($matches[1]);
            $companyIds = OAuthCompanySelection::fromClaims($claims);
        } catch (\InvalidArgumentException) {
            return false;
        }

        $request->headers->set('app-domain', (string) $claims['tenant']);
        $request->attributes->set('app-domain', (string) $claims['tenant']);
        $request->attributes->set('oauth_user_id', (int) $claims['sub']);
        $request->attributes->set('oauth_scopes', (string) $claims['scope']);
        $request->attributes->set(OAuthAccessTokenAuthenticator::DELEGATED_CLAIMS_ATTRIBUTE, $claims);
        if ($companyIds !== null) {
            $request->attributes->set(OAuthAccessTokenAuthenticator::COMPANY_IDS_ATTRIBUTE, $companyIds);
        }
        // One identity per request: the token, never an API key sent along with it.
        $request->headers->remove('API-TOKEN');
        $request->headers->remove('API-KEY');

        return true;
    }

    private function isApiHostOAuthEndpoint(Request $request): bool
    {
        $path = $request->getPathInfo();
        if ($path === '/oauth/register' && $request->isMethod('POST')) {
            return true;
        }

        return in_array($request->getMethod(), ['GET', 'HEAD'], true)
            && preg_match('#^/\.well-known/oauth-(?:authorization-server|protected-resource)(?:/mcp(?:/[^/]+)?)?/?$#', $path) === 1;
    }

    /**
     * Resolve the tenant from the API host (same as a request without Origin) unless the caller
     * explicitly chose one with the App-Domain header; Origin/Referer of third parties never select it.
     */
    private function pinApiHostUnlessTenantGiven(Request $request): void
    {
        $explicit = trim((string) $request->headers->get('app-domain', ''));
        if ($explicit !== '' && !in_array(strtolower($explicit), ['undefined', 'null', 'false'], true)) {
            return;
        }

        $host = $request->getHttpHost();
        if ($host === '') {
            return;
        }

        $request->headers->set('app-domain', $host);
        $request->attributes->set('app-domain', $host);
    }

    private function resourceMetadataUri(string $path): string
    {
        return $this->oauthService->protectedResource->metadataUri($path);
    }
}
