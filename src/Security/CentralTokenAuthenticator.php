<?php

declare(strict_types=1);

namespace ControleOnline\Security;

use ControleOnline\Entity\User;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\PeopleRoleService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\CustomCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;

/**
 * Accepts the central SSO token (JWT from auth.controleonline.com) alongside the legacy API-KEY
 * (app-community#2331). OFF unless SSO_CENTRAL_ENABLED=1; the legacy authenticator keeps working until the
 * real proof (app-community#2332).
 *
 * Where the token comes from: `Authorization: Bearer <jwt>` or the `API-TOKEN`/`API-KEY` header the apps
 * already send (protected environments use `Authorization` for HTTP Basic, so the apps keep API-TOKEN and only
 * the value changes). TokenAuthenticator skips JWT-shaped values, so a central token never hits the api_key lookup.
 *
 * Fail-closed: the token's tenant must be the request tenant (or an alias of it in SSO_TENANT_KEYS), its `uid`
 * an enabled user of this tenant's database and, when present, its `people` that user's person.
 */
final class CentralTokenAuthenticator extends AbstractAuthenticator
{
    /** Request attribute with the verified claims (read by CentralSessionAction). */
    public const CLAIMS_ATTRIBUTE = 'sso_central_claims';

    /** @var array<string,string> */
    private readonly array $aliases;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PeopleRoleService $peopleRoleService,
        private readonly DomainService $domainService,
        private readonly bool $enabled,
        private readonly string $secret,
        string $tenantKeys = '',
    ) {
        $this->aliases = CentralTokenVerifier::aliasesFromTenantKeys($tenantKeys);
    }

    public function supports(Request $request): ?bool
    {
        return $this->enabled && $this->secret !== '' && self::centralToken($request) !== null;
    }

    public function authenticate(Request $request): Passport
    {
        try {
            $claims = (new CentralTokenVerifier($this->secret))->verify(
                (string) self::centralToken($request),
                (string) $this->domainService->getDomain(),
                null,
                $this->aliases
            );
        } catch (\DomainException|\InvalidArgumentException) {
            throw new CustomUserMessageAuthenticationException('Invalid central token');
        }
        $userId = (int) $claims['uid'];
        $peopleId = isset($claims['people']) ? (int) $claims['people'] : null;
        $request->attributes->set(self::CLAIMS_ATTRIBUTE, $claims);

        return new Passport(
            new UserBadge('sso-user:' . $userId, function () use ($userId, $peopleId): User {
                $user = $this->entityManager->getRepository(User::class)->find($userId);
                $people = $user instanceof User ? $user->getPeople() : null;
                if ($people === null || !$people->getEnabled() || ($peopleId !== null && (int) $people->getId() !== $peopleId)) {
                    throw new CustomUserMessageAuthenticationException('Invalid central token');
                }
                $user->setResolvedRoles($this->peopleRoleService->getGrantedRoles($people));

                return $user;
            }),
            new CustomCredentials(static fn (): bool => true, $claims)
        );
    }

    /** The central token of the request, from Authorization: Bearer or API-TOKEN/API-KEY; null when none. */
    public static function centralToken(Request $request): ?string
    {
        $candidates = [$request->headers->get('API-TOKEN'), $request->headers->get('API-KEY')];
        if (preg_match('/^Bearer\s+(\S+)$/i', trim((string) $request->headers->get('Authorization', '')), $m) === 1) {
            array_unshift($candidates, $m[1]);
        }
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && CentralTokenVerifier::looksLikeCentralToken(trim($candidate))) {
                return trim($candidate);
            }
        }

        return null;
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $user = $passport->getUser();

        return new UsernamePasswordToken($user, $firewallName, $user->getRoles());
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        return new JsonResponse(['message' => 'Authentication failed', 'code' => 'SSO_TOKEN_INVALID'], Response::HTTP_UNAUTHORIZED);
    }
}
