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

use MuckiFacilityPlugin\Entity\DumpReport;

/**
 * Database dump runners expose which invalid objects the last dump left out.
 */
interface DumpWarningAwareInterface
{
    /**
     * Report of the last createBackupData() run. Null if the dumper cannot inspect the database or the
     * inspection failed, an empty report if nothing had to be skipped.
     */
    public function getDumpReport(): ?DumpReport;
}
