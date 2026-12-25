<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service;

use ControleOnline\Controller\OAuthController;
use ControleOnline\Controller\OAuthMetadataController;
use ControleOnline\Entity\People;
use ControleOnline\Entity\User;
use ControleOnline\EventListener\OAuthTenantRequestListener;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\OAuth\OAuthException;
use ControleOnline\Service\OAuth\OAuthRefreshTokenStoreInterface;
use ControleOnline\Service\OAuthService;
use ControleOnline\Service\PublicAppUrlResolver;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Durable MCP OAuth: refresh_token grant, rotation, reuse detection and
 * mcp:write consent (api-platform-mcp#230 / #224).
 */
final class OAuthRefreshTokenTest extends TestCase
{
    private InMemoryRefreshTokenStore $store;
    private ArrayAdapter $cache;
    private OAuthService $oauthService;
    private string $authorizedTenant = 'tenant-a.example';

    protected function setUp(): void
    {
        $this->store = new InMemoryRefreshTokenStore();
        $this->cache = new ArrayAdapter();
        $this->oauthService = $this->service(['mcp:read', 'mcp:write'], $this->store, $this->cache);
    }

    public function testAuthorizationCodeIssuesRefreshTokenStoredOnlyAsHash(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read']);

        self::assertArrayHasKey('refresh_token', $grant['tokens']);
        self::assertSame(900, $grant['tokens']['expires_in']);
        self::assertCount(1, $this->store->records);
        $record = array_values($this->store->records)[0];
        self::assertSame(hash('sha256', $grant['tokens']['refresh_token']), $record['token_hash']);
        self::assertStringNotContainsString($grant['tokens']['refresh_token'], json_encode($this->store->records, JSON_THROW_ON_ERROR));
        self::assertSame('tenant-a.example', $record['tenant']);
        self::assertSame(OAuthService::DEFAULT_REFRESH_TOKEN_TTL, $record['expires_at'] - $record['created_at']);
    }

    public function testValidRefreshRotatesAndKeepsUserTenantAndScope(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read']);

        $refreshed = $this->refresh($grant['client_id'], $grant['tokens']['refresh_token']);

        self::assertNotSame($grant['tokens']['refresh_token'], $refreshed['refresh_token']);
        self::assertNotSame($grant['tokens']['access_token'], $refreshed['access_token']);
        $claims = $this->oauthService->resolveAccessToken($refreshed['access_token']);
        self::assertSame(42, $claims['sub']);
        self::assertSame('tenant-a.example', $claims['tenant']);
        self::assertSame('mcp:read', $claims['scope']);
        self::assertNotNull($this->store->records[hash('sha256', $grant['tokens']['refresh_token'])]['rotated_at']);

        // The rotated successor keeps working (chain of refreshes).
        $again = $this->refresh($grant['client_id'], $refreshed['refresh_token']);
        self::assertArrayHasKey('access_token', $again);
    }

    public function testReusingRotatedRefreshTokenRevokesTheWholeFamily(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read']);
        $refreshed = $this->refresh($grant['client_id'], $grant['tokens']['refresh_token']);
        // Simulate a replay well after the parallel-refresh grace window.
        $this->store->records[hash('sha256', $grant['tokens']['refresh_token'])]['rotated_at'] -= 60;

        try {
            $this->refresh($grant['client_id'], $grant['tokens']['refresh_token']);
            self::fail('Reused refresh token must be rejected');
        } catch (OAuthException $exception) {
            self::assertSame('invalid_grant', $exception->getError());
        }

        // The legitimate successor and its access token are dead as well.
        $this->assertGrantRejected(fn () => $this->refresh($grant['client_id'], $refreshed['refresh_token']));
        $this->expectException(\InvalidArgumentException::class);
        $this->oauthService->resolveAccessToken($refreshed['access_token']);
    }

    public function testParallelReuseInsideGraceWindowSucceedsWithinTheSameFamily(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read']);
        $first = $this->refresh($grant['client_id'], $grant['tokens']['refresh_token']);

        // The losing request of a parallel refresh (api-platform-mcp#224) must not get invalid_grant.
        $second = $this->refresh($grant['client_id'], $grant['tokens']['refresh_token']);

        self::assertNotSame($first['refresh_token'], $second['refresh_token']);
        $claims = $this->oauthService->resolveAccessToken($second['access_token']);
        self::assertSame(42, $claims['sub']);
        self::assertSame('tenant-a.example', $claims['tenant']);
        self::assertSame('mcp:read', $claims['scope']);
        $originalFamily = $this->store->records[hash('sha256', $grant['tokens']['refresh_token'])]['family_id'];
        self::assertSame($originalFamily, $this->store->records[hash('sha256', $second['refresh_token'])]['family_id']);

        // Both successors keep the connector alive and nothing was revoked.
        self::assertArrayHasKey('refresh_token', $this->refresh($grant['client_id'], $first['refresh_token']));
        self::assertArrayHasKey('refresh_token', $this->refresh($grant['client_id'], $second['refresh_token']));
        $this->oauthService->resolveAccessToken($first['access_token']);
    }

    public function testRequestThatLosesTheRotationRaceStillGetsTokens(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read']);
        $tokenHash = hash('sha256', $grant['tokens']['refresh_token']);
        // A concurrent request rotates the token between find() and rotate().
        $this->store->beforeRotate = function () use ($tokenHash): void {
            $this->store->beforeRotate = null;
            $this->store->records[$tokenHash]['rotated_at'] = time();
        };

        $refreshed = $this->refresh($grant['client_id'], $grant['tokens']['refresh_token']);

        self::assertArrayHasKey('access_token', $refreshed);
        self::assertNull($this->store->records[hash('sha256', $refreshed['refresh_token'])]['revoked_at']);
    }

    public function testGraceWindowDoesNotReviveRevokedOrForeignTokens(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read']);
        $this->refresh($grant['client_id'], $grant['tokens']['refresh_token']);
        $otherClient = $this->oauthService->registerClient([
            'client_name' => 'Other MCP',
            'redirect_uris' => ['https://other.example/callback'],
        ]);

        // Another client replaying inside the window kills the family instead of getting tokens.
        $this->assertGrantRejected(fn () => $this->refresh($otherClient['client_id'], $grant['tokens']['refresh_token']));
        $this->assertGrantRejected(fn () => $this->refresh($grant['client_id'], $grant['tokens']['refresh_token']));
    }

    public function testRefreshFromAnotherClientIsRejected(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read']);
        $otherClient = $this->oauthService->registerClient([
            'client_name' => 'Other MCP',
            'redirect_uris' => ['https://other.example/callback'],
        ]);

        $this->assertGrantRejected(fn () => $this->refresh($otherClient['client_id'], $grant['tokens']['refresh_token']));
        // A leaked token presented by another client revokes the family.
        $this->assertGrantRejected(fn () => $this->refresh($grant['client_id'], $grant['tokens']['refresh_token']));
    }

    public function testRefreshCannotSwitchTenant(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read']);

        $this->assertGrantRejected(fn () => $this->oauthService->exchangeToken([
            'grant_type' => 'refresh_token',
            'client_id' => $grant['client_id'],
            'refresh_token' => $grant['tokens']['refresh_token'],
            'resource' => $this->oauthService->protectedResourceIdentifier('tenant-b.example'),
        ]));

        // Same tenant resource is accepted.
        $ok = $this->oauthService->exchangeToken([
            'grant_type' => 'refresh_token',
            'client_id' => $grant['client_id'],
            'refresh_token' => $grant['tokens']['refresh_token'],
            'resource' => $this->oauthService->protectedResourceIdentifier('tenant-a.example'),
        ]);
        self::assertSame('tenant-a.example', $this->oauthService->resolveAccessToken($ok['access_token'])['tenant']);
    }

    public function testRefreshTokenSignedForAnotherTenantDatabaseIsRejected(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read']);
        // Same family, but the stored row says another tenant (e.g. copied across databases).
        $hash = hash('sha256', $grant['tokens']['refresh_token']);
        $this->store->records[$hash]['tenant'] = 'tenant-b.example';

        $this->assertGrantRejected(fn () => $this->refresh($grant['client_id'], $grant['tokens']['refresh_token']));
    }

    public function testRefreshCannotBroadenScopeButMayNarrowIt(): void
    {
        $readOnly = $this->connect(['scope' => 'mcp:read']);
        try {
            $this->oauthService->exchangeToken([
                'grant_type' => 'refresh_token',
                'client_id' => $readOnly['client_id'],
                'refresh_token' => $readOnly['tokens']['refresh_token'],
                'scope' => 'mcp:read mcp:write',
            ]);
            self::fail('Scope escalation must be rejected');
        } catch (OAuthException $exception) {
            self::assertSame('invalid_scope', $exception->getError());
        }

        $write = $this->connect(['scope' => 'mcp:read mcp:write']);
        $narrowed = $this->oauthService->exchangeToken([
            'grant_type' => 'refresh_token',
            'client_id' => $write['client_id'],
            'refresh_token' => $write['tokens']['refresh_token'],
            'scope' => 'mcp:read',
        ]);
        self::assertSame('mcp:read', $narrowed['scope']);
        // The family keeps the original grant for later refreshes.
        $full = $this->refresh($write['client_id'], $narrowed['refresh_token']);
        self::assertSame('mcp:read mcp:write', $full['scope']);
    }

    public function testWriteScopeIsGrantedOnlyWhenRequestedAndConsented(): void
    {
        $default = $this->connect([]);
        self::assertSame('mcp:read', $default['tokens']['scope']);

        $write = $this->connect(['scope' => 'mcp:write']);
        self::assertSame('mcp:read mcp:write', $write['tokens']['scope']);
        self::assertSame('mcp:read mcp:write', $this->oauthService->resolveAccessToken($write['tokens']['access_token'])['scope']);

        // Denied consent issues nothing.
        $client = $this->oauthService->registerClient(['client_name' => 'MCP', 'redirect_uris' => ['https://client.example/cb']]);
        $denied = $this->oauthService->authorize($this->activeUser(42), [
            ...$this->authorizationParams($client, str_repeat('d', 43), ['scope' => 'mcp:read mcp:write']),
            'decision' => 'deny',
        ]);
        self::assertStringContainsString('error=access_denied', $denied['redirect_to']);
        self::assertStringNotContainsString('code=', $denied['redirect_to']);

        // A server that does not allow mcp:write rejects it.
        $readOnlyServer = $this->service(['mcp:read'], new InMemoryRefreshTokenStore(), new ArrayAdapter());
        $readOnlyClient = $readOnlyServer->registerClient(['client_name' => 'MCP', 'redirect_uris' => ['https://client.example/cb']]);
        $this->expectException(\InvalidArgumentException::class);
        $readOnlyServer->validateAuthorizationRequest(
            $this->authorizationParams($readOnlyClient, str_repeat('e', 43), ['scope' => 'mcp:write'])
        );
    }

    public function testRevokingRefreshTokenRevokesFamilyAndItsAccessTokens(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read']);

        $this->oauthService->revokeToken($grant['tokens']['refresh_token'], $grant['client_id'], 'refresh_token');

        $this->assertGrantRejected(fn () => $this->refresh($grant['client_id'], $grant['tokens']['refresh_token']));
        $this->expectException(\InvalidArgumentException::class);
        $this->oauthService->resolveAccessToken($grant['tokens']['access_token']);
    }

    public function testRevocationByAnotherClientIsIgnored(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read']);
        $other = $this->oauthService->registerClient(['client_name' => 'Other', 'redirect_uris' => ['https://o.example/cb']]);

        $this->oauthService->revokeToken($grant['tokens']['refresh_token'], $other['client_id']);

        self::assertArrayHasKey('access_token', $this->refresh($grant['client_id'], $grant['tokens']['refresh_token']));
    }

    public function testMetadataAdvertisesRefreshGrantAndWriteScope(): void
    {
        $controller = new OAuthMetadataController($this->oauthService);

        $server = json_decode((string) $controller->authorizationServer()->getContent(), true);
        self::assertSame(['authorization_code', 'refresh_token'], $server['grant_types_supported']);
        self::assertSame(['mcp:read', 'mcp:write'], $server['scopes_supported']);
        self::assertSame(['S256'], $server['code_challenge_methods_supported']);

        $resource = json_decode((string) $controller->protectedResource('erp.jaguncos.com.br')->getContent(), true);
        self::assertSame(['mcp:read', 'mcp:write'], $resource['scopes_supported']);
        self::assertSame('https://api.controleonline.com/mcp/erp.jaguncos.com.br', $resource['resource']);
    }

    public function testTokenEndpointMapsErrorsAndNeverTurnsOutagesIntoInvalidGrant(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read']);
        $body = [
            'grant_type' => 'refresh_token',
            'client_id' => $grant['client_id'],
            'refresh_token' => $grant['tokens']['refresh_token'],
        ];

        $ok = $this->controller($this->oauthService)->token(Request::create('/oauth/token', 'POST', $body));
        self::assertSame(200, $ok->getStatusCode());
        self::assertArrayHasKey('refresh_token', json_decode((string) $ok->getContent(), true));

        $unsupported = $this->controller($this->oauthService)->token(Request::create('/oauth/token', 'POST', ['grant_type' => 'password']));
        self::assertSame(400, $unsupported->getStatusCode());
        self::assertSame('unsupported_grant_type', json_decode((string) $unsupported->getContent(), true)['error']);

        $brokenStore = new InMemoryRefreshTokenStore();
        $broken = $this->service(['mcp:read', 'mcp:write'], $brokenStore, new ArrayAdapter());
        $brokenGrant = $this->connect(['scope' => 'mcp:read'], $broken);
        $brokenStore->failWith = new \RuntimeException('SQLSTATE[HY000] [2002] Connection refused');
        $outage = $this->controller($broken)->token(Request::create('/oauth/token', 'POST', [
            'grant_type' => 'refresh_token',
            'client_id' => $brokenGrant['client_id'],
            'refresh_token' => $brokenGrant['tokens']['refresh_token'],
        ]));
        self::assertSame(503, $outage->getStatusCode());
        self::assertSame('temporarily_unavailable', json_decode((string) $outage->getContent(), true)['error']);
        self::assertStringNotContainsString('SQLSTATE', (string) $outage->getContent());

        // After the outage the same refresh token still works (nothing was consumed).
        $brokenStore->failWith = null;
        self::assertArrayHasKey('access_token', $this->refresh($brokenGrant['client_id'], $brokenGrant['tokens']['refresh_token'], $broken));
    }

    public function testRefreshGrantSelectsTenantFromSignedTokenBeforeDatabaseSwitch(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read']);
        $request = Request::create('/oauth/token', 'POST', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $grant['tokens']['refresh_token'],
        ]);
        $request->headers->set('app-domain', 'attacker.example');
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        (new OAuthTenantRequestListener($this->oauthService))->onKernelRequest($event);

        self::assertNull($event->getResponse());
        self::assertSame('tenant-a.example', $request->headers->get('app-domain'));

        $forged = Request::create('/oauth/token', 'POST', ['grant_type' => 'refresh_token', 'refresh_token' => 'forged.token.value']);
        $forgedEvent = new RequestEvent($this->createStub(HttpKernelInterface::class), $forged, HttpKernelInterface::MAIN_REQUEST);
        (new OAuthTenantRequestListener($this->oauthService))->onKernelRequest($forgedEvent);
        self::assertSame(400, $forgedEvent->getResponse()?->getStatusCode());
    }

    public function testRevokeSelectsTenantFromSignedToken(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read']);
        $request = Request::create('/oauth/revoke', 'POST', ['token' => $grant['tokens']['refresh_token']]);
        $request->headers->set('app-domain', 'attacker.example');
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        (new OAuthTenantRequestListener($this->oauthService))->onKernelRequest($event);

        self::assertNull($event->getResponse());
        self::assertSame('tenant-a.example', $request->headers->get('app-domain'));
    }

    public function testTransientFailureWithValidMcpTokenAnswers503Not401(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read']);
        $failingCache = $this->createStub(CacheItemPoolInterface::class);
        $failingCache->method('getItem')->willThrowException(new \RuntimeException('cache backend down'));
        $service = $this->service(['mcp:read', 'mcp:write'], $this->store, $failingCache);

        $request = Request::create('/mcp/tenant-a.example', 'POST');
        $request->headers->set('Authorization', 'Bearer ' . $grant['tokens']['access_token']);
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        (new OAuthTenantRequestListener($service))->onKernelRequest($event);

        self::assertSame(503, $event->getResponse()?->getStatusCode());
        self::assertSame('5', $event->getResponse()?->headers->get('Retry-After'));
        self::assertTrue($event->isPropagationStopped());
    }

    public function testMcpRequestExposesGrantedScopesToTheMcpModule(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read mcp:write']);
        $request = Request::create('/mcp/tenant-a.example', 'POST');
        $request->headers->set('Authorization', 'Bearer ' . $grant['tokens']['access_token']);
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        (new OAuthTenantRequestListener($this->oauthService))->onKernelRequest($event);

        self::assertNull($event->getResponse());
        self::assertSame('mcp:read mcp:write', $request->attributes->get('oauth_scopes'));
    }

    public function testServerWithoutStoreKeepsLegacyBehaviour(): void
    {
        $legacy = $this->service(['mcp:read'], null, new ArrayAdapter());
        $grant = $this->connect(['scope' => 'mcp:read'], $legacy);

        self::assertArrayNotHasKey('refresh_token', $grant['tokens']);
        self::assertSame(['authorization_code'], $legacy->getSupportedGrantTypes());
    }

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

    private function controller(OAuthService $service): OAuthController
    {
        return new OAuthController(
            $service,
            $this->createStub(PublicAppUrlResolver::class),
            $this->createStub(Security::class),
        );
    }

    private function activeUser(int $id): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);
        $user->setPeople((new People())->setEnabled(1));

        return $user;
    }
}

