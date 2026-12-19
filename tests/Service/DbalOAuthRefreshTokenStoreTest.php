<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\OAuth\DbalOAuthRefreshTokenStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class DbalOAuthRefreshTokenStoreTest extends TestCase
{
    private Connection $connection;
    private DbalOAuthRefreshTokenStore $store;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is required');
        }

        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE oauth_refresh_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            token_hash CHAR(64) NOT NULL UNIQUE,
            family_id CHAR(48) NOT NULL,
            user_id INTEGER NOT NULL,
            tenant VARCHAR(255) NOT NULL,
            client_id_hash CHAR(64) NOT NULL,
            scope VARCHAR(255) NOT NULL,
            created_at INTEGER NOT NULL,
            expires_at INTEGER NOT NULL,
            rotated_at INTEGER DEFAULT NULL,
            replaced_by_hash CHAR(64) DEFAULT NULL,
            revoked_at INTEGER DEFAULT NULL
        )');
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);
        $this->store = new DbalOAuthRefreshTokenStore($entityManager);
    }

    public function testRotationIsSingleUseAndRevocationCoversTheFamily(): void
    {
        $this->store->create($this->record('a', 'fam'));

        self::assertTrue($this->store->rotate(hash('sha256', 'a'), $this->record('b', 'fam'), 2000));
        // The losing concurrent request stores nothing.
        self::assertFalse($this->store->rotate(hash('sha256', 'a'), $this->record('c', 'fam'), 2001));
        self::assertNull($this->store->find(hash('sha256', 'c')));

        $old = $this->store->find(hash('sha256', 'a'));
        self::assertSame(2000, $old['rotated_at']);
        self::assertSame(42, $old['user_id']);
        self::assertNull($this->store->find(hash('sha256', 'b'))['rotated_at']);

        $this->store->revokeFamily('fam', 3000);
        self::assertSame(3000, $this->store->find(hash('sha256', 'b'))['revoked_at']);
        self::assertFalse($this->store->rotate(hash('sha256', 'b'), $this->record('d', 'fam'), 3001));
    }

    /** @return array{token_hash: string, family_id: string, user_id: int, tenant: string, client_id_hash: string, scope: string, created_at: int, expires_at: int} */
    private function record(string $raw, string $family): array
    {
        return [
            'token_hash' => hash('sha256', $raw),
            'family_id' => $family,
            'user_id' => 42,
            'tenant' => 'erp.jaguncos.com.br',
            'client_id_hash' => hash('sha256', 'client'),
            'scope' => 'mcp:read mcp:write',
            'created_at' => 1000,
            'expires_at' => 1000 + 5184000,
        ];
    }
}
