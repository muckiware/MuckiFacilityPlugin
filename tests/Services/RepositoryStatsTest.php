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
namespace MuckiFacilityPlugin\tests\Services;

use League\Flysystem\UnableToListContents;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Uuid\Uuid;

use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryEntity;
use MuckiFacilityPlugin\Core\Content\BackupRepository\Checks\BackupRepositoryChecksEntity;
use MuckiFacilityPlugin\Services\Content\BackupRepository;
use MuckiFacilityPlugin\Services\Content\BackupRepositoryChecks;
use MuckiFacilityPlugin\Services\Content\BackupRepositoryStats;
use MuckiFacilityPlugin\Services\Helper as PluginHelper;
use MuckiFacilityPlugin\Services\ManageRepository as ManageService;
use MuckiFacilityPlugin\Services\RepositoryStats;

class RepositoryStatsTest extends TestCase
{
    private function createBackupRepositoryMock(string $repositoryPath = '/tmp/repo'): BackupRepository
    {
        $entity = new BackupRepositoryEntity();
        $entity->setRepositoryPath($repositoryPath);

        $backupRepository = $this->createMock(BackupRepository::class);
        $backupRepository->method('getBackupRepositoryById')->willReturn($entity);

        return $backupRepository;
    }

    public function testCollectMapsCompleteResticOutput(): void
    {
        $manageService = $this->createMock(ManageService::class);
        $manageService->method('getRepositoryStatsById')->willReturn(
            json_encode(['total_size' => 4096, 'total_file_count' => 12, 'snapshots_count' => 3])
        );

        $pluginHelper = $this->createMock(PluginHelper::class);
        $pluginHelper->method('getDirectorySize')->willReturn(8192);

        $checksEntity = new BackupRepositoryChecksEntity();
        $checksEntity->setCheckStatus('no errors were found');
        $backupRepositoryChecks = $this->createMock(BackupRepositoryChecks::class);
        $backupRepositoryChecks->method('getLatestChecksByRepositoryId')->willReturn($checksEntity);

        $repositoryStats = new RepositoryStats(
            $this->createMock(LoggerInterface::class),
            $manageService,
            $this->createBackupRepositoryMock(),
            $backupRepositoryChecks,
            $this->createMock(BackupRepositoryStats::class),
            $pluginHelper
        );

        $collected = $repositoryStats->collect(Uuid::randomHex());

        static::assertSame(4096, $collected['totalSize'], 'total_size should be mapped to totalSize');
        static::assertSame(12, $collected['totalFileCount'], 'total_file_count should be mapped to totalFileCount');
        static::assertSame(3, $collected['snapshotsCount'], 'snapshots_count should be mapped to snapshotsCount');
        static::assertSame(8192, $collected['fileSystemSize'], 'directory size should be mapped to fileSystemSize');
        static::assertSame('no errors were found', $collected['checkStatus'], 'latest check status should be copied');
    }

    public function testCollectReturnsNullForMissingResticKeys(): void
    {
        $manageService = $this->createMock(ManageService::class);
        $manageService->method('getRepositoryStatsById')->willReturn(json_encode(['total_size' => 0]));

        $pluginHelper = $this->createMock(PluginHelper::class);
        $pluginHelper->method('getDirectorySize')->willReturn(0);

        $backupRepositoryChecks = $this->createMock(BackupRepositoryChecks::class);
        $backupRepositoryChecks->method('getLatestChecksByRepositoryId')->willReturn(null);

        $repositoryStats = new RepositoryStats(
            $this->createMock(LoggerInterface::class),
            $manageService,
            $this->createBackupRepositoryMock(),
            $backupRepositoryChecks,
            $this->createMock(BackupRepositoryStats::class),
            $pluginHelper
        );

        $collected = $repositoryStats->collect(Uuid::randomHex());

        static::assertSame(0, $collected['totalSize'], 'a present zero value must stay zero, not become null');
        static::assertNull($collected['totalFileCount'], 'missing total_file_count should be null');
        static::assertNull($collected['snapshotsCount'], 'missing snapshots_count should be null');
        static::assertNull($collected['checkStatus'], 'missing check should be null');
        static::assertSame(0, $collected['fileSystemSize'], 'a directory size of zero must stay zero');
    }

