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
 * Backup discrepancies: snapshot size of a run (compared with the next one) and the optional thresholds in percent
 * per repository (NULL = global setting).
 */
class Migration1798272000 extends MigrationStep
{
    private const COLUMNS = [
        ['muwa_backup_run', 'snapshot_size', 'BIGINT NULL'],
        ['muwa_backup_repository', 'runtime_discrepancy_threshold', 'INT NULL'],
        ['muwa_backup_repository', 'storage_discrepancy_threshold', 'INT NULL'],
    ];

    public function getCreationTimestamp(): int
    {
        return 1798272000;
    }

    public function update(Connection $connection): void
    {
        foreach (self::COLUMNS as [$table, $column, $type]) {
            if ($this->columnExists($connection, $table, $column)) {
                continue;
            }
            $connection->executeStatement('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $type);
        }
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
