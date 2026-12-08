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

use MuckiFacilityPlugin\Entity\BackupResult;

/**
 * Base for the Flow Builder events at the end of a backup run.
 * getName()/getAvailableData() must not depend on constructor state
 * (BusinessEventCollector instantiates without constructor).
 */
abstract class AbstractBackupResultEvent extends Event implements FlowEventAware, MailAware, ScalarValuesAware
{
    public function __construct(
        protected BackupResult $result,
        protected Context $context
    ) {
    }

    public static function getAvailableData(): EventDataCollection
    {
        $collection = new EventDataCollection();
        foreach (['backupRepositoryId', 'backupRepositoryName', 'status', 'source', 'startedAt', 'finishedAt', 'message', 'summary'] as $key) {
            $collection->add($key, new ScalarValueType(ScalarValueType::TYPE_STRING));
        }

        return $collection;
    }

    /**
     * @return array<string, string>
     */
    public function getValues(): array
    {
        return [
            'backupRepositoryId' => $this->result->backupRepositoryId,
            'backupRepositoryName' => $this->result->backupRepositoryName,
            'status' => $this->result->status->value,
            'source' => $this->result->source->value ?? '',
            'startedAt' => $this->result->startedAt->format(\DATE_ATOM),
            'finishedAt' => $this->result->finishedAt->format(\DATE_ATOM),
            'message' => $this->result->message ?? '',
            'summary' => $this->result->summary,
        ];
    }

    public function getResult(): BackupResult
    {
        return $this->result;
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
