<?php

declare(strict_types=1);

namespace ControleOnline\Service\OAuth;

/**
 * Organizations the user ticked on the MCP consent screen (ui-login#85, item 2
 * of api-platform-mcp#284).
 *
 * The selection travels as the signed `companies` claim: authorization code,
 * access token and refresh token. A token without the claim is a legacy grant
 * and keeps the tenant-locked scope of api-platform-mcp#285.
 */
final class OAuthCompanySelection
{
    public const CLAIM = 'companies';

    /** Request attribute read by api-platform-mcp (PeopleRoleCompanyScopeProvider). */
    public const REQUEST_ATTRIBUTE = 'oauth_company_ids';

    /** Upper bound so a forged body cannot grow the signed tokens without limit. */
    private const MAX_COMPANIES = 500;

    /**
     * Validates the `company_ids` posted by the consent screen against the
     * companies the user may grant. Anything outside $allowedCompanyIds, an
     * empty list or a malformed id rejects the whole decision: the server never
     * silently drops or widens a selection.
     *
     * @param list<int> $allowedCompanyIds
     * @return list<int> sorted, unique ids
     *
     * @throws \InvalidArgumentException
     */
    public static function fromConsent(mixed $companyIds, array $allowedCompanyIds): array
    {
        if (!is_array($companyIds) || $companyIds === [] || count($companyIds) > self::MAX_COMPANIES) {
            throw new \InvalidArgumentException('Select at least one organization');
        }

        $selected = [];
        foreach ($companyIds as $companyId) {
            $id = self::toId($companyId);
            if ($id === null || !in_array($id, $allowedCompanyIds, true)) {
                throw new \InvalidArgumentException('Organization outside the user scope');
            }
            $selected[$id] = $id;
        }

        ksort($selected);

        return array_values($selected);
    }

    /**
     * Reads the claim from decoded, signature-checked token claims.
     *
     * @param array<string, mixed> $claims
     * @return list<int>|null null for a legacy token without the claim
     *
     * @throws \InvalidArgumentException when the claim is present but malformed
     */
    public static function fromClaims(array $claims): ?array
    {
        if (!array_key_exists(self::CLAIM, $claims)) {
            return null;
        }

        $value = $claims[self::CLAIM];
        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            throw new \InvalidArgumentException('Invalid organization claim');
        }
        foreach ($value as $id) {
            if (!is_int($id) || $id < 1) {
                throw new \InvalidArgumentException('Invalid organization claim');
            }
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $claims
     * @param list<int>|null $companyIds
     * @return array<string, mixed>
     */
    public static function withClaim(array $claims, ?array $companyIds): array
    {
        if ($companyIds !== null) {
            $claims[self::CLAIM] = $companyIds;
        }

        return $claims;
    }

    private static function toId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,18}$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }
}
