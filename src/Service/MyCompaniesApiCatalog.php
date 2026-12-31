<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Service\ApiCatalog\ApiCatalogContributorInterface;

final class MyCompaniesApiCatalog implements ApiCatalogContributorInterface
{
    public function endpoints(): array
    {
        return ['GET /my-companies' => [
            'area' => 'people',
            'resource' => 'MyCompanies',
            'description' => 'Companies the user can operate, with id, name and alias. Start here when another operation needs a company_id or provider_id.',
        ]];
    }
}
