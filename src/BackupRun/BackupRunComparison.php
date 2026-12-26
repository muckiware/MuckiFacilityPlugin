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
namespace MuckiFacilityPlugin\BackupRun;

use MuckiFacilityPlugin\Core\BackupRunSource;

/**
 * Measured values of a finished backup run and the finished run before it. Sizes are null when restic did not
 * report them. The thresholds are the settings of the repository, null = use the global setting.
 */
final readonly class BackupRunComparison
{
    public function __construct(
        public int $previousDurationMs,
        public int $currentDurationMs,
        public ?int $previousSnapshotBytes,
        public ?int $currentSnapshotBytes,
        public \DateTimeImmutable $previousStartedAt,
        public \DateTimeImmutable $startedAt,
        public \DateTimeImmutable $finishedAt,
        public ?BackupRunSource $source,
        public ?int $runtimeThreshold,
        public ?int $storageThreshold
    ) {}
}
