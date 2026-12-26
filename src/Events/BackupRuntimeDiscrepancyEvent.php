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
 * Runtime of a backup differs from the previous backup by more than the threshold. Flow Builder trigger.
 * Values in milliseconds, formatted as hh:mm:ss.
 */
class BackupRuntimeDiscrepancyEvent extends AbstractBackupDiscrepancyEvent
{
    public const EVENT_NAME = 'mucki_facility.backup.runtime_discrepancy';

    public function getName(): string
    {
        return self::EVENT_NAME;
    }

    protected function format(int $value): string
    {
        $seconds = intdiv($value, 1000);

        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60);
    }
}
