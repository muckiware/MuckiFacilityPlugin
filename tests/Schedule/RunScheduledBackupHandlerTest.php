<?php declare(strict_types=1);
namespace MuckiFacilityPlugin\tests\Schedule;

use Doctrine\DBAL\Connection;
use MuckiFacilityPlugin\BackupRun\BackupRunTracker;
use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Schedule\BackupExecution;
use MuckiFacilityPlugin\Schedule\DueScheduleDispatcher;
use MuckiFacilityPlugin\Schedule\Exception\BackupAlreadyRunningException;
use MuckiFacilityPlugin\Schedule\Handler\RunScheduledBackupHandler;
use MuckiFacilityPlugin\Schedule\Message\RunScheduledBackupMessage;
use MuckiFacilityPlugin\Services\Helper;
use MuckiFacilityPlugin\Services\SettingsInterface;
use PHPUnit\Framework\TestCase;

final class RunScheduledBackupHandlerTest extends TestCase
{
    public function testRejectsStaleToken(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturn(['run_token' => 'other', 'status' => 'queued', 'repository_active' => 1]);
        $execution = $this->createMock(BackupExecution::class);
        $execution->expects(self::never())->method('execute');

        (new RunScheduledBackupHandler($db, $execution, new Helper(), $this->settings(true), $this->createMock(BackupRunTracker::class)))(
            new RunScheduledBackupMessage('aa', 'bb', 'token')
        );
    }

    public function testGlobalLockContentionMarksRunSkipped(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturn(['run_token' => 'token', 'status' => 'queued', 'repository_active' => 1]);
        $db->expects(self::exactly(2))->method('executeStatement')->willReturnCallback(
            function (string $sql, array $params): int {
                if (str_contains($sql, "`status` = 'running'")) {
                    return 1;
                }
                self::assertSame('skipped', $params['status']);
                self::assertSame('Another backup is already running.', $params['error']);
                return 1;
            }
        );
        $execution = $this->createMock(BackupExecution::class);
        $execution->method('execute')->willThrowException(new BackupAlreadyRunningException());

        (new RunScheduledBackupHandler($db, $execution, new Helper(), $this->settings(true), $this->createMock(BackupRunTracker::class)))(
            new RunScheduledBackupMessage('aa', 'bb', 'token')
        );
    }

    public function testFailureIsPersisted(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturn(['run_token' => 'token', 'status' => 'queued', 'repository_active' => 1]);
        $db->expects(self::exactly(2))->method('executeStatement')->willReturnCallback(
            function (string $sql, array $params): int {
                if (str_contains($sql, "`status` = 'running'")) {
                    return 1;
                }
                self::assertSame('failed', $params['status']);
                self::assertSame('boom', $params['error']);
                return 1;
            }
        );
        $execution = $this->createMock(BackupExecution::class);
        $execution->method('execute')->willThrowException(new \RuntimeException('boom'));

        (new RunScheduledBackupHandler($db, $execution, new Helper(), $this->settings(true), $this->createMock(BackupRunTracker::class)))(
            new RunScheduledBackupMessage('aa', 'bb', 'token')
        );
    }

    public function testSuccessfulExecutionIsPersisted(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturn(['run_token' => 'token', 'status' => 'queued', 'repository_active' => 1]);
        $db->expects(self::exactly(2))->method('executeStatement')->willReturnCallback(
            function (string $sql, array $params): int {
                if (str_contains($sql, "`status` = 'running'")) {
                    return 1;
                }
                self::assertSame('success', $params['status']);
                self::assertNull($params['error']);
                return 1;
            }
        );
        $execution = $this->createMock(BackupExecution::class);
        $execution->expects(self::once())->method('execute')->with('bb', null, false);

        (new RunScheduledBackupHandler($db, $execution, new Helper(), $this->settings(true), $this->createMock(BackupRunTracker::class)))(
            new RunScheduledBackupMessage('aa', 'bb', 'token')
        );
    }

