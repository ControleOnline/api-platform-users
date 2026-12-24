<?php

namespace ControleOnline\Users\Tests\Controller\Oauth;

use ControleOnline\Controller\Oauth\DefaultClientController;
use ControleOnline\Entity\People;
use ControleOnline\Entity\User;
use ControleOnline\Service\UserService;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use League\OAuth2\Client\Token\AccessToken;
use League\OAuth2\Client\Token\AccessTokenInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * api-platform-users#90: the public OAuth return route must answer a generic
 * 400/401 for scanner/malformed input and provider failures, never 500 and
 * never echo internal details.
 */
#[AllowMockObjectsWithoutExpectations]
class DefaultClientControllerReturnTest extends TestCase
{
    private const VALID_CODE = '4/0AeanS0aXyZ-valid_code.123';
    private const VALID_ACCESS_TOKEN = 'ya29.a0AfB_byC-valid_token~abc+def/ghi==';

    /** Strings that must never reach a response body. */
    private const LEAK_MARKERS = [
        '/etc/', 'passwd', '.env', 'DATABASE_URL', 'APP_SECRET', 'secret', 'Stack', '#0 ',
        '.php', 'vendor', 'Exception', 'Error', 'TypeError', 'getResourceOwner', 'Undefined',
    ];

    public static function scannerPayloads(): iterable
    {
        yield 'no parameters' => [[], 'GET', null];
        yield 'empty code' => [['code' => ''], 'GET', null];
        yield 'empty access_token' => [['access_token' => ''], 'POST', null];
        yield 'code as array' => [['code' => ['x']], 'GET', null];
        yield 'access_token as array' => [['access_token' => ['a' => 'b']], 'POST', null];
        yield 'traversal code' => [['code' => '../../../../etc/passwd'], 'GET', null];
        yield 'traversal env file' => [['code' => '../../.env'], 'GET', null];
        yield 'absolute path' => [['code' => '/etc/passwd'], 'GET', null];
        yield 'encoded traversal' => [['code' => '..%2f..%2fconfig%2fsecrets'], 'GET', null];
        yield 'windows traversal' => [['code' => '..\\..\\config\\parameters.yml'], 'GET', null];
        yield 'php wrapper' => [['code' => 'php://filter/resource=config/packages/doctrine.yaml'], 'GET', null];
        yield 'file wrapper' => [['access_token' => 'file:///proc/self/environ'], 'POST', null];
        yield 'too long code' => [['code' => str_repeat('a', DefaultClientController::MAX_CREDENTIAL_LENGTH + 1)], 'GET', null];
        yield 'too long access_token' => [['access_token' => str_repeat('A', 100000)], 'POST', null];
        yield 'control char' => [['code' => "abc\x00def"], 'GET', null];
        yield 'newline injection' => [['access_token' => "abc\r\nX-Injected: 1"], 'POST', null];
        yield 'whitespace' => [['code' => 'abc def'], 'GET', null];
        yield 'json array access_token' => [[], 'POST', '{"access_token":["x"]}'];
        yield 'json object code' => [[], 'POST', '{"code":{"a":1}}'];
        yield 'json malformed' => [[], 'POST', '{"access_token":'];
        yield 'json scalar body' => [[], 'POST', '"x"'];
    }

    #[DataProvider('scannerPayloads')]
    public function testScannerPayloadsAreRejectedWithGeneric400(array $params, string $method, ?string $json): void
    {
        $provider = $this->createMock(AbstractProvider::class);
        $provider->expects(self::never())->method('getAccessToken');
        $provider->expects(self::never())->method('getResourceOwner');

        $userService = $this->createMock(UserService::class);
        $userService->expects(self::never())->method('discoveryUser');

        $request = $json !== null
            ? Request::create('/oauth/google/return', $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], $json)
            : Request::create('/oauth/google/return', $method, $params);

        $response = $this->controller($provider, $userService)->callReturn($request);

