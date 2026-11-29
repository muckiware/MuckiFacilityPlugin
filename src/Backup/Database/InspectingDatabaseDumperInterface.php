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
namespace MuckiFacilityPlugin\Backup\Database;

use MuckiFacilityPlugin\Entity\DatabaseInspection;
use MuckiFacilityPlugin\Entity\ResolvedDatabaseConnection;
use MuckiFacilityPlugin\Exception\DatabaseBackupFailedException;

/**
 * Dumper that can inspect the database first and leave invalid objects out of the dump.
 *
 * Every error is thrown as DatabaseBackupFailedException with a message that never contains the password.
 */
interface InspectingDatabaseDumperInterface extends DatabaseDumperInterface
{
    /**
     * Read-only preflight: which tables can be dumped and which invalid objects have to be skipped.
     *
     * @throws DatabaseBackupFailedException
     */
    public function inspect(ResolvedDatabaseConnection $connection): DatabaseInspection;

    /**
     * Like dump(), but excludes the skipped objects of the inspection. An empty inspection gives
     * exactly the dump() result.
     *
     * @param array<int, string> $tables
     * @throws DatabaseBackupFailedException
     */
    public function dumpInspected(
        ResolvedDatabaseConnection $connection,
        string $dumpFile,
        DatabaseInspection $inspection,
        array $tables = []
    ): void;
}
