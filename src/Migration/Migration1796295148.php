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
 * Adds muwa_backup_repository.exclude_patterns: JSON list of restic --exclude patterns for the
 * file paths of the repository. NULL or [] = nothing excluded.
 */
final class Migration1796295148 extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1796295148;
    }

    public function update(Connection $connection): void
    {
        if ($this->columnExists($connection, 'muwa_backup_repository', 'exclude_patterns')) {
            return;
        }

        $connection->executeStatement(
            'ALTER TABLE `muwa_backup_repository` ADD COLUMN `exclude_patterns` JSON NULL AFTER `backup_paths`;'
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
