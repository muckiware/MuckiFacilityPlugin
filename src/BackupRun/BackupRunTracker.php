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
use MuckiFacilityPlugin\BackupRun\Exception\BackupAlreadyQueuedException;
use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Core\BackupRunStep;
use MuckiFacilityPlugin\Core\Defaults as PluginDefaults;
use MuckiFacilityPlugin\Entity\DumpReport;
use MuckiFacilityPlugin\Services\Helper;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

/**
 * Persists the lifecycle of a backup run in muwa_backup_run (DBAL, no DAL).
 * Calls from the backup path never throw; queueManual() is the exception (web request).
 */
class BackupRunTracker
{
    public const REQUEUE_DELAY_MS = 30000;
    public const MAX_WAIT_SECONDS = 21600;
    public const KEEP_FINISHED_RUNS = 50;
    public const RUN_LOCK_PREFIX = 'mucki-facility.backup.run.';
    public const ERROR_MAX_LENGTH = 1024;
    public const ERROR_PREVIEW_LENGTH = 300;
    public const WAIT_EXPIRED_ERROR = 'Maximum waiting time exceeded.';
    public const RUN_LOCK_ATTEMPTS = 3;
    public const RUN_LOCK_RETRY_MS = 100;
    public const ABORTED_ERROR = 'Backup process ended unexpectedly.';

