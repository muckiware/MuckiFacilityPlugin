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

use MuckiFacilityPlugin\Entity\BackupDiscrepancy;

/**
 * Base for the Flow Builder events of a backup that differs from the previous one by more than the threshold.
 * getName()/getAvailableData() must not depend on constructor state
 * (BusinessEventCollector instantiates without constructor).
 */
abstract class AbstractBackupDiscrepancyEvent extends Event implements FlowEventAware, MailAware, ScalarValuesAware
{
    public function __construct(
        protected BackupDiscrepancy $discrepancy,
        protected Context $context
    ) {
    }

    public static function getAvailableData(): EventDataCollection
    {
        $collection = new EventDataCollection();
        foreach ([
            'backupRepositoryId', 'backupRepositoryName', 'status', 'source', 'startedAt', 'finishedAt', 'previousStartedAt',
            'discrepancyPercent', 'threshold', 'previousValue', 'currentValue', 'previousValueFormatted', 'currentValueFormatted',
        ] as $key) {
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
            'backupRepositoryId' => $this->discrepancy->backupRepositoryId,
            'backupRepositoryName' => $this->discrepancy->backupRepositoryName,
            'status' => $this->discrepancy->status->value,
            'source' => $this->discrepancy->source->value ?? '',
            'startedAt' => $this->discrepancy->startedAt->format(\DATE_ATOM),
            'finishedAt' => $this->discrepancy->finishedAt->format(\DATE_ATOM),
            'previousStartedAt' => $this->discrepancy->previousStartedAt->format(\DATE_ATOM),
            'discrepancyPercent' => sprintf('%+.1F', $this->discrepancy->percent() ?? 0.0),
            'threshold' => (string) $this->discrepancy->threshold,
            'previousValue' => (string) $this->discrepancy->previousValue,
            'currentValue' => (string) $this->discrepancy->currentValue,
            'previousValueFormatted' => $this->format($this->discrepancy->previousValue),
            'currentValueFormatted' => $this->format($this->discrepancy->currentValue),
        ];
    }

    abstract protected function format(int $value): string;

    public function getDiscrepancy(): BackupDiscrepancy
    {
        return $this->discrepancy;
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
