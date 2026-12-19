<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service;

use ControleOnline\Controller\OAuthController;
use ControleOnline\Controller\OAuthMetadataController;
use ControleOnline\Entity\People;
use ControleOnline\Entity\User;
use ControleOnline\EventListener\OAuthTenantRequestListener;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\OAuthService;
use ControleOnline\Service\OAuthTemporarilyUnavailableException;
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
 * api-platform-users#78 / api-platform-mcp#224: the MCP connector must survive access-token
 * expiry (refresh), parallel refreshes (rotation grace) and transient storage failures (503).
 */
final class OAuthRefreshTokenTest extends TestCase
{
    private const SECRET = 'unit-test-oauth-signing-secret';
    private ArrayAdapter $cache;
    private OAuthService $oauthService;
    private DomainService $domainService;

    protected function setUp(): void
    {
        $domainService = $this->createStub(DomainService::class);
        $domainService->method('getDomain')->willReturn('tenant-a.example');
        $domainService->method('getMainDomain')->willReturn('api.controleonline.com');
        $this->domainService = $domainService;
        $this->cache = new ArrayAdapter();
        $this->oauthService = $this->service($this->cache);
    }

    public function testCodeExchangeIssuesRefreshTokenAndMetadataAdvertisesTheGrant(): void
    {
        [$tokens] = $this->connect();

        self::assertIsString($tokens['refresh_token']);
        self::assertSame(3600, $tokens['expires_in']);
        $metadata = json_decode((string) (new OAuthMetadataController($this->oauthService))->authorizationServer()->getContent(), true);
        self::assertContains('refresh_token', $metadata['grant_types_supported']);
    }

    public function testValidRefreshIssuesWorkingAccessTokenWithSameUserTenantAndScope(): void
    {
        [$tokens, $clientId] = $this->connect();

        $refreshed = $this->oauthService->refreshAccessToken([
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens['refresh_token'],
        ]);

        $claims = $this->oauthService->resolveAccessToken($refreshed['access_token']);
        self::assertSame(42, $claims['sub']);
        self::assertSame('tenant-a.example', $claims['tenant']);
        self::assertSame('mcp:read', $refreshed['scope']);
        self::assertNotSame($tokens['refresh_token'], $refreshed['refresh_token']);

        // The new refresh token keeps the session going (sliding lifetime).
        $again = $this->oauthService->refreshAccessToken([
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $refreshed['refresh_token'],
        ]);
        self::assertIsString($again['access_token']);
    }

    public function testParallelRefreshOfTheSameRotatedTokenSucceedsWithinGrace(): void
    {
        [$tokens, $clientId] = $this->connect();
        $params = ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $tokens['refresh_token']];

        $first = $this->oauthService->refreshAccessToken($params);
        $second = $this->oauthService->refreshAccessToken($params);

