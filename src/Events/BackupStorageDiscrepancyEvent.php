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
namespace MuckiFacilityPlugin\Events;

/**
 * Snapshot size of a backup differs from the previous backup by more than the threshold. Flow Builder trigger.
 * Values in bytes, formatted like the size in the snapshot list.
 */
class BackupStorageDiscrepancyEvent extends AbstractBackupDiscrepancyEvent
{
    public const EVENT_NAME = 'mucki_facility.backup.storage_discrepancy';

    public function getName(): string
    {
        return self::EVENT_NAME;
    }

    protected function format(int $value): string
    {
        return \ByteUnits\Binary::bytes($value)->asMetric()->format();
    }
}
