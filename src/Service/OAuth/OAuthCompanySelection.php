<?php

declare(strict_types=1);

namespace ControleOnline\Service\OAuth;

/**
 * Organizations the user ticked on the MCP OAuth consent screen
 * (ui-login#85, item 2 of api-platform-mcp#284).
 *
 * The selection travels as the signed `company_ids` claim of the
 * authorization code, the access token and the refresh token, so a refresh
 * keeps the same selection without any extra storage. A grant without the
 * claim is a legacy grant: the MCP keeps the plain user/tenant scope for it.
 */
final class OAuthCompanySelection
{
    public const CLAIM = 'company_ids';
    private const MAX_COMPANIES = 500;

    /**
     * Selection sent by the consent screen. Returns null when the request does
     * not carry `company_ids` at all (consent screen older than this feature).
     *
     * @param array<string, mixed> $params
     * @param list<int>|null $allowedCompanyIds companies the user may grant for this tenant
     * @return list<int>|null
     *
     * @throws \InvalidArgumentException empty selection, malformed ids or a company outside the allowed list
     */
    public static function fromRequest(array $params, ?array $allowedCompanyIds): ?array
    {
        if (!array_key_exists(self::CLAIM, $params)) {
            return null;
        }

        $selected = self::normalize($params[self::CLAIM]);
        if ($selected === null || $selected === [] || $allowedCompanyIds === null) {
            throw new \InvalidArgumentException('Invalid company selection');
        }

        // Fail closed: one id outside the user's tenant scope rejects the whole consent.
        if (array_diff($selected, $allowedCompanyIds) !== []) {
            throw new \InvalidArgumentException('Company outside the user scope');
        }

        return $selected;
    }

    /**
     * Selection carried by a signed token. Null for legacy tokens.
     *
     * @param array<string, mixed> $claims
     * @return list<int>|null
     *
     * @throws \InvalidArgumentException when the claim exists but is malformed
     */
    public static function fromClaims(array $claims): ?array
    {
        if (!array_key_exists(self::CLAIM, $claims)) {
            return null;
        }

        $selected = self::normalize($claims[self::CLAIM]);
        if ($selected === null || $selected === []) {
            throw new \InvalidArgumentException('Invalid company selection claim');
        }

        return $selected;
    }

    /**
     * Adds the claim to a token payload when there is a selection.
     *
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

    /** @return list<int>|null null when the value is not a list of positive integer ids */
    private static function normalize(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_COMPANIES) {
            return null;
        }

        $ids = [];
        foreach ($value as $id) {
            if (is_string($id) && preg_match('/^[1-9][0-9]{0,18}$/', $id) === 1) {
                $id = (int) $id;
            }
            if (!is_int($id) || $id < 1) {
                return null;
            }
            $ids[$id] = $id;
        }
        sort($ids);

        return array_values($ids);
    }
}
