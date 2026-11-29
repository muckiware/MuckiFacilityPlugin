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

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Flow\Dispatching\Aware\ScalarValuesAware;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Event\FlowEventAware;
use Shopware\Core\Framework\Event\MailAware;

use MuckiFacilityPlugin\Entity\BackupRepositorySettings;
use MuckiFacilityPlugin\Entity\DumpReport;
use MuckiFacilityPlugin\Entity\SkippedDatabaseObject;
use MuckiFacilityPlugin\Events\DatabaseDumpIncompleteEvent;

class DatabaseDumpIncompleteEventTest extends TestCase
{
    private function report(): DumpReport
    {
        return new DumpReport('shop', true, [
            new SkippedDatabaseObject(SkippedDatabaseObject::TYPE_VIEW, 'v_a', 1449, 'no definer', 'CREATE VIEW secret'),
            new SkippedDatabaseObject(SkippedDatabaseObject::TYPE_TRIGGER, 'trg', 1449, 'no definer', null, 'orders'),
        ], 'x.skipped-objects.sql');
    }

    public function testValues(): void
    {
        $settings = new BackupRepositorySettings();
        $settings->setBackupRepositoryId('repo-id');
        $settings->setName('Shop');

        $event = new DatabaseDumpIncompleteEvent($settings, $this->report(), Context::createDefaultContext());

        static::assertSame([
            'backupRepositoryId' => 'repo-id',
            'backupRepositoryName' => 'Shop',
            'skippedCount' => 2,
            'skippedObjects' => 'view v_a (1449)' . PHP_EOL . 'trigger trg on orders (1449)',
            'message' => 'view v_a (1449), trigger trg on orders (1449)',
        ], $event->getValues());
        static::assertStringNotContainsString('secret', json_encode($event->getValues()));
        static::assertInstanceOf(FlowEventAware::class, $event);
        static::assertInstanceOf(MailAware::class, $event);
        static::assertInstanceOf(ScalarValuesAware::class, $event);
        static::assertNull($event->getSalesChannelId());
    }

    public function testValuesWithoutRepository(): void
    {
        $event = new DatabaseDumpIncompleteEvent(new BackupRepositorySettings(), $this->report(), Context::createDefaultContext());

        static::assertSame('', $event->getValues()['backupRepositoryId']);
        static::assertSame('', $event->getValues()['backupRepositoryName']);
    }

    public function testNameWorksWithoutConstructor(): void
    {
        $event = (new \ReflectionClass(DatabaseDumpIncompleteEvent::class))->newInstanceWithoutConstructor();

        static::assertSame('mucki_facility.database_dump.incomplete', $event->getName());
    }

    public function testAvailableDataMatchesValues(): void
    {
        $event = new DatabaseDumpIncompleteEvent(new BackupRepositorySettings(), $this->report(), Context::createDefaultContext());

        static::assertSame(
            array_keys($event->getValues()),
            array_keys(DatabaseDumpIncompleteEvent::getAvailableData()->toArray())
        );
    }
}
