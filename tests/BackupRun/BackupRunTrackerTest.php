<?php declare(strict_types=1);
namespace MuckiFacilityPlugin\tests\BackupRun;

use Doctrine\DBAL\Connection;
use MuckiFacilityPlugin\BackupRun\BackupRunTracker;
use MuckiFacilityPlugin\BackupRun\Exception\BackupAlreadyQueuedException;
use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Core\BackupRunStep;
use MuckiFacilityPlugin\Entity\DumpReport;
use MuckiFacilityPlugin\Entity\SkippedDatabaseObject;
use MuckiFacilityPlugin\Services\Helper;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

final class BackupRunTrackerTest extends TestCase
{
    private const REPO = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const RUN = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private function tracker(Connection $db, ?LockFactory $locks = null, ?LoggerInterface $logger = null): BackupRunTracker
    {
        return new BackupRunTracker(
            $db,
            $locks ?? $this->createMock(LockFactory::class),
            $logger ?? $this->createMock(LoggerInterface::class),
            new Helper()
        );
    }

    public function testFindRunReturnsSource(): void
    {
        $db = $this->createMock(Connection::class);
        $sqls = [];
        $db->method('fetchAssociative')->willReturnCallback(function (string $sql) use (&$sqls): array {
            $sqls[] = $sql;
            return ['status' => 'running', 'error' => null, 'queued_at' => '2026-12-08 10:00:00.000', 'created_at' => '2026-12-08 10:00:00.000', 'source' => 'schedule'];
        });

        $state = $this->tracker($db)->findRun(self::RUN);

        self::assertNotNull($state);
        self::assertSame(BackupRunSource::SCHEDULE, $state->source);
        self::assertStringContainsString('`source`', $sqls[0]);
    }

    public function testFindRunWithUnknownSourceReturnsNullSource(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturn(['status' => 'running', 'error' => null, 'queued_at' => '2026-12-08 10:00:00.000', 'created_at' => '2026-12-08 10:00:00.000', 'source' => 'unknown']);

        self::assertNull($this->tracker($db)->findRun(self::RUN)?->source);
    }

    public function testFinishStoresTheSnapshotSizeOnlyWhenKnown(): void
    {
        $db = $this->createMock(Connection::class);
        $statements = [];
        $db->method('executeStatement')->willReturnCallback(function (string $sql, array $params = []) use (&$statements): int {
            $statements[] = [$sql, $params];
            return 1;
        });

        $this->tracker($db)->finish(self::RUN, BackupRunStatus::SUCCEEDED, null, null, 322490);
        $this->tracker($db)->finish(self::RUN, BackupRunStatus::SUCCEEDED);

        self::assertStringContainsString('`snapshot_size` = :snapshotSize', $statements[0][0]);
        self::assertSame(322490, $statements[0][1]['snapshotSize']);
        self::assertStringNotContainsString('snapshot_size', $statements[1][0]);
    }