    private ?string $activeRunId = null;
    private ?SharedLockInterface $runLock = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
        private readonly Helper $helper
    ) {}

    public function create(string $repositoryId, BackupRunSource $source): ?string
    {
        try {
            return $this->insertAndPrune($repositoryId, $source);
        } catch (\Throwable $e) {
            $this->logFailure('create', $e);
            return null;
        }
    }

    /**
     * @throws BackupAlreadyQueuedException
     * @throws \Throwable database errors
     */
    public function queueManual(string $repositoryId): string
    {
        $this->connection->beginTransaction();
        try {
            $bytes = $this->helper->normalizeUuidToBytes($repositoryId);
            // serialises concurrent queueManual() calls per repository
            $this->connection->fetchOne('SELECT `id` FROM `muwa_backup_repository` WHERE `id` = :id FOR UPDATE', ['id' => $bytes]);
            $active = $this->connection->fetchOne(
                "SELECT `id` FROM `muwa_backup_run` WHERE `backup_repository_id` = :id AND `status` IN ('waiting','running') LIMIT 1",
                ['id' => $bytes]
            );
            if ($active !== false && $active !== null) {
                throw new BackupAlreadyQueuedException();
            }
            $runId = $this->insertAndPrune($repositoryId, BackupRunSource::MANUAL);
            $this->connection->commit();
            return $runId;
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }
    }

    public function start(string $runId): void
    {
        try {
            $lock = $this->lockFactory->createLock(self::RUN_LOCK_PREFIX . $runId, null);
            $this->acquireRunLock($lock, $runId);
            $this->runLock = $lock;
            $this->activeRunId = $runId;
            $this->update($runId, "`status` = 'running', `started_at` = :now, `step` = NULL", [], "AND `status` IN ('waiting','running')");
        } catch (\Throwable $e) {
            $this->logFailure('start', $e);
        }
    }

    /**
     * heal() in another process probes the same lock briefly, so a collision is retried before giving up.
     */
    private function acquireRunLock(SharedLockInterface $lock, string $runId): void
    {
        for ($attempt = 1; $attempt <= self::RUN_LOCK_ATTEMPTS; $attempt++) {
            if ($lock->acquire(false)) {
                return;
            }
            if ($attempt < self::RUN_LOCK_ATTEMPTS) {
                $this->pause(self::RUN_LOCK_RETRY_MS);
            }
        }
        $this->logger->warning(
            'Backup run lock could not be acquired, run ' . $runId . ' proceeds unprotected against self-healing.',
            PluginDefaults::DEFAULT_LOGGER_CONFIG
        );
    }

    protected function pause(int $milliseconds): void
    {
        usleep($milliseconds * 1000);
    }

    public function step(BackupRunStep $step, ?int $current = null, ?int $total = null): void
    {
        if ($this->activeRunId === null) {
            return;
        }
        try {
            $this->update(
                $this->activeRunId,
                '`step` = :step, `step_current` = :current, `step_total` = :total',
                ['step' => $step->value, 'current' => $current, 'total' => $total]
            );
        } catch (\Throwable $e) {
            $this->logFailure('step', $e);
        }
    }

    public function pathProgress(int $current, int $total): void
    {
        if ($this->activeRunId === null) {
            return;
        }
        try {
            $this->update($this->activeRunId, '`step_current` = :current, `step_total` = :total', ['current' => $current, 'total' => $total]);
        } catch (\Throwable $e) {
            $this->logFailure('pathProgress', $e);
        }
    }

    public function markWaitingForLock(string $runId): void
    {
        try {
            $this->update($runId, '`step` = :step', ['step' => BackupRunStep::WAITING_FOR_LOCK->value], "AND `status` = 'waiting'");
        } catch (\Throwable $e) {
            $this->logFailure('markWaitingForLock', $e);
        }
    }

    public function finish(string $runId, BackupRunStatus $status, ?string $error = null, ?DumpReport $dumpReport = null, ?int $snapshotSize = null): void
    {
        // the owning process knows the real result: a false abort by heal() self-corrects here
        $guard = $this->activeRunId === $runId
            ? "AND `status` IN ('waiting','running','aborted')"
            : "AND `status` IN ('waiting','running')";
        try {
            $set = '`status` = :status, `error` = :error, `finished_at` = :now';
            $params = ['status' => $status->value, 'error' => $error === null ? null : mb_substr($error, 0, self::ERROR_MAX_LENGTH)];
            $encoded = $this->encodeReport($dumpReport);
            if ($encoded !== null) {
                $set .= ', `dump_report` = :dumpReport';
                $params['dumpReport'] = $encoded;
            }
            if ($snapshotSize !== null) {
                $set .= ', `snapshot_size` = :snapshotSize';
                $params['snapshotSize'] = $snapshotSize;
            }
            $this->update($runId, $set, $params, $guard);
        } catch (\Throwable $e) {
            $this->logFailure('finish', $e);
        } finally {
            $this->releaseIfActive($runId);
        }
    }

    /**
     * An unencodable report (e.g. invalid UTF-8) is logged and dropped, it must never keep the run from finishing.
     */
    private function encodeReport(?DumpReport $dumpReport): ?string
    {
        if ($dumpReport === null) {
            return null;
        }
        try {
            return json_encode($dumpReport->toArray(), JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->logFailure('finish.dumpReport', $e);

            return null;
        }
    }

    public function findRun(string $runId): ?BackupRunState
    {
        $row = $this->connection->fetchAssociative(
            'SELECT `status`, `error`, `queued_at`, `created_at`, `source` FROM `muwa_backup_run` WHERE `id` = :id',
            ['id' => $this->helper->normalizeUuidToBytes($runId)]
        );
        if (!$row) {
            return null;
        }

        return new BackupRunState(
            BackupRunStatus::from((string) $row['status']),
            $row['error'] === null ? null : (string) $row['error'],
            new \DateTimeImmutable((string) ($row['queued_at'] ?? $row['created_at']), new \DateTimeZone('UTC')),
            BackupRunSource::tryFrom((string) ($row['source'] ?? ''))
        );
    }

    /**
     * Self-healing: running runs whose run lock is free are aborted, long-waiting runs are skipped. Never throws.
     */
    public function heal(): void
    {
        try {
            $this->abortDeadRuns();
        } catch (\Throwable $e) {
            $this->logFailure('heal.abort', $e);
        }
        try {
            $this->skipExpiredWaitingRuns();
        } catch (\Throwable $e) {
            $this->logFailure('heal.expire', $e);
        }
    }

    /**
     * Latest run per repository: the active one, otherwise the most recently created.
     *
     * @return array<string, array{id:string,status:string,step:?string,stepCurrent:?int,stepTotal:?int,queuedAt:?string,startedAt:?string,finishedAt:?string,error:?string}>
     */
    public function statusMap(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT LOWER(HEX(`backup_repository_id`)) AS `repository_id`, LOWER(HEX(`id`)) AS `id`, `status`, `step`,
                    `step_current`, `step_total`, `queued_at`, `started_at`, `finished_at`, `error`
             FROM (
                 SELECT r.*, ROW_NUMBER() OVER (
                     PARTITION BY `backup_repository_id`
                     ORDER BY (`status` IN ('waiting','running')) DESC, `created_at` DESC
                 ) AS `rn`
                 FROM `muwa_backup_run` r
             ) `ranked`
             WHERE `rn` = 1"
        );

        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['repository_id']] = [
                'id' => (string) $row['id'],
                'status' => (string) $row['status'],
                'step' => $row['step'] === null ? null : (string) $row['step'],
                'stepCurrent' => $row['step_current'] === null ? null : (int) $row['step_current'],
                'stepTotal' => $row['step_total'] === null ? null : (int) $row['step_total'],
                'queuedAt' => $this->toIso($row['queued_at']),
                'startedAt' => $this->toIso($row['started_at']),
                'finishedAt' => $this->toIso($row['finished_at']),
                'error' => $row['error'] === null ? null : mb_substr((string) $row['error'], 0, self::ERROR_PREVIEW_LENGTH),
            ];
        }

        return $map;
    }

    private function toIso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.vP');
    }

    private function abortDeadRuns(): void
    {
        $ids = $this->connection->fetchFirstColumn("SELECT LOWER(HEX(`id`)) FROM `muwa_backup_run` WHERE `status` = 'running'");
        foreach ($ids as $id) {
            $runId = (string) $id;
            if ($runId === $this->activeRunId) {
                continue;
            }
            try {
                if (!$this->isRunLockFree($runId)) {
                    continue;
                }
                $this->update(
                    $runId,
                    '`status` = :status, `error` = :error, `finished_at` = :now',
                    ['status' => BackupRunStatus::ABORTED->value, 'error' => self::ABORTED_ERROR],
                    "AND `status` = 'running'"
                );
            } catch (\Throwable $e) {
                $this->logFailure('heal.abortRun', $e);
            }
        }
    }

    private function isRunLockFree(string $runId): bool
    {
        $lock = $this->lockFactory->createLock(self::RUN_LOCK_PREFIX . $runId, null);
        if (!$lock->acquire(false)) {
            return false;
        }
        $lock->release();

        return true;
    }

    private function skipExpiredWaitingRuns(): void
    {
        $limit = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-' . self::MAX_WAIT_SECONDS . ' seconds')->format('Y-m-d H:i:s.v');
        $this->connection->executeStatement(
            "UPDATE `muwa_backup_run` SET `status` = :status, `error` = :error, `finished_at` = :now, `updated_at` = :now
             WHERE `status` = 'waiting' AND COALESCE(`queued_at`, `created_at`) < :limit",
            [
                'status' => BackupRunStatus::SKIPPED->value,
                'error' => self::WAIT_EXPIRED_ERROR,
                'now' => $this->now(),
                'limit' => $limit,
            ]
        );
    }

    private function insertAndPrune(string $repositoryId, BackupRunSource $source): string
    {
        $runId = Uuid::randomHex();
        $repositoryBytes = $this->helper->normalizeUuidToBytes($repositoryId);
        $now = $this->now();
        $this->connection->executeStatement(
            'INSERT INTO `muwa_backup_run` (`id`, `backup_repository_id`, `status`, `step`, `source`, `queued_at`, `created_at`)
             VALUES (:id, :repository, :status, :step, :source, :now, :now)',
            [
                'id' => Uuid::fromHexToBytes($runId),
                'repository' => $repositoryBytes,
                'status' => BackupRunStatus::WAITING->value,
                'step' => BackupRunStep::QUEUED->value,
                'source' => $source->value,
                'now' => $now,
            ]
        );
        try {
            $this->prune($repositoryBytes);
        } catch (\Throwable $e) {
            $this->logFailure('prune', $e);
        }

        return $runId;
    }

    private function prune(string $repositoryBytes): void
    {
        // single statement: keep list and delete cannot race with a run that finishes in between
        $this->connection->executeStatement(
            "DELETE FROM `muwa_backup_run` WHERE `backup_repository_id` = :id AND `status` NOT IN ('waiting','running')
             AND `id` NOT IN (SELECT `id` FROM (
                 SELECT `id` FROM `muwa_backup_run` WHERE `backup_repository_id` = :keepId AND `status` NOT IN ('waiting','running')
                 ORDER BY `created_at` DESC, `id` DESC LIMIT " . (int) self::KEEP_FINISHED_RUNS . '
             ) `keep`)',
            ['id' => $repositoryBytes, 'keepId' => $repositoryBytes]
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private function update(string $runId, string $set, array $params, string $where = ''): void
    {
        $this->connection->executeStatement(
            'UPDATE `muwa_backup_run` SET ' . $set . ', `updated_at` = :now WHERE `id` = :runId ' . $where,
            $params + ['now' => $this->now(), 'runId' => $this->helper->normalizeUuidToBytes($runId)]
        );
    }

    private function releaseIfActive(string $runId): void
    {
        if ($this->activeRunId !== $runId) {
            return;
        }
        try {
            $this->runLock?->release();
        } catch (\Throwable $e) {
            $this->logFailure('release', $e);
        } finally {
            $this->runLock = null;
            $this->activeRunId = null;
        }
    }

    private function logFailure(string $operation, \Throwable $e): void
    {
        $this->logger->error(
            'Backup run tracking failed (' . $operation . '): ' . $e->getMessage(),
            PluginDefaults::DEFAULT_LOGGER_CONFIG
        );
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');
    }
}
