<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Security;

use ControleOnline\Security\CentralTokenVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CentralTokenVerifierTest extends TestCase
{
    private const SECRET = 'unit-test-secret-unit-test-secret-0123';

    private function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function token(array $claims, string $secret = self::SECRET): string
    {
        $h = $this->b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $b = $this->b64(json_encode($claims));

        return "$h.$b." . $this->b64(hash_hmac('sha256', "$h.$b", $secret, true));
    }

    private function claims(array $over = []): array
    {
        return $over + ['iss' => CentralTokenVerifier::ISSUER, 'sub' => 'i1', 'tenant' => 'a.example', 'uid' => 7, 'exp' => 2000];
    }

    public function testValidTokenForItsTenant(): void
    {
        $c = (new CentralTokenVerifier(self::SECRET))->verify($this->token($this->claims()), 'A.example', 1000);
        self::assertSame(7, $c['uid']);
    }

    #[DataProvider('badTokens')]
    public function testBadTokensAreDenied(array $claims, string $secret, string $tenant): void
    {
        $this->expectException(\DomainException::class);
        (new CentralTokenVerifier(self::SECRET))->verify($this->token($claims, $secret), $tenant, 1000);
    }

    public static function badTokens(): iterable
    {
        yield 'other tenant' => [['iss' => CentralTokenVerifier::ISSUER, 'tenant' => 'a.example', 'uid' => 7, 'exp' => 2000], self::SECRET, 'b.example'];
        yield 'expired' => [['iss' => CentralTokenVerifier::ISSUER, 'tenant' => 'a.example', 'uid' => 7, 'exp' => 999], self::SECRET, 'a.example'];
        yield 'wrong secret' => [['iss' => CentralTokenVerifier::ISSUER, 'tenant' => 'a.example', 'uid' => 7, 'exp' => 2000], 'another-secret-another-secret-0123456', 'a.example'];
        yield 'wrong issuer' => [['iss' => 'evil', 'tenant' => 'a.example', 'uid' => 7, 'exp' => 2000], self::SECRET, 'a.example'];
        yield 'no uid (ticket)' => [['iss' => CentralTokenVerifier::ISSUER, 'tenant' => 'a.example', 'exp' => 2000], self::SECRET, 'a.example'];
    }

    public function testAliasOfTheSameTenantIsAcceptedAndAliasesComeFromTenantKeys(): void
    {
        $aliases = CentralTokenVerifier::aliasesFromTenantKeys((string) json_encode([
            'a.example' => ['key' => 'k', 'aliases' => ['PDV.a.example', '']],
            'b.example' => 'plain-key',
        ]));
        self::assertSame(['pdv.a.example' => 'a.example'], $aliases);
        self::assertSame([], CentralTokenVerifier::aliasesFromTenantKeys('not json'));

        $c = (new CentralTokenVerifier(self::SECRET))->verify($this->token($this->claims()), 'pdv.a.example', 1000, $aliases);
        self::assertSame('a.example', $c['tenant']);
        $this->expectException(\DomainException::class);
        (new CentralTokenVerifier(self::SECRET))->verify($this->token($this->claims()), 'b.example', 1000, $aliases);
    }

    public function testLooksLikeCentralTokenOnlyForOurIssuer(): void
    {
        self::assertTrue(CentralTokenVerifier::looksLikeCentralToken($this->token($this->claims())));
        self::assertFalse(CentralTokenVerifier::looksLikeCentralToken($this->token($this->claims(['iss' => 'x']))));
        self::assertFalse(CentralTokenVerifier::looksLikeCentralToken('plain-api-key'));
    }
}
