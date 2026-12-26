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
namespace MuckiFacilityPlugin\Schedule;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

use MuckiFacilityPlugin\BackupRun\BackupRunTracker;
use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Entity\BackupRepositorySettings;
use MuckiFacilityPlugin\Schedule\Exception\BackupAlreadyRunningException;
use MuckiFacilityPlugin\Schedule\Exception\BackupRepositoryInactiveException;
use MuckiFacilityPlugin\Services\Backup;
use MuckiFacilityPlugin\Services\AdminNotification;
use MuckiFacilityPlugin\Services\BackupRunLogCollector;
use MuckiFacilityPlugin\Services\Mirror\ErrorSanitizer;

class BackupExecution
{
    public function __construct(
        private readonly Backup $backup,
        private readonly LockFactory $lockFactory,
        private readonly AdminNotification $adminNotification,
        private readonly BackupRunTracker $tracker,
        private readonly ?BackupResultEventDispatcher $resultEvents = null,
        private readonly ?BackupRunLogCollector $runLog = null,
        private readonly ?BackupDiscrepancyEventDispatcher $discrepancyEvents = null
    ) {}

    /**
     * @param bool $createRunIfMissing false for callers that already tried to create a run (no second, orphaned run)
     */
    public function execute(string $repositoryId, ?string $runId = null, bool $createRunIfMissing = true): void
    {
        if ($runId === null && $createRunIfMissing) {
            $runId = $this->tracker->create($repositoryId, BackupRunSource::CLI);
        }

        $lock = $this->acquireGlobalLock($runId);

        try {
            if ($runId !== null) {
                $this->tracker->start($runId);
            }
            $this->executeTracked($repositoryId, $runId);
        } finally {
            $lock->release();
        }
    }

    private function acquireGlobalLock(?string $runId): SharedLockInterface
    {
        try {
            $lock = $this->lockFactory->createLock('mucki-facility.backup', null);
            if (!$lock->acquire(false)) {
                // the run stays waiting, the caller decides whether to requeue
                throw new BackupAlreadyRunningException();
            }

            return $lock;
        } catch (BackupAlreadyRunningException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // a lock store failure must not leave the run waiting (it would block manual starts)
            if ($runId !== null) {
                $this->tracker->finish($runId, BackupRunStatus::FAILED, ErrorSanitizer::sanitize($e));
            }
            throw $e;
        }
    }

    /**
     * Reports an expired wait to the user, never throws.
     */
    public function notifyWaitExpired(string $repositoryId): void
    {
        try {
            try {
                $name = $this->backup->prepareCreateBackup($repositoryId)->getName();
            } catch (\Throwable) {
                $name = $repositoryId;
            }
            $this->notify(
                'error',
                'muwa-backup-repository.notification.backupFailed',
                ['name' => $name, 'error' => BackupRunTracker::WAIT_EXPIRED_ERROR],
                Context::createDefaultContext()
            );
        } catch (\Throwable) {
            // a failing notification must not break the queue handler
        }
    }

    private function executeTracked(string $repositoryId, ?string $runId): void
    {
        $context = Context::createDefaultContext();
        $status = BackupRunStatus::FAILED;
        $error = null;
        $password = null;
        $backupStarted = false;
        $startedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $name = $repositoryId;
        $this->runLog?->start();

        try {
            $settings = $this->backup->prepareCreateBackup($repositoryId);
            $name = $settings->getName();
            $password = $this->passwordOf($settings);
            // every backup path (administration, CLI, schedule) runs through here, an inactive repository never backs up
            if (!$settings->isActive()) {
                throw new BackupRepositoryInactiveException();
            }
            $this->notify(
                'success',
                'muwa-backup-repository.notification.backupStarted',
                ['name' => $settings->getName()],
                $context
            );

            $backupStarted = true;
            $this->runBackup($settings, $context);

            $checkFailure = $this->backup->getCheckFailure();
            if ($checkFailure !== null) {
                $error = $checkFailure;
                $this->notify(
                    'error',
                    'muwa-backup-repository.notification.backupFailed',
                    ['name' => $settings->getName(), 'error' => $checkFailure],
                    $context
                );
                return;
            }

            [$status, $error] = $this->reportDumpOutcome($settings, $context);
        } catch (BackupRepositoryInactiveException $exception) {
            $status = BackupRunStatus::SKIPPED;
            $error = DueScheduleDispatcher::INACTIVE_REPOSITORY_ERROR;
            throw $exception;
        } catch (\Throwable $exception) {
            $status = BackupRunStatus::FAILED;
            $error = ErrorSanitizer::sanitize($exception, ...($password === null ? [] : [$password]));
            throw $exception;
        } finally {
            if ($runId !== null) {
                $this->tracker->finish(
                    $runId,
                    $status,
                    $error,
                    $backupStarted ? $this->backup->getDumpReport() : null,
                    $backupStarted ? $this->backup->getSnapshotBytes() : null
                );
            }
            $this->runLog?->stop();
            $this->reportResult($repositoryId, $name, $status, $runId, $startedAt, $error, $password);
            $this->discrepancyEvents?->dispatch($repositoryId, $name, $status, $runId);
        }
    }

