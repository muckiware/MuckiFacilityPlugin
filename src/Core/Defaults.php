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
namespace MuckiFacilityPlugin\Core;

class Defaults
{
    const DATABASE_BACKUP_PATH = '/var/db/backup';
    const BACKUP_FOLDER_PERMISSION = 0770;
    const DB_DUMP_TIMEOUT_MINUTES = 240;
    const RESTIC_TIMEOUT_MINUTES = 240;
    const DISCREPANCY_THRESHOLD_PERCENT = 75;
    const CURRENT_DATETIME_STR_FORMAT = 'Y-m-d_H-i-s';
    const CURRENT_DATE_STR_FORMAT = 'Y-m-d';
    const DEFAULT_LOGGER_CONFIG = array('muwa', 'facility');
    const DEFAULT_REPOSITORY_HOST_NAME = 'muwa-facility-client';
    const DEFAULT_REPOSITORY_TAG = 'muwa-facility-Repository';
}