    public function testInactiveRepositoryIsSkippedWithoutBackup(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturn(['run_token' => 'token', 'status' => 'queued', 'repository_active' => 0]);
        $db->expects(self::once())->method('executeStatement')->willReturnCallback(
            function (string $sql, array $params): int {
                self::assertStringNotContainsString("`status` = 'running'", $sql);
                self::assertSame('skipped', $params['status']);
                self::assertSame(DueScheduleDispatcher::INACTIVE_REPOSITORY_ERROR, $params['error']);
                return 1;
            }
        );
        $execution = $this->createMock(BackupExecution::class);
        $execution->expects(self::never())->method('execute');

        (new RunScheduledBackupHandler($db, $execution, new Helper(), $this->settings(true), $this->createMock(BackupRunTracker::class)))(
            new RunScheduledBackupMessage('aa', 'bb', 'token')
        );
    }

    public function testInactivePluginIsSkippedWithoutBackup(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturn(['run_token' => 'token', 'status' => 'queued', 'repository_active' => 1]);
        $db->expects(self::once())->method('executeStatement')->willReturnCallback(
            function (string $sql, array $params): int {
                self::assertStringNotContainsString("`status` = 'running'", $sql);
                self::assertSame('skipped', $params['status']);
                self::assertSame(DueScheduleDispatcher::INACTIVE_PLUGIN_ERROR, $params['error']);
                return 1;
            }
        );
        $execution = $this->createMock(BackupExecution::class);
        $execution->expects(self::never())->method('execute');

        (new RunScheduledBackupHandler($db, $execution, new Helper(), $this->settings(false), $this->createMock(BackupRunTracker::class)))(
            new RunScheduledBackupMessage('aa', 'bb', 'token')
        );
    }

    public function testScheduledRunCreatesScheduleRun(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturn(['run_token' => 'token', 'status' => 'queued', 'repository_active' => 1]);
        $db->method('executeStatement')->willReturn(1);
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::once())->method('create')->with('bb', BackupRunSource::SCHEDULE)->willReturn('run-id');
        $tracker->expects(self::never())->method('finish');
        $execution = $this->createMock(BackupExecution::class);
        $execution->expects(self::once())->method('execute')->with('bb', 'run-id');

        (new RunScheduledBackupHandler($db, $execution, new Helper(), $this->settings(true), $tracker))(
            new RunScheduledBackupMessage('aa', 'bb', 'token')
        );
    }

    public function testLockContentionMarksScheduleRunSkipped(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturn(['run_token' => 'token', 'status' => 'queued', 'repository_active' => 1]);
        $db->method('executeStatement')->willReturn(1);
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->method('create')->willReturn('run-id');
        $tracker->expects(self::once())->method('finish')
            ->with('run-id', BackupRunStatus::SKIPPED, 'Another backup is already running.');
        $execution = $this->createMock(BackupExecution::class);
        $execution->method('execute')->willThrowException(new BackupAlreadyRunningException());

        (new RunScheduledBackupHandler($db, $execution, new Helper(), $this->settings(true), $tracker))(
            new RunScheduledBackupMessage('aa', 'bb', 'token')
        );
    }

    public function testLockContentionWithoutRunIdFinishesNothing(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturn(['run_token' => 'token', 'status' => 'queued', 'repository_active' => 1]);
        $db->method('executeStatement')->willReturn(1);
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->method('create')->willReturn(null);
        $tracker->expects(self::never())->method('finish');
        $execution = $this->createMock(BackupExecution::class);
        $execution->expects(self::once())->method('execute')->with('bb', null)
            ->willThrowException(new BackupAlreadyRunningException());

        (new RunScheduledBackupHandler($db, $execution, new Helper(), $this->settings(true), $tracker))(
            new RunScheduledBackupMessage('aa', 'bb', 'token')
        );
    }

    public function testInactiveRepositoryCreatesNoRun(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturn(['run_token' => 'token', 'status' => 'queued', 'repository_active' => 0]);
        $db->method('executeStatement')->willReturn(1);
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::never())->method('create');

        (new RunScheduledBackupHandler($db, $this->createMock(BackupExecution::class), new Helper(), $this->settings(true), $tracker))(
            new RunScheduledBackupMessage('aa', 'bb', 'token')
        );
    }

    private function settings(bool $enabled): SettingsInterface
    {
        $settings = $this->createMock(SettingsInterface::class);
        $settings->method('isEnabled')->willReturn($enabled);

        return $settings;
    }
}
