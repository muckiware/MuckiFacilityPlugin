<?php declare(strict_types=1);
/**
 * MuckiFacilityPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiFacility
 * @copyright  Copyright (c) 2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiFacilityPlugin\tests\BackupRun;

use Doctrine\DBAL\Connection;
use MuckiFacilityPlugin\BackupRun\DumpReportReader;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Uuid\Uuid;

class DumpReportReaderTest extends TestCase
{
    public function testReturnsLatestRunWithReportAndLatestRunPerActiveRepository(): void
    {
        $repoA = Uuid::randomHex();
        $repoB = Uuid::randomHex();
        $reportRunA = Uuid::randomHex();
        $latestRunA = Uuid::randomHex();
        $runB = Uuid::randomHex();
        $report = ['version' => 1, 'databaseName' => 'shop', 'skippedObjects' => []];

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('fetchAllAssociative')
            ->with(
                $this->logicalAnd(
                    $this->stringContains('ROW_NUMBER() OVER'),
                    $this->stringContains('finished_at IS NOT NULL'),
                    $this->stringContains('dump_report IS NOT NULL'),
                    $this->stringContains('LEFT JOIN'),
                    $this->stringContains('COALESCE(r.active, 0) = 1'),
                    $this->stringContains('ORDER BY r.name ASC')
                )
            )
            ->willReturn([
                [
                    'repository_id' => Uuid::fromHexToBytes($repoA),
                    'repository_name' => 'Shop A',
                    'latest_run_id' => Uuid::fromHexToBytes($latestRunA),
                    'latest_status' => 'skipped',
                    'latest_finished_at' => '2026-11-30 02:10:00.000',
                    'report_run_id' => Uuid::fromHexToBytes($reportRunA),
                    'report_status' => 'warning',
                    'report_finished_at' => '2026-11-29 02:10:00.000',
                    'dump_report' => json_encode($report),
                ],
                [
                    'repository_id' => Uuid::fromHexToBytes($repoB),
                    'repository_name' => 'Shop B',
                    'latest_run_id' => Uuid::fromHexToBytes($runB),
                    'latest_status' => 'succeeded',
                    'latest_finished_at' => null,
                    'report_run_id' => Uuid::fromHexToBytes($runB),
                    'report_status' => 'succeeded',
                    'report_finished_at' => null,
                    'dump_report' => '{not json',
                ],
            ]);

        $result = (new DumpReportReader($connection))->fetchLatest();

        static::assertCount(2, $result);
        static::assertSame($repoA, $result[0]['repositoryId']);
        static::assertSame(strtolower($repoA), $result[0]['repositoryId']);
        static::assertSame('Shop A', $result[0]['repositoryName']);
        static::assertSame($reportRunA, $result[0]['runId']);
        static::assertSame('warning', $result[0]['status']);
        static::assertSame('2026-11-29T02:10:00+00:00', $result[0]['finishedAt']);
        static::assertSame($report, $result[0]['report']);
        static::assertSame('skipped', $result[0]['latestStatus']);
        static::assertSame('2026-11-30T02:10:00+00:00', $result[0]['latestFinishedAt']);
        static::assertSame($runB, $result[1]['runId']);
        static::assertNull($result[1]['finishedAt']);
        static::assertNull($result[1]['latestFinishedAt']);
        static::assertNull($result[1]['report']);
    }

    public function testRepositoryWithoutAnyReportUsesTheLatestRun(): void
    {
        $latestRun = Uuid::randomHex();
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            [
                'repository_id' => Uuid::fromHexToBytes(Uuid::randomHex()),
                'repository_name' => 'A',
                'latest_run_id' => Uuid::fromHexToBytes($latestRun),
                'latest_status' => 'failed',
                'latest_finished_at' => '2026-11-29 02:10:00',
                'report_run_id' => null,
                'report_status' => null,
                'report_finished_at' => null,
                'dump_report' => null,
            ],
        ]);

        $result = (new DumpReportReader($connection))->fetchLatest();

        static::assertSame($latestRun, $result[0]['runId']);
        static::assertSame('failed', $result[0]['status']);
        static::assertSame('2026-11-29T02:10:00+00:00', $result[0]['finishedAt']);
        static::assertNull($result[0]['report']);
        static::assertSame('failed', $result[0]['latestStatus']);
        static::assertSame('2026-11-29T02:10:00+00:00', $result[0]['latestFinishedAt']);
    }

    public function testNonArrayReportBecomesNull(): void
    {
        $run = Uuid::fromHexToBytes(Uuid::randomHex());
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            [
                'repository_id' => Uuid::fromHexToBytes(Uuid::randomHex()),
                'repository_name' => 'B',
                'latest_run_id' => $run,
                'latest_status' => 'failed',
                'latest_finished_at' => '2026-11-29 02:10:00',
                'report_run_id' => $run,
                'report_status' => 'failed',
                'report_finished_at' => '2026-11-29 02:10:00',
                'dump_report' => '"just a string"',
            ],
        ]);

        $result = (new DumpReportReader($connection))->fetchLatest();

        static::assertNull($result[0]['report']);
    }

    public function testReturnsEmptyListWithoutRows(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([]);

        static::assertSame([], (new DumpReportReader($connection))->fetchLatest());
    }
}