    public function testCollectKeepsResticValuesWhenDirectorySizeFails(): void
    {
        $manageService = $this->createMock(ManageService::class);
        $manageService->method('getRepositoryStatsById')->willReturn(
            json_encode(['total_size' => 4096, 'total_file_count' => 12, 'snapshots_count' => 3])
        );

        $pluginHelper = $this->createMock(PluginHelper::class);
        $pluginHelper->method('getDirectorySize')->willThrowException(
            UnableToListContents::atLocation('/tmp/repo', true, new \RuntimeException('scan failed'))
        );

        $backupRepositoryChecks = $this->createMock(BackupRepositoryChecks::class);
        $backupRepositoryChecks->method('getLatestChecksByRepositoryId')->willReturn(null);

        $repositoryStats = new RepositoryStats(
            $this->createMock(LoggerInterface::class),
            $manageService,
            $this->createBackupRepositoryMock(),
            $backupRepositoryChecks,
            $this->createMock(BackupRepositoryStats::class),
            $pluginHelper
        );

        $collected = $repositoryStats->collect(Uuid::randomHex());

        static::assertNull($collected['fileSystemSize'], 'a failing directory scan should leave fileSystemSize null');
        static::assertSame(4096, $collected['totalSize'], 'restic values must survive a failing directory scan');
        static::assertSame(12, $collected['totalFileCount'], 'restic values must survive a failing directory scan');
    }

    public function testCollectAndSaveSwallowsExceptions(): void
    {
        $manageService = $this->createMock(ManageService::class);
        $manageService->method('getRepositoryStatsById')->willThrowException(
            new \Exception('Repository path does not exist: /tmp/repo')
        );

        $backupRepositoryStats = $this->createMock(BackupRepositoryStats::class);
        $backupRepositoryStats->expects(static::never())->method('saveNewStats');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::atLeastOnce())->method('error');

        $repositoryStats = new RepositoryStats(
            $logger,
            $manageService,
            $this->createBackupRepositoryMock(),
            $this->createMock(BackupRepositoryChecks::class),
            $backupRepositoryStats,
            $this->createMock(PluginHelper::class)
        );

        $result = $repositoryStats->collectAndSave(Uuid::randomHex());

