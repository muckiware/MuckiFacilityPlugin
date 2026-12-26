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
namespace MuckiFacilityPlugin\tests\Events;

use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Entity\BackupDiscrepancy;
use MuckiFacilityPlugin\Events\AbstractBackupDiscrepancyEvent;
use MuckiFacilityPlugin\Events\BackupRuntimeDiscrepancyEvent;
use MuckiFacilityPlugin\Events\BackupStorageDiscrepancyEvent;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Flow\Dispatching\Aware\ScalarValuesAware;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Event\FlowEventAware;
use Shopware\Core\Framework\Event\MailAware;

final class BackupDiscrepancyEventTest extends TestCase
{
    public function testEventNamesDoNotNeedTheConstructor(): void
    {
        // BusinessEventCollector instantiates without constructor
        foreach ([
            BackupRuntimeDiscrepancyEvent::class => 'mucki_facility.backup.runtime_discrepancy',
            BackupStorageDiscrepancyEvent::class => 'mucki_facility.backup.storage_discrepancy',
        ] as $class => $name) {
            $event = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            self::assertSame($name, $event->getName());
            self::assertInstanceOf(FlowEventAware::class, $event);
            self::assertInstanceOf(MailAware::class, $event);
            self::assertInstanceOf(ScalarValuesAware::class, $event);
        }
    }

    public function testAvailableDataMatchesTheValues(): void
    {
        foreach ([$this->runtimeEvent(), $this->storageEvent()] as $event) {
            self::assertSame(array_keys($event::getAvailableData()->toArray()), array_keys($event->getValues()));
            foreach ($event->getValues() as $value) {
                self::assertIsString($value);
            }
        }
    }

    public function testRuntimeValues(): void
    {
        self::assertSame([
            'backupRepositoryId' => 'repo-id',
            'backupRepositoryName' => 'Daily backup',
            'status' => 'warning',
            'source' => 'schedule',
            'startedAt' => '2026-12-26T10:00:00+00:00',
            'finishedAt' => '2026-12-26T11:02:03+00:00',
            'previousStartedAt' => '2026-12-25T10:00:00+00:00',
            'discrepancyPercent' => '+6103.3',
            'threshold' => '75',
            'previousValue' => '60000',
            'currentValue' => '3722000',
            'previousValueFormatted' => '00:01:00',
            'currentValueFormatted' => '01:02:02',
        ], $this->runtimeEvent()->getValues());
    }

    public function testStorageValuesAreFormattedAsSize(): void
    {
        $values = $this->storageEvent()->getValues();

        self::assertSame('328710', $values['previousValue']);
        self::assertSame('328.71kB', $values['previousValueFormatted']);
        self::assertSame('32.00kB', $values['currentValueFormatted']);
        self::assertSame('-90.3', $values['discrepancyPercent']);
        self::assertSame('', $values['source']);
    }

    public function testRuntimeLongerThanADayKeepsTheHours(): void
    {
        $event = new BackupRuntimeDiscrepancyEvent($this->discrepancy(1_000, 90_061_000), Context::createDefaultContext());

        self::assertSame('25:01:01', $event->getValues()['currentValueFormatted']);
    }

    private function runtimeEvent(): AbstractBackupDiscrepancyEvent
    {
        return new BackupRuntimeDiscrepancyEvent($this->discrepancy(60_000, 3_722_000), Context::createDefaultContext());
    }

    private function storageEvent(): AbstractBackupDiscrepancyEvent
    {
        return new BackupStorageDiscrepancyEvent($this->discrepancy(328_710, 32_000, null), Context::createDefaultContext());
    }

    private function discrepancy(int $previous, int $current, ?BackupRunSource $source = BackupRunSource::SCHEDULE): BackupDiscrepancy
    {
        return new BackupDiscrepancy(
            'repo-id',
            'Daily backup',
            BackupRunStatus::WARNING,
            $source,
            new \DateTimeImmutable('2026-12-26T10:00:00+00:00'),
            new \DateTimeImmutable('2026-12-26T11:02:03+00:00'),
            new \DateTimeImmutable('2026-12-25T10:00:00+00:00'),
            $previous,
            $current,
            75
        );
    }
}
