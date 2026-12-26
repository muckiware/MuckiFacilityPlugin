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
namespace MuckiFacilityPlugin\tests\BackupRun;

use Doctrine\DBAL\Connection;
use MuckiFacilityPlugin\BackupRun\BackupRunComparisonReader;
use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Services\Helper;
use PHPUnit\Framework\TestCase;

final class BackupRunComparisonReaderTest extends TestCase
{
    private const REPO = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const RUN = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const PREVIOUS = 'cccccccccccccccccccccccccccccccc';

    public function testReadsCurrentAndPreviousRunWithTheThresholdsOfTheRepository(): void
    {
        $sql = '';
        $comparison = $this->read([
            $this->row(self::RUN, '2026-12-26 10:00:00.250', '2026-12-26 10:00:14.500', '322490'),
            $this->row(self::PREVIOUS, '2026-12-25 10:00:00.000', '2026-12-25 10:00:05.000', null),
        ], ['runtime_discrepancy_threshold' => '0', 'storage_discrepancy_threshold' => null], $sql);

        self::assertNotNull($comparison);
        self::assertSame(14_250, $comparison->currentDurationMs);
        self::assertSame(5_000, $comparison->previousDurationMs);
        self::assertSame(322_490, $comparison->currentSnapshotBytes);
        self::assertNull($comparison->previousSnapshotBytes);
        self::assertSame(0, $comparison->runtimeThreshold);
        self::assertNull($comparison->storageThreshold);
        self::assertSame(BackupRunSource::SCHEDULE, $comparison->source);
        self::assertSame('2026-12-25T10:00:00+00:00', $comparison->previousStartedAt->format(\DATE_ATOM));
        // failed, skipped and aborted runs are no baseline
        self::assertStringContainsString("`status` IN ('succeeded','warning')", $sql);
    }

    public function testFirstRunHasNoComparison(): void
    {
        self::assertNull($this->read([$this->row(self::RUN, '2026-12-26 10:00:00.000', '2026-12-26 10:00:14.000', '1')]));
    }

    public function testUnknownCurrentRunHasNoComparison(): void
    {
        self::assertNull($this->read([
            $this->row(self::PREVIOUS, '2026-12-25 10:00:00.000', '2026-12-25 10:00:05.000', '1'),
            $this->row('dddddddddddddddddddddddddddddddd', '2026-12-24 10:00:00.000', '2026-12-24 10:00:05.000', '1'),
        ]));
    }

    /**
     * @return array<string, ?string>
     */
    private function row(string $id, string $startedAt, string $finishedAt, ?string $size): array
    {
        return ['id' => $id, 'source' => 'schedule', 'started_at' => $startedAt, 'finished_at' => $finishedAt, 'snapshot_size' => $size];
    }

    /**
     * @param array<int, array<string, ?string>> $rows
     * @param array<string, ?string>|false $thresholds
     */
    private function read(array $rows, array|false $thresholds = false, string &$sql = ''): ?\MuckiFacilityPlugin\BackupRun\BackupRunComparison
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(function (string $query) use ($rows, &$sql): array {
            $sql = $query;

            return $rows;
        });
        $connection->method('fetchAssociative')->willReturn($thresholds);

        return (new BackupRunComparisonReader($connection, new Helper()))->read(self::REPO, self::RUN);
    }
}
