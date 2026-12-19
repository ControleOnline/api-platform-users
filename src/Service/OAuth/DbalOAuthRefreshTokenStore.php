<?php

declare(strict_types=1);

namespace ControleOnline\Service\OAuth;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Refresh token state in the tenant database (table oauth_refresh_tokens).
 *
 * The filesystem cache (cache.app) is wiped on every deploy, so durable
 * refresh state must live in the database. The connection is resolved per
 * call because the multi-tenancy listener switches it per request.
 */
final class DbalOAuthRefreshTokenStore implements OAuthRefreshTokenStoreInterface
{
    private const TABLE = 'oauth_refresh_tokens';
    /** Rows are kept a while after expiry/revocation for reuse detection and audit. */
    private const PURGE_AFTER_SECONDS = 604800;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function create(array $record): void
    {
        $this->connection()->insert(self::TABLE, $this->row($record));
        $this->purgeExpired((int) $record['created_at']);
    }

    public function find(string $tokenHash): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT token_hash, family_id, user_id, tenant, client_id_hash, scope, created_at, expires_at, rotated_at, revoked_at
               FROM ' . self::TABLE . ' WHERE token_hash = ?',
            [$tokenHash]
        );
        if ($row === false) {
            return null;
        }

        return [
            'token_hash' => (string) $row['token_hash'],
            'family_id' => (string) $row['family_id'],
            'user_id' => (int) $row['user_id'],
            'tenant' => (string) $row['tenant'],
            'client_id_hash' => (string) $row['client_id_hash'],
            'scope' => (string) $row['scope'],
            'created_at' => (int) $row['created_at'],
            'expires_at' => (int) $row['expires_at'],
            'rotated_at' => $row['rotated_at'] === null ? null : (int) $row['rotated_at'],
            'revoked_at' => $row['revoked_at'] === null ? null : (int) $row['revoked_at'],
        ];
    }

    public function rotate(string $oldTokenHash, array $newRecord, int $now): bool
    {
        $connection = $this->connection();

        return (bool) $connection->transactional(function (Connection $connection) use ($oldTokenHash, $newRecord, $now): bool {
            // The conditional UPDATE is the race arbiter: only one request can rotate a token.
            $updated = $connection->executeStatement(
                'UPDATE ' . self::TABLE . ' SET rotated_at = ?, replaced_by_hash = ?
                  WHERE token_hash = ? AND rotated_at IS NULL AND revoked_at IS NULL',
                [$now, $newRecord['token_hash'], $oldTokenHash]
            );
            if ($updated !== 1) {
                return false;
            }

            $connection->insert(self::TABLE, $this->row($newRecord));

            return true;
        });
    }

    public function revokeFamily(string $familyId, int $now): void
    {
        $this->connection()->executeStatement(
            'UPDATE ' . self::TABLE . ' SET revoked_at = ? WHERE family_id = ? AND revoked_at IS NULL',
            [$now, $familyId]
        );
    }

    private function purgeExpired(int $now): void
    {
        // Opportunistic cleanup keeps the table small without a cron job.
        if (random_int(1, 50) !== 1) {
            return;
        }

        $this->connection()->executeStatement(
            'DELETE FROM ' . self::TABLE . ' WHERE expires_at < ? LIMIT 500',
            [$now - self::PURGE_AFTER_SECONDS]
        );
    }

    /** @return array<string, int|string> */
    private function row(array $record): array
    {
        return [
            'token_hash' => (string) $record['token_hash'],
            'family_id' => (string) $record['family_id'],
            'user_id' => (int) $record['user_id'],
            'tenant' => (string) $record['tenant'],
            'client_id_hash' => (string) $record['client_id_hash'],
            'scope' => (string) $record['scope'],
            'created_at' => (int) $record['created_at'],
            'expires_at' => (int) $record['expires_at'],
        ];
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
