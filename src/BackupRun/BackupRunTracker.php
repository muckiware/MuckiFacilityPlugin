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

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use MuckiFacilityPlugin\BackupRun\Exception\BackupAlreadyQueuedException;
use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Core\BackupRunStep;
use MuckiFacilityPlugin\Core\Defaults as PluginDefaults;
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
            $lock->acquire(false);
            $this->runLock = $lock;
            $this->activeRunId = $runId;
            $this->update($runId, "`status` = 'running', `started_at` = :now, `step` = NULL", [], "AND `status` IN ('waiting','running')");
        } catch (\Throwable $e) {
            $this->logFailure('start', $e);
        }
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

    public function finish(string $runId, BackupRunStatus $status, ?string $error = null): void
    {
        try {
            $this->update(
                $runId,
                '`status` = :status, `error` = :error, `finished_at` = :now',
                ['status' => $status->value, 'error' => $error === null ? null : mb_substr($error, 0, self::ERROR_MAX_LENGTH)],
                "AND `status` IN ('waiting','running')"
            );
        } catch (\Throwable $e) {
            $this->logFailure('finish', $e);
        } finally {
            $this->releaseIfActive($runId);
        }
    }

    public function findRun(string $runId): ?BackupRunState
    {
        $row = $this->connection->fetchAssociative(
            'SELECT `status`, `error`, `queued_at`, `created_at` FROM `muwa_backup_run` WHERE `id` = :id',
            ['id' => $this->helper->normalizeUuidToBytes($runId)]
        );
        if (!$row) {
            return null;
        }

        return new BackupRunState(
            BackupRunStatus::from((string) $row['status']),
            $row['error'] === null ? null : (string) $row['error'],
            new \DateTimeImmutable((string) ($row['queued_at'] ?? $row['created_at']), new \DateTimeZone('UTC'))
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
        $keep = $this->connection->fetchFirstColumn(
            "SELECT `id` FROM `muwa_backup_run` WHERE `backup_repository_id` = :id AND `status` NOT IN ('waiting','running')
             ORDER BY `created_at` DESC, `id` DESC LIMIT " . self::KEEP_FINISHED_RUNS,
            ['id' => $repositoryBytes]
        );
        if (\count($keep) < self::KEEP_FINISHED_RUNS) {
            return;
        }
        $this->connection->executeStatement(
            "DELETE FROM `muwa_backup_run` WHERE `backup_repository_id` = :id AND `status` NOT IN ('waiting','running') AND `id` NOT IN (:keep)",
            ['id' => $repositoryBytes, 'keep' => $keep],
            ['keep' => ArrayParameterType::BINARY]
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
