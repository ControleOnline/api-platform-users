<?php

declare(strict_types=1);

namespace ControleOnline\Service\OAuth;

/**
 * Dynamic Client Registration (RFC 7591) for public PKCE clients. The
 * client_id is a signed, stateless registration. Extracted from OAuthService
 * (api-platform-mcp#230).
 */
final class OAuthClientRegistrationService
{
    public const DEFAULT_CLIENT_NAME = 'MCP Client';
    private const READ_SCOPE = 'mcp:read';
    private const CLIENT_ID_TTL = 315360000;

    /**
     * @param list<string> $allowedScopes
     * @param list<string> $defaultScopes
     * @param list<string> $supportedGrantTypes
     */
    public function __construct(
        private readonly OAuthTokenCodec $codec,
        private readonly array $allowedScopes,
        private readonly array $defaultScopes,
        private readonly array $supportedGrantTypes,
    ) {
    }

    /**
     * Only redirect_uris is required. Optional metadata, when sent, is
     * validated against what this server supports and echoed back.
     *
     * @param array<string, mixed> $registration
     * @return array{client_id: string, client_id_issued_at: int, client_name: string, redirect_uris: list<string>, grant_types: list<string>, response_types: list<string>, token_endpoint_auth_method: string, scope: string}
     *
     * @throws OAuthException invalid_client_metadata with a description
     */
    public function register(array $registration): array
    {
        $name = $this->clientName($registration);
        $redirectUris = $this->redirectUris($registration);

        $grantTypes = $this->registrationList($registration, 'grant_types', $this->supportedGrantTypes);
        if (array_diff($grantTypes, $this->supportedGrantTypes) !== []) {
            throw new OAuthException(
                'invalid_client_metadata',
                'Unsupported grant_types; supported: ' . implode(', ', $this->supportedGrantTypes)
            );
        }
        if (!in_array('authorization_code', $grantTypes, true)) {
            throw new OAuthException('invalid_client_metadata', 'grant_types must include authorization_code');
        }

        $responseTypes = $this->registrationList($registration, 'response_types', ['code']);
        if ($responseTypes !== ['code']) {
            throw new OAuthException('invalid_client_metadata', 'Unsupported response_types; supported: code');
        }

        if (($registration['token_endpoint_auth_method'] ?? 'none') !== 'none') {
            throw new OAuthException(
                'invalid_client_metadata',
                'Unsupported token_endpoint_auth_method; supported: none (public client with PKCE)'
            );
        }

        $scope = $this->scope($registration);
        $issuedAt = time();
        $clientId = $this->codec->sign([
            'type' => 'client',
            'client_name' => $name,
            'redirect_uris' => $redirectUris,
            'iat' => $issuedAt,
            'exp' => $issuedAt + self::CLIENT_ID_TTL,
        ]);

        return [
            'client_id' => $clientId,
            'client_id_issued_at' => $issuedAt,
            'client_name' => $name,
            'redirect_uris' => $redirectUris,
            'grant_types' => $grantTypes,
            'response_types' => $responseTypes,
            'token_endpoint_auth_method' => 'none',
            'scope' => $scope,
        ];
    }

    /** @param array<string, mixed> $registration */
    private function clientName(array $registration): string
    {
        $name = $registration['client_name'] ?? null;
        if ($name !== null && !is_string($name)) {
            throw new OAuthException('invalid_client_metadata', 'client_name must be a string');
        }
        $name = trim((string) $name);
        if ($name === '') {
            return self::DEFAULT_CLIENT_NAME;
        }
        if (mb_strlen($name) > 120) {
            throw new OAuthException('invalid_client_metadata', 'client_name must have at most 120 characters');
        }

        return $name;
    }

    /**
     * @param array<string, mixed> $registration
     * @return list<string>
     */
    private function redirectUris(array $registration): array
    {
        $redirectUris = $registration['redirect_uris'] ?? null;
        if (!is_array($redirectUris) || $redirectUris === [] || !array_is_list($redirectUris)) {
            throw new OAuthException('invalid_client_metadata', 'redirect_uris is required');
        }
        foreach ($redirectUris as $uri) {
            if (!is_string($uri)) {
                throw new OAuthException('invalid_client_metadata', 'redirect_uris must be strings');
            }
        }

        $redirectUris = array_values(array_unique(array_map('trim', $redirectUris)));
        if (count($redirectUris) > 10) {
            throw new OAuthException('invalid_client_metadata', 'At most 10 redirect_uris are allowed');
        }
        foreach ($redirectUris as $uri) {
            if (!OAuthRedirectUri::isAllowed($uri)) {
                throw new OAuthException(
                    'invalid_client_metadata',
                    'redirect_uris must use https, or http on localhost, without fragment or credentials'
                );
            }
        }

        return $redirectUris;
    }

    /** @param array<string, mixed> $registration */
    private function scope(array $registration): string
    {
        $scope = $registration['scope'] ?? null;
        if ($scope !== null && !is_string($scope)) {
            throw new OAuthException('invalid_client_metadata', 'scope must be a space-separated string');
        }
        $scopes = trim((string) $scope) === ''
            ? ($this->defaultScopes !== [] ? $this->defaultScopes : [self::READ_SCOPE])
            : (preg_split('/\s+/', trim((string) $scope)) ?: []);
        foreach ($scopes as $item) {
            if (!in_array($item, $this->allowedScopes, true)) {
                throw new OAuthException(
                    'invalid_client_metadata',
                    'Unsupported scope; supported: ' . implode(' ', $this->allowedScopes)
                );
            }
        }

        return implode(' ', array_values(array_unique($scopes)));
    }

    /**
     * @param array<string, mixed> $registration
     * @param list<string> $default
     * @return list<string>
     */
    private function registrationList(array $registration, string $field, array $default): array
    {
        if (!array_key_exists($field, $registration) || $registration[$field] === null) {
            return $default;
        }

        $value = $registration[$field];
        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            throw new OAuthException('invalid_client_metadata', $field . ' must be a non-empty array of strings');
        }
        foreach ($value as $item) {
            if (!is_string($item) || $item === '') {
                throw new OAuthException('invalid_client_metadata', $field . ' must be a non-empty array of strings');
            }
        }

        return array_values(array_unique($value));
    }
}
