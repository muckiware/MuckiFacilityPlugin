<?php declare(strict_types=1);
/**
 * MuckiFacilityPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiFacility
 * @copyright  Copyright (c) 2024-2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiFacilityPlugin\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Remote repository targets: creates muwa_ssh_connection (SSH/SFTP target of a repository). Idempotent.
 */
final class Migration1798300000 extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798300000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `muwa_ssh_connection` (
                `id` BINARY(16) NOT NULL,
                `name` VARCHAR(255) NOT NULL,
                `host` VARCHAR(255) NOT NULL,
                `port` INT NOT NULL DEFAULT 22,
                `username` VARCHAR(64) NOT NULL,
                `private_key` LONGTEXT NULL,
                `private_key_source` VARCHAR(16) NOT NULL,
                `host_key` LONGTEXT NULL,
                `host_key_fingerprint` VARCHAR(255) NULL,
                `custom_fields` JSON NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ');
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
