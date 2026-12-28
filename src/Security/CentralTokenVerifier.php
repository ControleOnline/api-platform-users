<?php

declare(strict_types=1);

namespace ControleOnline\Security;

/**
 * Validates the central session token issued by auth.controleonline.com (HS256 JWT).
 * Contract: api-auth docs/technical/sso-model-and-token.md. Fail-closed: any problem throws.
 */
final class CentralTokenVerifier
{
    public const ISSUER = 'auth.controleonline.com';

    public function __construct(private readonly string $secret)
    {
        if (strlen($secret) < 32) {
            throw new \InvalidArgumentException('SSO token secret must have at least 32 bytes.');
        }
    }

    /** Cheap shape check (no signature) used by supports(). */
    public static function looksLikeCentralToken(string $token): bool
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return false;
        }
        $body = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);

        return is_array($body) && ($body['iss'] ?? null) === self::ISSUER;
    }

    /**
     * @return array<string,mixed>
     * @throws \DomainException
     */
    public function verify(string $token, string $requestTenantHost, ?int $now = null): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new \DomainException('malformed token');
        }
        [$head, $body, $sig] = $parts;
        $header = json_decode((string) base64_decode(strtr($head, '-_', '+/'), true), true);
        if (!is_array($header) || ($header['alg'] ?? '') !== 'HS256') {
            throw new \DomainException('unsupported algorithm');
        }
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $head . '.' . $body, $this->secret, true)), '+/', '-_'), '=');
        if (!hash_equals($expected, $sig)) {
            throw new \DomainException('bad signature');
        }
        $claims = json_decode((string) base64_decode(strtr($body, '-_', '+/'), true), true);
        if (!is_array($claims) || ($claims['iss'] ?? '') !== self::ISSUER) {
            throw new \DomainException('bad issuer');
        }
        if ((int) ($claims['exp'] ?? 0) <= ($now ?? time())) {
            throw new \DomainException('token expired');
        }
        if (($claims['tenant'] ?? '') !== strtolower($requestTenantHost) || !isset($claims['uid'])) {
            throw new \DomainException('token is not valid for this tenant');
        }

        return $claims;
    }
}
