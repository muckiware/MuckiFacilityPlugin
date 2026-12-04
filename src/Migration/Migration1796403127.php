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
 * Sets muwa_backup_repository.exclude_patterns = [] where it is NULL: repositories from before
 * Migration1796295148 and repositories written without the field. The administration reads
 * the column as a list.
 */
final class Migration1796403127 extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1796403127;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(
            'UPDATE `muwa_backup_repository` SET `exclude_patterns` = JSON_ARRAY() WHERE `exclude_patterns` IS NULL;'
        );
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
