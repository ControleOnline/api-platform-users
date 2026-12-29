<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\User;

/**
 * Reports a user just created in this tenant to the central login (auth.controleonline.com, api-auth#5):
 * the auth creates the identity or, when the e-mail already exists there, only LINKS it to this tenant and to
 * the natural person of this tenant. A user is always a natural person; the company is optional.
 *
 * OFF unless SSO_CENTRAL_ENABLED=1 (same flag as CentralTokenAuthenticator): with it off nothing changes.
 * Sends the SSO_SERVICE_KEY as Bearer; never logs credentials, e-mails or passwords.
 */
class CentralUserRegistrar
{
    /** @var callable(string,string,array):array{0:int,1:string} */
    private $transport;

    public function __construct(
        private readonly DomainService $domainService,
        private readonly bool $enabled,
        private readonly string $authUrl,
        private readonly string $serviceKey,
        ?callable $transport = null,
    ) {
        $this->transport = $transport ?? [$this, 'post'];
    }

    public function isEnabled(): bool
    {
        return $this->enabled && $this->serviceKey !== '' && $this->authUrl !== '';
    }

    /**
     * @throws \RuntimeException when the auth did not accept the registration (the caller rolls the creation back)
     * @return array<string,mixed> the auth answer: status created|linked|exists
     */
    public function register(User $user, ?string $plainPassword = null): array
    {
        if (!$this->isEnabled()) {
            return ['status' => 'disabled'];
        }
        $people = $user->getPeople();
        $roles = [];
        foreach ($people->getLink() as $link) {
            if ($link->getEnabled() !== false && $link->getLinkType() !== null) {
                $roles[] = (string) $link->getLinkType();
            }
        }
        $email = '';
        if ($people->getEmail()->count() > 0) {
            $email = (string) $people->getEmail()->first()->getEmail();
        }
        $payload = [
            'tenant_host' => (string) $this->domainService->getDomain(),
            'login' => (string) $user->getUsername(),
            'email' => $email,
            'legacy_user_id' => (int) $user->getId(),
            'people_id' => (int) $people->getId(),
            'roles' => $roles,
        ];
        if ($plainPassword !== null && $plainPassword !== '') {
            $payload['password'] = $plainPassword;
        }
        [$status, $body] = ($this->transport)(rtrim($this->authUrl, '/') . '/sso/register', $this->serviceKey, $payload);
        $data = json_decode($body, true);
        if ($status !== 200 || !is_array($data) || !in_array($data['status'] ?? '', ['created', 'linked', 'exists'], true)) {
            throw new \RuntimeException(sprintf('Central login did not accept the user registration (HTTP %d).', $status));
        }

        return $data;
    }

    /** @return array{0:int,1:string} */
    private function post(string $url, string $key, array $payload): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [$status, $body];
    }
}
