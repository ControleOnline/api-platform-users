<?php

declare(strict_types=1);

namespace ControleOnline\Service\OAuth;

use ControleOnline\Service\OAuthResourceConfig;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Refresh token families (api-platform-mcp#230): issue on code exchange,
 * rotate on every use, revoke the whole family when a rotated token is
 * replayed or presented by another client. Only token hashes are stored.
 * Extracted from OAuthService.
 */
final class OAuthRefreshTokenService
{
    /**
     * A rotated refresh token presented again by the same client within this
     * window stays valid and is answered with fresh tokens of the same family
     * (parallel refresh race, api-platform-mcp#224 / api-platform-users#78):
     * answering invalid_grant would make MCP clients drop the connector.
     * After the window, reuse revokes the whole family.
     */
    private const REFRESH_REUSE_GRACE_SECONDS = 10;

    /**
     * @param \Closure(?string): string $resolveTenantFromResource throws \InvalidArgumentException on an invalid resource
     */
    public function __construct(
        private readonly OAuthTokenCodec $codec,
        private readonly OAuthRefreshTokenStoreInterface $store,
        private readonly CacheItemPoolInterface $cache,
        private readonly OAuthAccessTokenService $accessTokens,
        private readonly string $issuer,
        private readonly int $refreshTokenTtl,
        private readonly \Closure $resolveTenantFromResource,
        private readonly OAuthResourceConfig $resources = new OAuthResourceConfig(),
    ) {
    }

    /**
     * Opens a new family for a freshly exchanged authorization code.
     *
     * @param list<int>|null $companyIds organizations ticked on consent, kept in the signed token
     * @return array{family_id: string, refresh_token: string}
     */
    public function startFamily(int $userId, string $tenant, string $clientIdHash, string $scope, ?array $companyIds = null, ?string $audience = null): array
    {
        $familyId = bin2hex(random_bytes(24));
        $refreshToken = $this->issue($familyId, $tenant, $companyIds, $audience);
        $now = time();
        $this->store->create([
            'token_hash' => hash('sha256', $refreshToken),
            'family_id' => $familyId,
            'user_id' => $userId,
            'tenant' => $tenant,
            'client_id_hash' => $clientIdHash,
            'scope' => $scope,
            'created_at' => $now,
            'expires_at' => $now + $this->refreshTokenTtl,
        ]);

        return ['family_id' => $familyId, 'refresh_token' => $refreshToken];
    }

    /**
     * grant_type=refresh_token. The token stays bound to the original client,
     * tenant and scopes: a different client, a different tenant resource, or a
     * broader scope is rejected and can never switch tenant.
     *
     * @param array<string, mixed> $params
     * @return array{access_token: string, token_type: string, expires_in: int, scope: string, refresh_token: string}
     */
    public function refresh(array $params): array
    {
        $clientId = (string) ($params['client_id'] ?? '');
        try {
            $this->codec->decode($clientId, 'client');
        } catch (\InvalidArgumentException) {
            throw new OAuthException('invalid_client', 'Invalid client');
        }

        $rawToken = (string) ($params['refresh_token'] ?? '');
        try {
            $claims = $this->codec->decode($rawToken, 'refresh_token');
        } catch (\InvalidArgumentException) {
            throw new OAuthException('invalid_grant', 'Invalid refresh token');
        }

        try {
            // The consent selection lives in the signed token; every rotation carries it over.
            $companyIds = OAuthCompanySelection::fromClaims($claims);
        } catch (\InvalidArgumentException) {
            throw new OAuthException('invalid_grant', 'Invalid refresh token');
        }

        $tokenHash = hash('sha256', $rawToken);
        $record = $this->store->find($tokenHash);
        $now = time();
        if ($record === null
            || !hash_equals($record['tenant'], (string) ($claims['tenant'] ?? ''))
            || !hash_equals($record['family_id'], (string) ($claims['fid'] ?? ''))) {
            throw new OAuthException('invalid_grant', 'Invalid refresh token');
        }

        $this->assertUsable($record, $clientId, $now);
        $this->assertSameTenant($params, $record['tenant']);
        $audience = $this->resources->grantedAudience($claims['resource'] ?? null, $params['resource'] ?? null);
        $scope = $this->narrowedScope($params, $record['scope']);

        $newRefreshToken = $this->issue($record['family_id'], $record['tenant'], $companyIds, $audience);
        $newRecord = [
            'token_hash' => hash('sha256', $newRefreshToken),
            'family_id' => $record['family_id'],
            'user_id' => $record['user_id'],
            'tenant' => $record['tenant'],
            'client_id_hash' => $record['client_id_hash'],
            // The family keeps the original grant even if this access token was narrowed.
            'scope' => $record['scope'],
            'created_at' => $now,
            'expires_at' => $now + $this->refreshTokenTtl,
        ];
        if ($record['rotated_at'] !== null) {
            // Grace-window replay (checked in assertUsable): only the successor hash
            // is stored, so answer with a sibling token of the same family instead.
            $this->store->create($newRecord);
        } elseif (!$this->store->rotate($tokenHash, $newRecord, $now)) {
            // A concurrent refresh rotated (or revoked) this token between find() and
            // rotate(). Re-read it: a fresh rotation is the parallel race and gets a sibling.
            $current = $this->store->find($tokenHash);
            if ($current === null || !$this->isGraceReplay($current, $now)) {
                throw new OAuthException('invalid_grant', 'Refresh token already used');
            }
            $this->store->create($newRecord);
        }

        return $this->accessTokens->tokenResponse(
            $record['user_id'],
            $record['tenant'],
            $scope,
            $record['client_id_hash'],
            $record['family_id'],
            $newRefreshToken,
            $companyIds,
            $audience
        );
    }

    /**
     * Revokes a refresh token family presented by the client it was issued to.
     * Invalid or mismatched tokens are ignored per RFC 7009. Storage failures
     * propagate so the endpoint can answer 503 instead of claiming success.
     */
    public function revoke(string $token, string $clientId): void
    {
        try {
            $this->codec->decode($clientId, 'client');
            $claims = $this->codec->decode($token, 'refresh_token');
        } catch (\InvalidArgumentException) {
            return;
        }

        $record = $this->store->find(hash('sha256', $token));
        if ($record === null
            || !hash_equals($record['family_id'], (string) ($claims['fid'] ?? ''))
            || !hash_equals($record['client_id_hash'], hash('sha256', $clientId))) {
            return;
        }

        $this->revokeFamily($record['family_id'], time());
    }

    /** @param array<string, mixed> $record */
    private function assertUsable(array $record, string $clientId, int $now): void
    {
        if (!hash_equals($record['client_id_hash'], hash('sha256', $clientId))) {
            // A refresh token presented by another client has leaked: kill the family.
            $this->revokeFamily($record['family_id'], $now);
            throw new OAuthException('invalid_grant', 'Refresh token was not issued to this client');
        }

        if ($record['revoked_at'] !== null || $record['expires_at'] < $now) {
            throw new OAuthException('invalid_grant', 'Refresh token expired or revoked');
        }

        if ($record['rotated_at'] !== null && !$this->isGraceReplay($record, $now)) {
            // Replay outside the grace window: treat as stolen and kill the family.
            $this->revokeFamily($record['family_id'], $now);
            throw new OAuthException('invalid_grant', 'Refresh token already used');
        }
    }

    /** @param array<string, mixed> $record */
    private function isGraceReplay(array $record, int $now): bool
    {
        return $record['revoked_at'] === null
            && $record['rotated_at'] !== null
            && $now - $record['rotated_at'] <= self::REFRESH_REUSE_GRACE_SECONDS;
    }

    /** @param array<string, mixed> $params */
    private function assertSameTenant(array $params, string $tenant): void
    {
        if (!isset($params['resource'])) {
            return;
        }

        try {
            $resourceTenant = ($this->resolveTenantFromResource)(is_string($params['resource']) ? $params['resource'] : null);
        } catch (\InvalidArgumentException) {
            throw new OAuthException('invalid_grant', 'Invalid protected resource');
        }
        if (strcasecmp($resourceTenant, $tenant) !== 0) {
            throw new OAuthException('invalid_grant', 'Refresh token is bound to another tenant');
        }
    }

    /** @param array<string, mixed> $params */
    private function narrowedScope(array $params, string $grantedScope): string
    {
        $requestedScope = trim((string) ($params['scope'] ?? ''));
        if ($requestedScope === '') {
            return $grantedScope;
        }

        $originalScopes = preg_split('/\\s+/', trim($grantedScope)) ?: [];
        $requestedScopes = array_values(array_unique(preg_split('/\\s+/', $requestedScope) ?: []));
        if (array_diff($requestedScopes, $originalScopes) !== []) {
            throw new OAuthException('invalid_scope', 'Requested scope exceeds the original grant');
        }

        return implode(' ', $requestedScopes);
    }

    private function revokeFamily(string $familyId, int $now): void
    {
        $this->store->revokeFamily($familyId, $now);

        // Access tokens minted from this family die too (they live at most ACCESS_TOKEN_TTL).
        $item = $this->cache->getItem(OAuthAccessTokenService::revokedFamilyKey($familyId));
        $item->set(true);
        $item->expiresAfter(OAuthAccessTokenService::ACCESS_TOKEN_TTL);
        $this->cache->save($item);
    }

    /** @param list<int>|null $companyIds */
    private function issue(string $familyId, string $tenant, ?array $companyIds, ?string $audience = null): string
    {
        $now = time();

        return $this->codec->sign(OAuthCompanySelection::withClaim([
            'type' => 'refresh_token',
            'iss' => $this->issuer,
            'tenant' => $tenant,
            'fid' => $familyId,
            'jti' => bin2hex(random_bytes(24)),
            'iat' => $now,
            'exp' => $now + $this->refreshTokenTtl,
            ...($audience === null ? [] : ['resource' => $audience]),
        ], $companyIds));
    }
}
