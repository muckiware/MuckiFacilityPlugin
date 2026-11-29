<?php declare(strict_types=1);
namespace MuckiFacilityPlugin\tests\BackupRun;

use Doctrine\DBAL\Connection;
use MuckiFacilityPlugin\BackupRun\BackupRunTracker;
use MuckiFacilityPlugin\Services\Helper;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

final class BackupRunTrackerHealTest extends TestCase
{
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

    private function dbWithRunning(array $runningIds, array &$statements): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchFirstColumn')->willReturn($runningIds);
        $db->method('executeStatement')->willReturnCallback(function (string $sql, array $params = []) use (&$statements): int {
            $statements[] = [$sql, $params];
            return 1;
        });

        return $db;
    }

    public function testRunningRunWithFreeRunLockBecomesAborted(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->expects(self::once())->method('acquire')->with(false)->willReturn(true);
        $lock->expects(self::once())->method('release');
        $locks = $this->createMock(LockFactory::class);
        $locks->method('createLock')->with('mucki-facility.backup.run.' . self::RUN, null)->willReturn($lock);
        $statements = [];

        $this->tracker($this->dbWithRunning([self::RUN], $statements), $locks)->heal();

        $aborted = array_values(array_filter($statements, static fn (array $s): bool => ($s[1]['status'] ?? null) === 'aborted'));
        self::assertCount(1, $aborted);
        self::assertStringContainsString("AND `status` = 'running'", $aborted[0][0]);
        self::assertStringContainsString('`finished_at` = :now', $aborted[0][0]);
        self::assertSame(BackupRunTracker::ABORTED_ERROR, $aborted[0][1]['error']);
        self::assertSame('Backup process ended unexpectedly.', BackupRunTracker::ABORTED_ERROR);
    }

    public function testRunningRunWithHeldRunLockStaysRunning(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(false);
        $lock->expects(self::never())->method('release');
        $locks = $this->createMock(LockFactory::class);
        $locks->method('createLock')->willReturn($lock);
        $statements = [];

        $this->tracker($this->dbWithRunning([self::RUN], $statements), $locks)->heal();

        foreach ($statements as $s) {
            self::assertNotSame('aborted', $s[1]['status'] ?? null);
        }
    }

    public function testOwnActiveRunIsSkipped(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $locks = $this->createMock(LockFactory::class);
        $locks->expects(self::once())->method('createLock')->willReturn($lock); // only from start()
        $statements = [];
        $tracker = $this->tracker($this->dbWithRunning([self::RUN], $statements), $locks);
        $tracker->start(self::RUN);
        $statements = [];

        $tracker->heal();

        foreach ($statements as $s) {
            self::assertNotSame('aborted', $s[1]['status'] ?? null);
        }
    }

    public function testWaitingRunOlderThanSixHoursBecomesSkipped(): void
    {
        $statements = [];
        $this->tracker($this->dbWithRunning([], $statements))->heal();

        $skipped = array_values(array_filter($statements, static fn (array $s): bool => ($s[1]['status'] ?? null) === 'skipped'));
        self::assertCount(1, $skipped);
        self::assertStringContainsString("`status` = 'waiting'", $skipped[0][0]);
        self::assertSame('Maximum waiting time exceeded.', $skipped[0][1]['error']);
        $limit = new \DateTimeImmutable((string) $skipped[0][1]['limit'], new \DateTimeZone('UTC'));
        $expected = time() - 21600;
        self::assertEqualsWithDelta($expected, $limit->getTimestamp(), 2);
    }

    public function testStartAcquiresRunLockBeforeWritingRunning(): void
    {
        $order = [];
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturnCallback(function () use (&$order): bool {
            $order[] = 'acquire';
            return true;
        });
        $locks = $this->createMock(LockFactory::class);
        $locks->method('createLock')->willReturn($lock);
        $db = $this->createMock(Connection::class);
        $db->method('executeStatement')->willReturnCallback(function () use (&$order): int {
            $order[] = 'update';
            return 1;
        });

        $this->tracker($db, $locks)->start(self::RUN);

        self::assertSame(['acquire', 'update'], $order);
    }

    public function testStatusMapCastsIntsAndFormatsDatesAsIso(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAllAssociative')->willReturn([[
            'repository_id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            'id' => self::RUN,
            'status' => 'running',
            'step' => 'files',
            'step_current' => '2',
            'step_total' => '5',
            'queued_at' => '2026-11-18 03:10:00.000',
            'started_at' => '2026-11-18 03:12:00.000',
            'finished_at' => null,
            'error' => null,
        ]]);

        $map = $this->tracker($db)->statusMap();

        self::assertSame([
            'id' => self::RUN,
            'status' => 'running',
            'step' => 'files',
            'stepCurrent' => 2,
            'stepTotal' => 5,
            'queuedAt' => '2026-11-18T03:10:00.000+00:00',
            'startedAt' => '2026-11-18T03:12:00.000+00:00',
            'finishedAt' => null,
            'error' => null,
        ], $map['aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa']);
    }

    public function testStatusMapTruncatesError(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAllAssociative')->willReturn([[
            'repository_id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'id' => self::RUN, 'status' => 'failed', 'step' => null,
            'step_current' => null, 'step_total' => null, 'queued_at' => null, 'started_at' => null,
            'finished_at' => null, 'error' => str_repeat('x', 500),
        ]]);

        $map = $this->tracker($db)->statusMap();

        self::assertSame(300, mb_strlen($map['aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa']['error']));
        self::assertNull($map['aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa']['stepCurrent']);
    }

    public function testHealNeverThrows(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchFirstColumn')->willThrowException(new \RuntimeException('db down'));
        $db->method('executeStatement')->willThrowException(new \RuntimeException('db down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())->method('error');

        $this->tracker($db, null, $logger)->heal();

        self::addToAssertionCount(1);
    }

    public function testHealContinuesWithExpiredWaitingWhenAbortStepFails(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchFirstColumn')->willThrowException(new \RuntimeException('db down'));
        $calls = 0;
        $db->method('executeStatement')->willReturnCallback(function () use (&$calls): int {
            $calls++;
            return 0;
        });

        $this->tracker($db)->heal();

        self::assertSame(1, $calls);
    }
}
