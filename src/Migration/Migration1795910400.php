<?php declare(strict_types=1);
/**
 * Adds muwa_backup_run.dump_report (structured database dump report as JSON, NULL when no inspecting dump ran).
 */
namespace MuckiFacilityPlugin\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Adds muwa_backup_run.dump_report (structured database dump report as JSON, NULL when no inspecting dump ran).
 */
final class Migration1795910400 extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1795910400;
    }

    public function update(Connection $connection): void
    {
        if ($this->columnExists($connection, 'muwa_backup_run', 'dump_report')) {
            return;
        }

        $connection->executeStatement(
            'ALTER TABLE `muwa_backup_run` ADD COLUMN `dump_report` JSON NULL AFTER `error`;'
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
