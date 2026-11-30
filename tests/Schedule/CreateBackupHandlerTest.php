<?php declare(strict_types=1);
namespace MuckiFacilityPlugin\tests\Schedule;

use MuckiFacilityPlugin\BackupRun\BackupRunState;
use MuckiFacilityPlugin\BackupRun\BackupRunTracker;
use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\MessageQueue\Handler\CreateBackupHandler;
use MuckiFacilityPlugin\MessageQueue\Message\CreateBackupMessage;
use MuckiFacilityPlugin\Schedule\BackupExecution;
use MuckiFacilityPlugin\Schedule\DueScheduleDispatcher;
use MuckiFacilityPlugin\Schedule\Exception\BackupAlreadyRunningException;
use MuckiFacilityPlugin\Schedule\Exception\BackupRepositoryInactiveException;
use MuckiFacilityPlugin\Services\SettingsInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

final class CreateBackupHandlerTest extends TestCase
{
    private BackupExecution&MockObject $execution;
    private BackupRunTracker&MockObject $tracker;
    private MessageBusInterface&MockObject $bus;
    private SettingsInterface&MockObject $settings;
    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->execution = $this->createMock(BackupExecution::class);
        $this->tracker = $this->createMock(BackupRunTracker::class);
        $this->bus = $this->createMock(MessageBusInterface::class);
        $this->settings = $this->createMock(SettingsInterface::class);
        $this->settings->method('isEnabled')->willReturn(true);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    private function handler(): CreateBackupHandler
    {
        return new CreateBackupHandler($this->execution, $this->tracker, $this->bus, $this->settings, $this->logger);
    }

    private function state(BackupRunStatus $status, ?string $error = null): BackupRunState
    {
        return new BackupRunState($status, $error, new \DateTimeImmutable());
    }

    public function testInactiveRepositoryIsNotRedelivered(): void
    {
        $this->tracker->method('findRun')->willReturn($this->state(BackupRunStatus::WAITING));
        $this->execution->expects(self::once())->method('execute')->willThrowException(new BackupRepositoryInactiveException());
        $this->bus->expects(self::never())->method('dispatch');

        $this->handler()(new CreateBackupMessage('bb', 'run1'));
    }

    public function testFailedBackupIsNotRedelivered(): void
    {
        $this->tracker->method('findRun')->willReturn($this->state(BackupRunStatus::WAITING));
        $this->execution->method('execute')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects(self::once())->method('error');
        $this->bus->expects(self::never())->method('dispatch');

        $this->handler()(new CreateBackupMessage('bb', 'run1'));
    }

    public function testBusyLockRequeuesSameMessageWithDelay(): void
    {
        $message = new CreateBackupMessage('bb', 'run1');
        $this->tracker->expects(self::once())->method('heal');
        $this->tracker->method('findRun')->willReturn($this->state(BackupRunStatus::WAITING));
        $this->execution->method('execute')->willThrowException(new BackupAlreadyRunningException());
        $this->tracker->expects(self::once())->method('markWaitingForLock')->with('run1');
        $this->bus->expects(self::once())->method('dispatch')->with(
            self::identicalTo($message),
            self::callback(static function (array $stamps): bool {
                return 1 === count($stamps) && $stamps[0] instanceof DelayStamp && 30000 === $stamps[0]->getDelay();
            })
        )->willReturn(new Envelope($message));

        $this->handler()($message);
    }

    public function testExpiredRunIsDroppedAndNotified(): void
    {
        $this->tracker->method('findRun')->willReturn(
            $this->state(BackupRunStatus::SKIPPED, BackupRunTracker::WAIT_EXPIRED_ERROR)
        );
        $this->execution->expects(self::never())->method('execute');
        $this->execution->expects(self::once())->method('notifyWaitExpired')->with('bb');

        $this->handler()(new CreateBackupMessage('bb', 'run1'));
    }

    public function testMessageOfDeletedRunIsDropped(): void
    {
        $this->tracker->method('findRun')->willReturn(null);
        $this->execution->expects(self::never())->method('execute');
        $this->bus->expects(self::never())->method('dispatch');

        $this->handler()(new CreateBackupMessage('bb', 'run1'));
    }

