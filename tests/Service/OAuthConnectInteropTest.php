<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service;

use ControleOnline\Controller\OAuthController;
use ControleOnline\Entity\People;
use ControleOnline\Entity\User;
use ControleOnline\EventListener\OAuthTenantRequestListener;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\OAuth\OAuthException;
use ControleOnline\Service\OAuth\OAuthConsentCompanyScope;
use ControleOnline\Service\OAuthService;
use ControleOnline\Service\PublicAppUrlResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

require_once __DIR__ . '/../Support/InMemoryRefreshTokenStore.php';

/**
 * Hosted MCP connectors (Claude, ChatGPT, Muse) interoperability:
 * RFC 7591 DCR without client_name, authorization errors returned to the
 * verified redirect_uri, and authorization_code bound to its tenant
 * (api-platform-mcp#230, "Connect" failure 2026-12-19).
 */
final class OAuthConnectInteropTest extends TestCase
{
    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';
    private const RESOURCE = 'https://api.controleonline.com/mcp/tenant-a.example';

    private OAuthService $oauthService;
    private string $authorizedTenant = 'tenant-a.example';

    protected function setUp(): void
    {
        $this->oauthService = $this->service(new InMemoryRefreshTokenStore());
    }

    // ---- a. Dynamic Client Registration (RFC 7591) ----

