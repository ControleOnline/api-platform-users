<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\User;
use ControleOnline\Service\OAuth\OAuthAccessTokenService;
use ControleOnline\Service\OAuth\OAuthAuthorizationCodeGuard;
use ControleOnline\Service\OAuth\OAuthAuthorizationRedirectException;
use ControleOnline\Service\OAuth\OAuthClientRegistrationService;
use ControleOnline\Service\OAuth\OAuthCompanySelection;
use ControleOnline\Service\OAuth\OAuthException;
use ControleOnline\Service\OAuth\OAuthProtectedResource;
use ControleOnline\Service\OAuth\OAuthRedirectUri;
use ControleOnline\Service\OAuth\OAuthRefreshTokenService;
use ControleOnline\Service\OAuth\OAuthRefreshTokenStoreInterface;
use ControleOnline\Service\OAuth\OAuthTokenCodec;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * OAuth 2.1 authorization server facade for the MCP endpoint. Client
 * registration, refresh token families, access token minting, token signing
 * and redirect URI rules live in Service\OAuth collaborators
 * (api-platform-mcp#230); this class keeps the authorize/token/revoke flow and
 * tenant binding.
 */
final class OAuthService
{
    /**
     * Default refresh token lifetime: 60 days, sliding (every rotation issues a
     * new token with a fresh lifetime). An MCP connector stays connected while
     * it is used at least once every 60 days, unless revoked. Override with the
     * $refreshTokenTtl service argument.
     */
    public const DEFAULT_REFRESH_TOKEN_TTL = 5184000;
    private const READ_SCOPE = 'mcp:read';
    private const WRITE_SCOPE = 'mcp:write';
    public const DEFAULT_CLIENT_NAME = OAuthClientRegistrationService::DEFAULT_CLIENT_NAME;
    private string $issuer;
    private OAuthTokenCodec $codec;
    private OAuthAccessTokenService $accessTokens;
    public readonly OAuthProtectedResource $protectedResource;
    private OAuthClientRegistrationService $clientRegistration;
    private OAuthAuthorizationCodeGuard $authorizationCodes;
    private ?OAuthRefreshTokenService $refreshTokens = null;

    /**
     * @param list<string> $allowedScopes
     */
    public function __construct(
        string $secret,
        string $issuer,
        private readonly array $allowedScopes,
        private readonly DomainService $domainService,
        CacheItemPoolInterface $cache,
        LockFactory $lockFactory,
        private readonly array $defaultScopes = [],
        ?OAuthRefreshTokenStoreInterface $refreshTokenStore = null,
        int $refreshTokenTtl = self::DEFAULT_REFRESH_TOKEN_TTL,
        private readonly OAuthResourceConfig $resources = new OAuthResourceConfig(),
    ) {
        $issuer = trim($issuer);
        $this->issuer = rtrim(
            preg_match('#^https?://#i', $issuer) === 1 ? $issuer : 'https://' . $issuer,
            '/'
        );
        $this->codec = new OAuthTokenCodec($secret);
        $this->authorizationCodes = new OAuthAuthorizationCodeGuard($cache, $lockFactory);
        $this->accessTokens = new OAuthAccessTokenService($this->codec, $cache, $this->issuer, $resources);
        $this->protectedResource = new OAuthProtectedResource($domainService, $this->issuer, $resources);
        if ($refreshTokenStore !== null) {
            $this->refreshTokens = new OAuthRefreshTokenService(
                $this->codec,
                $refreshTokenStore,
                $cache,
                $this->accessTokens,
                $this->issuer,
                $refreshTokenTtl,
                $this->protectedResource->resolveTenant(...),
                $resources,
            );
        }
        $this->clientRegistration = new OAuthClientRegistrationService(
            $this->codec,
            $allowedScopes,
            $defaultScopes,
            $this->getSupportedGrantTypes(),
        );
    }

    /**
     * Dynamic Client Registration (RFC 7591) for public PKCE clients.
     *
     * @param array<string, mixed> $registration
     * @return array{client_id: string, client_id_issued_at: int, client_name: string, redirect_uris: list<string>, grant_types: list<string>, response_types: list<string>, token_endpoint_auth_method: string, scope: string}
     *
     * @throws OAuthException invalid_client_metadata with a description
     */
    public function registerClient(array $registration): array
    {
        return $this->clientRegistration->register($registration);
    }

    /**
     * Validates all request-controlled OAuth parameters before a browser is
     * sent to the manager consent screen.
     *
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    public function validateAuthorizationRequest(array $params): array
    {
        // client_id and redirect_uri first: only after both are verified may an
        // error be sent back to the client (RFC 6749 §4.1.2.1, no open redirect).
        $clientId = is_string($params['client_id'] ?? null) ? $params['client_id'] : '';
        $client = $this->decode($clientId, 'client');
        $redirectUri = is_string($params['redirect_uri'] ?? null) ? $params['redirect_uri'] : '';

        if (!OAuthRedirectUri::isRegistered($client, $redirectUri)) {
            throw new \InvalidArgumentException('Invalid redirect URI');
        }

        $state = is_string($params['state'] ?? null) ? $params['state'] : '';
        $fail = function (string $error, string $description) use ($redirectUri, $state): never {
            throw new OAuthAuthorizationRedirectException(
                $error,
                $description,
                OAuthRedirectUri::authorizationError($redirectUri, $error, $description, $state)
            );
        };

        if (($params['response_type'] ?? null) !== 'code') {
            $fail('unsupported_response_type', 'Only response_type=code is supported');
        }

        if ($state === '' || strlen($state) > 2048) {
            $fail('invalid_request', 'state is required (at most 2048 characters)');
        }

        $challenge = is_string($params['code_challenge'] ?? null) ? $params['code_challenge'] : '';
        $challengeMethod = $params['code_challenge_method'] ?? null;
        if ($challengeMethod !== 'S256' || preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge) !== 1) {
            $fail('invalid_request', 'PKCE with code_challenge_method=S256 is required');
        }

        $scope = $params['scope'] ?? '';
        if (!is_string($scope)) {
            $fail('invalid_scope', 'scope must be a space-separated string');
        }
        $scope = trim($scope);
        $requestedScopes = $scope === ''
            ? $this->defaultScopes
            : (preg_split('/\\s+/', $scope) ?: []);
        if ($requestedScopes === []) {
            $fail('invalid_scope', 'At least one scope is required');
        }
        foreach ($requestedScopes as $item) {
            if ($item === '' || !in_array($item, $this->allowedScopes, true)) {
                $fail('invalid_scope', 'Unsupported scope; supported: ' . implode(' ', $this->allowedScopes));
            }
        }
        // Write access is a superset of read access: the MCP endpoint itself requires mcp:read.
        if (in_array(self::WRITE_SCOPE, $requestedScopes, true)
            && !in_array(self::READ_SCOPE, $requestedScopes, true)
            && in_array(self::READ_SCOPE, $this->allowedScopes, true)) {
            array_unshift($requestedScopes, self::READ_SCOPE);
        }

        if (isset($params['resource']) && !is_string($params['resource'])) {
            $fail('invalid_target', 'Invalid protected resource');
        }

        $resource = trim((string) ($params['resource'] ?? ($this->issuer . '/mcp')));
        try {
            $this->resolveTenantFromResource($resource);
        } catch (\InvalidArgumentException) {
            $fail('invalid_target', 'Invalid protected resource');
        }

        return [
            'response_type' => 'code',
            'client_id' => $clientId,
            'client_name' => (string) ($client['client_name'] ?? ''),
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => implode(' ', array_values(array_unique($requestedScopes))),
            'resource' => $resource,
        ];
    }

    /**
     * Error redirect for an authorization request whose resource could not even
     * select a tenant (used by the tenant listener). Returns null unless
     * client_id and redirect_uri match a signed registration, in which case the
     * caller must answer with a plain 400 instead of redirecting.
     *
     * @param array<string, mixed> $params
     */
    public function authorizationErrorRedirectFor(array $params, string $error, string $description): ?string
    {
        try {
            $client = $this->decode(is_string($params['client_id'] ?? null) ? $params['client_id'] : '', 'client');
        } catch (\InvalidArgumentException) {
            return null;
        }
        $redirectUri = is_string($params['redirect_uri'] ?? null) ? $params['redirect_uri'] : '';
        if (!OAuthRedirectUri::isRegistered($client, $redirectUri)) {
            return null;
        }

        return OAuthRedirectUri::authorizationError(
            $redirectUri,
            $error,
            $description,
            is_string($params['state'] ?? null) ? $params['state'] : ''
        );
    }

    /**
     * @param array<string, mixed> $params
     * @param list<int>|null $allowedCompanyIds companies the consent may grant (OAuthConsentCompanyScope)
     * @return array{redirect_to: string}
     */
    public function authorize(User $user, array $params, ?array $allowedCompanyIds = null): array
    {
        $authorization = $this->validateAuthorizationRequest($params);

        if (($params['decision'] ?? null) !== 'approve') {
            return ['redirect_to' => OAuthRedirectUri::appendQuery($authorization['redirect_uri'], [
                'error' => 'access_denied',
                'state' => $authorization['state'],
            ])];
        }

        if ($user->getId() === null || $user->getPeople() === null || !$user->getPeople()->getEnabled()) {
            throw new \InvalidArgumentException('Active user required');
        }

        $tenant = $this->resolveTenantFromResource($authorization['resource']);
        if (strcasecmp($tenant, $this->protectedResource->normalizeTenantDomain((string) $this->domainService->getDomain())) !== 0) {
            throw new \InvalidArgumentException('Authenticated tenant does not match protected resource');
        }

        $companyIds = OAuthCompanySelection::fromRequest($params, $allowedCompanyIds);
        $audience = $this->resources->audience($authorization['resource']);
        $jti = bin2hex(random_bytes(24));
        $code = $this->codec->sign(OAuthCompanySelection::withClaim([
            'type' => 'authorization_code',
            'sub' => (int) $user->getId(),
            'tenant' => $tenant,
            'client_id_hash' => hash('sha256', $authorization['client_id']),
            'redirect_uri' => $authorization['redirect_uri'],
            'state' => $authorization['state'],
            'code_challenge' => $authorization['code_challenge'],
            'scope' => $authorization['scope'],
            'jti' => $jti,
            'iat' => time(),
            'exp' => time() + OAuthAuthorizationCodeGuard::AUTHORIZATION_CODE_TTL,
            ...($audience === null ? [] : ['resource' => $audience]),
        ], $companyIds));

        return ['redirect_to' => OAuthRedirectUri::appendQuery($authorization['redirect_uri'], [
            'code' => $code,
            'state' => $authorization['state'],
        ])];
    }

    /**
     * Token endpoint dispatcher (POST /oauth/token).
     *
     * @param array<string, mixed> $params
     * @return array{access_token: string, token_type: string, expires_in: int, scope: string, refresh_token?: string}
     */
    public function exchangeToken(array $params): array
    {
        return match ($params['grant_type'] ?? null) {
            'authorization_code' => $this->exchangeAuthorizationCode($params),
            'refresh_token' => $this->refreshAccessToken($params),
            default => throw new OAuthException('unsupported_grant_type'),
        };
    }

    public function supportsRefreshTokens(): bool
    {
        return $this->refreshTokens !== null;
    }

    /** @return list<string> */
    public function getSupportedScopes(): array
    {
        return array_values($this->allowedScopes);
    }

    /** @return list<string> */
    public function getSupportedGrantTypes(): array
    {
        return $this->supportsRefreshTokens() ? ['authorization_code', 'refresh_token'] : ['authorization_code'];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{access_token: string, token_type: string, expires_in: int, scope: string, refresh_token?: string}
     */
    public function exchangeAuthorizationCode(array $params): array
    {
        if (($params['grant_type'] ?? null) !== 'authorization_code') {
            throw new \InvalidArgumentException('Unsupported grant type');
        }

        $clientId = (string) ($params['client_id'] ?? '');
        $this->decode($clientId, 'client');
        $claims = $this->decode((string) ($params['code'] ?? ''), 'authorization_code');

        if (!hash_equals((string) ($claims['client_id_hash'] ?? ''), hash('sha256', $clientId))
            || !hash_equals((string) ($claims['redirect_uri'] ?? ''), (string) ($params['redirect_uri'] ?? ''))) {
            throw new \InvalidArgumentException('Invalid authorization code');
        }

        $verifier = (string) ($params['code_verifier'] ?? '');
        if (preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) !== 1) {
            throw new \InvalidArgumentException('Invalid PKCE verifier');
        }

        $expectedChallenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if (!hash_equals((string) $claims['code_challenge'], $expectedChallenge)) {
            throw new \InvalidArgumentException('Invalid PKCE verifier');
        }

        if (array_key_exists('resource', $params) && $params['resource'] !== null && $params['resource'] !== '') {
            // RFC 8707: the code is bound to the tenant it was consented for.
            try {
                if (!is_string($params['resource'])) {
                    throw new \InvalidArgumentException('Invalid protected resource');
                }
                $resourceTenant = $this->resolveTenantFromResource($params['resource']);
            } catch (\InvalidArgumentException) {
                throw new OAuthException('invalid_grant', 'Invalid protected resource');
            }
            if (strcasecmp($resourceTenant, (string) ($claims['tenant'] ?? '')) !== 0) {
                throw new OAuthException('invalid_grant', 'Authorization code is bound to another tenant');
            }
        }

        $audience = $this->resources->grantedAudience($claims['resource'] ?? null, $params['resource'] ?? null);
        $companyIds = OAuthCompanySelection::fromClaims($claims);
        $this->authorizationCodes->consume((string) $claims['jti']);

        $familyId = null;
        $refreshToken = null;
        if ($this->refreshTokens !== null) {
            $family = $this->refreshTokens->startFamily(
                (int) $claims['sub'],
                (string) $claims['tenant'],
                hash('sha256', $clientId),
                (string) $claims['scope'],
                $companyIds, $audience
            );
            ['family_id' => $familyId, 'refresh_token' => $refreshToken] = $family;
        }

        return $this->accessTokens->tokenResponse(
            (int) $claims['sub'],
            (string) $claims['tenant'],
            (string) $claims['scope'],
            hash('sha256', $clientId),
            $familyId, $refreshToken,
            $companyIds, $audience
        );
    }

    /**
     * grant_type=refresh_token with rotation on every use and family-wide
     * revocation when an already rotated token is replayed.
     *
     * @param array<string, mixed> $params
     * @return array{access_token: string, token_type: string, expires_in: int, scope: string, refresh_token: string}
     */
    public function refreshAccessToken(array $params): array
    {
        if (($params['grant_type'] ?? null) !== 'refresh_token' || $this->refreshTokens === null) {
            throw new OAuthException('unsupported_grant_type');
        }

        return $this->refreshTokens->refresh($params);
    }

    /**
     * Tenant claim of a signed refresh token, used to select the tenant
     * database before the token endpoint runs. Never client-controlled.
     */
    public function resolveTenantFromRefreshToken(string $refreshToken): string
    {
        return $this->tenantClaim($refreshToken, 'refresh_token', 'Invalid refresh token');
    }

    /**
     * Revokes a refresh token family presented by the client it was issued to.
     * Invalid or mismatched tokens are ignored per RFC 7009.
     */
    public function revokeRefreshToken(string $token, string $clientId): void
    {
        $this->refreshTokens?->revoke($token, $clientId);
    }

    /**
     * RFC 7009 entry point: accepts access or refresh tokens.
     */
    public function revokeToken(string $token, string $clientId, ?string $tokenTypeHint = null): void
    {
        if ($tokenTypeHint === 'refresh_token') {
            $this->revokeRefreshToken($token, $clientId);
            $this->revokeAccessToken($token, $clientId);

            return;
        }

        $this->revokeAccessToken($token, $clientId);
        $this->revokeRefreshToken($token, $clientId);
    }

    /**
     * Tenant claim of any signed token accepted by /oauth/revoke.
     */
    public function resolveTenantFromRevocableToken(string $token): ?string
    {
        foreach (['refresh_token', 'access_token'] as $type) {
            try {
                $claims = $this->decode($token, $type);
            } catch (\InvalidArgumentException) {
                continue;
            }
            $tenant = trim((string) ($claims['tenant'] ?? ''));

            return $tenant !== '' ? $tenant : null;
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function resolveAccessToken(string $token): array
    {
        return $this->accessTokens->resolve($token);
    }

    /** @return array<string, mixed> */
    public function resolveDelegatedToken(string $token): array
    {
        return $this->accessTokens->resolveDelegated($token);
    }

    /**
     * Revokes an access token presented by its public OAuth client. Invalid,
     * expired, or mismatched tokens are intentionally ignored per RFC 7009.
     */
    public function revokeAccessToken(string $token, string $clientId): void
    {
        $this->accessTokens->revoke($token, $clientId);
    }

    public function resolveTenantFromAuthorizationCode(string $code): string
    {
        return $this->tenantClaim($code, 'authorization_code', 'Invalid authorization code');
    }

    public function getIssuer(): string
    {
        return $this->protectedResource->getIssuer();
    }

    public function resolveTenantFromResource(?string $resource): string
    {
        return $this->protectedResource->resolveTenant($resource);
    }

    public function protectedResourceIdentifier(?string $tenantDomain = null): string
    {
        return $this->protectedResource->identifier($tenantDomain);
    }

    private function tenantClaim(string $token, string $type, string $error): string
    {
        $tenant = trim((string) ($this->decode($token, $type)['tenant'] ?? ''));
        if ($tenant === '') {
            throw new \InvalidArgumentException($error);
        }

        return $tenant;
    }

    /** @return array<string, mixed> */
    private function decode(string $token, string $expectedType): array
    {
        return $this->codec->decode($token, $expectedType);
    }
}
