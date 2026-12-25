<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\User;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\OAuth\OAuthException;
use ControleOnline\Service\OAuth\OAuthRefreshTokenStoreInterface;
use ControleOnline\Service\OAuthService;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Shared OAuth server / connect / refresh helpers for TestCase classes
 * covering the durable MCP refresh token flow (api-platform-users#78).
 */
trait OAuthRefreshTokenFixtures
{
    private OAuthService $oauthService;
    private string $authorizedTenant = 'tenant-a.example';

    /**
     * @param list<string> $allowedScopes
     */
    private function service(array $allowedScopes, ?OAuthRefreshTokenStoreInterface $store, CacheItemPoolInterface $cache): OAuthService
    {
        $domainService = $this->createStub(DomainService::class);
        $domainService->method('getDomain')->willReturnCallback(fn (): string => $this->authorizedTenant);
        $domainService->method('getMainDomain')->willReturn('api.controleonline.com');

        return new OAuthService(
            'unit-test-oauth-signing-secret',
            'api.controleonline.com',
            $allowedScopes,
            $domainService,
            $cache,
            new LockFactory(new InMemoryStore()),
            ['mcp:read'],
            $store,
        );
    }

    /**
     * @param array<string, string> $extra
     * @return array{client_id: string, tokens: array<string, mixed>}
     */
    private function connect(array $extra, ?OAuthService $service = null): array
    {
        $service ??= $this->oauthService;
        $client = $service->registerClient([
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ]);
        $verifier = bin2hex(random_bytes(24));
        $authorization = $service->authorize($this->activeUser(42), [
            ...$this->authorizationParams($client, $verifier, $extra),
            'decision' => 'approve',
        ]);
        parse_str((string) parse_url($authorization['redirect_to'], PHP_URL_QUERY), $callback);

        $tokens = $service->exchangeToken([
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code' => $callback['code'],
            'code_verifier' => $verifier,
        ]);

        return ['client_id' => $client['client_id'], 'tokens' => $tokens];
    }

    /**
     * @param array{client_id: string, redirect_uris: list<string>} $client
     * @param array<string, string> $extra
     * @return array<string, string>
     */
    private function authorizationParams(array $client, string $verifier, array $extra): array
    {
        return [
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'resource' => 'https://api.controleonline.com/mcp/tenant-a.example',
            'state' => bin2hex(random_bytes(8)),
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            ...$extra,
        ];
    }

    /** @return array<string, mixed> */
    private function refresh(string $clientId, string $refreshToken, ?OAuthService $service = null): array
    {
        return ($service ?? $this->oauthService)->exchangeToken([
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $refreshToken,
        ]);
    }

    private function assertGrantRejected(callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected invalid_grant');
        } catch (OAuthException $exception) {
            self::assertSame('invalid_grant', $exception->getError());
        }
    }

    private function activeUser(int $id): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);
        $user->setPeople((new People())->setEnabled(1));

        return $user;
    }
}
