<?php declare(strict_types=1);
/**
 * MuckiFacilityPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiFacility
 * @copyright  Copyright (c) 2024-2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 */
namespace MuckiFacilityPlugin\Subscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;

use MuckiFacilityPlugin\BackupRun\BackupRunTracker;
use MuckiFacilityPlugin\Core\BackupRunStep;
use MuckiFacilityPlugin\Events\AfterBackupCreatedEvent;
use MuckiFacilityPlugin\Events\BeforeBackupCreatedEvent;
use MuckiFacilityPlugin\Services\BackupCommandExecutor;
use MuckiFacilityPlugin\Services\Content\BackupRepository;

class BackupCommandSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly BackupCommandExecutor $backupCommandExecutor,
        private readonly BackupRunTracker $runTracker
    )
    {}

    public static function getSubscribedEvents(): array
    {
        return [
            BeforeBackupCreatedEvent::NAME => 'onBeforeBackupCreated',
            AfterBackupCreatedEvent::NAME => 'onAfterBackupCreated',
        ];
    }

    public function onBeforeBackupCreated(BeforeBackupCreatedEvent $event): void
    {
        $settings = $event->getBackupSettings();

        if (BackupRepository::isCommandConfigured($settings->getPreBackupCommandType(), $settings->getPreBackupCommand())) {
            $this->runTracker->step(BackupRunStep::PRE_COMMAND);
        }

        $this->backupCommandExecutor->execute(
            $settings->getPreBackupCommandType(),
            $settings->getPreBackupCommand(),
            $settings->isPreBackupFailOnError(),
            $settings->getPreBackupCommandArguments()
        );
    }

    public function onAfterBackupCreated(AfterBackupCreatedEvent $event): void
    {
        $settings = $event->getBackupSettings();

        if (BackupRepository::isCommandConfigured($settings->getPostBackupCommandType(), $settings->getPostBackupCommand())) {
            $this->runTracker->step(BackupRunStep::POST_COMMAND);
        }

        $this->backupCommandExecutor->execute(
            $settings->getPostBackupCommandType(),
            $settings->getPostBackupCommand(),
            $settings->isPostBackupFailOnError(),
            $settings->getPostBackupCommandArguments()
        );
    }
}
