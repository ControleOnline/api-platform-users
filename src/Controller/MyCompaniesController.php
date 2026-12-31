<?php

declare(strict_types=1);

namespace ControleOnline\Controller;

use ControleOnline\Service\OAuthOperableCompanies;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Companies the caller may operate; the MCP tool list_my_companies (api-community#1144). */
#[IsGranted('ROLE_HUMAN')]
final class MyCompaniesController
{
    public function __construct(private readonly OAuthOperableCompanies $companies)
    {
    }

    #[Route('/my-companies', name: 'users_my_companies', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        return new JsonResponse(
            ['companies' => $this->companies->list($request)],
            headers: ['Cache-Control' => 'private, no-store']
        );
    }
}
