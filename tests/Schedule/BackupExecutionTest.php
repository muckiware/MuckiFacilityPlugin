<?php declare(strict_types=1);
namespace MuckiFacilityPlugin\tests\Schedule;

use MuckiFacilityPlugin\BackupRun\BackupRunTracker;
use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Entity\DumpReport;
use MuckiFacilityPlugin\Schedule\BackupExecution;
use MuckiFacilityPlugin\Schedule\DueScheduleDispatcher;
use MuckiFacilityPlugin\Schedule\Exception\BackupAlreadyRunningException;
use MuckiFacilityPlugin\Schedule\Exception\BackupRepositoryInactiveException;
use MuckiFacilityPlugin\Services\AdminNotification;
use MuckiFacilityPlugin\Services\Backup;
use MuckiFacilityPlugin\Services\BackupRunLogCollector;
use MuckiFacilityPlugin\Schedule\BackupResultEventDispatcher;
use Psr\Log\NullLogger;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

final class BackupExecutionTest extends TestCase
{
    public function testLoadsCurrentConfigurationAndExecutesBackupUnderGlobalLock(): void
    {
        $settings = new \MuckiFacilityPlugin\Entity\BackupRepositorySettings();
        $settings->setName('Daily backup');
        $settings->setActive(true);
        $backup = $this->createMock(Backup::class);
        $backup->expects(self::once())->method('prepareCreateBackup')->with('repository-id')->willReturn($settings);
        $backup->expects(self::once())->method('createBackup')->with($settings, false);

        $lock = $this->createMock(SharedLockInterface::class);
        $lock->expects(self::once())->method('acquire')->with(false)->willReturn(true);
        $lock->expects(self::once())->method('release');
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->expects(self::once())->method('createLock')->with('mucki-facility.backup', null)->willReturn($lock);

        $notifications = [];
        $notificationService = $this->createMock(AdminNotification::class);
        $notificationService->expects(self::exactly(2))
            ->method('createNotification')
            ->willReturnCallback(static function (array $data, Context $context) use (&$notifications): void {
                $notifications[] = $data;
            });

        (new BackupExecution($backup, $lockFactory, $notificationService, $this->createMock(BackupRunTracker::class)))->execute('repository-id');

        self::assertCount(2, $notifications);
        self::assertSame('success', $notifications[0]['status']);
        self::assertSame([
            'source' => 'mucki-facility',
            'snippet' => 'muwa-backup-repository.notification.backupStarted',
            'parameters' => ['name' => 'Daily backup'],
        ], json_decode($notifications[0]['message'], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame('info', $notifications[1]['status']);
        self::assertSame([
            'source' => 'mucki-facility',
            'snippet' => 'muwa-backup-repository.notification.backupSucceeded',
            'parameters' => ['name' => 'Daily backup'],
        ], json_decode($notifications[1]['message'], true, 512, JSON_THROW_ON_ERROR));
        foreach ($notifications as $notification) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $notification['id']);
            self::assertTrue($notification['adminOnly']);
            self::assertSame(['muwa_backup_repository:backup'], $notification['requiredPrivileges']);
        }
    }

    public function testDumpFailureIsReportedAsWarningInsteadOfSuccess(): void
    {
        $settings = new \MuckiFacilityPlugin\Entity\BackupRepositorySettings();
        $settings->setName('Daily backup');
        $settings->setActive(true);
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($settings);
        $backup->method('getDumpFailure')->willReturn('database dump failed: Dump failed:boom');

        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->expects(self::once())->method('release');
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);

        $notifications = [];
        $notificationService = $this->createMock(AdminNotification::class);
        $notificationService->method('createNotification')
            ->willReturnCallback(static function (array $data, Context $context) use (&$notifications): void {
                $notifications[] = $data;
            });

        (new BackupExecution($backup, $lockFactory, $notificationService, $this->createMock(BackupRunTracker::class)))->execute('repository-id');

