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
 * Backup run finished with status failed or warning (incomplete database dump). Flow Builder trigger.
 */
class BackupFailedEvent extends AbstractBackupResultEvent
{
    public const EVENT_NAME = 'mucki_facility.backup.failed';

    public function getName(): string
    {
        return self::EVENT_NAME;
    }
}
