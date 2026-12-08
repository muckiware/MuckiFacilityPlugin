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
namespace MuckiFacilityPlugin\tests\Schedule;

use MuckiFacilityPlugin\BackupRun\BackupRunState;
use MuckiFacilityPlugin\BackupRun\BackupRunTracker;
use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Events\AbstractBackupResultEvent;
use MuckiFacilityPlugin\Events\BackupFailedEvent;
use MuckiFacilityPlugin\Events\BackupSucceededEvent;
use MuckiFacilityPlugin\Schedule\BackupResultEventDispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class BackupResultEventDispatcherTest extends TestCase
{
    /**
     * @var array<int, array{0: object, 1: ?string}>
     */
    private array $dispatched = [];

    private function eventDispatcher(?\Throwable $failure = null): EventDispatcherInterface
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $event, ?string $name = null) use ($failure): object {
            if ($failure !== null) {
                throw $failure;
            }
            $this->dispatched[] = [$event, $name];

            return $event;
        });

        return $dispatcher;
    }

    private function tracker(?BackupRunSource $source = BackupRunSource::MANUAL): BackupRunTracker
    {
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->method('findRun')->willReturn(
            new BackupRunState(BackupRunStatus::SUCCEEDED, null, new \DateTimeImmutable(), $source)
        );

        return $tracker;
    }

    private function dispatch(BackupResultEventDispatcher $dispatcher, BackupRunStatus $status, ?string $runId = 'run-id'): void
    {
        $dispatcher->dispatch(
            'repo-id',
            'Daily backup',
            $status,
            $runId,
            new \DateTimeImmutable('2026-12-08T10:00:00+00:00'),
            $status === BackupRunStatus::SUCCEEDED ? null : 'boom',
            'the summary'
        );
    }

    private function onlyEvent(): AbstractBackupResultEvent
    {
        self::assertCount(1, $this->dispatched);
        $event = $this->dispatched[0][0];
        self::assertInstanceOf(AbstractBackupResultEvent::class, $event);
        self::assertSame($event->getName(), $this->dispatched[0][1]);

        return $event;
    }

    public function testSucceededDispatchesSucceededEvent(): void
    {
        $this->dispatch(new BackupResultEventDispatcher($this->eventDispatcher(), $this->tracker(), $this->createMock(LoggerInterface::class)), BackupRunStatus::SUCCEEDED);

        $event = $this->onlyEvent();
        self::assertInstanceOf(BackupSucceededEvent::class, $event);
        self::assertSame(BackupSucceededEvent::EVENT_NAME, $this->dispatched[0][1]);
        $values = $event->getValues();
        self::assertSame('succeeded', $values['status']);
        self::assertSame('repo-id', $values['backupRepositoryId']);
        self::assertSame('Daily backup', $values['backupRepositoryName']);
        self::assertSame('2026-12-08T10:00:00+00:00', $values['startedAt']);
        self::assertSame('', $values['message']);
        self::assertSame('the summary', $values['summary']);
        self::assertGreaterThanOrEqual(new \DateTimeImmutable('2026-12-08T10:00:00+00:00'), $event->getResult()->finishedAt);
        self::assertSame('UTC', $event->getResult()->finishedAt->getTimezone()->getName());
    }

    public function testWarningDispatchesFailedEvent(): void
    {
        $this->dispatch(new BackupResultEventDispatcher($this->eventDispatcher(), $this->tracker(), $this->createMock(LoggerInterface::class)), BackupRunStatus::WARNING);

        $event = $this->onlyEvent();
        self::assertInstanceOf(BackupFailedEvent::class, $event);
        self::assertSame(BackupFailedEvent::EVENT_NAME, $this->dispatched[0][1]);
        self::assertSame('warning', $event->getValues()['status']);
        self::assertSame('boom', $event->getValues()['message']);
    }

    public function testFailedDispatchesFailedEvent(): void
    {
        $this->dispatch(new BackupResultEventDispatcher($this->eventDispatcher(), $this->tracker(), $this->createMock(LoggerInterface::class)), BackupRunStatus::FAILED);

        $event = $this->onlyEvent();
        self::assertInstanceOf(BackupFailedEvent::class, $event);
        self::assertSame('failed', $event->getValues()['status']);
    }

    /**
     * @return array<string, array{0: BackupRunStatus}>
     */
    public static function silentStatuses(): array
    {
        return [
            'skipped' => [BackupRunStatus::SKIPPED],
            'aborted' => [BackupRunStatus::ABORTED],
            'waiting' => [BackupRunStatus::WAITING],
            'running' => [BackupRunStatus::RUNNING],
        ];
    }

    #[DataProvider('silentStatuses')]
    public function testSilentStatusesDispatchNothing(BackupRunStatus $status): void
    {
        $this->dispatch(new BackupResultEventDispatcher($this->eventDispatcher(), $this->tracker(), $this->createMock(LoggerInterface::class)), $status);

        self::assertSame([], $this->dispatched);
    }

    public function testSourceComesFromRun(): void
    {
        $this->dispatch(new BackupResultEventDispatcher($this->eventDispatcher(), $this->tracker(BackupRunSource::SCHEDULE), $this->createMock(LoggerInterface::class)), BackupRunStatus::SUCCEEDED);

        self::assertSame('schedule', $this->onlyEvent()->getValues()['source']);
    }

    public function testMissingRunIdLeavesSourceEmpty(): void
    {
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::never())->method('findRun');

        $this->dispatch(new BackupResultEventDispatcher($this->eventDispatcher(), $tracker, $this->createMock(LoggerInterface::class)), BackupRunStatus::FAILED, null);

        self::assertSame('', $this->onlyEvent()->getValues()['source']);
    }

    public function testFindRunFailureLeavesSourceEmpty(): void
    {
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->method('findRun')->willThrowException(new \RuntimeException('db gone'));

        $this->dispatch(new BackupResultEventDispatcher($this->eventDispatcher(), $tracker, $this->createMock(LoggerInterface::class)), BackupRunStatus::FAILED);

        self::assertSame('', $this->onlyEvent()->getValues()['source']);
    }

    public function testDispatchFailureIsLoggedAndSwallowed(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('mail transport down'));

        $this->dispatch(
            new BackupResultEventDispatcher($this->eventDispatcher(new \RuntimeException('mail transport down')), $this->tracker(), $logger),
            BackupRunStatus::FAILED
        );

        self::assertSame([], $this->dispatched);
    }
}