        self::assertSame(42, $this->oauthService->resolveAccessToken($first['access_token'])['sub']);
        self::assertSame(42, $this->oauthService->resolveAccessToken($second['access_token'])['sub']);
    }

    public function testReplayedRefreshTokenAfterGraceIsRefused(): void
    {
        [$tokens, $clientId] = $this->connect();
        $jti = $this->claims($tokens['refresh_token'])['jti'];
        $item = $this->cache->getItem('users.oauth.refresh_token_rotated.' . hash('sha256', $jti));
        $item->set(time() - 600);
        $this->cache->save($item);

        $this->expectException(\InvalidArgumentException::class);
        $this->oauthService->refreshAccessToken([
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens['refresh_token'],
        ]);
    }

    public function testRefreshTokenIsBoundToItsClientAndCannotWidenScope(): void
    {
        [$tokens] = $this->connect();
        $other = $this->oauthService->registerClient(['client_name' => 'Other', 'redirect_uris' => ['https://other.example/cb']]);

        try {
            $this->oauthService->refreshAccessToken([
                'grant_type' => 'refresh_token',
                'client_id' => $other['client_id'],
                'refresh_token' => $tokens['refresh_token'],
            ]);
            self::fail('Refresh token accepted for another client');
        } catch (\InvalidArgumentException) {
        }

        $this->expectException(\InvalidArgumentException::class);
        [$tokens, $clientId] = $this->connect();
        $this->oauthService->refreshAccessToken([
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens['refresh_token'],
            'scope' => 'mcp:read mcp:write',
        ]);
    }

    public function testAccessTokenIsNotAcceptedAsRefreshToken(): void
    {
        [$tokens, $clientId] = $this->connect();

        $this->expectException(\InvalidArgumentException::class);
        $this->oauthService->refreshAccessToken([
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens['access_token'],
        ]);
    }

    public function testRevokedRefreshTokenIsRefused(): void
    {
        [$tokens, $clientId] = $this->connect();
        $this->oauthService->revokeAccessToken($tokens['refresh_token'], $clientId);

        $this->expectException(\InvalidArgumentException::class);
        $this->oauthService->refreshAccessToken([
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens['refresh_token'],
        ]);
    }

    public function testTokenEndpointRefreshesAndListenerTakesTenantFromSignedRefreshToken(): void
    {
        [$tokens, $clientId] = $this->connect();
        $request = Request::create('/oauth/token', 'POST', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens['refresh_token'],
        ]);
        $request->headers->set('app-domain', 'attacker.example');
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        (new OAuthTenantRequestListener($this->oauthService))->onKernelRequest($event);

        self::assertNull($event->getResponse());
        self::assertSame('tenant-a.example', $request->headers->get('app-domain'));

        $response = $this->controller($this->oauthService)->token($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertArrayHasKey('refresh_token', json_decode((string) $response->getContent(), true));
    }

    public function testTransientCacheFailureOnMcpAnswers503InsteadOf401(): void
    {
        [$tokens] = $this->connect();
        $broken = $this->service($this->brokenCache());
        $request = Request::create('/mcp', 'POST');
        $request->headers->set('Authorization', 'Bearer ' . $tokens['access_token']);
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        (new OAuthTenantRequestListener($broken))->onKernelRequest($event);

        self::assertSame(503, $event->getResponse()?->getStatusCode());
        self::assertSame('5', $event->getResponse()?->headers->get('Retry-After'));
    }

    public function testTransientCacheFailureOnRefreshAnswers503InsteadOfInvalidGrant(): void
    {
        [$tokens, $clientId] = $this->connect();
        $broken = $this->service($this->brokenCache());
        $params = ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $tokens['refresh_token']];

        try {
            $broken->refreshAccessToken($params);
            self::fail('Transient failure was not reported as such');
        } catch (OAuthTemporarilyUnavailableException) {
        }

        $response = $this->controller($broken)->token(Request::create('/oauth/token', 'POST', $params));
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('temporarily_unavailable', json_decode((string) $response->getContent(), true)['error']);
    }

    /** @return array{0: array<string, mixed>, 1: string} */
    private function connect(): array
    {
        $client = $this->oauthService->registerClient([
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ]);
        $verifier = str_repeat('v', 43);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 42);
        $user->setPeople((new People())->setEnabled(1));
        $authorization = $this->oauthService->authorize($user, [
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'resource' => $this->oauthService->protectedResourceIdentifier('tenant-a.example'),
            'state' => 'state',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'mcp:read',
            'decision' => 'approve',
        ]);
        parse_str((string) parse_url($authorization['redirect_to'], PHP_URL_QUERY), $callback);

        return [$this->oauthService->exchangeAuthorizationCode([
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code' => $callback['code'],
            'code_verifier' => $verifier,
        ]), $client['client_id']];
    }

    private function service(CacheItemPoolInterface $cache): OAuthService
    {
        return new OAuthService(
            self::SECRET,
            'api.controleonline.com',
            ['mcp:read'],
            $this->domainService,
            $cache,
            new LockFactory(new InMemoryStore()),
            ['mcp:read']
        );
    }

    private function brokenCache(): CacheItemPoolInterface
    {
        $cache = $this->createStub(CacheItemPoolInterface::class);
        $cache->method('getItem')->willThrowException(new \RuntimeException('cache backend down'));

        return $cache;
    }

    private function controller(OAuthService $service): OAuthController
    {
        return new OAuthController(
            $service,
            $this->createStub(PublicAppUrlResolver::class),
            $this->createStub(Security::class),
        );
    }

    /** @return array<string, mixed> */
    private function claims(string $token): array
    {
        return json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
    }
}
