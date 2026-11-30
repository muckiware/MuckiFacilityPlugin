<?php declare(strict_types=1);
/**
 * MuckiFacilityPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiFacility
 * @copyright  Copyright (c) 2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiFacilityPlugin\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

final class Migration1795860000 extends MigrationStep
{
    public function getCreationTimestamp(): int { return 1795860000; }
    public function update(Connection $connection): void { $connection->executeStatement($this->sql()); }
    public function updateDestructive(Connection $connection): void {}
    private function sql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS `muwa_backup_run` (
 `id` BINARY(16) NOT NULL,
 `backup_repository_id` BINARY(16) NOT NULL,
 `status` VARCHAR(16) NOT NULL,
 `step` VARCHAR(32) NULL,
 `step_current` INT NULL,
 `step_total` INT NULL,
 `source` VARCHAR(16) NOT NULL,
 `error` VARCHAR(1024) NULL,
 `queued_at` DATETIME(3) NULL,
 `started_at` DATETIME(3) NULL,
 `finished_at` DATETIME(3) NULL,
 `created_at` DATETIME(3) NOT NULL,
 `updated_at` DATETIME(3) NULL,
 PRIMARY KEY (`id`),
 KEY `idx.muwa_backup_run.repository_created` (`backup_repository_id`, `created_at`),
 KEY `idx.muwa_backup_run.status` (`status`),
 CONSTRAINT `fk.muwa_backup_run.repository_id` FOREIGN KEY (`backup_repository_id`)
 REFERENCES `muwa_backup_repository` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL;
    }
}
