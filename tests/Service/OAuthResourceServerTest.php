<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service;

use ControleOnline\Controller\OAuthMetadataController;
use ControleOnline\EventListener\OAuthTenantRequestListener;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\OAuth\OAuthAuthorizationRedirectException;
use ControleOnline\Service\OAuthResourceConfig;
use ControleOnline\Service\OAuthService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

require_once dirname(__DIR__) . '/Support/InMemoryRefreshTokenStore.php';
require_once dirname(__DIR__) . '/Support/OAuthRefreshTokenFixtures.php';

/** The API issues tokens for the MCP host, which only validates them (api-community#1144). */
final class OAuthResourceServerTest extends TestCase
{
    use OAuthRefreshTokenFixtures;

    private const API = 'https://api.controleonline.com';
    private const MCP = 'https://mcp.controleonline.com';

    private InMemoryRefreshTokenStore $store;

    protected function setUp(): void
    {
        $this->authorizedTenant = 'mcp.controleonline.com';
        $this->store = new InMemoryRefreshTokenStore();
        $this->oauthService = $this->server('api.controleonline.com', new OAuthResourceConfig(self::MCP));
    }

    #[DataProvider('mcpResources')]
    public function testTokenForTheMcpIsAcceptedOnlyByTheMcp(string $resource): void
    {
        $tokens = $this->connect(['resource' => $resource])['tokens'];

        $claims = $this->mcp()->resolveAccessToken($tokens['access_token']);
        self::assertSame(self::API, $claims['iss']);
        self::assertSame(self::MCP, $claims['aud']);
        self::assertSame('mcp.controleonline.com', $claims['tenant']);

        $this->assertTokenRefused($this->oauthService, $tokens['access_token']);
    }

    public static function mcpResources(): iterable
    {
        yield 'origin' => [self::MCP];
        yield 'with trailing slash, as URL parsers send it' => [self::MCP . '/'];
    }

    public function testApiTokenIsRefusedByTheMcp(): void
    {
        $this->authorizedTenant = 'tenant-a.example';
        $tokens = $this->connect([])['tokens'];

        self::assertSame(self::API . '/mcp', $this->oauthService->resolveAccessToken($tokens['access_token'])['aud']);
        $this->assertTokenRefused($this->mcp(), $tokens['access_token']);
    }

    public function testMcpDoesNotTrustATokenItWouldIssueItself(): void
    {
        $selfIssued = $this->connect(
            ['resource' => self::MCP],
            $this->server('mcp.controleonline.com', new OAuthResourceConfig(self::MCP))
        )['tokens']['access_token'];

        $this->assertTokenRefused($this->mcp(), $selfIssued);
    }

    public function testRefreshKeepsTheAudienceAndCannotMoveToAnotherResource(): void
    {
        ['client_id' => $clientId, 'tokens' => $tokens] = $this->connect(['resource' => self::MCP]);

        $this->assertGrantRejected(fn () => $this->oauthService->exchangeToken([
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens['refresh_token'],
            'resource' => self::API . '/mcp/mcp.controleonline.com',
        ]));

        $refreshed = $this->refresh($clientId, $tokens['refresh_token']);
        self::assertSame(self::MCP, $this->mcp()->resolveAccessToken($refreshed['access_token'])['aud']);
        $again = $this->refresh($clientId, $refreshed['refresh_token']);
        self::assertSame(self::MCP, $this->mcp()->resolveAccessToken($again['access_token'])['aud']);
    }

    public function testApiGrantCannotBeUpgradedToTheMcp(): void
    {
        ['client_id' => $clientId, 'tokens' => $tokens] = $this->connect([
            'resource' => self::API . '/mcp/mcp.controleonline.com',
        ]);

        $this->assertGrantRejected(fn () => $this->oauthService->exchangeToken([
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens['refresh_token'],
            'resource' => self::MCP,
        ]));
    }

    public function testRemovingTheResourceFromTheConfigurationEndsItsGrants(): void
    {
        ['client_id' => $clientId, 'tokens' => $tokens] = $this->connect(['resource' => self::MCP]);
        $withoutMcp = $this->server('api.controleonline.com', new OAuthResourceConfig());

        $this->assertGrantRejected(fn () => $this->refresh($clientId, $tokens['refresh_token'], $withoutMcp));
    }

