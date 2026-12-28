<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Security;

use ControleOnline\Security\CentralTokenAuthenticator;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\PeopleRoleService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

final class CentralTokenAuthenticatorTest extends TestCase
{
    private const SECRET = 'unit-test-secret-unit-test-secret-0123';

    private function authenticator(bool $enabled, string $secret = self::SECRET): CentralTokenAuthenticator
    {
        return new CentralTokenAuthenticator(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(PeopleRoleService::class),
            $this->createStub(DomainService::class),
            $enabled,
            $secret
        );
    }

    private function centralToken(): string
    {
        $b = static fn (string $r): string => rtrim(strtr(base64_encode($r), '+/', '-_'), '=');
        $h = $b(json_encode(['alg' => 'HS256']));
        $p = $b(json_encode(['iss' => 'auth.controleonline.com', 'tenant' => 'a.example', 'uid' => 1, 'exp' => time() + 60]));

        return "$h.$p." . $b(hash_hmac('sha256', "$h.$p", self::SECRET, true));
    }

    private function request(string $authorization): Request
    {
        $request = new Request();
        $request->headers->set('Authorization', $authorization);

        return $request;
    }

    public function testOffByDefaultAndLegacyKeysAreNotTouched(): void
    {
        self::assertFalse($this->authenticator(false)->supports($this->request('Bearer ' . $this->centralToken())));
        self::assertFalse($this->authenticator(true, '')->supports($this->request('Bearer ' . $this->centralToken())));
        self::assertFalse($this->authenticator(true)->supports($this->request('Bearer some-legacy-token')));
        self::assertFalse($this->authenticator(true)->supports(new Request()));
    }

    public function testSupportsOnlyCentralTokenWhenEnabled(): void
    {
        self::assertTrue($this->authenticator(true)->supports($this->request('Bearer ' . $this->centralToken())));
    }

    public function testTokenOfAnotherTenantIsDenied(): void
    {
        $domain = $this->createStub(DomainService::class);
        $domain->method('getDomain')->willReturn('b.example');
        $a = new CentralTokenAuthenticator($this->createStub(EntityManagerInterface::class), $this->createStub(PeopleRoleService::class), $domain, true, self::SECRET);
        $this->expectException(CustomUserMessageAuthenticationException::class);
        $a->authenticate($this->request('Bearer ' . $this->centralToken()));
    }
}
