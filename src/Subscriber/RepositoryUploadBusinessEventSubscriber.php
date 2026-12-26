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
namespace MuckiFacilityPlugin\Subscriber;

use MuckiFacilityPlugin\Events\BackupFailedEvent;
use MuckiFacilityPlugin\Events\BackupRuntimeDiscrepancyEvent;
use MuckiFacilityPlugin\Events\BackupStorageDiscrepancyEvent;
use MuckiFacilityPlugin\Events\BackupSucceededEvent;
use MuckiFacilityPlugin\Events\DatabaseDumpFailedEvent;
use MuckiFacilityPlugin\Events\DatabaseDumpIncompleteEvent;
use MuckiFacilityPlugin\Events\RepositoryUploadFailedEvent;
use MuckiFacilityPlugin\Events\RepositoryUploadSucceededEvent;
use Shopware\Core\Framework\Event\BusinessEventCollector;
use Shopware\Core\Framework\Event\BusinessEventCollectorEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Makes the repository upload events, the database dump failure/incomplete events, the backup result events
 * (succeeded / failed) and the backup discrepancy events selectable as triggers in the Flow Builder.
 */
class RepositoryUploadBusinessEventSubscriber implements EventSubscriberInterface
{
    public function __construct(protected BusinessEventCollector $collector)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            BusinessEventCollectorEvent::NAME => 'onCollect',
        ];
    }

    public function onCollect(BusinessEventCollectorEvent $event): void
    {
        $collection = $event->getCollection();

        foreach ([
            RepositoryUploadSucceededEvent::class,
            RepositoryUploadFailedEvent::class,
            DatabaseDumpFailedEvent::class,
            DatabaseDumpIncompleteEvent::class,
            BackupSucceededEvent::class,
            BackupFailedEvent::class,
            BackupRuntimeDiscrepancyEvent::class,
            BackupStorageDiscrepancyEvent::class,
        ] as $class) {
            $definition = $this->collector->define($class);
            if ($definition === null) {
                continue;
            }
            $collection->set($definition->getName(), $definition);
        }
    }
}
