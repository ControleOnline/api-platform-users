<?php

declare(strict_types=1);

namespace ControleOnline\Security;

use ControleOnline\Entity\User;
use ControleOnline\Service\OAuth\OAuthCompanySelection;
use ControleOnline\Service\OAuthService;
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

final class OAuthAccessTokenAuthenticator extends AbstractAuthenticator
{
    /** Request attribute read by api-platform-mcp PeopleRoleCompanyScopeProvider. */
    public const COMPANY_IDS_ATTRIBUTE = 'oauth_company_ids';
    /** Claims of a verified token of an external service (OAuthTenantRequestListener), on any API route. */
    public const DELEGATED_CLAIMS_ATTRIBUTE = 'oauth_delegated_claims';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PeopleRoleService $peopleRoleService,
        private readonly OAuthService $oauthService,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        if (is_array($request->attributes->get(self::DELEGATED_CLAIMS_ATTRIBUTE))) {
            return true;
        }

        $path = $request->getPathInfo();
        $isMcpJsonRpc = preg_match('#^/mcp/?$#', $path) === 1
            || preg_match('#^/mcp/((?=.*\.)[^/]+)/?$#', $path) === 1;

        return $isMcpJsonRpc
            && preg_match('/^Bearer\\s+\\S+/i', trim((string) $request->headers->get('Authorization', ''))) === 1;
    }

    public function authenticate(Request $request): Passport
    {
        $authorization = trim((string) $request->headers->get('Authorization', ''));
        if (!preg_match('/^Bearer\\s+(\\S+)$/i', $authorization, $matches)) {
            throw new CustomUserMessageAuthenticationException('Invalid access token');
        }

        try {
            $claims = $request->attributes->get(self::DELEGATED_CLAIMS_ATTRIBUTE)
                ?? $this->oauthService->resolveAccessToken($matches[1]);
        } catch (\InvalidArgumentException) {
            throw new CustomUserMessageAuthenticationException('Invalid access token');
        }
        if (!in_array('mcp:read', preg_split('/\\s+/', (string) ($claims['scope'] ?? '')) ?: [], true)) {
            throw new CustomUserMessageAuthenticationException('Insufficient scope');
        }

        $userId = (int) $claims['sub'];
        // Consent selection (ui-login#85) for api-platform-mcp's company scope. A token
        // without the claim is a legacy grant; a malformed claim is rejected.
        try {
            $companyIds = OAuthCompanySelection::fromClaims($claims);
        } catch (\InvalidArgumentException) {
            throw new CustomUserMessageAuthenticationException('Invalid access token');
        }
        if ($companyIds !== null) {
            $request->attributes->set(self::COMPANY_IDS_ATTRIBUTE, $companyIds);
        }

        return new Passport(
            new UserBadge('oauth-user:' . $userId, function () use ($userId): User {
                $user = $this->entityManager->getRepository(User::class)->find($userId);
                if (!$user instanceof User
                    || $user->getPeople() === null
                    || !$user->getPeople()->getEnabled()) {
                    throw new CustomUserMessageAuthenticationException('Invalid access token');
                }

                $user->setResolvedRoles($this->peopleRoleService->getGrantedRoles($user->getPeople()));

                return $user;
            }),
            new CustomCredentials(
                static fn (mixed $credentials): bool => true,
                $claims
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
        // RFC 6750 / RFC 9728: unescaped quoted params plus resource_metadata so
        // MCP clients can rediscover the authorization server (api-platform-users#78).
        return new JsonResponse(
            ['error' => 'invalid_token'],
            Response::HTTP_UNAUTHORIZED,
            ['WWW-Authenticate' => 'Bearer error="invalid_token", resource_metadata="' . $this->resourceMetadataUri($request->getPathInfo()) . '"']
        );
    }

    private function resourceMetadataUri(string $path): string
    {
        return $this->oauthService->protectedResource->metadataUri($path);
    }
}
