<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Security;

use ControleOnline\Entity\People;
use ControleOnline\Entity\User;
use ControleOnline\Security\CentralTokenAuthenticator;
use ControleOnline\Security\TokenAuthenticator;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\PeopleRoleService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

final class CentralTokenAuthenticatorTest extends TestCase
{
    private const SECRET = 'unit-test-secret-unit-test-secret-0123';

    private function authenticator(bool $enabled, string $secret = self::SECRET, string $requestDomain = 'a.example', ?User $user = null, string $tenantKeys = ''): CentralTokenAuthenticator
    {
        $domain = $this->createStub(DomainService::class);
        $domain->method('getDomain')->willReturn($requestDomain);
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('find')->willReturn($user);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $roles = $this->createStub(PeopleRoleService::class);
        $roles->method('getGrantedRoles')->willReturn(['ROLE_HUMAN']);

        return new CentralTokenAuthenticator($em, $roles, $domain, $enabled, $secret, $tenantKeys);
    }

    private function centralToken(array $over = []): string
    {
        $b = static fn (string $r): string => rtrim(strtr(base64_encode($r), '+/', '-_'), '=');
        $h = $b(json_encode(['alg' => 'HS256']));
        $p = $b(json_encode($over + ['iss' => 'auth.controleonline.com', 'sub' => 'i1', 'tenant' => 'a.example', 'uid' => 1, 'people' => 100, 'exp' => time() + 60]));

        return "$h.$p." . $b(hash_hmac('sha256', "$h.$p", self::SECRET, true));
    }

    private function request(string $header, string $value): Request
    {
        $request = new Request();
        $request->headers->set($header, $value);

        return $request;
    }

    private function user(int $peopleId, bool $enabled = true): User
    {
        $people = $this->createStub(People::class);
        $people->method('getId')->willReturn($peopleId);
        $people->method('getEnabled')->willReturn($enabled);
        $user = new User();
        $user->setPeople($people);

        return $user;
    }

    public function testOffByDefaultAndLegacyKeysAreNotTouched(): void
    {
        self::assertFalse($this->authenticator(false)->supports($this->request('Authorization', 'Bearer ' . $this->centralToken())));
        self::assertFalse($this->authenticator(true, '')->supports($this->request('Authorization', 'Bearer ' . $this->centralToken())));
        self::assertFalse($this->authenticator(true)->supports($this->request('Authorization', 'Bearer some-legacy-token')));
        self::assertFalse($this->authenticator(true)->supports($this->request('API-TOKEN', 'legacy-api-key')));
        self::assertFalse($this->authenticator(true)->supports(new Request()));
    }

    public function testSupportsCentralTokenInBearerOrInTheApiTokenHeaderTheAppsAlreadySend(): void
    {
        self::assertTrue($this->authenticator(true)->supports($this->request('Authorization', 'Bearer ' . $this->centralToken())));
        self::assertTrue($this->authenticator(true)->supports($this->request('API-TOKEN', $this->centralToken())));
        // HTTP Basic of a protected environment + central token in API-TOKEN
        $basic = $this->request('Authorization', 'Basic dXNlcjpwYXNz');
        $basic->headers->set('API-TOKEN', $this->centralToken());
        self::assertTrue($this->authenticator(true)->supports($basic));
    }

    public function testLegacyTokenAuthenticatorSkipsCentralTokens(): void
    {
        $legacy = new TokenAuthenticator($this->createStub(EntityManagerInterface::class), $this->createStub(PeopleRoleService::class));
        self::assertFalse($legacy->supports($this->request('API-TOKEN', $this->centralToken())));
        self::assertTrue($legacy->supports($this->request('API-TOKEN', 'legacy-api-key')));
    }

    public function testValidTokenResolvesTheEnabledUserOfThisTenantAndExposesTheClaims(): void
    {
        $request = $this->request('API-TOKEN', $this->centralToken(['company' => 5]));
        $passport = $this->authenticator(true, self::SECRET, 'a.example', $this->user(100))->authenticate($request);

        self::assertInstanceOf(User::class, $passport->getUser());
        self::assertSame(5, $request->attributes->get(CentralTokenAuthenticator::CLAIMS_ATTRIBUTE)['company']);
    }

    public function testTokenOfAnotherTenantIsDenied(): void
    {
        $this->expectException(CustomUserMessageAuthenticationException::class);
        $this->authenticator(true, self::SECRET, 'b.example', $this->user(100))->authenticate($this->request('Authorization', 'Bearer ' . $this->centralToken()));
    }

    public function testAliasOfTheSameTenantDatabaseIsAcceptedButNotAnUnrelatedHost(): void
    {
        $keys = json_encode(['a.example' => ['key' => str_repeat('k', 32), 'aliases' => ['pdv.a.example']], 'c.example' => str_repeat('c', 32)]);
        $ok = $this->authenticator(true, self::SECRET, 'pdv.a.example', $this->user(100), $keys)->authenticate($this->request('API-TOKEN', $this->centralToken()));
        self::assertInstanceOf(User::class, $ok->getUser());

        $this->expectException(CustomUserMessageAuthenticationException::class);
        $this->authenticator(true, self::SECRET, 'c.example', $this->user(100), $keys)->authenticate($this->request('API-TOKEN', $this->centralToken()));
    }

    public function testPeopleOfTheTokenMustBeThePersonOfTheUser(): void
    {
        $passport = $this->authenticator(true, self::SECRET, 'a.example', $this->user(999))->authenticate($this->request('API-TOKEN', $this->centralToken()));
        $this->expectException(CustomUserMessageAuthenticationException::class);
        $passport->getUser();
    }

    public function testDisabledOrMissingUserIsDenied(): void
    {
        $passport = $this->authenticator(true, self::SECRET, 'a.example', $this->user(100, false))->authenticate($this->request('API-TOKEN', $this->centralToken()));
        try {
            $passport->getUser();
            self::fail('disabled user accepted');
        } catch (CustomUserMessageAuthenticationException) {
        }
        $missing = $this->authenticator(true, self::SECRET, 'a.example', null)->authenticate($this->request('API-TOKEN', $this->centralToken()));
        $this->expectException(CustomUserMessageAuthenticationException::class);
        $missing->getUser();
    }

    public function testExpiredTokenIsDenied(): void
    {
        $this->expectException(CustomUserMessageAuthenticationException::class);
        $this->authenticator(true, self::SECRET, 'a.example', $this->user(100))->authenticate($this->request('API-TOKEN', $this->centralToken(['exp' => time() - 1])));
    }
}
