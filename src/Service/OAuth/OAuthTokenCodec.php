<?php

declare(strict_types=1);

namespace ControleOnline\Service\OAuth;

/**
 * HS256 signing and verification of the stateless OAuth artifacts (client_id,
 * authorization code, access and refresh tokens). Extracted from OAuthService
 * (api-platform-mcp#230) so every OAuth collaborator shares one codec.
 */
final class OAuthTokenCodec
{
    public function __construct(private readonly string $secret)
    {
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function sign(array $claims): string
    {
        $header = self::base64UrlEncode(json_encode(
            ['alg' => 'HS256', 'typ' => 'JWT'],
            JSON_THROW_ON_ERROR
        ));
        $payload = self::base64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $signature = self::base64UrlEncode(hash_hmac('sha256', $header . '.' . $payload, $this->secret, true));

        return $header . '.' . $payload . '.' . $signature;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException when the signature, type or expiry is invalid
     */
    public function decode(string $token, string $expectedType): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new \InvalidArgumentException('Invalid OAuth token');
        }

        [$header, $payload, $signature] = $parts;
        $expectedSignature = self::base64UrlEncode(hash_hmac('sha256', $header . '.' . $payload, $this->secret, true));
        if (!hash_equals($expectedSignature, $signature)) {
            throw new \InvalidArgumentException('Invalid OAuth token');
        }

        $headerData = json_decode(self::base64UrlDecode($header), true);
        $claims = json_decode(self::base64UrlDecode($payload), true);
        if (!is_array($headerData) || ($headerData['alg'] ?? null) !== 'HS256'
            || !is_array($claims) || ($claims['type'] ?? null) !== $expectedType
            || !is_int($claims['exp'] ?? null) || $claims['exp'] < time()) {
            throw new \InvalidArgumentException('Expired or invalid OAuth token');
        }

        return $claims;
    }

    public static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false) {
            throw new \InvalidArgumentException('Invalid OAuth token');
        }

        return $decoded;
    }
}
