<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\User;
use ControleOnline\Service\OAuth\OAuthException;
use ControleOnline\Service\OAuth\OAuthRefreshTokenStoreInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Lock\LockFactory;

final class OAuthService
{
    private const AUTHORIZATION_CODE_TTL = 120;
    private const ACCESS_TOKEN_TTL = 900;
    /**
     * Default refresh token lifetime: 60 days, sliding (every rotation issues a
     * new token with a fresh lifetime). An MCP connector stays connected while
     * it is used at least once every 60 days, unless revoked. Override with the
     * $refreshTokenTtl service argument.
     */
    public const DEFAULT_REFRESH_TOKEN_TTL = 5184000;
    /**
     * A rotated refresh token presented again within this window is rejected
     * without revoking the family (parallel refresh race from the same client,
     * api-platform-mcp#224). After the window, reuse revokes the whole family.
     */
    private const REFRESH_REUSE_GRACE_SECONDS = 10;
    private const READ_SCOPE = 'mcp:read';
    private const WRITE_SCOPE = 'mcp:write';
    private const CLIENT_ID_TTL = 315360000;
    private string $issuer;

    /**
     * @param list<string> $allowedScopes
     */
    public function __construct(
        private readonly string $secret,
        string $issuer,
        private readonly array $allowedScopes,
        private readonly DomainService $domainService,
        private readonly CacheItemPoolInterface $cache,
        private readonly LockFactory $lockFactory,
        private readonly array $defaultScopes = [],
        private readonly ?OAuthRefreshTokenStoreInterface $refreshTokenStore = null,
        private readonly int $refreshTokenTtl = self::DEFAULT_REFRESH_TOKEN_TTL,
    ) {
        $issuer = trim($issuer);
        $this->issuer = rtrim(
            preg_match('#^https?://#i', $issuer) === 1 ? $issuer : 'https://' . $issuer,
            '/'
        );
    }

    /**
     * @param array<string, mixed> $registration
     * @return array{client_id: string, client_name: string, redirect_uris: list<string>, token_endpoint_auth_method: string}
     */
    public function registerClient(array $registration): array
    {
        $name = trim((string) ($registration['client_name'] ?? ''));
        $redirectUris = $registration['redirect_uris'] ?? null;

        if ($name === '' || mb_strlen($name) > 120 || !is_array($redirectUris) || $redirectUris === []) {
            throw new \InvalidArgumentException('Invalid client metadata');
        }

        foreach ($redirectUris as $uri) {
            if (!is_string($uri)) {
                throw new \InvalidArgumentException('Invalid redirect URI');
            }
        }

        $redirectUris = array_values(array_unique(array_map('trim', $redirectUris)));

        if (count($redirectUris) > 10) {
            throw new \InvalidArgumentException('Too many redirect URIs');
        }

        foreach ($redirectUris as $uri) {
            if (!$this->isAllowedRedirectUri($uri)) {
                throw new \InvalidArgumentException('Invalid redirect URI');
            }
        }

        $clientId = $this->sign([
            'type' => 'client',
            'client_name' => $name,
            'redirect_uris' => $redirectUris,
            'iat' => time(),
            'exp' => time() + self::CLIENT_ID_TTL,
        ]);

        return [
            'client_id' => $clientId,
            'client_name' => $name,
            'redirect_uris' => $redirectUris,
            'token_endpoint_auth_method' => 'none',
        ];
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
        if (($params['response_type'] ?? null) !== 'code') {
            throw new \InvalidArgumentException('Unsupported response type');
        }

        $clientId = (string) ($params['client_id'] ?? '');
        $client = $this->decode($clientId, 'client');
        $redirectUri = (string) ($params['redirect_uri'] ?? '');
        $state = (string) ($params['state'] ?? '');
        $challenge = (string) ($params['code_challenge'] ?? '');
        $challengeMethod = (string) ($params['code_challenge_method'] ?? '');

        if (!in_array($redirectUri, $client['redirect_uris'] ?? [], true)
            || !$this->isAllowedRedirectUri($redirectUri)) {
            throw new \InvalidArgumentException('Invalid redirect URI');
        }

        if ($state === '' || strlen($state) > 2048) {
            throw new \InvalidArgumentException('Invalid state');
        }

        if ($challengeMethod !== 'S256' || preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge) !== 1) {
            throw new \InvalidArgumentException('PKCE S256 is required');
        }

