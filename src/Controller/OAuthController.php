<?php

declare(strict_types=1);

namespace ControleOnline\Controller;

use ControleOnline\Entity\User;
use ControleOnline\Service\OAuth\OAuthAuthorizationRedirectException;
use ControleOnline\Service\OAuth\OAuthCompanySelection;
use ControleOnline\Service\OAuth\OAuthConsentCompanyScope;
use ControleOnline\Service\OAuth\OAuthException;
use ControleOnline\Service\OAuthService;
use ControleOnline\Service\PublicAppUrlResolver;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/oauth')]
final class OAuthController
{
    public function __construct(
        private readonly OAuthService $oauthService,
        private readonly PublicAppUrlResolver $publicAppUrlResolver,
        private readonly Security $security,
        private readonly OAuthConsentCompanyScope $consentCompanies,
    ) {
    }

    #[Route('/register', name: 'users_oauth_register', methods: ['POST'])]
    public function register(Request $request): JsonResponse
    {
        try {
            return new JsonResponse(
                $this->oauthService->registerClient($request->toArray()),
                Response::HTTP_CREATED,
                $this->noStoreHeaders()
            );
        } catch (OAuthException $exception) {
            return $this->oauthError($exception->getError(), Response::HTTP_BAD_REQUEST, $exception->getMessage());
        } catch (JsonException) {
            return $this->oauthError(
                'invalid_client_metadata',
                Response::HTTP_BAD_REQUEST,
                'Request body must be a JSON object'
            );
        } catch (\InvalidArgumentException) {
            return $this->oauthError('invalid_client_metadata', Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route('/authorize', name: 'users_oauth_authorize', methods: ['GET'])]
    public function authorize(Request $request): Response
    {
        try {
            $params = $this->oauthService->validateAuthorizationRequest($request->query->all());
        } catch (OAuthAuthorizationRedirectException $exception) {
            // client_id + redirect_uri were verified: report the error to the client (RFC 6749 §4.1.2.1).
            return new RedirectResponse(
                $exception->getRedirectUri(),
                Response::HTTP_FOUND,
                ['Cache-Control' => 'no-store']
            );
        } catch (\InvalidArgumentException $exception) {
            // Unknown client or unregistered redirect_uri: never redirect (open redirect).
            return $this->oauthError(
                'invalid_request',
                Response::HTTP_BAD_REQUEST,
                $exception->getMessage()
            );
        }

        // Resolve the consent origin from tenant-aware configuration, never from a request redirect.
        // An external resource has no frontend of its own (the tenant is the resource host).
        $frontend = $this->oauthService->protectedResource->isExternal($params['resource'])
            ? $this->publicAppUrlResolver->resolveConfigured()
            : $this->publicAppUrlResolver->resolve();
        $consentUrl = $frontend . '/mcp/oauth/consent';

        return new RedirectResponse(
            $consentUrl . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986),
            Response::HTTP_FOUND,
            ['Cache-Control' => 'no-store']
        );
    }

    #[Route('/authorize', name: 'users_oauth_decision', methods: ['POST'])]
    public function decide(Request $request): JsonResponse
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return $this->oauthError('login_required', Response::HTTP_UNAUTHORIZED);
        }

        try {
            $params = $request->toArray();
            // Organizations the user may grant are resolved server-side, never trusted from the body.
            $allowedCompanyIds = array_key_exists(OAuthCompanySelection::CLAIM, $params)
                ? $this->consentCompanies->idsFor(
                    $user,
                    $this->oauthService->validateAuthorizationRequest($params)['resource']
                )
                : null;

            return new JsonResponse(
                $this->oauthService->authorize($user, $params, $allowedCompanyIds),
                Response::HTTP_OK,
                $this->noStoreHeaders()
            );
        } catch (\InvalidArgumentException) {
            return $this->oauthError('invalid_request', Response::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Organizations listed on the consent screen (ui-login#85), already limited
     * to the user's direct links and, on a tenant resource, to the tenant.
     */
    #[Route('/authorize/companies', name: 'users_oauth_consent_companies', methods: ['GET'])]
    public function consentCompanies(Request $request): JsonResponse
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return $this->oauthError('login_required', Response::HTTP_UNAUTHORIZED);
        }

        try {
            $authorization = $this->oauthService->validateAuthorizationRequest($request->query->all());
        } catch (\InvalidArgumentException) {
            // Also covers OAuthAuthorizationRedirectException: this JSON endpoint never redirects.
            return $this->oauthError('invalid_request', Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(
            ['companies' => $this->consentCompanies->listFor($user, $authorization['resource'])],
            Response::HTTP_OK,
            $this->noStoreHeaders()
        );
    }

    #[Route('/token', name: 'users_oauth_token', methods: ['POST'])]
    public function token(Request $request): JsonResponse
    {
        try {
            return new JsonResponse(
                $this->oauthService->exchangeToken($request->getPayload()->all()),
                Response::HTTP_OK,
                $this->noStoreHeaders()
            );
        } catch (OAuthException $exception) {
            $status = $exception->getError() === 'invalid_client'
                ? Response::HTTP_UNAUTHORIZED
                : Response::HTTP_BAD_REQUEST;

            return $this->oauthError($exception->getError(), $status, $exception->getMessage() !== $exception->getError() ? $exception->getMessage() : null);
        } catch (\InvalidArgumentException) {
            return $this->oauthError('invalid_grant', Response::HTTP_BAD_REQUEST);
        } catch (\Throwable) {
            // Storage/cache outage must not look like a dead grant: clients keep the
            // refresh token and retry instead of disconnecting (api-platform-mcp#224).
            return $this->temporarilyUnavailable();
        }
    }

    #[Route('/revoke', name: 'users_oauth_revoke', methods: ['POST'])]
    public function revoke(Request $request): Response
    {
        $params = $request->getPayload()->all();
        $token = is_string($params['token'] ?? null) ? $params['token'] : '';
        $clientId = is_string($params['client_id'] ?? null) ? $params['client_id'] : '';
        $hint = is_string($params['token_type_hint'] ?? null) ? $params['token_type_hint'] : null;
        try {
            $this->oauthService->revokeToken($token, $clientId, $hint);
        } catch (\Throwable) {
            return $this->temporarilyUnavailable();
        }

        return new Response('', Response::HTTP_OK, $this->noStoreHeaders());
    }

    private function temporarilyUnavailable(): JsonResponse
    {
        return new JsonResponse(
            ['error' => 'temporarily_unavailable'],
            Response::HTTP_SERVICE_UNAVAILABLE,
            [...$this->noStoreHeaders(), 'Retry-After' => '5']
        );
    }

    private function oauthError(string $error, int $status, ?string $description = null): JsonResponse
    {
        $body = ['error' => $error];
        if ($description !== null) {
            $body['error_description'] = $description;
        }

        return new JsonResponse($body, $status, $this->noStoreHeaders());
    }

    /** @return array<string, string> */
    private function noStoreHeaders(): array
    {
        return ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'];
    }
}
