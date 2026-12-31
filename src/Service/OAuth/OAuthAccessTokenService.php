<?php

declare(strict_types=1);

namespace ControleOnline\Service\OAuth;

use ControleOnline\Service\OAuthResourceConfig;
use Psr\Cache\CacheItemPoolInterface;

/**
 * MCP access tokens: minting (shared by the authorization_code and
 * refresh_token grants), validation and RFC 7009 revocation. Extracted from
 * OAuthService (api-platform-mcp#230).
 */
final class OAuthAccessTokenService
{
    public const ACCESS_TOKEN_TTL = 900;

    public function __construct(
        private readonly OAuthTokenCodec $codec,
        private readonly CacheItemPoolInterface $cache,
        private readonly string $issuer,
        private readonly OAuthResourceConfig $resources = new OAuthResourceConfig(),
    ) {
    }

    /**
     * @param list<int>|null $companyIds
     * @return array{access_token: string, token_type: string, expires_in: int, scope: string, refresh_token?: string}
     */
    public function tokenResponse(
        int $userId,
        string $tenant,
        string $scope,
        string $clientIdHash,
        ?string $familyId,
        ?string $refreshToken,
        ?array $companyIds = null,
        ?string $audience = null,
    ): array {
        $now = time();
        $claims = [
            'type' => 'access_token',
            'iss' => $this->issuer,
            'aud' => $audience ?? $this->issuer . '/mcp',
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
        // Organizations ticked on consent (ui-login#85); absent on legacy grants.
        $claims = OAuthCompanySelection::withClaim($claims, $companyIds);

        $response = [
            'access_token' => $this->codec->sign($claims),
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
    public function resolve(string $token): array
    {
        $claims = $this->codec->decode($token, 'access_token');
        if (!$this->isMeantForThisServer($claims)) {
            throw new \InvalidArgumentException('Invalid access token');
        }

        return $this->validated($claims);
    }

    /**
     * Token issued here for a configured external service, which forwards it to the API for its user.
     *
     * @return array<string, mixed>
     */
    public function resolveDelegated(string $token): array
    {
        $claims = $this->codec->decode($token, 'access_token');
        if (($claims['iss'] ?? null) !== $this->issuer
            || !in_array($claims['aud'] ?? null, $this->resources->externalResources, true)) {
            throw new \InvalidArgumentException('Invalid access token');
        }

        return $this->validated($claims);
    }

    /**
     * @param array<string, mixed> $claims
     * @return array<string, mixed>
     */
    private function validated(array $claims): array
    {
        if (!is_int($claims['sub'] ?? null)
            || $claims['sub'] < 1
            || !is_string($claims['tenant'] ?? null)
            || trim($claims['tenant']) === '') {
            throw new \InvalidArgumentException('Invalid access token');
        }

        $jti = $claims['jti'] ?? null;
        if (!self::isValidJti($jti) || $this->cache->getItem(self::revokedAccessTokenKey($jti))->isHit()) {
            throw new \InvalidArgumentException('Invalid access token');
        }

        $familyId = $claims['fid'] ?? null;
        if ($familyId !== null
            && (!is_string($familyId) || $this->cache->getItem(self::revokedFamilyKey($familyId))->isHit())) {
            throw new \InvalidArgumentException('Invalid access token');
        }

        return $claims;
    }

    /**
     * Revokes an access token presented by its public OAuth client. Invalid,
     * expired, or mismatched tokens are intentionally ignored per RFC 7009.
     */
    public function revoke(string $token, string $clientId): void
    {
        try {
            $client = $this->codec->decode($clientId, 'client');
            $claims = $this->codec->decode($token, 'access_token');
        } catch (\InvalidArgumentException) {
            return;
        }

        $jti = $claims['jti'] ?? null;
        $clientIdHash = $claims['client_id_hash'] ?? null;
        $remainingLifetime = (int) ($claims['exp'] ?? 0) - time();
        if (!$this->isIssuedHere($claims)
            || !self::isValidJti($jti)
            || !is_string($clientIdHash)
            || !hash_equals($clientIdHash, hash('sha256', $clientId))
            || $remainingLifetime < 1
            || !isset($client['client_name'])) {
            return;
        }

        $item = $this->cache->getItem(self::revokedAccessTokenKey($jti));
        $item->set(true);
        $item->expiresAfter($remainingLifetime);
        $this->cache->save($item);
    }

    /**
     * Cache key marking every access token minted from a revoked refresh family.
     */
    public static function revokedFamilyKey(string $familyId): string
    {
        return 'users.oauth.revoked_refresh_family.' . hash('sha256', $familyId);
    }

    /** @param array<string, mixed> $claims */
    private function isIssuedHere(array $claims): bool
    {
        return ($claims['iss'] ?? null) === $this->issuer
            && in_array(
                $claims['aud'] ?? null,
                [$this->issuer . '/mcp', ...$this->resources->externalResources],
                true
            );
    }

    /**
     * A token minted for another resource is never accepted here, even with a valid signature.
     *
     * @param array<string, mixed> $claims
     */
    private function isMeantForThisServer(array $claims): bool
    {
        return ($claims['iss'] ?? null) === ($this->resources->authorizationServer ?? $this->issuer)
            && ($claims['aud'] ?? null) === ($this->resources->ownResource ?? $this->issuer . '/mcp');
    }

    /** @phpstan-assert-if-true string $jti */
    private static function isValidJti(mixed $jti): bool
    {
        return is_string($jti) && preg_match('/^[a-f0-9]{48}$/', $jti) === 1;
    }

    private static function revokedAccessTokenKey(string $jti): string
    {
        return 'users.oauth.revoked_access_token.' . hash('sha256', $jti);
    }
}