final class InMemoryRefreshTokenStore implements OAuthRefreshTokenStoreInterface
{
    /** @var array<string, array<string, mixed>> */
    public array $records = [];
    public ?\Throwable $failWith = null;
    /** Runs at the start of rotate() to simulate a concurrent request winning the race. */
    public ?\Closure $beforeRotate = null;

    public function create(array $record): void
    {
        $this->guard();
        $this->records[$record['token_hash']] = [...$record, 'rotated_at' => null, 'revoked_at' => null];
    }

    public function find(string $tokenHash): ?array
    {
        $this->guard();

        return $this->records[$tokenHash] ?? null;
    }

    public function rotate(string $oldTokenHash, array $newRecord, int $now): bool
    {
        $this->guard();
        if ($this->beforeRotate !== null) {
            ($this->beforeRotate)();
        }
        $old = $this->records[$oldTokenHash] ?? null;
        if ($old === null || $old['rotated_at'] !== null || $old['revoked_at'] !== null) {
            return false;
        }
        $this->records[$oldTokenHash]['rotated_at'] = $now;
        $this->records[$newRecord['token_hash']] = [...$newRecord, 'rotated_at' => null, 'revoked_at' => null];

        return true;
    }

    public function revokeFamily(string $familyId, int $now): void
    {
        $this->guard();
        foreach ($this->records as $hash => $record) {
            if ($record['family_id'] === $familyId && $record['revoked_at'] === null) {
                $this->records[$hash]['revoked_at'] = $now;
            }
        }
    }

    private function guard(): void
    {
        if ($this->failWith !== null) {
            throw $this->failWith;
        }
    }
}
