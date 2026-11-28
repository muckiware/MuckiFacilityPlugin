<?php declare(strict_types=1);
namespace MuckiFacilityPlugin\tests\Schedule;

use MuckiFacilityPlugin\Commands\BackupCreate;
use MuckiFacilityPlugin\BackupRun\BackupRunTracker;
use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Schedule\BackupExecution;
use MuckiFacilityPlugin\Schedule\Exception\BackupAlreadyRunningException;
use MuckiFacilityPlugin\Services\Backup;
use MuckiFacilityPlugin\Services\CliOutput;
use MuckiFacilityPlugin\Services\Helper;
use MuckiFacilityPlugin\Services\SettingsInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class BackupCreateCommandTest extends TestCase
{
    public function testReturnsFailureWhenSharedExecutionFails(): void
    {
        $settings=$this->createMock(SettingsInterface::class); $settings->method('isEnabled')->willReturn(true);
        $execution=$this->createMock(BackupExecution::class); $execution->method('execute')->willThrowException(new \RuntimeException('backup failed'));
        $command=new BackupCreate($this->createMock(LoggerInterface::class),$settings,$this->createMock(Backup::class),$execution,$this->createMock(Helper::class),new CliOutput(),$this->createMock(BackupRunTracker::class));
        $tester=new CommandTester($command);
        self::assertSame(Command::FAILURE,$tester->execute(['backupRepositoryId'=>Uuid::randomHex()]));
        self::assertStringContainsString('backup failed',$tester->getDisplay());
    }

    public function testCliCreatesCliRunAndSkipsOnBusyLock(): void
    {
        $repoId = Uuid::randomHex();
        $settings = $this->createMock(SettingsInterface::class); $settings->method('isEnabled')->willReturn(true);
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->expects(self::once())->method('create')->with($repoId, BackupRunSource::CLI)->willReturn('run-id');
        $tracker->expects(self::once())->method('finish')
            ->with('run-id', BackupRunStatus::SKIPPED, 'Another backup is already running.');
        $execution = $this->createMock(BackupExecution::class);
        $execution->expects(self::once())->method('execute')->with($repoId, 'run-id')
            ->willThrowException(new BackupAlreadyRunningException());
        $command = new BackupCreate($this->createMock(LoggerInterface::class), $settings, $this->createMock(Backup::class), $execution, $this->createMock(Helper::class), new CliOutput(), $tracker);
        $tester = new CommandTester($command);

        self::assertSame(Command::FAILURE, $tester->execute(['backupRepositoryId' => $repoId]));
        self::assertStringContainsString('Another backup is already running.', $tester->getDisplay());
    }

    public function testCliWithoutTrackingExecutesWithoutCreatingSecondRun(): void
    {
        $repoId = Uuid::randomHex();
        $settings = $this->createMock(SettingsInterface::class); $settings->method('isEnabled')->willReturn(true);
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->method('create')->willReturn(null);
        $execution = $this->createMock(BackupExecution::class);
        $execution->expects(self::once())->method('execute')->with($repoId, null, false);
        $backup = $this->createMock(Backup::class);
        $backup->method('getAllResults')->willReturn([]);
        $command = new BackupCreate($this->createMock(LoggerInterface::class), $settings, $backup, $execution, $this->createMock(Helper::class), new CliOutput(), $tracker);

        self::assertSame(Command::SUCCESS, (new CommandTester($command))->execute(['backupRepositoryId' => $repoId]));
    }

    public function testCliOtherFailureDoesNotFinishRunAgain(): void
    {
        $settings = $this->createMock(SettingsInterface::class); $settings->method('isEnabled')->willReturn(true);
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->method('create')->willReturn('run-id');
        $tracker->expects(self::never())->method('finish');
        $execution = $this->createMock(BackupExecution::class);
        $execution->method('execute')->willThrowException(new \RuntimeException('boom'));
        $command = new BackupCreate($this->createMock(LoggerInterface::class), $settings, $this->createMock(Backup::class), $execution, $this->createMock(Helper::class), new CliOutput(), $tracker);

        self::assertSame(Command::FAILURE, (new CommandTester($command))->execute(['backupRepositoryId' => Uuid::randomHex()]));
    }
}