    public function testAbortedRunIsDropped(): void
    {
        $this->tracker->method('findRun')->willReturn($this->state(BackupRunStatus::ABORTED));
        $this->execution->expects(self::never())->method('execute');
        $this->execution->expects(self::never())->method('notifyWaitExpired');

        $this->handler()(new CreateBackupMessage('bb', 'run1'));
    }

    public function testDisabledPluginSkipsRun(): void
    {
        $settings = $this->createMock(SettingsInterface::class);
        $settings->method('isEnabled')->willReturn(false);
        $this->tracker->method('findRun')->willReturn($this->state(BackupRunStatus::WAITING));
        $this->tracker->expects(self::once())->method('finish')
            ->with('run1', BackupRunStatus::SKIPPED, DueScheduleDispatcher::INACTIVE_PLUGIN_ERROR);
        $this->execution->expects(self::never())->method('execute');

        (new CreateBackupHandler($this->execution, $this->tracker, $this->bus, $settings, $this->logger))(
            new CreateBackupMessage('bb', 'run1')
        );
    }

    private function legacyMessage(): CreateBackupMessage
    {
        $reflection = new \ReflectionClass(CreateBackupMessage::class);
        $message = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('repositoryId')->setValue($message, 'bb');

        return $message;
    }

    public function testLegacyMessageGetsManualRunAndExecutes(): void
    {
        $this->tracker->expects(self::once())->method('create')->with('bb', BackupRunSource::MANUAL)->willReturn('run9');
        $this->tracker->method('findRun')->willReturn($this->state(BackupRunStatus::WAITING));
        $this->execution->expects(self::once())->method('execute')->with('bb', 'run9');

        $this->handler()($this->legacyMessage());
    }

    public function testLegacyMessageWithBusyLockRequeuesMessageWithCreatedRunId(): void
    {
        $this->tracker->method('create')->willReturn('run9');
        $this->tracker->method('findRun')->willReturn($this->state(BackupRunStatus::WAITING));
        $this->execution->method('execute')->willThrowException(new BackupAlreadyRunningException());
        $this->tracker->expects(self::once())->method('markWaitingForLock')->with('run9');
        $this->bus->expects(self::once())->method('dispatch')->with(
            self::callback(static fn (CreateBackupMessage $m): bool => 'bb' === $m->repositoryId && 'run9' === $m->runId),
            self::callback(static fn (array $stamps): bool => $stamps[0] instanceof DelayStamp && 30000 === $stamps[0]->getDelay())
        )->willReturn(new Envelope($this->legacyMessage()));

        $this->handler()($this->legacyMessage());
    }

    public function testLegacyMessageWithoutTrackingExecutesUntracked(): void
    {
        $this->tracker->method('create')->willReturn(null);
        $this->tracker->expects(self::never())->method('findRun');
        $this->execution->expects(self::once())->method('execute')->with('bb', null, false);

        $this->handler()($this->legacyMessage());
    }

    public function testMessageWithoutRunIdStillExecutes(): void
    {
        $this->execution->expects(self::once())->method('execute')->with('bb', null, false);

        $this->handler()(new CreateBackupMessage('bb'));
    }

    public function testRequeueFailureFinishesRunAsFailedAndLogs(): void
    {
        $this->tracker->method('findRun')->willReturn($this->state(BackupRunStatus::WAITING));
        $this->execution->method('execute')->willThrowException(new BackupAlreadyRunningException());
        $this->bus->method('dispatch')->willThrowException(new \RuntimeException('transport down'));
        $this->tracker->expects(self::once())->method('finish')->with(
            'run1',
            BackupRunStatus::FAILED,
            self::stringContains('transport down')
        );
        $this->logger->expects(self::once())->method('error');

        $this->handler()(new CreateBackupMessage('bb', 'run1'));
    }

    public function testMarkWaitingFailureFinishesRunAsFailed(): void
    {
        $this->tracker->method('findRun')->willReturn($this->state(BackupRunStatus::WAITING));
        $this->execution->method('execute')->willThrowException(new BackupAlreadyRunningException());
        $this->tracker->method('markWaitingForLock')->willThrowException(new \RuntimeException('db gone'));
        $this->bus->expects(self::never())->method('dispatch');
        $this->tracker->expects(self::once())->method('finish')->with('run1', BackupRunStatus::FAILED, self::stringContains('db gone'));

        $this->handler()(new CreateBackupMessage('bb', 'run1'));
    }
}
