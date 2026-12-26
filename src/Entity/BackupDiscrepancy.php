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
namespace MuckiFacilityPlugin\Entity;

use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;

/**
 * One value (runtime in milliseconds or snapshot size in bytes) of a backup run that differs from the previous run
 * by more than the threshold. Data of the Flow Builder events BackupRuntimeDiscrepancyEvent / BackupStorageDiscrepancyEvent.
 */
final readonly class BackupDiscrepancy
{
    public function __construct(
        public string $backupRepositoryId,
        public string $backupRepositoryName,
        public BackupRunStatus $status,
        public ?BackupRunSource $source,
        public \DateTimeImmutable $startedAt,
        public \DateTimeImmutable $finishedAt,
        public \DateTimeImmutable $previousStartedAt,
        public int $previousValue,
        public int $currentValue,
        public int $threshold
    ) {}

    /**
     * Change in percent of the previous value, negative = less than before. Null without a previous value.
     */
    public function percent(): ?float
    {
        if ($this->previousValue <= 0) {
            return null;
        }

        return ($this->currentValue - $this->previousValue) / $this->previousValue * 100;
    }

    public function exceedsThreshold(): bool
    {
        $percent = $this->percent();

        return $percent !== null && abs($percent) > $this->threshold;
    }
}
