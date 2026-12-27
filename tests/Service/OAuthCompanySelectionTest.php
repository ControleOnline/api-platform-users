<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service;

use ControleOnline\Controller\OAuthController;
use ControleOnline\Entity\People;
use ControleOnline\Security\OAuthAccessTokenAuthenticator;
use ControleOnline\Service\OAuth\OAuthCompanySelection;
use ControleOnline\Service\OAuth\OAuthConsentCompanyScope;
use ControleOnline\Service\OAuthService;
use ControleOnline\Service\PeopleRoleService;
use ControleOnline\Service\PublicAppUrlResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;

require_once __DIR__ . '/../Support/InMemoryRefreshTokenStore.php';
require_once __DIR__ . '/../Support/OAuthRefreshTokenFixtures.php';

/**
 * Individual organization selection on the MCP OAuth consent
 * (ui-login#85, item 2 of api-platform-mcp#284).
 */
final class OAuthCompanySelectionTest extends TestCase
{
    use OAuthRefreshTokenFixtures;

    private InMemoryRefreshTokenStore $store;

    protected function setUp(): void
    {
        $this->store = new InMemoryRefreshTokenStore();
        $this->oauthService = $this->service(['mcp:read', 'mcp:write'], $this->store, new ArrayAdapter());
    }

    public function testRequestWithoutCompanyIdsIsALegacyConsent(): void
    {
        self::assertNull(OAuthCompanySelection::fromRequest(['decision' => 'approve'], [1, 2]));
        self::assertNull(OAuthCompanySelection::fromClaims(['sub' => 42]));
    }

