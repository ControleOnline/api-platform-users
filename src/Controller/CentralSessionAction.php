<?php

declare(strict_types=1);

namespace ControleOnline\Controller;

use ControleOnline\Entity\User;
use ControleOnline\Security\CentralTokenAuthenticator;
use ControleOnline\Service\UserService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Attribute\Route;

/**
 * `GET /sso/session` (app-community#2331): after the SSO handoff the app has only the central token. This
 * returns the same session payload as `POST /token` for the user the token resolved in THIS tenant, without the
 * legacy `api_key`: the app keeps sending the central token (and refreshes it at auth.controleonline.com).
 * Only answered to a request authenticated by the central token.
 */
final class CentralSessionAction
{
    public function __construct(
        private readonly Security $security,
        private readonly UserService $userService,
    ) {
    }

    #[Route('/sso/session', name: 'users_sso_session', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        $user = $this->security->getUser();
        $claims = $request->attributes->get(CentralTokenAuthenticator::CLAIMS_ATTRIBUTE);
        if (!$user instanceof User || !is_array($claims)) {
            return new JsonResponse(['message' => 'Central token required', 'code' => 'SSO_TOKEN_REQUIRED'], Response::HTTP_FORBIDDEN);
        }
        $session = $this->userService->getUserSession($user);
        unset($session['api_key']);
        $session['sso'] = [
            'tenant' => $claims['tenant'] ?? null,
            'company' => isset($claims['company']) ? (int) $claims['company'] : null,
            'expires_at' => isset($claims['exp']) ? (int) $claims['exp'] : null,
        ];

        return new JsonResponse($session, Response::HTTP_OK, ['Cache-Control' => 'no-store']);
    }
}
