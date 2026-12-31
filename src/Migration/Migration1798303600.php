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
 * Remote repository targets: location columns on muwa_backup_repository. Existing repositories
 * stay local (location_type DEFAULT 'local'). Needs muwa_ssh_connection (Migration1798300000). Idempotent.
 */
final class Migration1798303600 extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798303600;
    }

    public function update(Connection $connection): void
    {
        if (!$this->columnExists($connection, 'muwa_backup_repository', 'location_type')) {
            $connection->executeStatement(
                "ALTER TABLE `muwa_backup_repository` ADD COLUMN `location_type` VARCHAR(16) NOT NULL DEFAULT 'local'"
            );
        }

        if (!$this->columnExists($connection, 'muwa_backup_repository', 'ssh_connection_id')) {
            $connection->executeStatement('
                ALTER TABLE `muwa_backup_repository`
                    ADD COLUMN `ssh_connection_id` BINARY(16) NULL DEFAULT NULL,
                    ADD CONSTRAINT `fk.muwa_backup_repository.ssh_connection_id`
                        FOREIGN KEY (`ssh_connection_id`)
                        REFERENCES `muwa_ssh_connection` (`id`)
                        ON DELETE RESTRICT ON UPDATE CASCADE;
            ');
        }

        if (!$this->columnExists($connection, 'muwa_backup_repository', 's3_connection_id')) {
            $connection->executeStatement('
                ALTER TABLE `muwa_backup_repository`
                    ADD COLUMN `s3_connection_id` BINARY(16) NULL DEFAULT NULL,
                    ADD CONSTRAINT `fk.muwa_backup_repository.s3_connection_id`
                        FOREIGN KEY (`s3_connection_id`)
                        REFERENCES `muwa_s3_connection` (`id`)
                        ON DELETE RESTRICT ON UPDATE CASCADE;
            ');
        }

        if (!$this->columnExists($connection, 'muwa_backup_repository', 's3_bucket')) {
            $connection->executeStatement(
                'ALTER TABLE `muwa_backup_repository` ADD COLUMN `s3_bucket` VARCHAR(255) NULL DEFAULT NULL'
            );
        }
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