        $scope = trim((string) ($params['scope'] ?? ''));
        $requestedScopes = $scope === ''
            ? $this->defaultScopes
            : (preg_split('/\\s+/', $scope) ?: []);
        if ($requestedScopes === []) {
            throw new \InvalidArgumentException('At least one scope is required');
        }
        foreach ($requestedScopes as $scope) {
            if ($scope === '' || !in_array($scope, $this->allowedScopes, true)) {
                throw new \InvalidArgumentException('Unsupported scope');
            }
        }
        // Write access is a superset of read access: the MCP endpoint itself requires mcp:read.
        if (in_array(self::WRITE_SCOPE, $requestedScopes, true)
            && !in_array(self::READ_SCOPE, $requestedScopes, true)
            && in_array(self::READ_SCOPE, $this->allowedScopes, true)) {
            array_unshift($requestedScopes, self::READ_SCOPE);
        }

        if (isset($params['resource']) && !is_string($params['resource'])) {
            throw new \InvalidArgumentException('Invalid protected resource');
        }

        $resource = trim((string) ($params['resource'] ?? ($this->issuer . '/mcp')));
        $this->resolveTenantFromResource($resource);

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
     * @param array<string, mixed> $params
     * @return array{redirect_to: string}
     */
    public function authorize(User $user, array $params): array
    {
        $authorization = $this->validateAuthorizationRequest($params);

        if (($params['decision'] ?? null) !== 'approve') {
            return ['redirect_to' => $this->appendQuery($authorization['redirect_uri'], [
                'error' => 'access_denied',
                'state' => $authorization['state'],
            ])];
        }

        if ($user->getId() === null || $user->getPeople() === null || !$user->getPeople()->getEnabled()) {
            throw new \InvalidArgumentException('Active user required');
        }

        $tenant = $this->resolveTenantFromResource($authorization['resource']);
        if (strcasecmp($tenant, $this->normalizeTenantDomain((string) $this->domainService->getDomain())) !== 0) {
            throw new \InvalidArgumentException('Authenticated tenant does not match protected resource');
        }

        $jti = bin2hex(random_bytes(24));
        $code = $this->sign([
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
            'exp' => time() + self::AUTHORIZATION_CODE_TTL,
        ]);

        return ['redirect_to' => $this->appendQuery($authorization['redirect_uri'], [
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
        return $this->refreshTokenStore !== null;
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

        $this->consumeAuthorizationCode((string) $claims['jti']);

        $familyId = null;
        $refreshToken = null;
        if ($this->refreshTokenStore !== null) {
            $familyId = bin2hex(random_bytes(24));
            $refreshToken = $this->issueRefreshToken($familyId, (string) $claims['tenant']);
            $now = time();
            $this->refreshTokenStore->create([
                'token_hash' => hash('sha256', $refreshToken),
                'family_id' => $familyId,
                'user_id' => (int) $claims['sub'],
                'tenant' => (string) $claims['tenant'],
                'client_id_hash' => hash('sha256', $clientId),
                'scope' => (string) $claims['scope'],
                'created_at' => $now,
                'expires_at' => $now + $this->refreshTokenTtl,
            ]);
        }

        return $this->tokenResponse(
            (int) $claims['sub'],
            (string) $claims['tenant'],
            (string) $claims['scope'],
            hash('sha256', $clientId),
            $familyId,
            $refreshToken
        );
    }

    /**
     * grant_type=refresh_token with rotation on every use and family-wide
     * revocation when an already rotated token is replayed.
     *
     * The refresh token stays bound to the original client, tenant and scopes:
     * a different client, a different tenant resource, or a broader scope is
     * rejected and can never switch tenant.
     *
     * @param array<string, mixed> $params
     * @return array{access_token: string, token_type: string, expires_in: int, scope: string, refresh_token: string}
     */
    public function refreshAccessToken(array $params): array
    {
        if (($params['grant_type'] ?? null) !== 'refresh_token' || $this->refreshTokenStore === null) {
            throw new OAuthException('unsupported_grant_type');
        }

        $clientId = (string) ($params['client_id'] ?? '');
        try {
            $this->decode($clientId, 'client');
        } catch (\InvalidArgumentException) {
            throw new OAuthException('invalid_client', 'Invalid client');
        }

        $rawToken = (string) ($params['refresh_token'] ?? '');
        try {
            $claims = $this->decode($rawToken, 'refresh_token');
        } catch (\InvalidArgumentException) {
            throw new OAuthException('invalid_grant', 'Invalid refresh token');
        }

        $tokenHash = hash('sha256', $rawToken);
        $record = $this->refreshTokenStore->find($tokenHash);
        $now = time();
        if ($record === null
            || !hash_equals($record['tenant'], (string) ($claims['tenant'] ?? ''))
            || !hash_equals($record['family_id'], (string) ($claims['fid'] ?? ''))) {
            throw new OAuthException('invalid_grant', 'Invalid refresh token');
        }

        if (!hash_equals($record['client_id_hash'], hash('sha256', $clientId))) {
            // A refresh token presented by another client has leaked: kill the family.
            $this->revokeFamily($record['family_id'], $now);
            throw new OAuthException('invalid_grant', 'Refresh token was not issued to this client');
        }

        if ($record['revoked_at'] !== null || $record['expires_at'] < $now) {
            throw new OAuthException('invalid_grant', 'Refresh token expired or revoked');
        }

        if ($record['rotated_at'] !== null) {
            if ($now - $record['rotated_at'] > self::REFRESH_REUSE_GRACE_SECONDS) {
                $this->revokeFamily($record['family_id'], $now);
            }

            throw new OAuthException('invalid_grant', 'Refresh token already used');
        }

        if (isset($params['resource'])) {
            try {
                $resourceTenant = $this->resolveTenantFromResource(is_string($params['resource']) ? $params['resource'] : null);
            } catch (\InvalidArgumentException) {
                throw new OAuthException('invalid_grant', 'Invalid protected resource');
            }
            if (strcasecmp($resourceTenant, $record['tenant']) !== 0) {
                throw new OAuthException('invalid_grant', 'Refresh token is bound to another tenant');
            }
        }

        $originalScopes = preg_split('/\\s+/', trim($record['scope'])) ?: [];
        $scope = $record['scope'];
        $requestedScope = trim((string) ($params['scope'] ?? ''));
        if ($requestedScope !== '') {
            $requestedScopes = array_values(array_unique(preg_split('/\\s+/', $requestedScope) ?: []));
            if (array_diff($requestedScopes, $originalScopes) !== []) {
                throw new OAuthException('invalid_scope', 'Requested scope exceeds the original grant');
            }
            $scope = implode(' ', $requestedScopes);
        }

        $newRefreshToken = $this->issueRefreshToken($record['family_id'], $record['tenant']);
        $rotated = $this->refreshTokenStore->rotate($tokenHash, [
            'token_hash' => hash('sha256', $newRefreshToken),
            'family_id' => $record['family_id'],
            'user_id' => $record['user_id'],
            'tenant' => $record['tenant'],
            'client_id_hash' => $record['client_id_hash'],
            // The family keeps the original grant even if this access token was narrowed.
            'scope' => $record['scope'],
            'created_at' => $now,
            'expires_at' => $now + $this->refreshTokenTtl,
        ], $now);
        if (!$rotated) {
            throw new OAuthException('invalid_grant', 'Refresh token already used');
        }

        return $this->tokenResponse(
            $record['user_id'],
            $record['tenant'],
            $scope,
            $record['client_id_hash'],
            $record['family_id'],
            $newRefreshToken
        );
    }

    /**
     * Tenant claim of a signed refresh token, used to select the tenant
     * database before the token endpoint runs. Never client-controlled.
     */
    public function resolveTenantFromRefreshToken(string $refreshToken): string
    {
        $claims = $this->decode($refreshToken, 'refresh_token');
        $tenant = trim((string) ($claims['tenant'] ?? ''));
        if ($tenant === '') {
            throw new \InvalidArgumentException('Invalid refresh token');
        }

        return $tenant;
    }

    /**
     * Revokes a refresh token family presented by the client it was issued to.
     * Invalid or mismatched tokens are ignored per RFC 7009. Storage failures
     * propagate so the endpoint can answer 503 instead of claiming success.
     */
    public function revokeRefreshToken(string $token, string $clientId): void
    {
        if ($this->refreshTokenStore === null) {
            return;
        }

        try {
            $this->decode($clientId, 'client');
            $claims = $this->decode($token, 'refresh_token');
        } catch (\InvalidArgumentException) {
            return;
        }

        $record = $this->refreshTokenStore->find(hash('sha256', $token));
        if ($record === null
            || !hash_equals($record['family_id'], (string) ($claims['fid'] ?? ''))
            || !hash_equals($record['client_id_hash'], hash('sha256', $clientId))) {
            return;
        }

        $this->revokeFamily($record['family_id'], time());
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

    private function revokeFamily(string $familyId, int $now): void
    {
        $this->refreshTokenStore?->revokeFamily($familyId, $now);

        // Access tokens minted from this family die too (they live at most ACCESS_TOKEN_TTL).
        $item = $this->cache->getItem($this->revokedFamilyKey($familyId));
        $item->set(true);
        $item->expiresAfter(self::ACCESS_TOKEN_TTL);
        $this->cache->save($item);
    }

    private function issueRefreshToken(string $familyId, string $tenant): string
    {
        $now = time();

        return $this->sign([
            'type' => 'refresh_token',
            'iss' => $this->issuer,
            'tenant' => $tenant,
            'fid' => $familyId,
            'jti' => bin2hex(random_bytes(24)),
            'iat' => $now,
            'exp' => $now + $this->refreshTokenTtl,
        ]);
    }

    /**
     * @return array{access_token: string, token_type: string, expires_in: int, scope: string, refresh_token?: string}
     */
    private function tokenResponse(
        int $userId,
        string $tenant,
        string $scope,
        string $clientIdHash,
        ?string $familyId,
        ?string $refreshToken,
    ): array {
        $now = time();
        $claims = [
            'type' => 'access_token',
            'iss' => $this->issuer,
            'aud' => $this->issuer . '/mcp',
            'sub' => $userId,
            'tenant' => $tenant,
            'scope' => $scope,
            'client_id_hash' => $clientIdHash,
            'jti' => bin2hex(random_bytes(24)),
            'iat' => $now,
            'exp' => $now + self::ACCESS_TOKEN_TTL,
        ];
        if ($familyId !== null) {
            $claims['fid'] = $familyId;
        }

        $response = [
            'access_token' => $this->sign($claims),
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TOKEN_TTL,
            'scope' => $scope,
        ];
        if ($refreshToken !== null) {
            $response['refresh_token'] = $refreshToken;
        }

        return $response;
    }

    /** @return array<string, mixed> */
    public function resolveAccessToken(string $token): array
    {
        $claims = $this->decode($token, 'access_token');
        if (($claims['iss'] ?? null) !== $this->issuer
            || ($claims['aud'] ?? null) !== $this->issuer . '/mcp'
            || !is_int($claims['sub'] ?? null)
            || $claims['sub'] < 1
            || !is_string($claims['tenant'] ?? null)
            || trim($claims['tenant']) === '') {
            throw new \InvalidArgumentException('Invalid access token');
        }

        $jti = $claims['jti'] ?? null;
        if (!is_string($jti) || preg_match('/^[a-f0-9]{48}$/', $jti) !== 1
            || $this->cache->getItem($this->revokedAccessTokenKey($jti))->isHit()) {
            throw new \InvalidArgumentException('Invalid access token');
        }

        $familyId = $claims['fid'] ?? null;
        if ($familyId !== null
            && (!is_string($familyId)
                || $this->cache->getItem($this->revokedFamilyKey($familyId))->isHit())) {
            throw new \InvalidArgumentException('Invalid access token');
        }

        return $claims;
    }

    /**
     * Revokes an access token presented by its public OAuth client. Invalid,
     * expired, or mismatched tokens are intentionally ignored per RFC 7009.
     */
    public function revokeAccessToken(string $token, string $clientId): void
    {
        try {
            $client = $this->decode($clientId, 'client');
            $claims = $this->decode($token, 'access_token');
        } catch (\InvalidArgumentException) {
            return;
        }

        $jti = $claims['jti'] ?? null;
        $clientIdHash = $claims['client_id_hash'] ?? null;
        $remainingLifetime = (int) ($claims['exp'] ?? 0) - time();
        if (($claims['iss'] ?? null) !== $this->issuer
            || ($claims['aud'] ?? null) !== $this->issuer . '/mcp'
            || !is_string($jti) || preg_match('/^[a-f0-9]{48}$/', $jti) !== 1
            || !is_string($clientIdHash)
            || !hash_equals($clientIdHash, hash('sha256', $clientId))
            || $remainingLifetime < 1
            || !isset($client['client_name'])) {
            return;
        }

        $item = $this->cache->getItem($this->revokedAccessTokenKey($jti));
        $item->set(true);
        $item->expiresAfter($remainingLifetime);
        $this->cache->save($item);
    }

    public function resolveTenantFromAuthorizationCode(string $code): string
    {
        $claims = $this->decode($code, 'authorization_code');
        $tenant = trim((string) ($claims['tenant'] ?? ''));
        if ($tenant === '') {
            throw new \InvalidArgumentException('Invalid authorization code');
        }

        return $tenant;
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

        return $this->issuer;
    }

    public function resolveTenantFromResource(?string $resource): string
    {
        $mainDomain = (string) $this->domainService->getMainDomain();
        if ($resource === null || trim($resource) === '') {
            return $this->normalizeTenantDomain($mainDomain);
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

    public function protectedResourceIdentifier(?string $tenantDomain = null): string
    {
        if ($tenantDomain === null || trim($tenantDomain) === '') {
            return $this->getIssuer() . '/mcp';
        }

        $tenantDomain = $this->normalizeTenantDomain(rawurldecode($tenantDomain));

        return $this->getIssuer() . '/mcp/' . rawurlencode($tenantDomain);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function sign(array $claims): string
    {
        $header = $this->base64UrlEncode(json_encode(
            ['alg' => 'HS256', 'typ' => 'JWT'],
            JSON_THROW_ON_ERROR
        ));
        $payload = $this->base64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $signature = $this->base64UrlEncode(hash_hmac('sha256', $header . '.' . $payload, $this->secret, true));

        return $header . '.' . $payload . '.' . $signature;
    }

    /** @return array<string, mixed> */
    private function decode(string $token, string $expectedType): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new \InvalidArgumentException('Invalid OAuth token');
        }

        [$header, $payload, $signature] = $parts;
        $expectedSignature = $this->base64UrlEncode(hash_hmac('sha256', $header . '.' . $payload, $this->secret, true));
        if (!hash_equals($expectedSignature, $signature)) {
            throw new \InvalidArgumentException('Invalid OAuth token');
        }

        $headerData = json_decode($this->base64UrlDecode($header), true);
        $claims = json_decode($this->base64UrlDecode($payload), true);
        if (!is_array($headerData) || ($headerData['alg'] ?? null) !== 'HS256'
            || !is_array($claims) || ($claims['type'] ?? null) !== $expectedType
            || !is_int($claims['exp'] ?? null) || $claims['exp'] < time()) {
            throw new \InvalidArgumentException('Expired or invalid OAuth token');
        }

        return $claims;
    }

    private function consumeAuthorizationCode(string $jti): void
    {
        if (preg_match('/^[a-f0-9]{48}$/', $jti) !== 1) {
            throw new \InvalidArgumentException('Invalid authorization code');
        }

        $cacheKey = 'users.oauth.authorization_code.' . hash('sha256', $jti);
        $lock = $this->lockFactory->createLock($cacheKey, 5);
        if (!$lock->acquire(true)) {
            throw new \InvalidArgumentException('Authorization code already used');
        }

        try {
            $item = $this->cache->getItem($cacheKey);
            if ($item->isHit()) {
                throw new \InvalidArgumentException('Authorization code already used');
            }

            $item->set(true);
            $item->expiresAfter(self::AUTHORIZATION_CODE_TTL);
            $this->cache->save($item);
        } finally {
            $lock->release();
        }
    }

    private function revokedAccessTokenKey(string $jti): string
    {
        return 'users.oauth.revoked_access_token.' . hash('sha256', $jti);
    }

    private function revokedFamilyKey(string $familyId): string
    {
        return 'users.oauth.revoked_refresh_family.' . hash('sha256', $familyId);
    }

    private function isAllowedRedirectUri(string $uri): bool
    {
        if ($uri === '' || strlen($uri) > 2048 || preg_match('/[\\r\\n]/', $uri) === 1) {
            return false;
        }

        $parts = parse_url($uri);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme === 'https') {
            return $host !== '';
        }

        return $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
    }

    private function normalizeTenantDomain(string $domain): string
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

    /** @param array<string, string> $query */
    private function appendQuery(string $uri, array $query): string
    {
        return $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false) {
            throw new \InvalidArgumentException('Invalid OAuth token');
        }

        return $decoded;
    }
}
