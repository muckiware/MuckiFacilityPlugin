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
namespace MuckiFacilityPlugin\tests\Schedule;

use MuckiFacilityPlugin\BackupRun\BackupRunComparison;
use MuckiFacilityPlugin\BackupRun\BackupRunComparisonReader;
use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Events\AbstractBackupDiscrepancyEvent;
use MuckiFacilityPlugin\Events\BackupRuntimeDiscrepancyEvent;
use MuckiFacilityPlugin\Events\BackupStorageDiscrepancyEvent;
use MuckiFacilityPlugin\Schedule\BackupDiscrepancyEventDispatcher;
use MuckiFacilityPlugin\Services\SettingsInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class BackupDiscrepancyEventDispatcherTest extends TestCase
{
    /**
     * @var array<string, AbstractBackupDiscrepancyEvent>
     */
    private array $events = [];

    /**
     * @return array<string, array{0: int, 1: int, 2: int, 3: ?string}>
     */
    public static function runtimes(): array
    {
        return [
            'longer than the threshold' => [10_000, 17_600, 75, '+76.0'],
            'exactly the threshold' => [10_000, 17_500, 75, null],
            'below the threshold' => [10_000, 17_400, 75, null],
            'much shorter' => [10_000, 2_000, 75, '-80.0'],
            'unchanged with threshold 0' => [10_000, 10_000, 0, null],
            'every change with threshold 0' => [10_000, 10_100, 0, '+1.0'],
            'nothing to compare with' => [0, 5_000, 75, null],
        ];
    }

    #[DataProvider('runtimes')]
    public function testRuntimeEventIsDispatchedAboveTheThresholdInBothDirections(int $previous, int $current, int $threshold, ?string $percent): void
    {
        $this->dispatch($this->comparison(previousMs: $previous, currentMs: $current), runtime: $threshold);

        self::assertSame($percent, ($this->events[BackupRuntimeDiscrepancyEvent::EVENT_NAME] ?? null)?->getValues()['discrepancyPercent']);
        self::assertArrayNotHasKey(BackupStorageDiscrepancyEvent::EVENT_NAME, $this->events);
    }

    /**
     * @return array<string, array{0: ?int, 1: ?int, 2: ?string}>
     */
    public static function sizes(): array
    {
        return [
            'larger' => [1_000_000, 2_000_000, '+100.0'],
            'smaller' => [1_000_000, 200_000, '-80.0'],
            'empty now' => [1_000_000, 0, '-100.0'],
            'small change' => [1_000_000, 1_100_000, null],
            'previous size unknown' => [null, 2_000_000, null],
            'current size unknown' => [1_000_000, null, null],
            'previous size zero' => [0, 2_000_000, null],
        ];
    }

    #[DataProvider('sizes')]
    public function testStorageEventComparesTheSnapshotSize(?int $previous, ?int $current, ?string $percent): void
    {
        $this->dispatch($this->comparison(previousBytes: $previous, currentBytes: $current));

        self::assertSame($percent, ($this->events[BackupStorageDiscrepancyEvent::EVENT_NAME] ?? null)?->getValues()['discrepancyPercent']);
        self::assertArrayNotHasKey(BackupRuntimeDiscrepancyEvent::EVENT_NAME, $this->events);
    }

    public function testThresholdOfTheRepositoryOverridesTheGlobalOne(): void
    {
        $this->dispatch($this->comparison(currentMs: 16_000, currentBytes: 1_900_000, runtimeThreshold: 50, storageThreshold: 95));

        self::assertSame([BackupRuntimeDiscrepancyEvent::EVENT_NAME], array_keys($this->events));
        self::assertSame('50', $this->events[BackupRuntimeDiscrepancyEvent::EVENT_NAME]->getValues()['threshold']);
    }

    public function testThresholdZeroOfTheRepositoryIsNotTreatedAsUnset(): void
    {
        $this->dispatch($this->comparison(currentMs: 10_500, runtimeThreshold: 0));

        self::assertSame([BackupRuntimeDiscrepancyEvent::EVENT_NAME], array_keys($this->events));
    }

    public function testFirstBackupHasNothingToCompare(): void
    {
        $this->dispatch(null);

        self::assertSame([], $this->events);
    }

    public function testUnfinishedRunsAreNotCompared(): void
    {
        foreach (BackupRunStatus::cases() as $status) {
            $this->events = [];
            $this->dispatch($this->comparison(currentMs: 90_000), status: $status);
            $expected = in_array($status, [BackupRunStatus::SUCCEEDED, BackupRunStatus::WARNING], true) ? 1 : 0;
            self::assertCount($expected, $this->events, $status->value);
        }
    }

    public function testRunWithoutTrackingIsNotCompared(): void
    {
        $this->dispatch($this->comparison(currentMs: 90_000), runId: null);

        self::assertSame([], $this->events);
    }

    public function testFailingRuntimeListenerDoesNotSuppressTheStorageEvent(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('mail transport down'));

        $this->dispatch($this->comparison(currentMs: 90_000, currentBytes: 9_000_000), logger: $logger, failOn: BackupRuntimeDiscrepancyEvent::EVENT_NAME);

        self::assertSame([BackupStorageDiscrepancyEvent::EVENT_NAME], array_keys($this->events));
    }

    public function testReaderFailureIsLoggedAndSwallowed(): void
    {
        $reader = $this->createMock(BackupRunComparisonReader::class);
        $reader->method('read')->willThrowException(new \RuntimeException('db gone'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('db gone'));

        (new BackupDiscrepancyEventDispatcher($this->createMock(EventDispatcherInterface::class), $reader, $this->createMock(SettingsInterface::class), $logger))
            ->dispatch('repo-id', 'Daily backup', BackupRunStatus::SUCCEEDED, 'run-id');
    }

    private function comparison(
        int $previousMs = 10_000,
        int $currentMs = 10_000,
        ?int $previousBytes = 1_000_000,
        ?int $currentBytes = 1_000_000,
        ?int $runtimeThreshold = null,
        ?int $storageThreshold = null
    ): BackupRunComparison {
        return new BackupRunComparison(
            $previousMs,
            $currentMs,
            $previousBytes,
            $currentBytes,
            new \DateTimeImmutable('2026-12-25T10:00:00+00:00'),
            new \DateTimeImmutable('2026-12-26T10:00:00+00:00'),
            new \DateTimeImmutable('2026-12-26T10:00:10+00:00'),
            BackupRunSource::SCHEDULE,
            $runtimeThreshold,
            $storageThreshold
        );
    }

    private function dispatch(
        ?BackupRunComparison $comparison,
        int $runtime = 75,
        int $storage = 75,
        BackupRunStatus $status = BackupRunStatus::SUCCEEDED,
        ?string $runId = 'run-id',
        ?LoggerInterface $logger = null,
        ?string $failOn = null
    ): void {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $event, ?string $name = null) use ($failOn): object {
            if ($name === $failOn) {
                throw new \RuntimeException('mail transport down');
            }
            self::assertInstanceOf(AbstractBackupDiscrepancyEvent::class, $event);
            $this->events[(string) $name] = $event;

            return $event;
        });
        $reader = $this->createMock(BackupRunComparisonReader::class);
        $reader->method('read')->willReturn($comparison);
        $settings = $this->createMock(SettingsInterface::class);
        $settings->method('getRuntimeDiscrepancyThreshold')->willReturn($runtime);
        $settings->method('getStorageDiscrepancyThreshold')->willReturn($storage);

        (new BackupDiscrepancyEventDispatcher($dispatcher, $reader, $settings, $logger ?? $this->createMock(LoggerInterface::class)))
            ->dispatch('repo-id', 'Daily backup', $status, $runId);
    }
}
