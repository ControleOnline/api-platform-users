<?php

namespace ControleOnline\Security;

use ControleOnline\Entity\User;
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
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

class TokenAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private PeopleRoleService $peopleRoleService,
    ) {}

    public function supports(Request $request): ?bool
    {
        $key = $this->getKey($request);
        // A central SSO token (JWT) is never an api_key: CentralTokenAuthenticator owns it (app-community#2331).
        return $key !== null && !empty(trim($key)) && !CentralTokenVerifier::looksLikeCentralToken(trim($key));
    }

    public function authenticate(Request $request): Passport
    {
        $apiToken = $this->getKey($request);
        if (null === $apiToken)
            throw new CustomUserMessageAuthenticationException('No API token provided');

        return new Passport(
            new UserBadge($apiToken, function ($apiToken) {
                $user = $this->em->getRepository(User::class)->findOneBy(['apiKey' => $apiToken]);
                if (null === $user)
                    throw new CustomUserMessageAuthenticationException('Invalid API token');

                $people = $user->getPeople();
                if ($people === null || !$people->getEnabled()) {
                    throw new CustomUserMessageAuthenticationException('Usuário desativado');
                }

                if ($user->hasExpiredPasswordChangeDeadline()) {
                    throw new CustomUserMessageAuthenticationException(
                        'Senha temporária expirada. Solicite uma nova recuperação de senha.'
                    );
                }

                $user->setResolvedRoles(
                    $this->peopleRoleService->getGrantedRoles($people)
                );
                return $user;
            }),
            new CustomCredentials(
                fn($credentials, $user) => true,
                $apiToken
            )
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
        $message = $exception->getMessageKey() ?: 'Authentication failed';
        // Preserve clear message for disabled users
        if (stripos($message, 'desativado') !== false || stripos($message, 'disabled') !== false) {
            return new JsonResponse([
                'message' => 'Usuário desativado',
                'code' => 'USER_DISABLED',
            ], Response::HTTP_FORBIDDEN);
        }
        if (stripos($message, 'temporária expirada') !== false || stripos($message, 'temporaria expirada') !== false) {
            return new JsonResponse([
                'message' => 'Senha temporária expirada. Solicite uma nova recuperação de senha.',
                'code' => 'TEMPORARY_PASSWORD_EXPIRED',
            ], Response::HTTP_FORBIDDEN);
        }
        return new JsonResponse(['message' => 'Authentication failed'], Response::HTTP_UNAUTHORIZED);
    }

    public function start(Request $request, AuthenticationException $authException = null): Response
    {
        return new JsonResponse(['message' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
    }

    private function getKey(Request $request): ?string
    {
        return $request->headers->get('API-KEY') ?? $request->headers->get('API-TOKEN');
    }
}
