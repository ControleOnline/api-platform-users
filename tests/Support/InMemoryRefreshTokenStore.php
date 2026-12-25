<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\OAuth\OAuthRefreshTokenStoreInterface;

/**
 * In-memory refresh token store shared by the OAuth refresh and connect interop tests.
 * Mirrors the atomic rotate() contract of DbalOAuthRefreshTokenStore.
 */
final class InMemoryRefreshTokenStore implements OAuthRefreshTokenStoreInterface
{
    /** @var array<string, array<string, mixed>> */
    public array $records = [];
    public ?\Throwable $failWith = null;
    /** Runs at the start of rotate() to simulate a concurrent request winning the race. */
    public ?\Closure $beforeRotate = null;

    public function create(array $record): void
    {
        $this->guard();
        $this->records[$record['token_hash']] = [...$record, 'rotated_at' => null, 'revoked_at' => null];
    }

    public function find(string $tokenHash): ?array
    {
        $this->guard();

        return $this->records[$tokenHash] ?? null;
    }

    public function rotate(string $oldTokenHash, array $newRecord, int $now): bool
    {
        $this->guard();
        if ($this->beforeRotate !== null) {
            ($this->beforeRotate)();
        }
        $old = $this->records[$oldTokenHash] ?? null;
        if ($old === null || $old['rotated_at'] !== null || $old['revoked_at'] !== null) {
            return false;
        }
        $this->records[$oldTokenHash]['rotated_at'] = $now;
        $this->records[$newRecord['token_hash']] = [...$newRecord, 'rotated_at' => null, 'revoked_at' => null];

        return true;
    }

    public function revokeFamily(string $familyId, int $now): void
    {
        $this->guard();
        foreach ($this->records as $hash => $record) {
            if ($record['family_id'] === $familyId && $record['revoked_at'] === null) {
                $this->records[$hash]['revoked_at'] = $now;
            }
        }
    }

    private function guard(): void
    {
        if ($this->failWith !== null) {
            throw $this->failWith;
        }
    }
}
