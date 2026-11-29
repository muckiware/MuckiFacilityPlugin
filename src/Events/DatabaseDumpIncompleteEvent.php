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
namespace MuckiFacilityPlugin\Events;

use Shopware\Core\Content\Flow\Dispatching\Aware\ScalarValuesAware;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Event\EventData\EventDataCollection;
use Shopware\Core\Framework\Event\EventData\MailRecipientStruct;
use Shopware\Core\Framework\Event\EventData\ScalarValueType;
use Shopware\Core\Framework\Event\FlowEventAware;
use Shopware\Core\Framework\Event\MailAware;
use Symfony\Contracts\EventDispatcher\Event;

use MuckiFacilityPlugin\Entity\BackupRepositorySettings;
use MuckiFacilityPlugin\Entity\DumpReport;
use MuckiFacilityPlugin\Entity\SkippedDatabaseObject;

/**
 * Database dump completed, but invalid database objects were skipped. Flow Builder trigger.
 * Only labels are exposed, never definitions. getName()/getAvailableData() must not depend on
 * constructor state (BusinessEventCollector instantiates without constructor).
 */
class DatabaseDumpIncompleteEvent extends Event implements FlowEventAware, MailAware, ScalarValuesAware
{
    public const EVENT_NAME = 'mucki_facility.database_dump.incomplete';

    public function __construct(
        protected BackupRepositorySettings $backupSettings,
        protected DumpReport $report,
        protected Context $context
    ) {
    }

    public function getName(): string
    {
        return self::EVENT_NAME;
    }

    public static function getAvailableData(): EventDataCollection
    {
        return (new EventDataCollection())
            ->add('backupRepositoryId', new ScalarValueType(ScalarValueType::TYPE_STRING))
            ->add('backupRepositoryName', new ScalarValueType(ScalarValueType::TYPE_STRING))
            ->add('skippedCount', new ScalarValueType(ScalarValueType::TYPE_INT))
            ->add('skippedObjects', new ScalarValueType(ScalarValueType::TYPE_STRING))
            ->add('message', new ScalarValueType(ScalarValueType::TYPE_STRING));
    }

    /**
     * @return array<string, scalar|null>
     */
    public function getValues(): array
    {
        $labels = array_map(
            static fn (SkippedDatabaseObject $object): string => $object->label(),
            $this->report->getSkippedObjects()
        );

        return [
            'backupRepositoryId' => $this->getBackupRepositoryId(),
            'backupRepositoryName' => $this->backupSettings->hasName() ? $this->backupSettings->getName() : '',
            'skippedCount' => count($labels),
            'skippedObjects' => implode(PHP_EOL, $labels),
            'message' => implode(', ', $labels),
        ];
    }

    public function getBackupRepositoryId(): string
    {
        return $this->backupSettings->hasBackupRepositoryId() ? $this->backupSettings->getBackupRepositoryId() : '';
    }

    public function getBackupSettings(): BackupRepositorySettings
    {
        return $this->backupSettings;
    }

    public function getReport(): DumpReport
    {
        return $this->report;
    }

    public function getContext(): Context
    {
        return $this->context;
    }

    public function getMailStruct(): MailRecipientStruct
    {
        return new MailRecipientStruct([]);
    }

    public function getSalesChannelId(): ?string
    {
        return null;
    }
}
