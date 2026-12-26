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

use Doctrine\DBAL\Connection;

use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Services\Helper;

/**
 * Reads a backup run together with the one before it. Only runs that stored a backup (`succeeded`, `warning`)
 * count: a run aborted after two seconds must not become the baseline of the next one.
 */
class BackupRunComparisonReader
{
    public function __construct(
        private readonly Connection $connection,
        private readonly Helper $helper
    ) {}

    public function read(string $repositoryId, string $runId): ?BackupRunComparison
    {
        $repositoryBytes = $this->helper->normalizeUuidToBytes($repositoryId);
        $rows = $this->connection->fetchAllAssociative(
            "SELECT LOWER(HEX(`id`)) AS `id`, `source`, `started_at`, `finished_at`, `snapshot_size`
             FROM `muwa_backup_run`
             WHERE `backup_repository_id` = :repositoryId AND `status` IN ('succeeded','warning')
               AND `started_at` IS NOT NULL AND `finished_at` IS NOT NULL
             ORDER BY (`id` = :runId) DESC, `started_at` DESC
             LIMIT 2",
            ['repositoryId' => $repositoryBytes, 'runId' => $this->helper->normalizeUuidToBytes($runId)]
        );
        if (count($rows) < 2 || $rows[0]['id'] !== strtolower($runId)) {
            return null;
        }
        [$current, $previous] = $rows;
        $thresholds = $this->connection->fetchAssociative(
            'SELECT `runtime_discrepancy_threshold`, `storage_discrepancy_threshold`
             FROM `muwa_backup_repository` WHERE `id` = :repositoryId',
            ['repositoryId' => $repositoryBytes]
        ) ?: [];

        return new BackupRunComparison(
            $this->durationMs($previous),
            $this->durationMs($current),
            $this->toInt($previous['snapshot_size']),
            $this->toInt($current['snapshot_size']),
            $this->toDate($previous['started_at']),
            $this->toDate($current['started_at']),
            $this->toDate($current['finished_at']),
            BackupRunSource::tryFrom((string) $current['source']),
            $this->toInt($thresholds['runtime_discrepancy_threshold'] ?? null),
            $this->toInt($thresholds['storage_discrepancy_threshold'] ?? null)
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function durationMs(array $row): int
    {
        return $this->timestampMs($row['finished_at']) - $this->timestampMs($row['started_at']);
    }

    private function timestampMs(mixed $value): int
    {
        return (int) $this->toDate($value)->format('Uv');
    }

    private function toDate(mixed $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC'));
    }

    private function toInt(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
