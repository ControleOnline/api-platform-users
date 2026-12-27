<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service;

use ControleOnline\Controller\OAuthController;
use ControleOnline\Entity\People;
use ControleOnline\Entity\User;
use ControleOnline\EventListener\OAuthTenantRequestListener;
use ControleOnline\Service\OAuth\OAuthCompanySelection;
use ControleOnline\Service\OAuth\OAuthConsentCompanies;
use ControleOnline\Service\OAuth\OAuthException;
use ControleOnline\Service\OAuthService;
use ControleOnline\Service\PeopleRoleService;
use ControleOnline\Service\PublicAppUrlResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

require_once __DIR__ . '/../Support/InMemoryRefreshTokenStore.php';
require_once __DIR__ . '/../Support/OAuthRefreshTokenFixtures.php';

/**
 * Individual organization selection on the MCP consent (ui-login#85, item 2 of
 * api-platform-mcp#284): the ticked ids become a signed claim of the code,
 * access token and refresh token, and reach the MCP module as a request attribute.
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

    public function testPartialSelectionIsSignedIntoTheAccessToken(): void
    {
        $grant = $this->connectWithCompanies(['7', 3], [3, 7, 9]);

        $claims = $this->oauthService->resolveAccessToken($grant['tokens']['access_token']);

        self::assertSame([3, 7], $claims[OAuthCompanySelection::CLAIM]);
    }

    public function testRefreshPreservesTheSelection(): void
    {
        $grant = $this->connectWithCompanies([9], [3, 7, 9]);

        $refreshed = $this->refresh($grant['client_id'], $grant['tokens']['refresh_token']);
        $again = $this->refresh($grant['client_id'], $refreshed['refresh_token']);

        self::assertSame([9], $this->oauthService->resolveAccessToken($refreshed['access_token'])[OAuthCompanySelection::CLAIM]);
        self::assertSame([9], $this->oauthService->resolveAccessToken($again['access_token'])[OAuthCompanySelection::CLAIM]);
    }

    public function testMcpRequestReceivesTheSelectionAsRequestAttribute(): void
    {
        $grant = $this->connectWithCompanies([7], [3, 7]);
        $request = Request::create('/mcp/tenant-a.example', 'POST');
        $request->headers->set('Authorization', 'Bearer ' . $grant['tokens']['access_token']);
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        (new OAuthTenantRequestListener($this->oauthService))->onKernelRequest($event);

        self::assertNull($event->getResponse());
        self::assertSame([7], $request->attributes->get(OAuthCompanySelection::REQUEST_ATTRIBUTE));
    }

    public function testLegacyGrantWithoutSelectionHasNoClaimNorAttribute(): void
    {
        $grant = $this->connect(['scope' => 'mcp:read']);
        $request = Request::create('/mcp/tenant-a.example', 'POST');
        $request->headers->set('Authorization', 'Bearer ' . $grant['tokens']['access_token']);
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        (new OAuthTenantRequestListener($this->oauthService))->onKernelRequest($event);

        self::assertArrayNotHasKey(OAuthCompanySelection::CLAIM, $this->oauthService->resolveAccessToken($grant['tokens']['access_token']));
        self::assertFalse($request->attributes->has(OAuthCompanySelection::REQUEST_ATTRIBUTE));
        $refreshed = $this->refresh($grant['client_id'], $grant['tokens']['refresh_token']);
        self::assertArrayNotHasKey(OAuthCompanySelection::CLAIM, $this->oauthService->resolveAccessToken($refreshed['access_token']));
    }

    /**
     * @return iterable<string, array{mixed, list<int>|null}>
     */
    public static function rejectedSelections(): iterable
    {
        yield 'company outside the user scope' => [[3, 99], [3, 7]];
        yield 'empty selection' => [[], [3, 7]];
        yield 'not a list' => ['3', [3, 7]];
        yield 'negative id' => [[-3], [3, 7]];
        yield 'numeric junk' => [['3abc'], [3, 7]];
        yield 'unknown scope fails closed' => [[3], null];
    }

    /**
     * @param list<int>|null $allowed
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('rejectedSelections')]
    public function testApproveRejectsAnInvalidSelection(mixed $companyIds, ?array $allowed): void
    {
        $client = $this->oauthService->registerClient([
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ]);

        $this->expectException(\InvalidArgumentException::class);

        $this->oauthService->authorize($this->activeUser(42), [
            ...$this->authorizationParams($client, bin2hex(random_bytes(24)), ['scope' => 'mcp:read']),
            'decision' => 'approve',
            'company_ids' => $companyIds,
        ], $allowed);
    }

    public function testDenyIgnoresTheSelection(): void
    {
        $client = $this->oauthService->registerClient([
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ]);

        $result = $this->oauthService->authorize($this->activeUser(42), [
            ...$this->authorizationParams($client, bin2hex(random_bytes(24)), ['scope' => 'mcp:read']),
            'decision' => 'deny',
            'company_ids' => [99],
        ], []);

        self::assertStringContainsString('error=access_denied', $result['redirect_to']);
    }

    public function testForgedClaimOnRefreshTokenIsRejected(): void
    {
        $grant = $this->connectWithCompanies([3], [3]);
        [$header, $payload, $signature] = explode('.', $grant['tokens']['refresh_token']);
        $tampered = json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);
        self::assertIsArray($tampered);
        $tampered[OAuthCompanySelection::CLAIM] = [3, 7];
        $forged = $header . '.' . rtrim(strtr(base64_encode((string) json_encode($tampered)), '+/', '-_'), '=') . '.' . $signature;

        $this->expectException(OAuthException::class);

        $this->refresh($grant['client_id'], $forged);
    }

    public function testConsentListLocksATenantResourceToTheTenantCompany(): void
    {
        $roles = $this->createStub(PeopleRoleService::class);
        $roles->method('getAccessibleCompaniesForPeople')->willReturn([
            $this->company(3, 'Matriz Ltda', '12345678000190'),
            $this->company(7, 'Outra ME', ''),
        ]);
        $roles->method('getMainCompany')->willReturn($this->company(7, 'Outra ME', ''));
        $companies = new OAuthConsentCompanies($roles);

        self::assertSame(
            [['id' => 7, 'name' => 'Outra ME', 'alias' => 'Outra ME', 'document' => '']],
            $companies->listForCurrentUser('https://api.controleonline.com/mcp/tenant-a.example')
        );
        self::assertSame([3, 7], $companies->allowedIdsForCurrentUser('https://api.controleonline.com/mcp'));
        self::assertSame('12345678000190', $companies->listForCurrentUser(null)[0]['document']);
    }

    public function testConsentListEndpointRequiresLogin(): void
    {
        $controller = new OAuthController(
            $this->oauthService,
            $this->createStub(PublicAppUrlResolver::class),
            $this->createStub(Security::class),
            $this->createStub(OAuthConsentCompanies::class),
        );

        $response = $controller->consentCompanies(Request::create('/oauth/authorize/companies', 'GET'));

        self::assertSame(401, $response->getStatusCode());
    }

    public function testConsentListEndpointReturnsTheUserCompanies(): void
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($this->activeUser(42));
        $companies = $this->createStub(OAuthConsentCompanies::class);
        $companies->method('listForCurrentUser')->willReturn([
            ['id' => 3, 'name' => 'Matriz Ltda', 'alias' => '', 'document' => '12345678000190'],
        ]);
        $controller = new OAuthController(
            $this->oauthService,
            $this->createStub(PublicAppUrlResolver::class),
            $security,
            $companies,
        );

        $response = $controller->consentCompanies(Request::create('/oauth/authorize/companies', 'GET', ['resource' => 'https://api.controleonline.com/mcp']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store', $response->headers->get('Cache-Control'));
        self::assertSame(3, json_decode((string) $response->getContent(), true)['companies'][0]['id']);
    }

    public function testDecisionValidatesTheSelectionAgainstTheConsentList(): void
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($this->activeUser(42));
        $companies = $this->createStub(OAuthConsentCompanies::class);
        $companies->method('allowedIdsForCurrentUser')->willReturn([3]);
        $controller = new OAuthController(
            $this->oauthService,
            $this->createStub(PublicAppUrlResolver::class),
            $security,
            $companies,
        );
        $client = $this->oauthService->registerClient([
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ]);
        $params = [
            ...$this->authorizationParams($client, bin2hex(random_bytes(24)), ['scope' => 'mcp:read']),
            'decision' => 'approve',
        ];

        $outside = $controller->decide($this->jsonRequest([...$params, 'company_ids' => [3, 7]]));
        $inside = $controller->decide($this->jsonRequest([...$params, 'company_ids' => [3]]));

        self::assertSame(400, $outside->getStatusCode());
        self::assertSame(200, $inside->getStatusCode());
        self::assertStringContainsString('code=', (string) json_decode((string) $inside->getContent(), true)['redirect_to']);
    }

    public function testConsentListRequestSelectsTheResourceTenantBeforeDatabaseSwitch(): void
    {
        $request = Request::create('/oauth/authorize/companies', 'GET', ['resource' => 'https://api.controleonline.com/mcp/tenant-c.example']);
        $request->headers->set('app-domain', 'forged.example');
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        (new OAuthTenantRequestListener($this->oauthService))->onKernelRequest($event);

        self::assertNull($event->getResponse());
        self::assertSame('tenant-c.example', $request->headers->get('app-domain'));

        $foreign = Request::create('/oauth/authorize/companies', 'GET', ['resource' => 'https://evil.example/mcp']);
        $foreignEvent = new RequestEvent($this->createStub(HttpKernelInterface::class), $foreign, HttpKernelInterface::MAIN_REQUEST);
        (new OAuthTenantRequestListener($this->oauthService))->onKernelRequest($foreignEvent);

        self::assertSame(400, $foreignEvent->getResponse()?->getStatusCode());
    }

    /**
     * @param list<int|string> $selected
     * @param list<int> $allowed
     * @return array{client_id: string, tokens: array<string, mixed>}
     */
    private function connectWithCompanies(array $selected, array $allowed): array
    {
        $client = $this->oauthService->registerClient([
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ]);
        $verifier = bin2hex(random_bytes(24));
        $authorization = $this->oauthService->authorize($this->activeUser(42), [
            ...$this->authorizationParams($client, $verifier, ['scope' => 'mcp:read']),
            'decision' => 'approve',
            'company_ids' => $selected,
        ], $allowed);
        parse_str((string) parse_url($authorization['redirect_to'], PHP_URL_QUERY), $callback);

        $tokens = $this->oauthService->exchangeToken([
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code' => $callback['code'],
            'code_verifier' => $verifier,
        ]);

        return ['client_id' => $client['client_id'], 'tokens' => $tokens];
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

    private function company(int $id, string $name, string $document): People
    {
        $documentStub = null;
        if ($document !== '') {
            $documentStub = $this->createStub(\ControleOnline\Entity\Document::class);
            $documentStub->method('getDocument')->willReturn($document);
        }
        $company = $this->createStub(People::class);
        $company->method('getId')->willReturn($id);
        $company->method('getName')->willReturn($name);
        $company->method('getAlias')->willReturn($name);
        $company->method('getOneDocument')->willReturn($documentStub);

        return $company;
    }
}
