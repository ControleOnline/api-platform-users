<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use ControleOnline\Security\OAuthAccessTokenAuthenticator;
use Symfony\Component\HttpFoundation\Request;

/**
 * Companies an API client may operate for the current user: those the user is directly linked to, never the
 * commercial chain (api-platform-mcp#284), reduced to the ones ticked on consent when there was a selection.
 */
class OAuthOperableCompanies
{
    public function __construct(private readonly PeopleRoleService $peopleRoleService)
    {
    }

    /** @return list<array{id: int, name: string, alias: string}> */
    public function list(Request $request): array
    {
        $consented = $request->attributes->get(OAuthAccessTokenAuthenticator::COMPANY_IDS_ATTRIBUTE);
        $companies = [];
        foreach ($this->peopleRoleService->getAccessibleCompaniesForPeople() as $company) {
            if ($company instanceof People && $company->getId() !== null
                && (!is_array($consented) || in_array((int) $company->getId(), $consented, true))) {
                $companies[] = [
                    'id' => (int) $company->getId(),
                    'name' => (string) $company->getName(),
                    'alias' => (string) $company->getAlias(),
                ];
            }
        }

        return $companies;
    }
}
