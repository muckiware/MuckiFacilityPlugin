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
namespace MuckiFacilityPlugin\MessageQueue\Handler;

use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

use MuckiFacilityPlugin\BackupRun\BackupRunTracker;
use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Core\Defaults as PluginDefaults;
use MuckiFacilityPlugin\MessageQueue\Message\CreateBackupMessage;
use MuckiFacilityPlugin\Schedule\BackupExecution;
use MuckiFacilityPlugin\Schedule\DueScheduleDispatcher;
use MuckiFacilityPlugin\Schedule\Exception\BackupAlreadyRunningException;
use MuckiFacilityPlugin\Schedule\Exception\BackupRepositoryInactiveException;
use MuckiFacilityPlugin\Services\Mirror\ErrorSanitizer;
use MuckiFacilityPlugin\Services\SettingsInterface;

#[AsMessageHandler]
final class CreateBackupHandler
{
    public function __construct(
        private readonly BackupExecution $execution,
        private readonly BackupRunTracker $runTracker,
        private readonly MessageBusInterface $messageBus,
        private readonly SettingsInterface $pluginSettings,
        private readonly LoggerInterface $logger
    ) {}

    /**
     * Never throws: a thrown exception would make the messenger retry the backup.
     */
    public function __invoke(CreateBackupMessage $message): void
    {
        try {
            $this->handle($message);
        } catch (\Throwable $e) {
            $this->logger->error('Backup message failed: '.ErrorSanitizer::sanitize($e), PluginDefaults::DEFAULT_LOGGER_CONFIG);
        }
    }

    private function handle(CreateBackupMessage $message): void
    {
        // old serialized messages may carry an uninitialized property
        $runId = $message->runId ?? null;
        if (null === $runId) {
            // legacy messages came from the admin start button
            $runId = $this->runTracker->create($message->repositoryId, BackupRunSource::MANUAL);
        }
        if (null === $runId) {
            $this->logger->warning('Backup run tracking unavailable, running untracked.', PluginDefaults::DEFAULT_LOGGER_CONFIG);
            $this->execute($message, null);

            return;
        }

        $this->runTracker->heal();
        if (!$this->isRunStillWaiting($message->repositoryId, $runId)) {
            return;
        }
        if (!$this->pluginSettings->isEnabled()) {
            $this->runTracker->finish($runId, BackupRunStatus::SKIPPED, DueScheduleDispatcher::INACTIVE_PLUGIN_ERROR);

            return;
        }

        $this->execute($message, $runId);
    }

    private function isRunStillWaiting(string $repositoryId, string $runId): bool
    {
        $state = $this->runTracker->findRun($runId);
        if (null === $state) {
            return false;
        }
        if (BackupRunStatus::SKIPPED === $state->status && BackupRunTracker::WAIT_EXPIRED_ERROR === $state->error) {
            $this->execution->notifyWaitExpired($repositoryId);

            return false;
        }

        return BackupRunStatus::WAITING === $state->status;
    }

    private function execute(CreateBackupMessage $message, ?string $runId): void
    {
        try {
            $this->executeBackup($message->repositoryId, $runId);
        } catch (BackupAlreadyRunningException) {
            $this->requeue($message, $runId);
        } catch (BackupRepositoryInactiveException) {
            // deactivated after the message was queued, retrying would not change anything
        } catch (\Throwable $e) {
            $this->logger->error(
                'Backup failed: '.ErrorSanitizer::sanitize($e),
                PluginDefaults::DEFAULT_LOGGER_CONFIG
            );
        }
    }

    private function executeBackup(string $repositoryId, ?string $runId): void
    {
        // create() already failed for an untracked run, execute() must not create an orphaned one
        $this->execution->execute($repositoryId, $runId, false);
    }

    private function requeue(CreateBackupMessage $message, ?string $runId): void
    {
        if (null === $runId) {
            $this->logger->warning('Untracked backup dropped, lock is busy.', PluginDefaults::DEFAULT_LOGGER_CONFIG);

            return;
        }
        try {
            $this->runTracker->markWaitingForLock($runId);
            if (($message->runId ?? null) !== $runId) {
                $message = new CreateBackupMessage($message->repositoryId, $runId);
            }
            $this->messageBus->dispatch($message, [new DelayStamp(BackupRunTracker::REQUEUE_DELAY_MS)]);
        } catch (\Throwable $e) {
            // without a requeued message the run would stay waiting and block manual starts
            $error = ErrorSanitizer::sanitize($e);
            $this->runTracker->finish($runId, BackupRunStatus::FAILED, $error);
            $this->logger->error('Backup requeue failed: '.$error, PluginDefaults::DEFAULT_LOGGER_CONFIG);
        }
    }
}
