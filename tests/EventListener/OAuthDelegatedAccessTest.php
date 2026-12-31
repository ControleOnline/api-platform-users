<?php

declare(strict_types=1);

namespace ControleOnline\Tests\EventListener;

use ControleOnline\Entity\People;
use ControleOnline\EventListener\OAuthDelegatedAccessListener;
use ControleOnline\EventListener\OAuthTenantRequestListener;
use ControleOnline\Security\OAuthAccessTokenAuthenticator;
use ControleOnline\Service\ApiCatalog\ApiCatalog;
use ControleOnline\Service\ApiCatalog\ApiCatalogContributorInterface;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\MyCompaniesApiCatalog;
use ControleOnline\Service\OAuthOperableCompanies;
use ControleOnline\Service\OAuthResourceConfig;
use ControleOnline\Service\OAuthService;
use ControleOnline\Service\PeopleRoleService;
use ControleOnline\Tests\Service\InMemoryRefreshTokenStore;
use ControleOnline\Tests\Service\OAuthRefreshTokenFixtures;
use Doctrine\ORM\EntityManagerInterface;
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

/** The MCP forwards its user's token to ordinary API routes (api-community#1144). */
final class OAuthDelegatedAccessTest extends TestCase
{
    use OAuthRefreshTokenFixtures;

    private const MCP = 'https://mcp.controleonline.com';

    protected function setUp(): void
    {
        $this->authorizedTenant = 'mcp.controleonline.com';
        $this->oauthService = $this->api(self::MCP);
    }

    public function testMcpTokenIdentifiesTheUserAndTenantOnApiRoutes(): void
    {
        $request = $this->tokenRequest($this->token(self::MCP), ['HTTP_API_TOKEN' => 'someone-else', 'HTTP_APP_DOMAIN' => 'other.example']);

        self::assertSame('mcp.controleonline.com', $request->headers->get('app-domain'));
        self::assertSame(42, $request->attributes->get('oauth_user_id'));
        self::assertFalse($request->headers->has('API-TOKEN'), 'A second identity must not ride along.');
        self::assertTrue($this->authenticator()->supports($request));
    }

    #[DataProvider('ignoredTokens')]
    public function testOtherTokensGiveNoAccessToApiRoutes(string $case): void
    {
        $token = match ($case) {
            'issued for the API /mcp' => $this->token('https://api.controleonline.com/mcp/mcp.controleonline.com'),
            'tampered' => $this->token(self::MCP) . 'x',
            'not ours' => 'aaa.bbb.ccc',
        };
        $request = $this->tokenRequest($token);

        self::assertFalse($request->attributes->has(OAuthAccessTokenAuthenticator::DELEGATED_CLAIMS_ATTRIBUTE));
        self::assertFalse($this->authenticator()->supports($request));
    }

    public static function ignoredTokens(): iterable
    {
        yield ['issued for the API /mcp'];
        yield ['tampered'];
        yield ['not ours'];
    }

    public function testFeatureIsOffWithoutConfiguration(): void
    {
        $token = $this->token(self::MCP);
        $this->oauthService = $this->api(null);

        self::assertFalse($this->tokenRequest($token)->attributes->has(OAuthAccessTokenAuthenticator::DELEGATED_CLAIMS_ATTRIBUTE));
    }

    #[DataProvider('calls')]
    public function testDelegatedAccessIsLimited(?string $error, string $scopes, string $method, string $uri, string $body = '', ?array $companies = null): void
    {
        $request = Request::create($uri, $method, content: $body);
        $request->attributes->add([OAuthAccessTokenAuthenticator::DELEGATED_CLAIMS_ATTRIBUTE => [], 'oauth_scopes' => $scopes]);
        if ($companies !== null) {
            $request->attributes->set(OAuthAccessTokenAuthenticator::COMPANY_IDS_ATTRIBUTE, $companies);
        }

        $response = $this->guard($request)->getResponse();
        self::assertSame($error, $response === null ? null : json_decode((string) $response->getContent(), true)['error']);
        self::assertSame($error === null ? null : 403, $response?->getStatusCode());
    }