    public function testRegistrationWithoutClientNameReturns201WithCompleteMetadata(): void
    {
        $response = $this->controller()->register($this->jsonRequest('/oauth/register', [
            'redirect_uris' => [self::REDIRECT],
        ]));

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        self::assertIsString($body['client_id']);
        self::assertNotSame('', $body['client_id']);
        self::assertIsInt($body['client_id_issued_at']);
        self::assertEqualsWithDelta(time(), $body['client_id_issued_at'], 5);
        self::assertSame(OAuthService::DEFAULT_CLIENT_NAME, $body['client_name']);
        self::assertSame([self::REDIRECT], $body['redirect_uris']);
        self::assertSame(['authorization_code', 'refresh_token'], $body['grant_types']);
        self::assertSame(['code'], $body['response_types']);
        self::assertSame('none', $body['token_endpoint_auth_method']);
        self::assertSame('mcp:read', $body['scope']);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testBlankOrNullClientNameFallsBackToDefault(): void
    {
        foreach (['', '   ', null] as $name) {
            $client = $this->oauthService->registerClient(['client_name' => $name, 'redirect_uris' => [self::REDIRECT]]);
            self::assertSame('MCP Client', $client['client_name']);
        }
    }

    public function testFullRegistrationEchoesValidatedMetadata(): void
    {
        $client = $this->oauthService->registerClient([
            'client_name' => 'Claude',
            'redirect_uris' => [self::REDIRECT, 'http://localhost:6274/oauth/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => 'mcp:read mcp:write',
        ]);

        self::assertSame('Claude', $client['client_name']);
        self::assertSame([self::REDIRECT, 'http://localhost:6274/oauth/callback'], $client['redirect_uris']);
        self::assertSame(['authorization_code', 'refresh_token'], $client['grant_types']);
        self::assertSame(['code'], $client['response_types']);
        self::assertSame('none', $client['token_endpoint_auth_method']);
        self::assertSame('mcp:read mcp:write', $client['scope']);
    }

    public function testRegistrationAcceptsAuthorizationCodeOnly(): void
    {
        $client = $this->oauthService->registerClient([
            'redirect_uris' => [self::REDIRECT],
            'grant_types' => ['authorization_code'],
        ]);

        self::assertSame(['authorization_code'], $client['grant_types']);
    }

    public function testServerWithoutRefreshStoreAdvertisesOnlyAuthorizationCodeByDefault(): void
    {
        $client = $this->service(null)->registerClient(['redirect_uris' => [self::REDIRECT]]);

        self::assertSame(['authorization_code'], $client['grant_types']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function unsupportedMetadata(): iterable
    {
        yield 'missing redirect_uris' => [[], 'redirect_uris'];
        yield 'empty redirect_uris' => [['redirect_uris' => []], 'redirect_uris'];
        yield 'untrusted redirect' => [['redirect_uris' => ['http://evil.example/cb']], 'redirect_uris'];
        yield 'client_name not string' => [['client_name' => ['x'], 'redirect_uris' => [self::REDIRECT]], 'client_name'];
        yield 'client_name too long' => [['client_name' => str_repeat('a', 121), 'redirect_uris' => [self::REDIRECT]], 'client_name'];
        yield 'implicit grant' => [['redirect_uris' => [self::REDIRECT], 'grant_types' => ['implicit']], 'grant_types'];
        yield 'client_credentials' => [['redirect_uris' => [self::REDIRECT], 'grant_types' => ['authorization_code', 'client_credentials']], 'grant_types'];
        yield 'refresh only' => [['redirect_uris' => [self::REDIRECT], 'grant_types' => ['refresh_token']], 'authorization_code'];
        yield 'grant_types not list' => [['redirect_uris' => [self::REDIRECT], 'grant_types' => 'authorization_code'], 'grant_types'];
        yield 'token response type' => [['redirect_uris' => [self::REDIRECT], 'response_types' => ['token']], 'response_types'];
        yield 'confidential client' => [['redirect_uris' => [self::REDIRECT], 'token_endpoint_auth_method' => 'client_secret_basic'], 'token_endpoint_auth_method'];
        yield 'unknown scope' => [['redirect_uris' => [self::REDIRECT], 'scope' => 'mcp:read admin'], 'scope'];
        yield 'scope not string' => [['redirect_uris' => [self::REDIRECT], 'scope' => ['mcp:read']], 'scope'];
    }

    /**
     * @param array<string, mixed> $metadata
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unsupportedMetadata')]
    public function testUnsupportedMetadataIsRejectedWithDescription(array $metadata, string $mentioned): void
    {
        $response = $this->controller()->register($this->jsonRequest('/oauth/register', $metadata));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        self::assertSame('invalid_client_metadata', $body['error']);
        self::assertStringContainsString($mentioned, $body['error_description']);
    }

    public function testMalformedRegistrationBodyIsInvalidClientMetadataNot500(): void
    {
        $request = Request::create('/oauth/register', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{not json');
        $response = $this->controller()->register($request);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('invalid_client_metadata', json_decode((string) $response->getContent(), true)['error']);
    }

    // ---- b. Authorization errors go back to the verified redirect_uri ----

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function redirectableAuthorizationErrors(): iterable
    {
        yield 'unknown scope' => [['scope' => 'mcp:read mcp:admin'], 'invalid_scope'];
        yield 'missing state' => [['state' => null], 'invalid_request'];
        yield 'missing PKCE' => [['code_challenge' => null], 'invalid_request'];
        yield 'plain PKCE' => [['code_challenge_method' => 'plain'], 'invalid_request'];
        yield 'token response type' => [['response_type' => 'token'], 'unsupported_response_type'];
        yield 'resource of another origin' => [['resource' => 'https://evil.example/mcp/tenant-a.example'], 'invalid_target'];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('redirectableAuthorizationErrors')]
    public function testInvalidParameterWithVerifiedClientRedirectsWithOAuthError(array $override, string $error): void
    {
        $client = $this->oauthService->registerClient(['redirect_uris' => [self::REDIRECT]]);
        $query = array_filter([...$this->authorizationQuery($client), ...$override], fn ($v) => $v !== null);

        $response = $this->controller()->authorize(Request::create('/oauth/authorize', 'GET', $query));

        self::assertSame(302, $response->getStatusCode());
        $location = (string) $response->headers->get('Location');
        self::assertStringStartsWith(self::REDIRECT . '?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $callback);
        self::assertSame($error, $callback['error']);
        self::assertNotSame('', $callback['error_description']);
        self::assertArrayNotHasKey('code', $callback);
        if (isset($query['state'])) {
            self::assertSame($query['state'], $callback['state']);
        } else {
            self::assertArrayNotHasKey('state', $callback);
        }
    }

    public function testUnknownClientOrUnregisteredRedirectNeverRedirects(): void
    {
        $client = $this->oauthService->registerClient(['redirect_uris' => [self::REDIRECT]]);
        $cases = [
            ['client_id' => 'forged.client.id', 'scope' => 'bogus'],
            ['redirect_uri' => 'https://attacker.example/cb', 'scope' => 'bogus'],
            ['redirect_uri' => 'https://attacker.example/cb', 'resource' => 'https://evil.example/mcp'],
        ];

        foreach ($cases as $override) {
            $response = $this->controller()->authorize(
                Request::create('/oauth/authorize', 'GET', [...$this->authorizationQuery($client), ...$override])
            );
            self::assertSame(400, $response->getStatusCode());
            self::assertNull($response->headers->get('Location'));
            self::assertSame('invalid_request', json_decode((string) $response->getContent(), true)['error']);
        }
    }

    public function testTenantListenerRedirectsInvalidResourceOnlyForVerifiedClient(): void
    {
        $client = $this->oauthService->registerClient(['redirect_uris' => [self::REDIRECT]]);
        $query = [...$this->authorizationQuery($client), 'resource' => 'https://evil.example/mcp/tenant-a.example'];

        $event = $this->listen(Request::create('/oauth/authorize', 'GET', $query));
        self::assertSame(302, $event->getResponse()?->getStatusCode());
        $location = (string) $event->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::REDIRECT . '?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $callback);
        self::assertSame('invalid_target', $callback['error']);
        self::assertSame($query['state'], $callback['state']);

        $forged = $this->listen(Request::create('/oauth/authorize', 'GET', [...$query, 'redirect_uri' => 'https://attacker.example/cb']));
        self::assertSame(400, $forged->getResponse()?->getStatusCode());
        self::assertNull($forged->getResponse()->headers->get('Location'));

        // Consent POST (XHR from the app) keeps answering JSON, never a redirect.
        $post = $this->listen(Request::create('/oauth/authorize', 'POST', $query));
        self::assertSame(400, $post->getResponse()?->getStatusCode());
    }

    public function testValidAuthorizationStillRedirectsToTenantConsent(): void
    {
        $client = $this->oauthService->registerClient(['redirect_uris' => [self::REDIRECT]]);
        $query = [...$this->authorizationQuery($client), 'scope' => 'mcp:read mcp:write'];

        $event = $this->listen(Request::create('/oauth/authorize', 'GET', $query));
        self::assertNull($event->getResponse());
        self::assertSame('tenant-a.example', $event->getRequest()->headers->get('app-domain'));

        $resolver = $this->createStub(PublicAppUrlResolver::class);
        $resolver->method('resolve')->willReturn('https://tenant-a.example');
        $response = $this->controller($resolver)->authorize(Request::create('/oauth/authorize', 'GET', $query));

        self::assertSame(302, $response->getStatusCode());
        $location = (string) $response->headers->get('Location');
        self::assertStringStartsWith('https://tenant-a.example/mcp/oauth/consent?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $consent);
        self::assertSame('mcp:read mcp:write', $consent['scope']);
        self::assertSame(self::RESOURCE, $consent['resource']);
        self::assertSame('MCP Client', $consent['client_name']);
    }

    // ---- c. authorization_code exchange is bound to the code's tenant ----

    public function testCodeExchangeWithMatchingResourceSucceeds(): void
    {
        [$client, $code, $verifier] = $this->approvedCode();

        $tokens = $this->oauthService->exchangeToken([
            ...$this->codeExchange($client, $code, $verifier),
            'resource' => self::RESOURCE,
        ]);

        self::assertArrayHasKey('access_token', $tokens);
        self::assertArrayHasKey('refresh_token', $tokens);
        self::assertSame('mcp:read mcp:write', $tokens['scope']);
        self::assertSame('tenant-a.example', $this->oauthService->resolveAccessToken($tokens['access_token'])['tenant']);
    }

    public function testCodeExchangeForAnotherTenantResourceIsInvalidGrantAndDoesNotBurnTheCode(): void
    {
        [$client, $code, $verifier] = $this->approvedCode();

        foreach (['https://api.controleonline.com/mcp/tenant-b.example', 'https://evil.example/mcp/tenant-a.example', ['x']] as $resource) {
            try {
                $this->oauthService->exchangeToken([...$this->codeExchange($client, $code, $verifier), 'resource' => $resource]);
                self::fail('Expected invalid_grant');
            } catch (OAuthException $exception) {
                self::assertSame('invalid_grant', $exception->getError());
            }
        }

        $response = $this->controller()->token(Request::create('/oauth/token', 'POST', [
            ...$this->codeExchange($client, $code, $verifier),
            'resource' => 'https://api.controleonline.com/mcp/tenant-b.example',
        ]));
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('invalid_grant', json_decode((string) $response->getContent(), true)['error']);

        // The legitimate exchange (no resource) still works afterwards.
        self::assertArrayHasKey('access_token', $this->oauthService->exchangeToken($this->codeExchange($client, $code, $verifier)));
    }

    public function testInvalidCodeIsInvalidGrant(): void
    {
        $client = $this->oauthService->registerClient(['redirect_uris' => [self::REDIRECT]]);
        $response = $this->controller()->token(Request::create('/oauth/token', 'POST', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'redirect_uri' => self::REDIRECT,
            'code' => 'invalid.code.value',
            'code_verifier' => str_repeat('v', 43),
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('invalid_grant', json_decode((string) $response->getContent(), true)['error']);
    }

    // ---- regression: full happy path as a hosted connector does it ----

    public function testHappyPathRegisterWithoutNameAuthorizeConsentTokenRefresh(): void
    {
        $register = json_decode((string) $this->controller()->register($this->jsonRequest('/oauth/register', [
            'redirect_uris' => [self::REDIRECT],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => 'mcp:read mcp:write',
        ]))->getContent(), true);
        $verifier = bin2hex(random_bytes(32));
        $query = [...$this->authorizationQuery($register, $verifier), 'scope' => 'mcp:read mcp:write'];

        $decision = $this->oauthService->authorize($this->activeUser(42), [...$query, 'decision' => 'approve']);
        parse_str((string) parse_url($decision['redirect_to'], PHP_URL_QUERY), $callback);
        self::assertSame($query['state'], $callback['state']);

        $tokenResponse = $this->controller()->token(Request::create('/oauth/token', 'POST', [
            ...$this->codeExchange($register, $callback['code'], $verifier),
            'resource' => self::RESOURCE,
        ]));
        self::assertSame(200, $tokenResponse->getStatusCode());
        $tokens = json_decode((string) $tokenResponse->getContent(), true);
        self::assertSame('mcp:read mcp:write', $tokens['scope']);

        $refreshed = $this->oauthService->exchangeToken([
            'grant_type' => 'refresh_token',
            'client_id' => $register['client_id'],
            'refresh_token' => $tokens['refresh_token'],
            'resource' => self::RESOURCE,
        ]);
        self::assertSame('mcp:read mcp:write', $refreshed['scope']);
    }

    // ---- helpers ----

    /** @return array{0: array<string, mixed>, 1: string, 2: string} */
    private function approvedCode(): array
    {
        $client = $this->oauthService->registerClient(['redirect_uris' => [self::REDIRECT]]);
        $verifier = bin2hex(random_bytes(32));
        $decision = $this->oauthService->authorize($this->activeUser(42), [
            ...$this->authorizationQuery($client, $verifier),
            'scope' => 'mcp:read mcp:write',
            'decision' => 'approve',
        ]);
        parse_str((string) parse_url($decision['redirect_to'], PHP_URL_QUERY), $callback);

        return [$client, (string) $callback['code'], $verifier];
    }

    /**
     * @param array<string, mixed> $client
     * @return array<string, string>
     */
    private function codeExchange(array $client, string $code, string $verifier): array
    {
        return [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'redirect_uri' => self::REDIRECT,
            'code' => $code,
            'code_verifier' => $verifier,
        ];
    }

    /**
     * @param array<string, mixed> $client
     * @return array<string, string>
     */
    private function authorizationQuery(array $client, ?string $verifier = null): array
    {
        $verifier ??= bin2hex(random_bytes(32));

        return [
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => self::REDIRECT,
            'resource' => self::RESOURCE,
            'state' => bin2hex(random_bytes(8)),
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'scope' => 'mcp:read',
        ];
    }

    private function listen(Request $request): RequestEvent
    {
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        (new OAuthTenantRequestListener($this->oauthService))->onKernelRequest($event);

        return $event;
    }

    /** @param array<string, mixed> $body */
    private function jsonRequest(string $uri, array $body): Request
    {
        return Request::create($uri, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function service(?InMemoryRefreshTokenStore $store): OAuthService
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
            $store,
        );
    }

    private function controller(?PublicAppUrlResolver $resolver = null): OAuthController
    {
        return new OAuthController(
            $this->oauthService,
            $resolver ?? $this->createStub(PublicAppUrlResolver::class),
            $this->createStub(Security::class),
            $this->createStub(OAuthConsentCompanyScope::class),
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
