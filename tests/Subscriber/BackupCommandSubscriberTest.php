<?php declare(strict_types=1);
namespace MuckiFacilityPlugin\tests\Subscriber;

use MuckiFacilityPlugin\BackupRun\BackupRunTracker;
use MuckiFacilityPlugin\Core\BackupRunStep;
use MuckiFacilityPlugin\Entity\BackupRepositorySettings;
use MuckiFacilityPlugin\Events\AfterBackupCreatedEvent;
use MuckiFacilityPlugin\Events\BeforeBackupCreatedEvent;
use MuckiFacilityPlugin\Services\BackupCommandExecutor;
use MuckiFacilityPlugin\Subscriber\BackupCommandSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

class BackupCommandSubscriberTest extends TestCase
{
    public function testConfiguredCommandsAreExecutedForBackupLifecycleEvents(): void
    {
        $settings = new BackupRepositorySettings();
        $settings->setPreBackupCommandType('batch');
        $settings->setPreBackupCommand('/hooks/pre.sh');
        $settings->setPreBackupCommandArguments('/var/www/html --mode fast');
        $settings->setPreBackupFailOnError(true);
        $settings->setPostBackupCommandType('php');
        $settings->setPostBackupCommand('cache:clear');
        $settings->setPostBackupCommandArguments('ignored for php');
        $settings->setPostBackupFailOnError(false);

        $calls = [];
        $executor = $this->createMock(BackupCommandExecutor::class);
        $executor->expects(static::exactly(2))
            ->method('execute')
            ->willReturnCallback(static function (string $type, string $command, bool $failOnError, string $arguments) use (&$calls): void {
                $calls[] = [$type, $command, $failOnError, $arguments];
            });

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new BackupCommandSubscriber($executor, $this->createMock(BackupRunTracker::class)));

        $dispatcher->dispatch(new BeforeBackupCreatedEvent($settings), BeforeBackupCreatedEvent::NAME);
        $dispatcher->dispatch(new AfterBackupCreatedEvent($settings, []), AfterBackupCreatedEvent::NAME);

        static::assertSame([
            ['batch', '/hooks/pre.sh', true, '/var/www/html --mode fast'],
            ['php', 'cache:clear', false, 'ignored for php'],
        ], $calls);
    }

    public function testPreCommandStepOnlyWhenConfigured(): void
    {
        $calls = [];
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->method('step')->willReturnCallback(static function (BackupRunStep $step) use (&$calls): void {
            $calls[] = 'step:' . $step->value;
        });
        $executor = $this->createMock(BackupCommandExecutor::class);
        $executor->method('execute')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'execute';
        });
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new BackupCommandSubscriber($executor, $tracker));

        $dispatcher->dispatch(new BeforeBackupCreatedEvent(new BackupRepositorySettings()), BeforeBackupCreatedEvent::NAME);
        static::assertSame(['execute'], $calls, 'no command configured: no step');

        $calls = [];
        $settings = new BackupRepositorySettings();
        $settings->setPreBackupCommandType('php');
        $settings->setPreBackupCommand('cache:clear');
        $dispatcher->dispatch(new BeforeBackupCreatedEvent($settings), BeforeBackupCreatedEvent::NAME);
        static::assertSame(['step:pre_command', 'execute'], $calls);
    }

    public function testPostCommandStepOnlyWhenConfigured(): void
    {
        $calls = [];
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->method('step')->willReturnCallback(static function (BackupRunStep $step) use (&$calls): void {
            $calls[] = 'step:' . $step->value;
        });
        $executor = $this->createMock(BackupCommandExecutor::class);
        $executor->method('execute')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'execute';
        });
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new BackupCommandSubscriber($executor, $tracker));

        $dispatcher->dispatch(new AfterBackupCreatedEvent(new BackupRepositorySettings(), []), AfterBackupCreatedEvent::NAME);
        static::assertSame(['execute'], $calls);

        $calls = [];
        $settings = new BackupRepositorySettings();
        $settings->setPostBackupCommandType('batch');
        $settings->setPostBackupCommand('/hooks/post.sh');
        $dispatcher->dispatch(new AfterBackupCreatedEvent($settings, []), AfterBackupCreatedEvent::NAME);
        static::assertSame(['step:post_command', 'execute'], $calls);
    }
}
