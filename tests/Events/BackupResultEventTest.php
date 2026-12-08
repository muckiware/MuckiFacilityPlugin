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
use MuckiFacilityPlugin\Entity\BackupResult;
use MuckiFacilityPlugin\Events\BackupFailedEvent;
use MuckiFacilityPlugin\Events\BackupSucceededEvent;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Flow\Dispatching\Aware\ScalarValuesAware;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Event\FlowEventAware;
use Shopware\Core\Framework\Event\MailAware;

class BackupResultEventTest extends TestCase
{
    private const KEYS = [
        'backupRepositoryId', 'backupRepositoryName', 'status', 'source',
        'startedAt', 'finishedAt', 'message', 'summary',
    ];

    private function backupResult(?BackupRunSource $source = BackupRunSource::SCHEDULE, ?string $message = 'dump incomplete', string $summary = "line 1\nline 2"): BackupResult
    {
        return new BackupResult(
            'repo-id',
            'Daily backup',
            BackupRunStatus::WARNING,
            $source,
            new \DateTimeImmutable('2026-12-08T10:00:00+00:00'),
            new \DateTimeImmutable('2026-12-08T10:05:00+00:00'),
            $message,
            $summary
        );
    }

    public function testEventNames(): void
    {
        static::assertSame('mucki_facility.backup.succeeded', BackupSucceededEvent::EVENT_NAME);
        static::assertSame('mucki_facility.backup.failed', BackupFailedEvent::EVENT_NAME);

        // BusinessEventCollector instantiates without constructor
        $succeeded = (new \ReflectionClass(BackupSucceededEvent::class))->newInstanceWithoutConstructor();
        $failed = (new \ReflectionClass(BackupFailedEvent::class))->newInstanceWithoutConstructor();
        static::assertSame(BackupSucceededEvent::EVENT_NAME, $succeeded->getName());
        static::assertSame(BackupFailedEvent::EVENT_NAME, $failed->getName());
    }

    public function testAvailableDataMatchesValueKeys(): void
    {
        $event = new BackupFailedEvent($this->backupResult(), Context::createDefaultContext());

        static::assertSame(self::KEYS, array_keys(BackupFailedEvent::getAvailableData()->toArray()));
        static::assertSame(self::KEYS, array_keys($event->getValues()));
    }

    public function testValues(): void
    {
        $values = (new BackupFailedEvent($this->backupResult(), Context::createDefaultContext()))->getValues();

        static::assertSame('repo-id', $values['backupRepositoryId']);
        static::assertSame('Daily backup', $values['backupRepositoryName']);
        static::assertSame('warning', $values['status']);
        static::assertSame('schedule', $values['source']);
        static::assertSame('2026-12-08T10:00:00+00:00', $values['startedAt']);
        static::assertSame('2026-12-08T10:05:00+00:00', $values['finishedAt']);
        static::assertSame('dump incomplete', $values['message']);
        static::assertSame("line 1\nline 2", $values['summary']);
    }

    public function testNullSourceAndMessageBecomeEmptyStrings(): void
    {
        $values = (new BackupSucceededEvent($this->backupResult(null, null, ''), Context::createDefaultContext()))->getValues();

        static::assertSame('', $values['source']);
        static::assertSame('', $values['message']);
        static::assertSame('', $values['summary']);
    }

    public function testMailStructIsEmptyAndNoSalesChannel(): void
    {
        $result = $this->backupResult();
        $event = new BackupSucceededEvent($result, Context::createDefaultContext());

        static::assertInstanceOf(FlowEventAware::class, $event);
        static::assertInstanceOf(MailAware::class, $event);
        static::assertInstanceOf(ScalarValuesAware::class, $event);
        static::assertSame([], $event->getMailStruct()->getRecipients());
        static::assertNull($event->getSalesChannelId());
        static::assertSame($result, $event->getResult());
    }
}