    public function testCreateInsertsWaitingRunWithQueuedStepAndPrunesOldRuns(): void
    {
        $db = $this->createMock(Connection::class);
        $statements = [];
        $db->method('executeStatement')->willReturnCallback(function (string $sql, array $params = []) use (&$statements): int {
            $statements[] = [$sql, $params];
            return 1;
        });

        $id = $this->tracker($db)->create(self::REPO, BackupRunSource::MANUAL);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $id);
        self::assertCount(2, $statements);
        self::assertStringContainsString('INSERT INTO `muwa_backup_run`', $statements[0][0]);
        self::assertSame('waiting', $statements[0][1]['status']);
        self::assertSame('queued', $statements[0][1]['step']);
        self::assertSame('manual', $statements[0][1]['source']);
        self::assertStringContainsString('DELETE FROM `muwa_backup_run`', $statements[1][0]);
        self::assertStringContainsString('LIMIT 50', $statements[1][0]);
    }

    public function testQueueManualThrowsWhenActiveRunExists(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchOne')->willReturn('some-active-id');
        $db->expects(self::once())->method('beginTransaction');
        $db->expects(self::once())->method('rollBack');
        $db->expects(self::never())->method('commit');
        $db->expects(self::never())->method('executeStatement');

        $this->expectException(BackupAlreadyQueuedException::class);
        $this->tracker($db)->queueManual(self::REPO);
    }

    public function testQueueManualLocksRepositoryRowBeforeActiveCheck(): void
    {
        $db = $this->createMock(Connection::class);
        $sqls = [];
        $db->method('fetchOne')->willReturnCallback(function (string $sql) use (&$sqls) {
            $sqls[] = $sql;
            return false;
        });
        $db->expects(self::once())->method('commit');

        $id = $this->tracker($db)->queueManual(self::REPO);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);
        self::assertStringContainsString('FOR UPDATE', $sqls[0]);
        self::assertStringContainsString('muwa_backup_repository', $sqls[0]);
        self::assertStringContainsString('muwa_backup_run', $sqls[1]);
    }

    public function testStartAcquiresRunLockAndMarksRunning(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->expects(self::once())->method('acquire')->willReturn(true);
        $locks = $this->createMock(LockFactory::class);
        $locks->expects(self::once())->method('createLock')
            ->with('mucki-facility.backup.run.' . self::RUN, null)->willReturn($lock);
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('executeStatement')->with(
            self::stringContains("`status` = 'running'"),
            self::anything()
        );

        $this->tracker($db, $locks)->start(self::RUN);
    }

    public function testStartRetriesRunLockAfterCollision(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->expects(self::exactly(2))->method('acquire')->willReturnOnConsecutiveCalls(false, true);
        $locks = $this->createMock(LockFactory::class);
        $locks->method('createLock')->willReturn($lock);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('executeStatement')->with(self::stringContains("`status` = 'running'"), self::anything());

        $tracker = new NoSleepBackupRunTracker($db, $locks, $logger, new Helper());
        $tracker->start(self::RUN);

        self::assertSame([100], $tracker->pauses);
    }

    public function testStartLogsWarningAfterThreeFailedLockAttemptsButStillRuns(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->expects(self::exactly(3))->method('acquire')->willReturn(false);
        $locks = $this->createMock(LockFactory::class);
        $locks->method('createLock')->willReturn($lock);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('executeStatement')->with(self::stringContains("`status` = 'running'"), self::anything());

        $tracker = new NoSleepBackupRunTracker($db, $locks, $logger, new Helper());
        $tracker->start(self::RUN);

        self::assertSame([100, 100], $tracker->pauses);
    }

    public function testStepWithoutActiveRunDoesNothing(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('executeStatement');

        $tracker = $this->tracker($db);
        $tracker->step(BackupRunStep::DB_DUMP);
        $tracker->pathProgress(1, 2);
    }

    public function testFinishTruncatesErrorAndReleasesRunLock(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->expects(self::once())->method('release');
        $locks = $this->createMock(LockFactory::class);
        $locks->method('createLock')->willReturn($lock);
        $params = [];
        $db = $this->createMock(Connection::class);
        $db->method('executeStatement')->willReturnCallback(function (string $sql, array $p) use (&$params): int {
            $params[] = $p;
            return 1;
        });

        $tracker = $this->tracker($db, $locks);
        $tracker->start(self::RUN);
        $tracker->finish(self::RUN, BackupRunStatus::FAILED, str_repeat('e', 2000));

        self::assertSame(1024, strlen((string) end($params)['error']));
        self::assertSame('failed', end($params)['status']);
    }

    public function testFinishStoresDumpReportAsJson(): void
    {
        $captured = [];
        $db = $this->createMock(Connection::class);
        $db->method('executeStatement')->willReturnCallback(function (string $sql, array $p) use (&$captured): int {
            $captured = [$sql, $p];
            return 1;
        });
        $report = new DumpReport('shop', true, [], 'x.skipped-objects.sql');

        $this->tracker($db)->finish(self::RUN, BackupRunStatus::WARNING, 'w', $report);

        self::assertStringContainsString('`dump_report` = :dumpReport', $captured[0]);
        self::assertSame(json_encode($report->toArray(), JSON_THROW_ON_ERROR), $captured[1]['dumpReport']);
        self::assertSame('warning', $captured[1]['status']);
    }

    public function testFinishWithUnencodableReportStillFinishesRunWithoutReport(): void
    {
        $captured = [];
        $db = $this->createMock(Connection::class);
        $db->method('executeStatement')->willReturnCallback(function (string $sql, array $p) use (&$captured): int {
            $captured = [$sql, $p];
            return 1;
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        $report = new DumpReport('shop', true, [new SkippedDatabaseObject('view', "v\xB1\x31", 1449, 'r')], null);

        $this->tracker($db, null, $logger)->finish(self::RUN, BackupRunStatus::WARNING, 'w', $report);

        self::assertNotSame([], $captured);
        self::assertSame('warning', $captured[1]['status']);
        self::assertSame('w', $captured[1]['error']);
        self::assertStringNotContainsString('dump_report', $captured[0]);
        self::assertArrayNotHasKey('dumpReport', $captured[1]);
    }

    public function testFinishWithoutDumpReportLeavesColumnUntouched(): void
    {
        $captured = [];
        $db = $this->createMock(Connection::class);
        $db->method('executeStatement')->willReturnCallback(function (string $sql, array $p) use (&$captured): int {
            $captured = [$sql, $p];
            return 1;
        });

        $this->tracker($db)->finish(self::RUN, BackupRunStatus::FAILED, 'e');

        self::assertStringNotContainsString('dump_report', $captured[0]);
        self::assertArrayNotHasKey('dumpReport', $captured[1]);
    }

    public function testFinishOfActiveRunAlsoAcceptsFalselyAbortedRun(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $locks = $this->createMock(LockFactory::class);
        $locks->method('createLock')->willReturn($lock);
        $sqls = [];
        $db = $this->createMock(Connection::class);
        $db->method('executeStatement')->willReturnCallback(function (string $sql) use (&$sqls): int {
            $sqls[] = $sql;
            return 1;
        });

        $tracker = $this->tracker($db, $locks);
        $tracker->start(self::RUN);
        $tracker->finish(self::RUN, BackupRunStatus::SUCCEEDED);

        self::assertStringContainsString("`status` IN ('waiting','running','aborted')", end($sqls));
    }

    public function testFinishOfForeignRunKeepsOldGuard(): void
    {
        $sqls = [];
        $db = $this->createMock(Connection::class);
        $db->method('executeStatement')->willReturnCallback(function (string $sql) use (&$sqls): int {
            $sqls[] = $sql;
            return 1;
        });

        $this->tracker($db)->finish(self::RUN, BackupRunStatus::SKIPPED, 'x');

        self::assertStringContainsString("`status` IN ('waiting','running')", $sqls[0]);
        self::assertStringNotContainsString('aborted', $sqls[0]);
    }

    public function testWriteErrorsAreSwallowedAndLogged(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('executeStatement')->willThrowException(new \RuntimeException('db down'));
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $locks = $this->createMock(LockFactory::class);
        $locks->method('createLock')->willReturn($lock);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(4))->method('error');

        $tracker = $this->tracker($db, $locks, $logger);
        $tracker->start(self::RUN);                                  // 1
        $tracker->step(BackupRunStep::FILES);                        // 2
        $tracker->finish(self::RUN, BackupRunStatus::SUCCEEDED);     // 3
        self::assertNull($tracker->create(self::REPO, BackupRunSource::CLI)); // 4
    }
}

final class NoSleepBackupRunTracker extends BackupRunTracker
{
    /** @var list<int> */
    public array $pauses = [];

    protected function pause(int $milliseconds): void
    {
        $this->pauses[] = $milliseconds;
    }
}
