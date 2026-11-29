<?php declare(strict_types=1);
/**
 * MuckiFacilityPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiFacility
 * @copyright  Copyright (c) 2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiFacilityPlugin\Core;

enum BackupRunStep: string
{
    case QUEUED = 'queued';
    case WAITING_FOR_LOCK = 'waiting_for_lock';
    case PRE_COMMAND = 'pre_command';
    case DB_DUMP = 'db_dump';
    case DB_UPLOAD = 'db_upload';
    case FILES = 'files';
    case CHECK = 'check';
    case SNAPSHOTS = 'snapshots';
    case POST_COMMAND = 'post_command';
}
