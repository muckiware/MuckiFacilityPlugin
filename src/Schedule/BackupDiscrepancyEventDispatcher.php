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
namespace MuckiFacilityPlugin\Schedule;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use MuckiFacilityPlugin\BackupRun\BackupRunComparison;
use MuckiFacilityPlugin\BackupRun\BackupRunComparisonReader;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Core\Defaults as PluginDefaults;
use MuckiFacilityPlugin\Entity\BackupDiscrepancy;
use MuckiFacilityPlugin\Events\AbstractBackupDiscrepancyEvent;
use MuckiFacilityPlugin\Events\BackupRuntimeDiscrepancyEvent;
use MuckiFacilityPlugin\Events\BackupStorageDiscrepancyEvent;
use MuckiFacilityPlugin\Services\SettingsInterface as PluginSettings;

/**
 * Compares a finished backup with the previous one and dispatches one event each for runtime and snapshot size when
 * the change (up or down) is above the threshold. Never throws, a failing flow must not touch the backup result.
 */
class BackupDiscrepancyEventDispatcher
{
    public function __construct(
        protected EventDispatcherInterface $eventDispatcher,
        protected BackupRunComparisonReader $comparisonReader,
        protected PluginSettings $pluginSettings,
        protected LoggerInterface $logger
    ) {
    }

    public function dispatch(string $repositoryId, string $repositoryName, BackupRunStatus $status, ?string $runId): void
    {
        if ($runId === null || !in_array($status, [BackupRunStatus::SUCCEEDED, BackupRunStatus::WARNING], true)) {
            return;
        }
        try {
            $comparison = $this->comparisonReader->read($repositoryId, $runId);
            if ($comparison === null) {
                return;
            }
            $create = static fn (int $previous, int $current, int $threshold): BackupDiscrepancy => new BackupDiscrepancy(
                $repositoryId,
                $repositoryName,
                $status,
                $comparison->source,
                $comparison->startedAt,
                $comparison->finishedAt,
                $comparison->previousStartedAt,
                $previous,
                $current,
                $threshold
            );
            $this->dispatchRuntime($comparison, $create);
            $this->dispatchStorage($comparison, $create);
        } catch (\Throwable $e) {
            $this->logFailure($e);
        }
    }

    /**
     * @param \Closure(int, int, int): BackupDiscrepancy $create
     */
    protected function dispatchRuntime(BackupRunComparison $comparison, \Closure $create): void
    {
        $discrepancy = $create(
            $comparison->previousDurationMs,
            $comparison->currentDurationMs,
            $comparison->runtimeThreshold ?? $this->pluginSettings->getRuntimeDiscrepancyThreshold()
        );
        if ($discrepancy->exceedsThreshold()) {
            $this->dispatchEvent(new BackupRuntimeDiscrepancyEvent($discrepancy, Context::createDefaultContext()));
        }
    }

    /**
     * @param \Closure(int, int, int): BackupDiscrepancy $create
     */
    protected function dispatchStorage(BackupRunComparison $comparison, \Closure $create): void
    {
        if ($comparison->previousSnapshotBytes === null || $comparison->currentSnapshotBytes === null) {
            return;
        }
        $discrepancy = $create(
            $comparison->previousSnapshotBytes,
            $comparison->currentSnapshotBytes,
            $comparison->storageThreshold ?? $this->pluginSettings->getStorageDiscrepancyThreshold()
        );
        if ($discrepancy->exceedsThreshold()) {
            $this->dispatchEvent(new BackupStorageDiscrepancyEvent($discrepancy, Context::createDefaultContext()));
        }
    }

    protected function dispatchEvent(AbstractBackupDiscrepancyEvent $event): void
    {
        try {
            $this->eventDispatcher->dispatch($event, $event->getName());
        } catch (\Throwable $e) {
            $this->logFailure($e);
        }
    }

    protected function logFailure(\Throwable $e): void
    {
        $this->logger->error('Backup discrepancy event could not be dispatched: ' . $e->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
    }
}
