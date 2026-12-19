<?php

declare(strict_types=1);

namespace ControleOnline\Service\OAuth;

/**
 * Server-side state for MCP OAuth refresh tokens.
 *
 * Only the SHA-256 hash of a refresh token is ever stored; the raw token is
 * returned to the client once and never persisted.
 *
 * Record shape:
 *   token_hash, family_id, user_id, tenant, client_id_hash, scope,
 *   created_at, expires_at, rotated_at (?int), revoked_at (?int)
 */
interface OAuthRefreshTokenStoreInterface
{
    /** @param array{token_hash: string, family_id: string, user_id: int, tenant: string, client_id_hash: string, scope: string, created_at: int, expires_at: int} $record */
    public function create(array $record): void;

    /** @return array{token_hash: string, family_id: string, user_id: int, tenant: string, client_id_hash: string, scope: string, created_at: int, expires_at: int, rotated_at: ?int, revoked_at: ?int}|null */
    public function find(string $tokenHash): ?array;

    /**
     * Atomically marks $oldTokenHash as rotated and stores $newRecord.
     * Returns false (and stores nothing) when the old token was already
     * rotated or revoked by a concurrent request.
     *
     * @param array{token_hash: string, family_id: string, user_id: int, tenant: string, client_id_hash: string, scope: string, created_at: int, expires_at: int} $newRecord
     */
    public function rotate(string $oldTokenHash, array $newRecord, int $now): bool;

    public function revokeFamily(string $familyId, int $now): void;
}
