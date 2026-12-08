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

use MuckiFacilityPlugin\BackupRun\BackupRunTracker;
use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Core\Defaults as PluginDefaults;
use MuckiFacilityPlugin\Entity\BackupResult;
use MuckiFacilityPlugin\Events\AbstractBackupResultEvent;
use MuckiFacilityPlugin\Events\BackupFailedEvent;
use MuckiFacilityPlugin\Events\BackupSucceededEvent;

/**
 * Dispatches the Flow Builder events at the end of a backup run: succeeded, or failed for `failed` and `warning`
 * (incomplete database dump). Other states (skipped, aborted, ...) send nothing. Never throws, a failing flow or
 * mail transport must not touch the backup result.
 */
class BackupResultEventDispatcher
{
    public function __construct(
        protected EventDispatcherInterface $eventDispatcher,
        protected BackupRunTracker $tracker,
        protected LoggerInterface $logger
    ) {
    }

    public function dispatch(
        string $repositoryId,
        string $repositoryName,
        BackupRunStatus $status,
        ?string $runId,
        \DateTimeImmutable $startedAt,
        ?string $message,
        string $summary
    ): void {
        try {
            $result = new BackupResult(
                $repositoryId,
                $repositoryName,
                $status,
                $this->sourceOf($runId),
                $startedAt,
                new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
                $message,
                $summary
            );
            $event = $this->createEvent($result);
            if ($event === null) {
                return;
            }
            $this->eventDispatcher->dispatch($event, $event->getName());
        } catch (\Throwable $e) {
            $this->logger->error('Backup result event could not be dispatched: ' . $e->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
        }
    }

    protected function createEvent(BackupResult $result): ?AbstractBackupResultEvent
    {
        $context = Context::createDefaultContext();

        return match ($result->status) {
            BackupRunStatus::SUCCEEDED => new BackupSucceededEvent($result, $context),
            BackupRunStatus::WARNING, BackupRunStatus::FAILED => new BackupFailedEvent($result, $context),
            default => null,
        };
    }

    protected function sourceOf(?string $runId): ?BackupRunSource
    {
        if ($runId === null) {
            return null;
        }
        try {
            return $this->tracker->findRun($runId)?->source;
        } catch (\Throwable) {
            return null;
        }
    }
}
