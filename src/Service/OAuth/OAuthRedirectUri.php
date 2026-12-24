<?php

declare(strict_types=1);

namespace ControleOnline\Service\OAuth;

/**
 * Redirect URI rules shared by client registration and the authorize
 * endpoint, including the RFC 6749 §4.1.2.1 error redirect. Extracted from
 * OAuthService (api-platform-mcp#230).
 */
final class OAuthRedirectUri
{
    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]', '::1'];

    /**
     * https anywhere, or http only on loopback; never credentials or fragment.
     */
    public static function isAllowed(string $uri): bool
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

        return $scheme === 'http' && in_array($host, self::LOOPBACK_HOSTS, true);
    }

    /**
     * True only when the redirect URI is one of the signed client's registered
     * URIs: the precondition for sending any OAuth error back to the client.
     *
     * @param array<string, mixed> $client decoded client_id claims
     */
    public static function isRegistered(array $client, string $redirectUri): bool
    {
        return in_array($redirectUri, $client['redirect_uris'] ?? [], true) && self::isAllowed($redirectUri);
    }

    public static function authorizationError(string $redirectUri, string $error, string $description, string $state): string
    {
        $query = ['error' => $error, 'error_description' => $description];
        if ($state !== '' && strlen($state) <= 2048) {
            $query['state'] = $state;
        }

        return self::appendQuery($redirectUri, $query);
    }

    /** @param array<string, string> $query */
    public static function appendQuery(string $uri, array $query): string
    {
        return $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