    public function testSelectionIsNormalizedAndMustStayInsideTheAllowedCompanies(): void
    {
        self::assertSame([3, 7], OAuthCompanySelection::fromRequest(['company_ids' => ['7', 3, 7]], [3, 7, 9]));

        foreach ([[], [0], [-1], ['abc'], ['/people/3'], [1.5], 'x', ['a' => 3], [3, 8]] as $invalid) {
            try {
                OAuthCompanySelection::fromRequest(['company_ids' => $invalid], [3, 7, 9]);
                self::fail('Selection must be rejected: ' . json_encode($invalid));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testSelectionWithoutAnAllowedListFailsClosed(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        OAuthCompanySelection::fromRequest(['company_ids' => [3]], null);
    }

    public function testSelectionTravelsFromCodeToAccessTokenAndSurvivesRefresh(): void
    {
        $grant = $this->connectWithCompanies(['company_ids' => [9, 3]], [3, 9, 12]);

        $claims = $this->oauthService->resolveAccessToken($grant['tokens']['access_token']);
        self::assertSame([3, 9], $claims['company_ids']);

        $refreshed = $this->refresh($grant['client_id'], $grant['tokens']['refresh_token']);
        self::assertSame([3, 9], $this->oauthService->resolveAccessToken($refreshed['access_token'])['company_ids']);

        // Chain of rotations keeps the selection too.
        $again = $this->refresh($grant['client_id'], $refreshed['refresh_token']);
        self::assertSame([3, 9], $this->oauthService->resolveAccessToken($again['access_token'])['company_ids']);
    }

    public function testLegacyConsentIssuesTokensWithoutTheClaim(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read']);

        self::assertArrayNotHasKey('company_ids', $this->oauthService->resolveAccessToken($grant['tokens']['access_token']));
        $refreshed = $this->refresh($grant['client_id'], $grant['tokens']['refresh_token']);
        self::assertArrayNotHasKey('company_ids', $this->oauthService->resolveAccessToken($refreshed['access_token']));
    }

    public function testCompanyOutsideTheUserScopeRejectsTheConsent(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->connectWithCompanies(['company_ids' => [3, 1814]], [3, 9]);
    }

    public function testDenyIgnoresTheSelection(): void
    {
        $client = $this->oauthService->registerClient([
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ]);

        $result = $this->oauthService->authorize($this->activeUser(42), [
            ...$this->authorizationParams($client, bin2hex(random_bytes(24)), []),
            'decision' => 'deny',
        ]);

        self::assertStringContainsString('error=access_denied', $result['redirect_to']);
    }

    public function testConsentScopeListsDirectCompaniesAndLocksTenantResourceToTheTenant(): void
    {
        $tenant = $this->company(3, 'Matriz');
        $other = $this->company(9, 'Filial');
        $roles = $this->createStub(PeopleRoleService::class);
        $roles->method('getAccessibleCompaniesForPeople')->willReturn([$tenant, $other]);
        $roles->method('getMainCompany')->willReturn($tenant);
        $scope = new OAuthConsentCompanyScope($roles);
        $user = $this->activeUser(42);

        self::assertSame([3, 9], $scope->idsFor($user, 'https://api.controleonline.com/mcp'));
        self::assertSame([3], $scope->idsFor($user, 'https://api.controleonline.com/mcp/tenant-a.example'));
        self::assertSame(
            ['id' => 3, 'name' => $tenant->getName(), 'alias' => '', 'document' => ''],
            $scope->listFor($user, 'https://api.controleonline.com/mcp/tenant-a.example')[0]
        );
    }

    public function testConsentScopeFailsClosedWhenTheTenantCompanyIsUnknown(): void
    {
        $roles = $this->createStub(PeopleRoleService::class);
        $roles->method('getAccessibleCompaniesForPeople')->willReturn([$this->company(3, 'Matriz')]);
        $roles->method('getMainCompany')->willThrowException(new \RuntimeException('no domain'));

        self::assertSame([], (new OAuthConsentCompanyScope($roles))->idsFor(
            $this->activeUser(42),
            'https://api.controleonline.com/mcp/tenant-a.example'
        ));
    }

    public function testConsentCompaniesEndpointRequiresLoginAndAValidRequest(): void
    {
        $scope = $this->createStub(OAuthConsentCompanyScope::class);
        $scope->method('listFor')->willReturn([['id' => 3, 'name' => 'Matriz', 'alias' => 'M', 'document' => '']]);
        $client = $this->oauthService->registerClient([
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ]);
        $query = $this->authorizationParams($client, bin2hex(random_bytes(24)), ['scope' => 'mcp:read']);

        $anonymous = $this->controller($scope, null)->consentCompanies(Request::create('/oauth/authorize/companies', 'GET', $query));
        self::assertSame(401, $anonymous->getStatusCode());

        $invalid = $this->controller($scope, $this->activeUser(42))
            ->consentCompanies(Request::create('/oauth/authorize/companies', 'GET', [...$query, 'code_challenge_method' => 'plain']));
        self::assertSame(400, $invalid->getStatusCode());

        $ok = $this->controller($scope, $this->activeUser(42))->consentCompanies(Request::create('/oauth/authorize/companies', 'GET', $query));
        self::assertSame(200, $ok->getStatusCode());
        self::assertStringContainsString('no-store', (string) $ok->headers->get('Cache-Control'));
        self::assertSame([['id' => 3, 'name' => 'Matriz', 'alias' => 'M', 'document' => '']], json_decode((string) $ok->getContent(), true)['companies']);
    }

    public function testDecisionEndpointRejectsCompaniesOutsideTheServerSideScope(): void
    {
        $scope = $this->createStub(OAuthConsentCompanyScope::class);
        $scope->method('idsFor')->willReturn([3]);
        $client = $this->oauthService->registerClient([
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ]);
        $body = [
            ...$this->authorizationParams($client, bin2hex(random_bytes(24)), ['scope' => 'mcp:read']),
            'decision' => 'approve',
        ];
        $controller = $this->controller($scope, $this->activeUser(42));

        $denied = $controller->decide($this->jsonRequest([...$body, 'company_ids' => [3, 9]]));
        self::assertSame(400, $denied->getStatusCode());

        $granted = $controller->decide($this->jsonRequest([...$body, 'company_ids' => [3]]));
        self::assertSame(200, $granted->getStatusCode());
        self::assertStringContainsString('code=', json_decode((string) $granted->getContent(), true)['redirect_to']);
    }

    public function testAuthenticatorAttributeNameIsStable(): void
    {
        // api-platform-mcp PeopleRoleCompanyScopeProvider reads this exact attribute.
        self::assertSame('oauth_company_ids', OAuthAccessTokenAuthenticator::COMPANY_IDS_ATTRIBUTE);
    }

    /**
     * @param array<string, mixed> $extra
     * @param list<int> $allowed
     * @return array{client_id: string, tokens: array<string, mixed>}
     */
    private function connectWithCompanies(array $extra, array $allowed): array
    {
        $client = $this->oauthService->registerClient([
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ]);
        $verifier = bin2hex(random_bytes(24));
        $authorization = $this->oauthService->authorize($this->activeUser(42), [
            ...$this->authorizationParams($client, $verifier, ['scope' => 'mcp:read']),
            ...$extra,
            'decision' => 'approve',
        ], $allowed);
        parse_str((string) parse_url($authorization['redirect_to'], PHP_URL_QUERY), $callback);

        return ['client_id' => $client['client_id'], 'tokens' => $this->oauthService->exchangeToken([
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code' => $callback['code'],
            'code_verifier' => $verifier,
        ])];
    }

    private function controller(OAuthConsentCompanyScope $scope, ?\ControleOnline\Entity\User $user): OAuthController
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        return new OAuthController(
            $this->oauthService,
            $this->createStub(PublicAppUrlResolver::class),
            $security,
            $scope,
        );
    }

    /** @param array<string, mixed> $body */
    private function jsonRequest(array $body): Request
    {
        return Request::create(
            '/oauth/authorize',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($body, JSON_THROW_ON_ERROR),
        );
    }

    private function company(int $id, string $name): People
    {
        $company = (new People())->setName($name);
        (new \ReflectionProperty(People::class, 'id'))->setValue($company, $id);

        return $company;
    }
}