        self::assertSame(400, $response->getStatusCode());
        $this->assertGenericFailureBody($response, 'OAUTH_INVALID_REQUEST');
    }

    public function testMixedSourcesWithConflictingValuesAreRejected(): void
    {
        $provider = $this->createMock(AbstractProvider::class);
        $provider->expects(self::never())->method('getResourceOwner');

        $request = Request::create('/oauth/google/return?access_token=abc', 'POST', ['access_token' => 'def']);
        $response = $this->controller($provider, $this->createMock(UserService::class))->callReturn($request);

        self::assertSame(400, $response->getStatusCode());
    }

    public function testValidAuthorizationCodeLogsInAndExchangesCodeOnlyOnce(): void
    {
        $token = new AccessToken(['access_token' => 'provider-issued']);

        $provider = $this->createMock(AbstractProvider::class);
        $provider->expects(self::once())
            ->method('getAccessToken')
            ->with('authorization_code', ['code' => self::VALID_CODE])
            ->willReturn($token);
        $provider->expects(self::once())
            ->method('getResourceOwner')
            ->with($token)
            ->willReturn($this->owner('ana@example.com', 'Ana'));

        $response = $this->controller($provider, $this->successfulUserService('ana@example.com', 'Ana'))
            ->callReturn(Request::create('/oauth/google/return', 'GET', ['code' => self::VALID_CODE]));

        $this->assertSuccess($response);
    }

    public static function accessTokenRequests(): iterable
    {
        // ui-login: api.fetch("oauth/google/return", { method: "POST", params: values })
        yield 'POST query string' => [Request::create('/oauth/google/return?access_token=' . rawurlencode(self::VALID_ACCESS_TOKEN), 'POST')];
        yield 'POST form body' => [Request::create('/oauth/google/return', 'POST', ['access_token' => self::VALID_ACCESS_TOKEN])];
        yield 'POST json body' => [Request::create('/oauth/google/return', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['access_token' => self::VALID_ACCESS_TOKEN]))];
        yield 'GET query string (postman)' => [Request::create('/oauth/google/return', 'GET', ['access_token' => self::VALID_ACCESS_TOKEN])];
    }

    #[DataProvider('accessTokenRequests')]
    public function testValidAccessTokenLogsIn(Request $request): void
    {
        $provider = $this->createMock(AbstractProvider::class);
        $provider->expects(self::never())->method('getAccessToken');
        $provider->expects(self::once())
            ->method('getResourceOwner')
            ->with(self::callback(static fn(AccessTokenInterface $t): bool => $t->getToken() === self::VALID_ACCESS_TOKEN))
            ->willReturn($this->owner('ana@example.com', 'Ana'));

        $response = $this->controller($provider, $this->successfulUserService('ana@example.com', 'Ana'))->callReturn($request);

        $this->assertSuccess($response);
    }

    public function testDisabledPeopleKeepsReturning403(): void
    {
        $provider = $this->createMock(AbstractProvider::class);
        $provider->method('getResourceOwner')->willReturn($this->owner('ana@example.com', 'Ana'));

        $people = $this->createStub(People::class);
        $people->method('getEnabled')->willReturn(false);
        $user = $this->createStub(User::class);
        $user->method('getPeople')->willReturn($people);

        $userService = $this->createMock(UserService::class);
        $userService->method('discoveryUser')->willReturn($user);
        $userService->expects(self::never())->method('getUserSession');

        $response = $this->controller($provider, $userService)
            ->callReturn(Request::create('/oauth/google/return', 'POST', ['access_token' => self::VALID_ACCESS_TOKEN]));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('USER_DISABLED', $this->decode($response)['response']['code']);
    }

    public static function providerFailures(): iterable
    {
        yield 'invalid_grant on code exchange' => ['code', new IdentityProviderException('invalid_grant: /var/www/vendor/league secret=abc', 400, ['error' => 'invalid_grant'])];
        yield 'expired token on resource owner' => ['access_token', new IdentityProviderException('Invalid Credentials', 401, [])];
        yield 'http client error' => ['access_token', new \RuntimeException('Client error: GET https://graph.example/me?access_token=ya29.SECRETSECRETSECRETSECRET resulted in 401')];
        yield 'TypeError from provider' => ['code', new \TypeError('Argument #1 must be of type array, null given in /var/www/vendor/x.php:12')];
        yield 'Error from provider' => ['access_token', new \Error('Call to a member function getEmail() on null')];
    }

    #[DataProvider('providerFailures')]
    public function testProviderFailureReturnsGeneric401(string $flow, \Throwable $failure): void
    {
        $provider = $this->createMock(AbstractProvider::class);
        if ($flow === 'code') {
            $provider->method('getAccessToken')->willThrowException($failure);
        } else {
            $provider->method('getResourceOwner')->willThrowException($failure);
        }

        $userService = $this->createMock(UserService::class);
        $userService->expects(self::never())->method('discoveryUser');

        $logger = $this->memoryLogger();
        $controller = $this->controller($provider, $userService);
        $controller->setLogger($logger);

        $response = $controller->callReturn(Request::create('/oauth/google/return', 'GET', [$flow => $flow === 'code' ? self::VALID_CODE : self::VALID_ACCESS_TOKEN]));

        self::assertSame(401, $response->getStatusCode());
        $this->assertGenericFailureBody($response, 'OAUTH_INVALID_CREDENTIALS');

        // detail goes only to the server log, without the credential itself
        self::assertCount(1, $logger->records);
        $logged = json_encode($logger->records);
        self::assertStringNotContainsString(self::VALID_CODE, $logged);
        self::assertStringNotContainsString(self::VALID_ACCESS_TOKEN, $logged);
        self::assertStringNotContainsString('SECRETSECRET', $logged);
    }

    public function testProviderWithoutEmailIsRejected(): void
    {
        $provider = $this->createMock(AbstractProvider::class);
        $provider->method('getResourceOwner')->willReturn($this->owner(null, null));
        $userService = $this->createMock(UserService::class);
        $userService->expects(self::never())->method('discoveryUser');

        $response = $this->controller($provider, $userService)
            ->callReturn(Request::create('/oauth/google/return', 'POST', ['access_token' => self::VALID_ACCESS_TOKEN]));

        self::assertSame(401, $response->getStatusCode());
        $this->assertGenericFailureBody($response, 'OAUTH_INVALID_CREDENTIALS');
    }

    public function testInternalSessionFailureDoesNotLeakDetails(): void
    {
        $provider = $this->createMock(AbstractProvider::class);
        $provider->method('getResourceOwner')->willReturn($this->owner('ana@example.com', 'Ana'));
        $userService = $this->createMock(UserService::class);
        $userService->method('discoveryUser')->willThrowException(new \RuntimeException('SQLSTATE[HY000] DATABASE_URL=mysql://root:pw@db /var/www/src/X.php'));

        $response = $this->controller($provider, $userService)
            ->callReturn(Request::create('/oauth/google/return', 'POST', ['access_token' => self::VALID_ACCESS_TOKEN]));

        self::assertSame(500, $response->getStatusCode());
        $this->assertGenericFailureBody($response, 'OAUTH_LOGIN_FAILED');
    }

    public function testAllSocialProvidersInheritTheHardenedReturn(): void
    {
        foreach ([
            \ControleOnline\Controller\Oauth\Google\GoogleConnectController::class,
            \ControleOnline\Controller\Oauth\Facebook\FacebookConnectController::class,
            \ControleOnline\Controller\Oauth\Instagram\InstagramConnectController::class,
            \ControleOnline\Controller\Oauth\Discord\DiscordConnectController::class,
            \ControleOnline\Controller\Oauth\iFood\iFoodConnectController::class,
        ] as $class) {
            self::assertTrue(is_subclass_of($class, DefaultClientController::class), $class);
            $source = (string) file_get_contents((new \ReflectionClass($class))->getFileName());
            self::assertStringContainsString('parent::returnAction($request)', $source, $class);
        }
    }

    public function testDiscordIdentityMappingKeepsEmailFallbackAndUsername(): void
    {
        $discord = (new \ReflectionClass(\ControleOnline\Controller\Oauth\Discord\DiscordConnectController::class))
            ->newInstanceWithoutConstructor();
        $resolve = new \ReflectionMethod($discord, 'resolveOwnerIdentity');

        $owner = new class implements ResourceOwnerInterface {
            public function getId() { return '9'; }
            public function getUsername() { return 'dev'; }
            public function toArray() { return ['email' => 'dev@example.com']; }
        };
        self::assertSame(['dev@example.com', 'dev'], $resolve->invoke($discord, $owner));

        $noEmail = new class implements ResourceOwnerInterface {
            public function getId() { return '9'; }
            public function toArray() { return ['username' => 'dev']; }
        };
        self::assertSame([null, 'dev'], $resolve->invoke($discord, $noEmail));
    }

    private function controller(AbstractProvider $provider, UserService $userService): object
    {
        return new class($provider, $userService) extends DefaultClientController {
            public function __construct(AbstractProvider $provider, UserService $userService)
            {
                $this->provider = $provider;
                $this->userService = $userService;
                // keep test output clean when no logger is injected
                $this->logger = new \Psr\Log\NullLogger();
            }

            public function callReturn(Request $request): JsonResponse
            {
                return $this->returnAction($request);
            }
        };
    }

    private function owner(?string $email, ?string $firstName): ResourceOwnerInterface
    {
        return new class($email, $firstName) implements ResourceOwnerInterface {
            public function __construct(private ?string $email, private ?string $firstName) {}
            public function getId() { return '1'; }
            public function getEmail() { return $this->email; }
            public function getFirstName() { return $this->firstName; }
            public function toArray() { return []; }
        };
    }

    private function successfulUserService(string $email, string $firstName): UserService
    {
        $people = $this->createStub(People::class);
        $people->method('getEnabled')->willReturn(true);
        $user = $this->createStub(User::class);
        $user->method('getPeople')->willReturn($people);

        $userService = $this->createMock(UserService::class);
        $userService->expects(self::once())
            ->method('discoveryUser')
            ->with($email, self::isString(), $firstName, '')
            ->willReturn($user);
        $userService->expects(self::once())
            ->method('getUserSession')
            ->with($user)
            ->willReturn(['api_key' => 'k', 'active' => 1]);

        return $userService;
    }

    private function memoryLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            public array $records = [];
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
    }

    private function assertSuccess(JsonResponse $response): void
    {
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'response' => [
                'data' => ['api_key' => 'k', 'active' => 1],
                'count' => 1,
                'error' => '',
                'success' => true,
            ],
        ], $this->decode($response));
    }

    private function assertGenericFailureBody(JsonResponse $response, string $code): void
    {
        $body = $this->decode($response);
        self::assertSame(['data', 'count', 'error', 'code', 'success'], array_keys($body['response']));
        self::assertFalse($body['response']['success']);
        self::assertSame($code, $body['response']['code']);
        self::assertSame([], $body['response']['data']);
        self::assertContains($body['response']['error'], ['Requisição inválida', 'Credenciais inválidas', 'Não foi possível concluir o login']);

        $raw = (string) $response->getContent();
        foreach (self::LEAK_MARKERS as $marker) {
            self::assertStringNotContainsString($marker, $raw);
        }
    }

    private function decode(JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