    public static function calls(): iterable
    {
        yield 'catalog' => [null, 'mcp:read', 'GET', '/api-catalog'];
        yield 'no read scope' => ['insufficient_scope', 'mcp:write', 'GET', '/api-catalog'];
        yield 'listed read' => [null, 'mcp:read', 'GET', '/shop/items'];
        yield 'write with read scope' => ['operation_not_available', 'mcp:read', 'POST', '/shop/stock'];
        yield 'write with write scope' => [null, 'mcp:read mcp:write', 'POST', '/shop/stock'];
        yield 'undeclared mutation' => ['operation_not_available', 'mcp:read mcp:write', 'DELETE', '/people/1'];
        yield 'undeclared read' => ['operation_not_available', 'mcp:read', 'GET', '/users/1/api-key'];
        yield 'own companies' => [null, 'mcp:read', 'GET', '/my-companies'];
        yield 'own company, no selection' => [null, 'mcp:read', 'GET', '/shop/items?company_id=5'];
        yield 'chain company, no selection' => ['company_not_authorized', 'mcp:read', 'GET', '/shop/items?provider_id=9'];
        yield 'own but not ticked' => ['company_not_authorized', 'mcp:read', 'GET', '/shop/items?company_id=5', '', [3]];
        yield 'ticked but no longer linked' => ['company_not_authorized', 'mcp:read', 'GET', '/shop/items?company_id=8', '', [8]];
        yield 'consented company' => [null, 'mcp:read', 'GET', '/shop/items?company_id=3', '', [3]];
        yield 'other company in the query' => ['company_not_authorized', 'mcp:read', 'GET', '/shop/items?company_id=4', '', [3]];
        yield 'other company as IRI' => ['company_not_authorized', 'mcp:read', 'GET', '/shop/items?provider=/people/4', '', [3]];
        yield 'one of several' => ['company_not_authorized', 'mcp:read', 'GET', '/shop/items?company[]=3&company[]=4', '', [3]];
        yield 'other company in the body' => ['company_not_authorized', 'mcp:read mcp:write', 'POST', '/shop/stock', '{"company_id":4}', [3]];
        yield 'unreadable company' => ['company_not_authorized', 'mcp:read', 'GET', '/shop/items?company_id=3x', '', [3]];
    }

    public function testOrdinaryCallersAreNotAffected(): void
    {
        self::assertNull($this->guard(Request::create('/people/1', 'DELETE'))->getResponse());
    }

    private function guard(Request $request): RequestEvent
    {
        $contributor = new class implements ApiCatalogContributorInterface {
            public function endpoints(): array
            {
                return ['GET /shop/items' => [], 'POST /shop/stock' => ['write' => true]];
            }
        };
        $people = $this->createStub(PeopleRoleService::class);
        $people->method('getAccessibleCompaniesForPeople')->willReturn([$this->company(3), $this->company(5)]);
        $companies = new OAuthOperableCompanies($people);
        $event = $this->event($request);
        (new OAuthDelegatedAccessListener(new ApiCatalog([$contributor, new MyCompaniesApiCatalog()]), $companies))($event);

        return $event;
    }

    private function company(int $id): People
    {
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn($id);

        return $company;
    }

    private function tokenRequest(string $token, array $server = []): Request
    {
        $request = Request::create('https://api.controleonline.com/shop/items', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token] + $server);
        (new OAuthTenantRequestListener($this->oauthService))->onKernelRequest($this->event($request));

        return $request;
    }

    private function event(Request $request): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }

    private function token(string $resource): string
    {
        return $this->connect(['resource' => $resource])['tokens']['access_token'];
    }

    private function authenticator(): OAuthAccessTokenAuthenticator
    {
        return new OAuthAccessTokenAuthenticator(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(PeopleRoleService::class),
            $this->oauthService
        );
    }

    private function api(?string $externalResources): OAuthService
    {
        $domainService = $this->createStub(DomainService::class);
        $domainService->method('getDomain')->willReturnCallback(fn (): string => $this->authorizedTenant);
        $domainService->method('getMainDomain')->willReturn('api.controleonline.com');

        return new OAuthService(
            'unit-test-oauth-signing-secret',
            'api.controleonline.com',
            ['mcp:read', 'mcp:write'],
            $domainService,
            new ArrayAdapter(),
            new LockFactory(new InMemoryStore()),
            ['mcp:read'],
            new InMemoryRefreshTokenStore(),
            resources: new OAuthResourceConfig($externalResources),
        );
    }
}
