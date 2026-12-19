<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Security;

use ControleOnline\Security\OAuthAccessTokenAuthenticator;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\OAuthService;
use ControleOnline\Service\PeopleRoleService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class OAuthAccessTokenAuthenticatorTest extends TestCase
{
    private function authenticator(): OAuthAccessTokenAuthenticator
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $domainService = new DomainService($entityManager, new RequestStack());
        $oauthService = new OAuthService(
            'test-secret',
            'https://api.controleonline.com',
            ['mcp:read'],
            $domainService,
            $this->createMock(CacheItemPoolInterface::class),
            new LockFactory(new InMemoryStore()),
        );

        return new OAuthAccessTokenAuthenticator(
            $entityManager,
            $this->createMock(PeopleRoleService::class),
            $oauthService,
        );
    }

    public function testSupportsBareAndTenantScopedMcpPathsWithBearerTokens(): void
    {
        $authenticator = $this->authenticator();

        foreach (['/mcp', '/mcp/app.controleonline.com'] as $path) {
            $request = Request::create($path, 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer signed-token']);
            self::assertTrue($authenticator->supports($request), $path);
        }
    }

    public function testDoesNotSupportOtherPathsOrRequestsWithoutBearerTokens(): void
    {
        $authenticator = $this->authenticator();
        $otherPath = Request::create('/mcp/app.controleonline.com/extra', 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer signed-token']);
        $missingBearer = Request::create('/mcp/app.controleonline.com', 'POST');

        self::assertFalse($authenticator->supports($otherPath));
        self::assertFalse($authenticator->supports($missingBearer));
    }

    public function testDatabaseFailureWithValidTokenIs503NotUnauthorized(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willThrowException(new \RuntimeException('database gone away'));
        $domainService = $this->createStub(DomainService::class);
        $domainService->method('getMainDomain')->willReturn('api.controleonline.com');
        $domainService->method('getDomain')->willReturn('api.controleonline.com');
        $oauthService = new OAuthService(
            'test-secret',
            'https://api.controleonline.com',
            ['mcp:read'],
            $domainService,
            new \Symfony\Component\Cache\Adapter\ArrayAdapter(),
            new LockFactory(new InMemoryStore()),
            ['mcp:read'],
        );
        $client = $oauthService->registerClient(['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/cb']]);
        $verifier = str_repeat('v', 43);
        $user = new \ControleOnline\Entity\User();
        (new \ReflectionProperty(\ControleOnline\Entity\User::class, 'id'))->setValue($user, 7);
        $user->setPeople((new \ControleOnline\Entity\People())->setEnabled(1));
        $redirect = $oauthService->authorize($user, [
            'response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => 'https://claude.ai/cb',
            'state' => 's', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256', 'scope' => 'mcp:read', 'decision' => 'approve',
        ])['redirect_to'];
        parse_str((string) parse_url($redirect, PHP_URL_QUERY), $callback);
        $token = $oauthService->exchangeAuthorizationCode([
            'grant_type' => 'authorization_code', 'client_id' => $client['client_id'], 'redirect_uri' => 'https://claude.ai/cb',
            'code' => $callback['code'], 'code_verifier' => $verifier,
        ])['access_token'];

        $authenticator = new OAuthAccessTokenAuthenticator($entityManager, $this->createStub(PeopleRoleService::class), $oauthService);
        $passport = $authenticator->authenticate(Request::create('/mcp', 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]));

        $this->expectException(\Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException::class);
        $passport->getUser();
    }
}