        self::assertCount(2, $notifications);
        self::assertSame('warning', $notifications[1]['status']);
        self::assertSame([
            'source' => 'mucki-facility',
            'snippet' => 'muwa-backup-repository.notification.backupDumpFailed',
            'parameters' => ['name' => 'Daily backup', 'error' => 'database dump failed: Dump failed:boom'],
        ], json_decode($notifications[1]['message'], true, 512, JSON_THROW_ON_ERROR));
    }

    public function testLockContentionStopsEveryExecutionPathBeforePreparingBackup(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->expects(self::never())->method('prepareCreateBackup');
        $backup->expects(self::never())->method('createBackup');

        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->with(false)->willReturn(false);
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->method('createLock')->with('mucki-facility.backup', null)->willReturn($lock);
        $notificationService = $this->createMock(AdminNotification::class);
        $notificationService->expects(self::never())->method('createNotification');

        $this->expectException(BackupAlreadyRunningException::class);
        (new BackupExecution($backup, $lockFactory, $notificationService, $this->createMock(BackupRunTracker::class)))->execute('repository-id');
    }

    public function testNoRunIsCreatedWhenCallerOptsOut(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(false);
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::never())->method('create');
        $tracker->expects(self::never())->method('finish');

        $this->expectException(BackupAlreadyRunningException::class);
        (new BackupExecution($this->createMock(Backup::class), $lockFactory, $this->createMock(AdminNotification::class), $tracker))
            ->execute('repository-id', null, false);
    }

    public function testRunIsCreatedByDefaultWhenMissing(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(false);
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::once())->method('create')->with('repository-id', BackupRunSource::CLI)->willReturn('run1');

        $this->expectException(BackupAlreadyRunningException::class);
        (new BackupExecution($this->createMock(Backup::class), $lockFactory, $this->createMock(AdminNotification::class), $tracker))
            ->execute('repository-id');
    }

    public function testLockStoreFailureFinishesRunAsFailedAndRethrows(): void
    {
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->method('createLock')->willThrowException(new \RuntimeException('lock store down'));
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::once())->method('finish')->with(
            'run1',
            BackupRunStatus::FAILED,
            self::stringContains('lock store down')
        );
        $backup = $this->createMock(Backup::class);
        $backup->expects(self::never())->method('prepareCreateBackup');

        $this->expectException(\RuntimeException::class);
        (new BackupExecution($backup, $lockFactory, $this->createMock(AdminNotification::class), $tracker))
            ->execute('repository-id', 'run1');
    }

    public function testBusyLockDoesNotFinishRun(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(false);
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::never())->method('finish');

        $this->expectException(BackupAlreadyRunningException::class);
        (new BackupExecution($this->createMock(Backup::class), $lockFactory, $this->createMock(AdminNotification::class), $tracker))
            ->execute('repository-id', 'run1');
    }

    public function testFailureIsObservableAndAlwaysReleasesGlobalLock(): void
    {
        $settings = new \MuckiFacilityPlugin\Entity\BackupRepositorySettings();
        $settings->setName('Daily backup');
        $settings->setActive(true);
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($settings);
        $backup->method('createBackup')->willThrowException(new \RuntimeException('failed'));

        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->expects(self::once())->method('release');
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);

        $notifications = [];
        $notificationService = $this->createMock(AdminNotification::class);
        $notificationService->expects(self::exactly(2))
            ->method('createNotification')
            ->willReturnCallback(static function (array $data, Context $context) use (&$notifications): void {
                $notifications[] = $data;
            });

        try {
            (new BackupExecution($backup, $lockFactory, $notificationService, $this->createMock(BackupRunTracker::class)))->execute('repository-id');
            self::fail('The backup exception was not rethrown.');
        } catch (\RuntimeException $exception) {
            self::assertSame('failed', $exception->getMessage());
        }

        self::assertCount(2, $notifications);
        self::assertSame('success', $notifications[0]['status']);
        self::assertSame([
            'source' => 'mucki-facility',
            'snippet' => 'muwa-backup-repository.notification.backupStarted',
            'parameters' => ['name' => 'Daily backup'],
        ], json_decode($notifications[0]['message'], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame('error', $notifications[1]['status']);
        self::assertSame([
            'source' => 'mucki-facility',
            'snippet' => 'muwa-backup-repository.notification.backupFailed',
            'parameters' => ['name' => 'Daily backup', 'error' => 'failed'],
        ], json_decode($notifications[1]['message'], true, 512, JSON_THROW_ON_ERROR));
    }

    public function testInactiveRepositoryNeverStartsBackup(): void
    {
        $settings = new \MuckiFacilityPlugin\Entity\BackupRepositorySettings();
        $settings->setName('Daily backup');
        $settings->setActive(false);
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($settings);
        $backup->expects(self::never())->method('createBackup');

        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->expects(self::once())->method('release');
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);

        $notificationService = $this->createMock(AdminNotification::class);
        $notificationService->expects(self::never())->method('createNotification');

        $this->expectException(BackupRepositoryInactiveException::class);
        (new BackupExecution($backup, $lockFactory, $notificationService, $this->createMock(BackupRunTracker::class)))->execute('repository-id');
    }

    private function settings(bool $active = true, ?string $password = null): \MuckiFacilityPlugin\Entity\BackupRepositorySettings
    {
        $settings = new \MuckiFacilityPlugin\Entity\BackupRepositorySettings();
        $settings->setName('Daily backup');
        $settings->setActive($active);
        if ($password !== null) {
            $settings->setRepositoryPassword($password);
        }

        return $settings;
    }

    private function lockFactory(bool $acquired = true): LockFactory
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn($acquired);
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);

        return $lockFactory;
    }

    /**
     * @param list<array<string, mixed>> $notifications
     */
    private function notifier(array &$notifications): AdminNotification
    {
        $service = $this->createMock(AdminNotification::class);
        $service->method('createNotification')
            ->willReturnCallback(static function (array $data, Context $context) use (&$notifications): void {
                $notifications[] = $data;
            });

        return $service;
    }

    /**
     * @param array<int, array<int, mixed>> $calls
     */
    private function resultEvents(array &$calls, ?array &$log = null): BackupResultEventDispatcher
    {
        $dispatcher = $this->createMock(BackupResultEventDispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (...$args) use (&$calls, &$log): void {
            $calls[] = $args;
            if (is_array($log)) {
                $log[] = 'dispatch';
            }
        });

        return $dispatcher;
    }

    /**
     * @param array<int, array<int, mixed>> $calls
     */
    private function runWithResult(Backup $backup, array &$calls, ?BackupRunLogCollector $runLog = null, ?BackupRunTracker $tracker = null): void
    {
        $n = [];
        (new BackupExecution(
            $backup,
            $this->lockFactory(),
            $this->notifier($n),
            $tracker ?? $this->createMock(BackupRunTracker::class),
            $this->resultEvents($calls),
            $runLog
        ))->execute('repository-id', 'run-id');
    }

    public function testSuccessfulRunReportsSucceededResult(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $calls = [];

        $this->runWithResult($backup, $calls);

        self::assertCount(1, $calls);
        [$repositoryId, $name, $status, $runId, $startedAt, $message] = $calls[0];
        self::assertSame('repository-id', $repositoryId);
        self::assertSame('Daily backup', $name);
        self::assertSame(BackupRunStatus::SUCCEEDED, $status);
        self::assertSame('run-id', $runId);
        self::assertInstanceOf(\DateTimeImmutable::class, $startedAt);
        self::assertNull($message);
    }

    public function testDumpFailureReportsWarningResult(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $backup->method('getDumpFailure')->willReturn('database dump failed: boom');
        $calls = [];

        $this->runWithResult($backup, $calls);

        self::assertSame(BackupRunStatus::WARNING, $calls[0][2]);
        self::assertSame('database dump failed: boom', $calls[0][5]);
        self::assertStringStartsWith('database dump failed: boom', $calls[0][6]);
    }

    public function testRedCheckReportsFailedResult(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $backup->method('getCheckFailure')->willReturn('check failed: x');
        $calls = [];

        $this->runWithResult($backup, $calls);

        self::assertSame(BackupRunStatus::FAILED, $calls[0][2]);
        self::assertSame('check failed: x', $calls[0][5]);
    }

    public function testExceptionReportsFailedResultAndRethrows(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings(true, 'secret123'));
        $backup->method('createBackup')->willThrowException(new \RuntimeException('pw secret123 bad'));
        $calls = [];

        try {
            $this->runWithResult($backup, $calls);
            self::fail('The backup exception was not rethrown.');
        } catch (\RuntimeException $e) {
            self::assertSame('pw secret123 bad', $e->getMessage());
        }

        self::assertSame(BackupRunStatus::FAILED, $calls[0][2]);
        self::assertStringContainsString('bad', (string) $calls[0][5]);
        self::assertStringNotContainsString('secret123', (string) $calls[0][5]);
        self::assertStringNotContainsString('secret123', $calls[0][6]);
    }

    public function testInactiveRepositoryReportsSkipped(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings(false));
        $calls = [];

        try {
            $this->runWithResult($backup, $calls);
        } catch (BackupRepositoryInactiveException) {
        }

        self::assertSame(BackupRunStatus::SKIPPED, $calls[0][2]);
    }

    public function testPrepareFailureUsesRepositoryIdAsName(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willThrowException(new \RuntimeException('not found'));
        $calls = [];

        try {
            $this->runWithResult($backup, $calls);
        } catch (\RuntimeException) {
        }

        self::assertSame('repository-id', $calls[0][1]);
        self::assertSame(BackupRunStatus::FAILED, $calls[0][2]);
    }

    public function testSucceededSummaryIsCheckOutput(): void
    {
        $output = "create exclusive lock for repository\nload indexes\ncheck all packs\nno errors were found";
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $backup->method('getCheckOutput')->willReturn($output);
        $calls = [];

        $this->runWithResult($backup, $calls, new BackupRunLogCollector(new NullLogger()));

        self::assertSame($output, $calls[0][6]);
    }

    public function testFailedSummaryContainsAllLoggedErrors(): void
    {
        $runLog = new BackupRunLogCollector(new NullLogger());
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $backup->method('createBackup')->willReturnCallback(function () use ($runLog): void {
            $runLog->error("The command \"'restic' 'backup'\" failed.\nExit Code: 11");
            $runLog->error("The command \"'restic' 'stats' '--json'\" failed.\nExit Code: 11");
            throw new \RuntimeException('restic backup failed');
        });
        $calls = [];

        try {
            $this->runWithResult($backup, $calls, $runLog);
        } catch (\RuntimeException) {
        }

        $summary = $calls[0][6];
        self::assertStringContainsString("'restic' 'backup'", $summary);
        self::assertStringContainsString("'restic' 'stats'", $summary);
        self::assertLessThan(strpos($summary, "'restic' 'stats'"), strpos($summary, "'restic' 'backup'"));
    }

    public function testFailedSummaryStartsWithRunErrorWhenLogMissesIt(): void
    {
        $runLog = new BackupRunLogCollector(new NullLogger());
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $backup->method('createBackup')->willReturnCallback(function () use ($runLog): void {
            $runLog->error('restic stats failed (harmless)');
            throw new \RuntimeException('saving snapshots failed: deadlock');
        });
        $calls = [];

        try {
            $this->runWithResult($backup, $calls, $runLog);
        } catch (\RuntimeException) {
        }

        $summary = $calls[0][6];
        self::assertStringStartsWith((string) $calls[0][5], $summary);
        self::assertStringContainsString('saving snapshots failed: deadlock', $summary);
        self::assertStringContainsString('restic stats failed (harmless)', $summary);
    }

    public function testFailedSummaryFallsBackToError(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willThrowException(new \RuntimeException('repository not found'));
        $calls = [];

        try {
            $this->runWithResult($backup, $calls, new BackupRunLogCollector(new NullLogger()));
        } catch (\RuntimeException) {
        }

        self::assertSame($calls[0][5], $calls[0][6]);
        self::assertStringContainsString('repository not found', $calls[0][6]);
    }

    public function testCollectorIsStoppedEvenWhenBackupThrows(): void
    {
        $runLog = new BackupRunLogCollector(new NullLogger());
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $backup->method('createBackup')->willThrowException(new \RuntimeException('boom'));
        $calls = [];

        try {
            $this->runWithResult($backup, $calls, $runLog);
        } catch (\RuntimeException) {
        }
        $runLog->error('logged after the run');

        self::assertStringNotContainsString('logged after the run', $runLog->getCollectedErrors());
    }

    public function testDispatchIsCalledAfterRunIsFinished(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $log = [];
        $calls = [];
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->method('finish')->willReturnCallback(function () use (&$log): void {
            $log[] = 'finish';
        });
        $n = [];

        (new BackupExecution($backup, $this->lockFactory(), $this->notifier($n), $tracker, $this->resultEvents($calls, $log)))
            ->execute('repository-id', 'run-id');

        self::assertSame(['finish', 'dispatch'], $log);
    }

    public function testDiscrepanciesAreReportedAfterTheResultWithTheSnapshotSizeOfTheRun(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $backup->method('getSnapshotBytes')->willReturn(322490);
        $log = [];
        $calls = [];
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::once())->method('finish')->with('run-id', BackupRunStatus::SUCCEEDED, null, null, 322490);
        $discrepancies = $this->createMock(\MuckiFacilityPlugin\Schedule\BackupDiscrepancyEventDispatcher::class);
        $discrepancies->expects(self::once())->method('dispatch')
            ->with('repository-id', 'Daily backup', BackupRunStatus::SUCCEEDED, 'run-id')
            ->willReturnCallback(function () use (&$log): void {
                $log[] = 'discrepancies';
            });
        $n = [];

        (new BackupExecution($backup, $this->lockFactory(), $this->notifier($n), $tracker, $this->resultEvents($calls, $log), null, $discrepancies))
            ->execute('repository-id', 'run-id');

        self::assertSame(['dispatch', 'discrepancies'], $log);
    }

    public function testSuccessfulRunIsStartedAndFinishedAsSucceeded(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::once())->method('start')->with('run-id');
        $tracker->expects(self::once())->method('finish')->with('run-id', BackupRunStatus::SUCCEEDED, null);
        $tracker->expects(self::never())->method('create');
        $n = [];

        (new BackupExecution($backup, $this->lockFactory(), $this->notifier($n), $tracker))->execute('repository-id', 'run-id');
    }

    public function testRunWithoutRunIdCreatesCliRun(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::once())->method('create')->with('repository-id', BackupRunSource::CLI)->willReturn('new-run');
        $tracker->expects(self::once())->method('start')->with('new-run');
        $tracker->expects(self::once())->method('finish')->with('new-run', BackupRunStatus::SUCCEEDED, null);
        $n = [];

        (new BackupExecution($backup, $this->lockFactory(), $this->notifier($n), $tracker))->execute('repository-id');
    }

    public function testBusyGlobalLockLeavesRunWaiting(): void
    {
        $backup = $this->createMock(Backup::class);
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::never())->method('start');
        $tracker->expects(self::never())->method('finish');
        $n = [];

        $this->expectException(BackupAlreadyRunningException::class);
        (new BackupExecution($backup, $this->lockFactory(false), $this->notifier($n), $tracker))->execute('repository-id', 'run-id');
    }

    public function testFailedBackupIsFinishedWithSanitizedError(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings(true, 'secret123'));
        $backup->method('createBackup')->willThrowException(new \RuntimeException('pw secret123 bad'));
        $captured = null;
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::once())->method('finish')->willReturnCallback(
            function (string $id, BackupRunStatus $status, ?string $error) use (&$captured): void {
                $captured = [$id, $status, $error];
            }
        );
        $n = [];

        try {
            (new BackupExecution($backup, $this->lockFactory(), $this->notifier($n), $tracker))->execute('repository-id', 'run-id');
            self::fail('The backup exception was not rethrown.');
        } catch (\RuntimeException $e) {
            self::assertSame('pw secret123 bad', $e->getMessage());
        }

        self::assertSame('run-id', $captured[0]);
        self::assertSame(BackupRunStatus::FAILED, $captured[1]);
        self::assertStringNotContainsString('secret123', (string) $captured[2]);
        self::assertStringContainsString('bad', (string) $captured[2]);
    }

    public function testFailureBeforeSettingsAreLoadedIsFinishedAsFailed(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willThrowException(new \RuntimeException('not found'));
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::once())->method('finish')->with('run-id', BackupRunStatus::FAILED, self::stringContains('not found'));
        $n = [];

        $this->expectException(\RuntimeException::class);
        (new BackupExecution($backup, $this->lockFactory(), $this->notifier($n), $tracker))->execute('repository-id', 'run-id');
    }

    public function testSettingsWithoutPasswordDoNotBreakSanitizing(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $backup->method('createBackup')->willThrowException(new \RuntimeException('boom'));
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::once())->method('finish')->with('run-id', BackupRunStatus::FAILED, self::stringContains('boom'));
        $n = [];

        $this->expectException(\RuntimeException::class);
        (new BackupExecution($backup, $this->lockFactory(), $this->notifier($n), $tracker))->execute('repository-id', 'run-id');
    }

    public function testRedCheckFinishesRunAsFailedAndNotifiesFailure(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $backup->method('getCheckFailure')->willReturn('check failed: x');
        $backup->method('getDumpFailure')->willReturn('dump also failed');
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::once())->method('finish')->with('run-id', BackupRunStatus::FAILED, 'check failed: x');
        $n = [];

        (new BackupExecution($backup, $this->lockFactory(), $this->notifier($n), $tracker))->execute('repository-id', 'run-id');

        self::assertCount(2, $n);
        $message = json_decode($n[1]['message'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('error', $n[1]['status']);
        self::assertSame('muwa-backup-repository.notification.backupFailed', $message['snippet']);
        self::assertSame('check failed: x', $message['parameters']['error']);
    }

    public function testDumpFailureFinishesRunAsWarning(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $backup->method('getDumpFailure')->willReturn('database dump failed: boom');
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::once())->method('finish')->with('run-id', BackupRunStatus::WARNING, 'database dump failed: boom');
        $n = [];

        (new BackupExecution($backup, $this->lockFactory(), $this->notifier($n), $tracker))->execute('repository-id', 'run-id');

        $message = json_decode($n[1]['message'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('warning', $n[1]['status']);
        self::assertSame('muwa-backup-repository.notification.backupDumpFailed', $message['snippet']);
        self::assertSame(['name' => 'Daily backup', 'error' => 'database dump failed: boom'], $message['parameters']);
    }

    public function testDumpWarningFinishesRunAsWarningWithReport(): void
    {
        $report = new DumpReport('shop', true, [], null);
        $warning = 'database dump incomplete: 1 invalid object skipped';
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $backup->method('getDumpWarning')->willReturn($warning);
        $backup->method('getDumpReport')->willReturn($report);
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::once())->method('finish')->with('run-id', BackupRunStatus::WARNING, $warning, $report);
        $n = [];

        (new BackupExecution($backup, $this->lockFactory(), $this->notifier($n), $tracker))->execute('repository-id', 'run-id');

        $message = json_decode($n[1]['message'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('warning', $n[1]['status']);
        self::assertSame('muwa-backup-repository.notification.backupDumpIncomplete', $message['snippet']);
        self::assertSame(['name' => 'Daily backup', 'warning' => $warning], $message['parameters']);
    }

    public function testInactiveRepositoryDoesNotStoreStaleDumpReport(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings(false));
        $backup->method('getDumpReport')->willReturn(new DumpReport('previous', true, [], null));
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::once())->method('finish')->with('run-id', BackupRunStatus::SKIPPED, self::anything(), null);
        $n = [];

        try {
            (new BackupExecution($backup, $this->lockFactory(), $this->notifier($n), $tracker))->execute('repository-id', 'run-id');
        } catch (\Throwable) {
        }
    }

    public function testPrepareFailureDoesNotStoreStaleDumpReport(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willThrowException(new \RuntimeException('boom'));
        $backup->method('getDumpReport')->willReturn(new DumpReport('previous', true, [], null));
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::once())->method('finish')->with('run-id', BackupRunStatus::FAILED, self::anything(), null);
        $n = [];

        try {
            (new BackupExecution($backup, $this->lockFactory(), $this->notifier($n), $tracker))->execute('repository-id', 'run-id');
        } catch (\Throwable) {
        }
    }

    public function testCleanRunStillSucceedsAndStoresEmptyReport(): void
    {
        $report = new DumpReport('shop', true, [], null);
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $backup->method('getDumpReport')->willReturn($report);
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::once())->method('finish')->with('run-id', BackupRunStatus::SUCCEEDED, null, $report);
        $n = [];

        (new BackupExecution($backup, $this->lockFactory(), $this->notifier($n), $tracker))->execute('repository-id', 'run-id');

        self::assertSame('info', $n[1]['status']);
    }

    public function testInactiveRepositoryFinishesRunAsSkipped(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings(false));
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::once())->method('finish')
            ->with('run-id', BackupRunStatus::SKIPPED, DueScheduleDispatcher::INACTIVE_REPOSITORY_ERROR);
        $n = [];

        $this->expectException(BackupRepositoryInactiveException::class);
        (new BackupExecution($backup, $this->lockFactory(), $this->notifier($n), $tracker))->execute('repository-id', 'run-id');
    }

    public function testFailedRunCreationStillRunsBackupUntracked(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $backup->expects(self::once())->method('createBackup');
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->method('create')->willReturn(null);
        $tracker->expects(self::never())->method('start');
        $tracker->expects(self::never())->method('finish');
        $n = [];

        (new BackupExecution($backup, $this->lockFactory(), $this->notifier($n), $tracker))->execute('repository-id');
    }

    public function testNotifyWaitExpiredReportsFailureWithName(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willReturn($this->settings());
        $n = [];

        (new BackupExecution($backup, $this->lockFactory(), $this->notifier($n), $this->createMock(BackupRunTracker::class)))
            ->notifyWaitExpired('repository-id');

        self::assertCount(1, $n);
        self::assertSame('error', $n[0]['status']);
        self::assertSame([
            'source' => 'mucki-facility',
            'snippet' => 'muwa-backup-repository.notification.backupFailed',
            'parameters' => ['name' => 'Daily backup', 'error' => BackupRunTracker::WAIT_EXPIRED_ERROR],
        ], json_decode($n[0]['message'], true, 512, JSON_THROW_ON_ERROR));
    }

    public function testNotifyWaitExpiredFallsBackToRepositoryIdAndNeverThrows(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('prepareCreateBackup')->willThrowException(new \RuntimeException('gone'));
        $n = [];

        (new BackupExecution($backup, $this->lockFactory(), $this->notifier($n), $this->createMock(BackupRunTracker::class)))
            ->notifyWaitExpired('repository-id');

        $message = json_decode($n[0]['message'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('repository-id', $message['parameters']['name']);
    }

    public function testRepositoryWithoutActiveFlagCountsAsInactive(): void
    {
        self::assertFalse((new \MuckiFacilityPlugin\Entity\BackupRepositorySettings())->isActive());
    }
}