    public function testRevokedMcpTokenIsRefused(): void
    {
        $cache = new ArrayAdapter();
        $api = $this->server('api.controleonline.com', new OAuthResourceConfig(self::MCP), $cache);
        ['client_id' => $clientId, 'tokens' => $tokens] = $this->connect(['resource' => self::MCP], $api);
        $api->revokeToken($tokens['access_token'], $clientId, 'access_token');

        $this->assertTokenRefused($this->mcp($cache), $tokens['access_token']);
    }

    #[DataProvider('refusedResources')]
    public function testOnlyTheExactConfiguredResourceIsAuthorized(string $resource, ?string $configured): void
    {
        $service = $this->server('api.controleonline.com', new OAuthResourceConfig($configured));

        $this->expectException(OAuthAuthorizationRedirectException::class);
        $this->connect(['resource' => $resource], $service);
    }

    public static function refusedResources(): iterable
    {
        yield 'not configured' => [self::MCP, null];
        yield 'other host' => ['https://evil.example', self::MCP];
        yield 'suffix host' => ['https://mcp.controleonline.com.evil.example', self::MCP];
        yield 'credentials' => ['https://mcp.controleonline.com@evil.example', self::MCP];
        yield 'plain http' => ['http://mcp.controleonline.com', self::MCP];
        yield 'path' => [self::MCP . '/mcp', self::MCP];
        yield 'query' => [self::MCP . '/?x=1', self::MCP];
    }

    public function testMcpMetadataPointsToTheApi(): void
    {
        $metadata = json_decode((string) (new OAuthMetadataController($this->mcp()))->protectedResource()->getContent(), true);

        self::assertSame(self::MCP, $metadata['resource']);
        self::assertSame([self::API], $metadata['authorization_servers']);
    }

    public function testApiMetadataIsUnchanged(): void
    {
        $metadata = json_decode((string) (new OAuthMetadataController($this->oauthService))->protectedResource()->getContent(), true);

        self::assertSame(self::API . '/mcp', $metadata['resource']);
        self::assertSame([self::API], $metadata['authorization_servers']);
    }

    public function testListenerAcceptsTheApiTokenOnTheMcpAndChallengesWithoutOne(): void
    {
        $token = $this->connect(['resource' => self::MCP])['tokens']['access_token'];

        $accepted = $this->mcpRequest($token);
        self::assertNull($accepted->getResponse());
        self::assertSame('mcp.controleonline.com', $accepted->getRequest()->headers->get('app-domain'));

        $challenged = $this->mcpRequest(null)->getResponse();
        self::assertSame(401, $challenged?->getStatusCode());
        self::assertStringContainsString(
            'resource_metadata="' . self::MCP . '/.well-known/oauth-protected-resource"',
            (string) $challenged->headers->get('WWW-Authenticate')
        );
    }

    #[DataProvider('halfConfigurations')]
    public function testHalfConfiguredResourceServerFailsClosed(?string $authorizationServer, ?string $resource): void
    {
        $this->expectException(\LogicException::class);
        new OAuthResourceConfig(null, $authorizationServer, $resource);
    }

    public static function halfConfigurations(): iterable
    {
        yield 'no resource' => [self::API, null];
        yield 'no authorization server' => ['', self::MCP];
        yield 'resource with path' => [self::API, self::MCP . '/mcp'];
        yield 'plain http' => ['http://api.controleonline.com', self::MCP];
    }

    private function mcpRequest(?string $token): RequestEvent
    {
        $request = Request::create(self::MCP . '/mcp', 'POST');
        if ($token !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $token);
        }
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        (new OAuthTenantRequestListener($this->mcp()))->onKernelRequest($event);

        return $event;
    }

    private function mcp(?ArrayAdapter $cache = null): OAuthService
    {
        return $this->server('mcp.controleonline.com', new OAuthResourceConfig(null, self::API, self::MCP), $cache);
    }

    private function server(string $host, OAuthResourceConfig $resources, ?ArrayAdapter $cache = null): OAuthService
    {
        $domainService = $this->createStub(DomainService::class);
        $domainService->method('getDomain')->willReturnCallback(fn (): string => $this->authorizedTenant);
        $domainService->method('getMainDomain')->willReturn($host);

        return new OAuthService(
            'unit-test-oauth-signing-secret',
            $host,
            ['mcp:read', 'mcp:write'],
            $domainService,
            $cache ?? new ArrayAdapter(),
            new LockFactory(new InMemoryStore()),
            ['mcp:read'],
            $this->store,
            resources: $resources,
        );
    }

    private function assertTokenRefused(OAuthService $service, string $token): void
    {
        try {
            $service->resolveAccessToken($token);
            self::fail('Token should be refused');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Invalid access token', $exception->getMessage());
        }
    }
}