        static::assertNull($result, 'collectAndSave must return null when it swallowed a throwable');
    }

    public function testCollectAndSaveSwallowsErrorsToo(): void
    {
        $manageService = $this->createMock(ManageService::class);
        $manageService->method('getRepositoryStatsById')->willThrowException(
            new \TypeError('Argument #1 ($value) must be of type string, int given')
        );

        $backupRepositoryStats = $this->createMock(BackupRepositoryStats::class);
        $backupRepositoryStats->expects(static::never())->method('saveNewStats');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::atLeastOnce())->method('error');

        $repositoryStats = new RepositoryStats(
            $logger,
            $manageService,
            $this->createBackupRepositoryMock(),
            $this->createMock(BackupRepositoryChecks::class),
            $backupRepositoryStats,
            $this->createMock(PluginHelper::class)
        );

        $result = $repositoryStats->collectAndSave(Uuid::randomHex());

        static::assertNull($result, 'collectAndSave must return null when it swallowed an \Error too');
    }

    public function testCollectAndSaveReturnsTheCollectedDataOnSuccess(): void
    {
        $manageService = $this->createMock(ManageService::class);
        $manageService->method('getRepositoryStatsById')->willReturn(
            json_encode(['total_size' => 4096, 'total_file_count' => 12, 'snapshots_count' => 3])
        );

        $pluginHelper = $this->createMock(PluginHelper::class);
        $pluginHelper->method('getDirectorySize')->willReturn(8192);

        $checksEntity = new BackupRepositoryChecksEntity();
        $checksEntity->setCheckStatus('no errors were found');
        $backupRepositoryChecks = $this->createMock(BackupRepositoryChecks::class);
        $backupRepositoryChecks->method('getLatestChecksByRepositoryId')->willReturn($checksEntity);

        $backupRepositoryStats = $this->createMock(BackupRepositoryStats::class);
        $backupRepositoryStats->expects(static::once())->method('saveNewStats');

        $repositoryStats = new RepositoryStats(
            $this->createMock(LoggerInterface::class),
            $manageService,
            $this->createBackupRepositoryMock(),
            $backupRepositoryChecks,
            $backupRepositoryStats,
            $pluginHelper
        );

        $backupRepositoryId = Uuid::randomHex();
        $expected = $repositoryStats->collect($backupRepositoryId);
        $result = $repositoryStats->collectAndSave($backupRepositoryId);

        static::assertSame($expected, $result, 'collectAndSave must return the same data collect() produces');
        static::assertSame(
            ['totalSize', 'totalFileCount', 'snapshotsCount', 'fileSystemSize', 'checkStatus'],
            array_keys($result ?? []),
            'the returned array must carry the same five keys as collect()'
        );
    }

    public function testCollectAndSaveForBackupReturnsTheIdOfTheSavedEntry(): void
    {
        $manageService = $this->createMock(ManageService::class);
        $manageService->method('getRepositoryStatsById')->willReturn(json_encode(['total_size' => 4096]));

        $backupRepositoryStats = $this->createMock(BackupRepositoryStats::class);
        $backupRepositoryStats->expects(static::once())->method('saveNewStats')->willReturn('stats-id');

        $repositoryStats = new RepositoryStats(
            $this->createMock(LoggerInterface::class),
            $manageService,
            $this->createBackupRepositoryMock(),
            $this->createMock(BackupRepositoryChecks::class),
            $backupRepositoryStats,
            $this->createMock(PluginHelper::class)
        );

        static::assertSame('stats-id', $repositoryStats->collectAndSaveForBackup(Uuid::randomHex()));
    }

    public function testCollectAndSaveForBackupReturnsNullWhenItSwallowedAThrowable(): void
    {
        $manageService = $this->createMock(ManageService::class);
        $manageService->method('getRepositoryStatsById')->willThrowException(new \RuntimeException('restic broke'));

        $repositoryStats = new RepositoryStats(
            $this->createMock(LoggerInterface::class),
            $manageService,
            $this->createBackupRepositoryMock(),
            $this->createMock(BackupRepositoryChecks::class),
            $this->createMock(BackupRepositoryStats::class),
            $this->createMock(PluginHelper::class)
        );

        static::assertNull($repositoryStats->collectAndSaveForBackup(Uuid::randomHex()));
    }

    public function testSaveBackupDurationUpdatesTheStatsEntryOfTheRun(): void
    {
        $manageService = $this->createMock(ManageService::class);
        $manageService->expects(static::never())->method('getRepositoryStatsById');

        $backupRepositoryStats = $this->createMock(BackupRepositoryStats::class);
        $backupRepositoryStats->expects(static::once())->method('updateBackupDuration')->with('stats-id', 125);
        $backupRepositoryStats->expects(static::never())->method('saveNewStats');

        $repositoryStats = new RepositoryStats(
            $this->createMock(LoggerInterface::class),
            $manageService,
            $this->createBackupRepositoryMock(),
            $this->createMock(BackupRepositoryChecks::class),
            $backupRepositoryStats,
            $this->createMock(PluginHelper::class)
        );

        $repositoryStats->saveBackupDuration(Uuid::randomHex(), 'stats-id', 125);
    }

    public function testSaveBackupDurationWithoutStatsEntrySavesANewEntryEvenIfCollectingFails(): void
    {
        $manageService = $this->createMock(ManageService::class);
        $manageService->method('getRepositoryStatsById')->willThrowException(new \RuntimeException('restic broke'));

        $backupRepositoryId = Uuid::randomHex();
        $backupRepositoryStats = $this->createMock(BackupRepositoryStats::class);
        $backupRepositoryStats->expects(static::once())->method('saveNewStats')->with($backupRepositoryId, [
            'totalSize' => null,
            'totalFileCount' => null,
            'snapshotsCount' => null,
            'fileSystemSize' => null,
            'checkStatus' => null,
            'backupDuration' => 7,
        ])->willReturn('stats-id');

        $repositoryStats = new RepositoryStats(
            $this->createMock(LoggerInterface::class),
            $manageService,
            $this->createBackupRepositoryMock(),
            $this->createMock(BackupRepositoryChecks::class),
            $backupRepositoryStats,
            $this->createMock(PluginHelper::class)
        );

        $repositoryStats->saveBackupDuration($backupRepositoryId, null, 7);
    }

    public function testSaveBackupDurationNeverThrows(): void
    {
        $backupRepositoryStats = $this->createMock(BackupRepositoryStats::class);
        $backupRepositoryStats->method('updateBackupDuration')->willThrowException(new \RuntimeException('db down'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('error');

        $repositoryStats = new RepositoryStats(
            $logger,
            $this->createMock(ManageService::class),
            $this->createBackupRepositoryMock(),
            $this->createMock(BackupRepositoryChecks::class),
            $backupRepositoryStats,
            $this->createMock(PluginHelper::class)
        );

        $repositoryStats->saveBackupDuration(Uuid::randomHex(), 'stats-id', 1);
    }

    private function createSftpRepositoryMock(): BackupRepository
    {
        $entity = new BackupRepositoryEntity();
        $entity->setRepositoryPath('/srv/restic');
        $entity->setLocationType('sftp');

        $backupRepository = $this->createMock(BackupRepository::class);
        $backupRepository->method('getBackupRepositoryById')->willReturn($entity);

        return $backupRepository;
    }

    public function testRemoteRepositoryTakesTheSizeFromRawDataStatsWithoutFileSystemAccess(): void
    {
        $manageService = $this->createMock(ManageService::class);
        $manageService->method('getRepositoryStatsById')->willReturn(json_encode(['total_size' => 10]));
        $manageService->expects(static::once())->method('getRepositoryRawDataSizeById')->willReturn(2048);

        $pluginHelper = $this->createMock(PluginHelper::class);
        $pluginHelper->expects(static::never())->method('getDirectorySize');

        $repositoryStats = new RepositoryStats(
            $this->createMock(LoggerInterface::class),
            $manageService,
            $this->createSftpRepositoryMock(),
            $this->createMock(BackupRepositoryChecks::class),
            $this->createMock(BackupRepositoryStats::class),
            $pluginHelper
        );

        $collected = $repositoryStats->collect(Uuid::randomHex());

        static::assertSame(2048, $collected['fileSystemSize']);
        static::assertSame(10, $collected['totalSize']);
    }

    public function testUnreachableRemoteYieldsNullSizeButSavesStats(): void
    {
        $manageService = $this->createMock(ManageService::class);
        $manageService->method('getRepositoryStatsById')->willReturn('');
        $manageService->method('getRepositoryRawDataSizeById')->willThrowException(
            new \MuckiFacilityPlugin\Exception\RemoteLocationException('restic failed with exit code 1: unreachable')
        );

        $backupRepositoryStats = $this->createMock(BackupRepositoryStats::class);
        $backupRepositoryStats->expects(static::once())->method('saveNewStats')
            ->with(static::anything(), static::callback(static fn (array $c): bool => $c['fileSystemSize'] === null))
            ->willReturn('stats-id');

        $repositoryStats = new RepositoryStats(
            $this->createMock(LoggerInterface::class),
            $manageService,
            $this->createSftpRepositoryMock(),
            $this->createMock(BackupRepositoryChecks::class),
            $backupRepositoryStats,
            $this->createMock(PluginHelper::class)
        );

        static::assertNull($repositoryStats->collect(Uuid::randomHex())['fileSystemSize']);
        static::assertSame('stats-id', $repositoryStats->collectAndSaveForBackup(Uuid::randomHex()));
    }
}
