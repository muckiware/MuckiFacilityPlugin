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

enum BackupRunStatus: string
{
    case WAITING = 'waiting';
    case RUNNING = 'running';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
    case SKIPPED = 'skipped';
    case ABORTED = 'aborted';
    case WARNING = 'warning';

    public function isActive(): bool
    {
        return $this === self::WAITING || $this === self::RUNNING;
    }
}
