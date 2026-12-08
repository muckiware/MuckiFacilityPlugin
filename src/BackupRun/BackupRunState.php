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
namespace MuckiFacilityPlugin\BackupRun;

use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;

final readonly class BackupRunState
{
    public function __construct(
        public BackupRunStatus $status,
        public ?string $error,
        public \DateTimeImmutable $queuedAt,
        public ?BackupRunSource $source = null
    ) {}
}