    /**
     * Flow Builder events (result mails) after the run is finished. Never throws.
     */
    private function reportResult(
        string $repositoryId,
        string $name,
        BackupRunStatus $status,
        ?string $runId,
        \DateTimeImmutable $startedAt,
        ?string $error,
        ?string $password
    ): void {
        if ($this->resultEvents === null) {
            return;
        }
        try {
            $summary = $this->buildSummary($status, $error, $password ?? '');
        } catch (\Throwable) {
            $summary = '';
        }
        $this->resultEvents->dispatch($repositoryId, $name, $status, $runId, $startedAt, $error, $summary);
    }

    /**
     * Success: output of `restic check`. Failure/warning: every error logged during the run, else the run error;
     * the run error (cause of the failure or dump warning) is put in front when the log does not contain it.
     */
    private function buildSummary(BackupRunStatus $status, ?string $error, string $password): string
    {
        if ($status === BackupRunStatus::SUCCEEDED) {
            return BackupRunLogCollector::limit($this->backup->getCheckOutput() ?? '', $password);
        }
        if ($status !== BackupRunStatus::FAILED && $status !== BackupRunStatus::WARNING) {
            return '';
        }
        $collected = $this->runLog?->getCollectedErrors($password) ?? '';
        if ($collected === '') {
            return BackupRunLogCollector::limit($error ?? '', $password);
        }
        if ($error !== null && !str_contains($collected, $error)) {
            return BackupRunLogCollector::limit($error . "\n\n" . $collected, $password);
        }

        return $collected;
    }

    /**
     * An incomplete database dump (skipped objects or a continued dump failure) ends the run with `warning`.
     *
     * @return array{0: BackupRunStatus, 1: ?string}
     */
    private function reportDumpOutcome(BackupRepositorySettings $settings, Context $context): array
    {
        $name = $settings->getName();
        $dumpFailure = $this->backup->getDumpFailure();
        if ($dumpFailure !== null) {
            // the backup went on without (complete) database, never report that as plain success
            $this->notify('warning', 'muwa-backup-repository.notification.backupDumpFailed', ['name' => $name, 'error' => $dumpFailure], $context);

            return [BackupRunStatus::WARNING, $dumpFailure];
        }

        $dumpWarning = $this->backup->getDumpWarning();
        if ($dumpWarning !== null) {
            $this->notify('warning', 'muwa-backup-repository.notification.backupDumpIncomplete', ['name' => $name, 'warning' => $dumpWarning], $context);

            return [BackupRunStatus::WARNING, $dumpWarning];
        }

        $this->notify('info', 'muwa-backup-repository.notification.backupSucceeded', ['name' => $name], $context);

        return [BackupRunStatus::SUCCEEDED, null];
    }

    private function runBackup(BackupRepositorySettings $settings, Context $context): void
    {
        try {
            $this->backup->createBackup($settings, false);
        } catch (\Throwable $exception) {
            $this->notify(
                'error',
                'muwa-backup-repository.notification.backupFailed',
                ['name' => $settings->getName(), 'error' => $exception->getMessage()],
                $context
            );
            throw $exception;
        }
    }

    private function passwordOf(BackupRepositorySettings $settings): ?string
    {
        try {
            $password = $settings->getRepositoryPassword();
        } catch (\Throwable) {
            return null;
        }

        return $password === '' ? null : $password;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function notify(string $status, string $snippet, array $parameters, Context $context): void
    {
        $message = json_encode([
            'source' => 'mucki-facility',
            'snippet' => $snippet,
            'parameters' => $parameters,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->adminNotification->createNotification([
            'id' => Uuid::randomHex(),
            'status' => $status,
            'message' => $message,
            'adminOnly' => true,
            'requiredPrivileges' => ['muwa_backup_repository:backup'],
        ], $context);
    }
}
