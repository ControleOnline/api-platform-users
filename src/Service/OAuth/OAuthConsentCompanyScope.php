<?php

declare(strict_types=1);

namespace ControleOnline\Service\OAuth;

use ControleOnline\Entity\People;
use ControleOnline\Entity\User;
use ControleOnline\Service\PeopleRoleService;

/**
 * Organizations offered on the MCP OAuth consent screen (ui-login#85).
 *
 * Mirrors api-platform-mcp PeopleRoleCompanyScopeProvider so the screen never
 * offers a company the MCP would refuse anyway:
 * - only companies the user is directly linked to (never the commercial chain);
 * - for a tenant resource (`<issuer>/mcp/<tenant>`) only the tenant company.
 */
class OAuthConsentCompanyScope
{
    public function __construct(
        private readonly PeopleRoleService $peopleRoleService,
    ) {
    }

    /**
     * @return list<array{id: int, name: string, alias: string, document: string}>
     */
    public function listFor(User $user, string $resource): array
    {
        $people = $user->getPeople();
        if (!$people instanceof People) {
            return [];
        }

        $tenantCompanyId = null;
        if (OAuthProtectedResource::isTenantResource($resource)) {
            try {
                $tenantCompanyId = (int) $this->peopleRoleService->getMainCompany()->getId();
            } catch (\Throwable) {
                return [];
            }
            if ($tenantCompanyId < 1) {
                return [];
            }
        }

        $companies = [];
        foreach ($this->peopleRoleService->getAccessibleCompaniesForPeople($people) as $company) {
            if (!$company instanceof People || $company->getId() === null) {
                continue;
            }
            if ($tenantCompanyId !== null && (int) $company->getId() !== $tenantCompanyId) {
                continue;
            }

            $companies[] = [
                'id' => (int) $company->getId(),
                'name' => (string) $company->getName(),
                'alias' => (string) $company->getAlias(),
                'document' => $this->document($company),
            ];
        }

        return $companies;
    }

    /** @return list<int> */
    public function idsFor(User $user, string $resource): array
    {
        return array_map(static fn (array $company): int => $company['id'], $this->listFor($user, $resource));
    }

    /** CNPJ first, then any other document; empty when the company has none. */
    private function document(People $company): string
    {
        try {
            $fallback = '';
            foreach ($company->getDocument() ?? [] as $document) {
                $type = (string) $document->getDocumentType()->getDocumentType();
                if ($type === 'CNPJ') {
                    return $document->getDocument();
                }
                $fallback = $fallback !== '' ? $fallback : $document->getDocument();
            }

            return $fallback;
        } catch (\Throwable) {
            return '';
        }
    }
}
