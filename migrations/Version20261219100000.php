<?php

declare(strict_types=1);

namespace DoctrineMigrations\Users;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Additive: new table only. Rollback (down) drops it; the only effect of a
 * rollback is that MCP clients must log in again (api-platform-mcp#230).
 */
final class Version20261219100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create oauth_refresh_tokens (hashed MCP OAuth refresh tokens with rotation/reuse detection)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS `oauth_refresh_tokens` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `token_hash` char(64) NOT NULL,
  `family_id` char(48) NOT NULL,
  `user_id` int(11) NOT NULL,
  `tenant` varchar(255) NOT NULL,
  `client_id_hash` char(64) NOT NULL,
  `scope` varchar(255) NOT NULL,
  `created_at` int unsigned NOT NULL,
  `expires_at` int unsigned NOT NULL,
  `rotated_at` int unsigned DEFAULT NULL,
  `replaced_by_hash` char(64) DEFAULT NULL,
  `revoked_at` int unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_oauth_refresh_token_hash` (`token_hash`),
  KEY `idx_oauth_refresh_family` (`family_id`),
  KEY `idx_oauth_refresh_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS `oauth_refresh_tokens`');
    }
}
