<?php

namespace ControleOnline\Controller\Oauth;

use ControleOnline\Service\UserService;
use Doctrine\ORM\EntityManagerInterface;
use League\OAuth2\Client\Token\AccessToken;
use League\OAuth2\Client\Token\AccessTokenInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\Attribute\Required;
use Throwable;

/**
 * Base for the OAuth "connect/return" social login controllers
 * (Google, Facebook, Instagram, Discord, iFood).
 *
 * The return endpoint is public and is regularly probed by scanners, so it
 * must never answer 500 nor echo internal details: malformed input is
 * rejected with a generic 400, provider/token failures with a generic 401
 * and the details only go to the server log (api-platform-users#90).
 */
class DefaultClientController extends AbstractController
{
    /** Upper bound for an authorization code / access token received from the client. */
    public const MAX_CREDENTIAL_LENGTH = 2048;

    /**
     * OAuth codes and bearer tokens only use these characters
     * (RFC 6749 code is VSCHAR, in practice base64/base64url plus "/" for Google).
     */
    private const CREDENTIAL_PATTERN = '#^[A-Za-z0-9\-._~+/=]+$#';

    protected $clientId;
    protected $clientSecret;
    protected $provider;

    protected ?LoggerInterface $logger = null;

    public function __construct(protected EntityManagerInterface $manager, protected UserService $userService) {}

    #[Required]
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    protected function connectAction()
    {
        $authUrl = $this->provider->getAuthorizationUrl();
        header('Location: ' . $authUrl);
        exit;
    }

    protected function returnAction(Request $request): JsonResponse
    {
        try {
            $credentials = $this->extractCredentials($request);
        } catch (Throwable $e) {
            $this->logFailure('invalid_request_payload', $e);
            $credentials = null;
        }

        if ($credentials === null) {
            return $this->errorResponse(400, 'Requisição inválida', 'OAUTH_INVALID_REQUEST');
        }

        try {
            $token = $this->resolveAccessToken($credentials);
            $ownerDetails = $this->provider->getResourceOwner($token);
            [$email, $firstName] = $this->resolveOwnerIdentity($ownerDetails);
        } catch (Throwable $e) {
            $this->logFailure('provider_rejected_credentials', $e);
            return $this->errorResponse(401, 'Credenciais inválidas', 'OAUTH_INVALID_CREDENTIALS');
        }

        if (!is_string($email) || trim($email) === '') {
            $this->logFailure('provider_without_email');
            return $this->errorResponse(401, 'Credenciais inválidas', 'OAUTH_INVALID_CREDENTIALS');
        }

        try {
            $user = $this->userService->discoveryUser(
                $email,
                md5(microtime()),
                is_string($firstName) ? $firstName : '',
                ''
            );

            $people = $user->getPeople();
            if ($people === null || !$people->getEnabled()) {
                return new JsonResponse([
                    'response' => [
                        'data'    => [],
                        'count'   => 0,
                        'error'   => 'Usuário desativado',
                        'code'    => 'USER_DISABLED',
                        'success' => false,
                    ],
                ], 403);
            }

            $data = $this->userService->getUserSession($user);
        } catch (Throwable $e) {
            $this->logFailure('session_failure', $e);
            return $this->errorResponse(500, 'Não foi possível concluir o login', 'OAUTH_LOGIN_FAILED');
        }

        return new JsonResponse([
            'response' => [
                'data'    => $data,
                'count'   => 1,
                'error'   => '',
                'success' => true,
            ],
        ]);
    }

    /**
     * Maps the provider resource owner to [email, first name]. Providers with a
     * different owner shape override this instead of the whole return flow.
     *
     * @return array{0: mixed, 1: mixed}
     */
    protected function resolveOwnerIdentity(object $ownerDetails): array
    {
        return [$ownerDetails->getEmail(), $ownerDetails->getFirstName()];
    }

    /**
     * Reads `code` / `access_token` from query string, form body or JSON body.
     *
     * @return array{type: 'code'|'access_token', value: string}|null null when the input is missing or malformed
     */
    protected function extractCredentials(Request $request): ?array
    {
        $sources = [$request->query->all(), $request->request->all()];

        $content = (string) $request->getContent();
        if ($content !== '' && str_contains((string) $request->headers->get('Content-Type', ''), 'json')) {
            if (strlen($content) > 4 * self::MAX_CREDENTIAL_LENGTH) {
                return null;
            }
            $json = json_decode($content, true, 8);
            if (!is_array($json)) {
                return null;
            }
            $sources[] = $json;
        }

        $found = [];
        foreach (['code', 'access_token'] as $key) {
            foreach ($sources as $source) {
                if (!array_key_exists($key, $source)) {
                    continue;
                }
                $value = $source[$key];
                if (!$this->isValidCredential($value)) {
                    return null;
                }
                if (isset($found[$key]) && $found[$key] !== $value) {
                    return null;
                }
                $found[$key] = $value;
            }
        }

        // Authorization code flow takes precedence (same behaviour as before).
        if (isset($found['code'])) {
            return ['type' => 'code', 'value' => $found['code']];
        }
        if (isset($found['access_token'])) {
            return ['type' => 'access_token', 'value' => $found['access_token']];
        }

        return null;
    }

    protected function isValidCredential(mixed $value): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }
        if (strlen($value) > self::MAX_CREDENTIAL_LENGTH) {
            return false;
        }
        if (preg_match(self::CREDENTIAL_PATTERN, $value) !== 1) {
            // control chars, whitespace, NUL, "\", "%", ":" etc.
            return false;
        }
        if (str_contains($value, '..') || str_starts_with($value, '/') || str_contains($value, '//')) {
            // path traversal / absolute path probes
            return false;
        }

        return true;
    }

    /**
     * @param array{type: 'code'|'access_token', value: string} $credentials
     */
    protected function resolveAccessToken(array $credentials): AccessTokenInterface
    {
        if ($credentials['type'] === 'code') {
            return $this->provider->getAccessToken('authorization_code', [
                'code' => $credentials['value'],
            ]);
        }

        return new AccessToken([
            'access_token' => $credentials['value'],
        ]);
    }

    protected function errorResponse(int $status, string $message, string $code): JsonResponse
    {
        return new JsonResponse([
            'response' => [
                'data'    => [],
                'count'   => 0,
                'error'   => $message,
                'code'    => $code,
                'success' => false,
            ],
        ], $status);
    }

    /**
     * Server-side only. Never logs the received code/token.
     */
    protected function logFailure(string $reason, ?Throwable $e = null): void
    {
        $context = [
            'provider' => is_object($this->provider) ? $this->provider::class : null,
            'reason'   => $reason,
        ];
        if ($e !== null) {
            $context['exception'] = $e::class;
            // Provider/HTTP client messages may embed request URLs (some providers send the
            // token in the query string): strip query strings and anything token-like.
            $detail = preg_replace('#\?\S*#', '?[redacted]', $e->getMessage()) ?? '';
            $detail = preg_replace('#[A-Za-z0-9\-._~+/=]{24,}#', '[redacted]', $detail) ?? '';
            $context['detail'] = mb_substr($detail, 0, 300);
        }

        if ($this->logger !== null) {
            $this->logger->warning('OAuth social login return rejected', $context);
            return;
        }

        error_log('OAuth social login return rejected: ' . json_encode($context));
    }
}
