<?php

declare(strict_types=1);

namespace ControleOnline\Service\OAuth;

use ControleOnline\Entity\People;
use ControleOnline\Service\PeopleRoleService;

/**
 * Organizations offered on the MCP consent screen (ui-login#85).
 *
 * Mirrors the operable scope of api-platform-mcp PeopleRoleCompanyScopeProvider
 * (api-platform-mcp#285): only the companies the user is directly linked to,
 * and for a tenant resource (`/mcp/{tenant.domain}`) only the tenant company.
 * The consent can therefore only narrow what the MCP endpoint would allow.
 */
class OAuthConsentCompanies
{
    public function __construct(
        private readonly PeopleRoleService $peopleRoleService,
    ) {
    }

    /**
     * @return list<array{id: int, name: string, alias: string, document: string}>
     */
    public function listForCurrentUser(?string $resource): array
    {
        $tenantCompanyId = null;
        if (self::isTenantResource($resource)) {
            try {
                $tenantCompanyId = (int) $this->peopleRoleService->getMainCompany()->getId();
            } catch (\Throwable) {
                return [];
            }
            if ($tenantCompanyId <= 0) {
                return [];
            }
        }

        $companies = [];
        foreach ($this->peopleRoleService->getAccessibleCompaniesForPeople() as $company) {
            if (!$company instanceof People || $company->getId() === null) {
                continue;
            }
            $id = (int) $company->getId();
            if ($tenantCompanyId !== null && $id !== $tenantCompanyId) {
                continue;
            }

            $companies[$id] = [
                'id' => $id,
                'name' => (string) $company->getName(),
                'alias' => (string) $company->getAlias(),
                'document' => self::document($company),
            ];
        }

        return array_values($companies);
    }

    /** @return list<int> */
    public function allowedIdsForCurrentUser(?string $resource): array
    {
        return array_column($this->listForCurrentUser($resource), 'id');
    }

    private static function isTenantResource(?string $resource): bool
    {
        $path = is_string($resource) ? (string) parse_url(trim($resource), PHP_URL_PATH) : '';

        return preg_match('#^/mcp/[^/]+$#', $path) === 1;
    }

    private static function document(People $company): string
    {
        try {
            $document = $company->getOneDocument();

            return $document === null ? '' : $document->getDocument();
        } catch (\Throwable) {
            // A broken document row must not hide the organization from the consent list.
            return '';
        }
    }
}
