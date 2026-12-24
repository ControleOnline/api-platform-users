<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\OAuth\OAuthRedirectUri;
use ControleOnline\Service\OAuth\OAuthTokenCodec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Collaborators extracted from OAuthService (api-platform-mcp#230).
 */
final class OAuthRedirectUriTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function redirectUris(): iterable
    {
        yield 'https' => ['https://client.example/cb', true];
        yield 'http loopback' => ['http://127.0.0.1:4321/cb', true];
        yield 'http public host' => ['http://client.example/cb', false];
        yield 'fragment' => ['https://client.example/cb#x', false];
        yield 'credentials' => ['https://user:pass@client.example/cb', false];
        yield 'header injection' => ["https://client.example/cb\r\nX: y", false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('redirectUris')]
    public function testIsAllowed(string $uri, bool $allowed): void
    {
        self::assertSame($allowed, OAuthRedirectUri::isAllowed($uri));
    }

    public function testIsRegisteredRequiresTheSignedRegistration(): void
    {
        $client = ['redirect_uris' => ['https://client.example/cb']];

        self::assertTrue(OAuthRedirectUri::isRegistered($client, 'https://client.example/cb'));
        self::assertFalse(OAuthRedirectUri::isRegistered($client, 'https://evil.example/cb'));
        self::assertFalse(OAuthRedirectUri::isRegistered([], 'https://client.example/cb'));
    }

    public function testAuthorizationErrorKeepsExistingQueryAndBoundedState(): void
    {
        self::assertSame(
            'https://client.example/cb?a=1&error=invalid_scope&error_description=Bad%20scope&state=s1',
            OAuthRedirectUri::authorizationError('https://client.example/cb?a=1', 'invalid_scope', 'Bad scope', 's1')
        );
        self::assertStringNotContainsString(
            'state=',
            OAuthRedirectUri::authorizationError('https://client.example/cb', 'invalid_request', 'x', str_repeat('s', 2049))
        );
    }

    public function testCodecRoundTripRejectsTamperingWrongTypeAndExpiry(): void
    {
        $codec = new OAuthTokenCodec('secret');
        $token = $codec->sign(['type' => 'client', 'exp' => time() + 60, 'n' => 1]);

        self::assertSame(1, $codec->decode($token, 'client')['n']);

        foreach ([
            static fn () => $codec->decode($token, 'access_token'),
            static fn () => (new OAuthTokenCodec('other'))->decode($token, 'client'),
            static fn () => $codec->decode($codec->sign(['type' => 'client', 'exp' => time() - 1]), 'client'),
            static fn () => $codec->decode('not-a-token', 'client'),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('Token must be rejected');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
