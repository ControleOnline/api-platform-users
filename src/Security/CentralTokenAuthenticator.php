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
 * Accepts the central SSO token (Authorization: Bearer <jwt from auth.controleonline.com>) alongside the
 * legacy API-KEY (app-community#2331). OFF unless SSO_CENTRAL_ENABLED=1; the legacy authenticator keeps
 * working until the real proof (app-community#2332). The token's tenant must equal the request tenant
 * and its `uid` must be an enabled user of this tenant's database.
 */
final class CentralTokenAuthenticator extends AbstractAuthenticator
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PeopleRoleService $peopleRoleService,
        private readonly DomainService $domainService,
        private readonly bool $enabled,
        private readonly string $secret,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        if (!$this->enabled || $this->secret === '') {
            return false;
        }

        return preg_match('/^Bearer\s+(\S+)$/i', trim((string) $request->headers->get('Authorization', '')), $m) === 1
            && CentralTokenVerifier::looksLikeCentralToken($m[1]);
    }

    public function authenticate(Request $request): Passport
    {
        preg_match('/^Bearer\s+(\S+)$/i', trim((string) $request->headers->get('Authorization', '')), $m);
        try {
            $claims = (new CentralTokenVerifier($this->secret))->verify($m[1] ?? '', (string) $this->domainService->getDomain());
        } catch (\DomainException|\InvalidArgumentException) {
            throw new CustomUserMessageAuthenticationException('Invalid central token');
        }
        $userId = (int) $claims['uid'];

        return new Passport(
            new UserBadge('sso-user:' . $userId, function () use ($userId): User {
                $user = $this->entityManager->getRepository(User::class)->find($userId);
                if (!$user instanceof User || $user->getPeople() === null || !$user->getPeople()->getEnabled()) {
                    throw new CustomUserMessageAuthenticationException('Invalid central token');
                }
                $user->setResolvedRoles($this->peopleRoleService->getGrantedRoles($user->getPeople()));

                return $user;
            }),
            new CustomCredentials(static fn (): bool => true, $claims)
        );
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
        return new JsonResponse(['message' => 'Authentication failed'], Response::HTTP_UNAUTHORIZED);
    }
}
