<?php

namespace ControleOnline\Controller\Oauth\Discord;

use ControleOnline\Controller\Oauth\DefaultClientController;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\UserService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\HttpFoundation\JsonResponse;
use Wohali\OAuth2\Client\Provider\Discord;

class DiscordConnectController extends DefaultClientController
{
    public function __construct(
        protected EntityManagerInterface $manager,
        protected UserService $userService,
        private DomainService $domainService
    ) {
        $this->clientId       = $_ENV['OAUTH_DISCORD_CLIENT_ID'] ?? '';
        $this->clientSecret   = $_ENV['OAUTH_DISCORD_CLIENT_SECRET'] ?? '';

        $this->provider = new Discord([
            'clientId'     => $this->clientId,
            'clientSecret' => $this->clientSecret,
            'redirectUri'  => 'https://' . $this->domainService->getMainDomain() . '/oauth/discord/return',
        ]);
    }

    #[Route('/oauth/discord/connect', name: 'discord_connect', methods: ['GET'])]
    public function connectAction()
    {
        return parent::connectAction();
    }

    #[Route('/oauth/discord/return', name: 'discord_return', methods: ['GET', 'POST'])]
    public function returnAction(Request $request): JsonResponse
    {
        return parent::returnAction($request);
    }

    protected function resolveOwnerIdentity(object $ownerDetails): array
    {
        $data = method_exists($ownerDetails, 'toArray') ? $ownerDetails->toArray() : [];

        $email = method_exists($ownerDetails, 'getEmail') ? $ownerDetails->getEmail() : null;
        if (!$email) {
            // Discord account without email (scope email required): rejected as invalid credentials
            $email = $data['email'] ?? null;
        }

        $username = method_exists($ownerDetails, 'getUsername')
            ? $ownerDetails->getUsername()
            : ($data['username'] ?? 'Discord User');

        return [$email, $username];
    }
}
