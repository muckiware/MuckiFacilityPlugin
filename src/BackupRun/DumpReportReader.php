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

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;

class DumpReportReader
{
    public function __construct(protected Connection $connection)
    {
    }

    /**
     * Per active repository (ordered by name): the latest finished backup run that has a dump report (runId, status,
     * finishedAt, report), plus status and finish time of the latest finished run overall (latestStatus,
     * latestFinishedAt), so a later run without report (skipped, failed before the dump) does not hide the last
     * report. Repositories with finished runs but no report at all are listed with the latest run and report null.
     *
     * @return list<array{repositoryId: string, repositoryName: string, runId: string, status: string, finishedAt: ?string, report: ?array<mixed>, latestStatus: string, latestFinishedAt: ?string}>
     */
    public function fetchLatest(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT r.id AS repository_id, r.name AS repository_name,
                    l.id AS latest_run_id, l.status AS latest_status, l.finished_at AS latest_finished_at,
                    p.id AS report_run_id, p.status AS report_status, p.finished_at AS report_finished_at,
                    p.dump_report
             FROM (
                 SELECT id, backup_repository_id, status, finished_at,
                        ROW_NUMBER() OVER (
                            PARTITION BY backup_repository_id ORDER BY finished_at DESC, created_at DESC
                        ) AS rn
                 FROM muwa_backup_run
                 WHERE finished_at IS NOT NULL
             ) l
             INNER JOIN muwa_backup_repository r ON r.id = l.backup_repository_id
             LEFT JOIN (
                 SELECT id, backup_repository_id, status, finished_at, dump_report,
                        ROW_NUMBER() OVER (
                            PARTITION BY backup_repository_id ORDER BY finished_at DESC, created_at DESC
                        ) AS rn
                 FROM muwa_backup_run
                 WHERE finished_at IS NOT NULL AND dump_report IS NOT NULL
             ) p ON p.backup_repository_id = l.backup_repository_id AND p.rn = 1
             WHERE l.rn = 1 AND COALESCE(r.active, 0) = 1
             ORDER BY r.name ASC'
        );

        $result = [];
        foreach ($rows as $row) {
            $hasReportRun = is_string($row['report_run_id'] ?? null) && $row['report_run_id'] !== '';
            $prefix = $hasReportRun ? 'report_' : 'latest_';
            $result[] = [
                'repositoryId' => Uuid::fromBytesToHex($row['repository_id']),
                'repositoryName' => (string)$row['repository_name'],
                'runId' => Uuid::fromBytesToHex($row[$prefix . 'run_id']),
                'status' => (string)$row[$prefix . 'status'],
                'finishedAt' => $this->formatDate($row[$prefix . 'finished_at']),
                'report' => $hasReportRun ? $this->decodeReport($row['dump_report']) : null,
                'latestStatus' => (string)$row['latest_status'],
                'latestFinishedAt' => $this->formatDate($row['latest_finished_at']),
            ];
        }

        return $result;
    }

    private function formatDate(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->format(\DATE_ATOM);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @return array<mixed>|null
     */
    private function decodeReport(mixed $value): ?array
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : null;
    }
}
