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
namespace MuckiFacilityPlugin\Services;

use League\Flysystem\FilesystemException;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use MuckiRestic\Core\RepositoryLocationTypes;
use MuckiRestic\Core\StatsModes;
use MuckiRestic\Entity\Result\ResultEntity;
use MuckiRestic\Library\Backup;
use MuckiRestic\Library\BackupInterface as LibraryBackupInterface;
use MuckiRestic\Library\Backup\AmazonS3 as AmazonS3BackupClient;
use MuckiRestic\Library\Backup\Local as LocalBackupClient;
use MuckiRestic\Library\Backup\Sftp as SftpBackupClient;
use MuckiRestic\Library\Configuration;
use MuckiRestic\Library\Manage;
use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryEntity;
use MuckiFacilityPlugin\Core\RepositoryLocation;
use MuckiFacilityPlugin\Entity\BackupRepositorySettings;
use MuckiFacilityPlugin\Entity\RemoteTarget;
use MuckiFacilityPlugin\Services\Remote\RepositoryLocationConfigurator;
use MuckiFacilityPlugin\Events\AfterRepositoryCleanedUpEvent;
use MuckiFacilityPlugin\Events\AfterSnapshotDeletedEvent;
use MuckiFacilityPlugin\Events\AfterSnapshotsDeletedEvent;
use MuckiFacilityPlugin\Events\AfterSnapshotsForgottenEvent;
use MuckiFacilityPlugin\Core\Defaults as PluginDefaults;
use MuckiFacilityPlugin\Services\SettingsInterface as PluginSettings;
use MuckiFacilityPlugin\Services\Helper as PluginHelper;
use MuckiFacilityPlugin\Services\Content\BackupRepository;
use MuckiFacilityPlugin\Services\Content\BackupFileSnapshotsRepository;
use MuckiFacilityPlugin\Services\Content\BackupRepositoryChecks;

class ManageRepository
{
    /**
     * @var array<mixed>|null restic snapshots of the last saveSnapshots() call
     */
    private ?array $savedSnapshots = null;

    public function __construct(
        protected LoggerInterface $logger,
        protected BackupRepository $backupRepository,
        protected BackupFileSnapshotsRepository $backupFileSnapshotsRepository,
        protected BackupRepositoryChecks $backupRepositoryChecks,
        protected PluginSettings $pluginSettings,
        protected PluginHelper $pluginHelper,
        protected EventDispatcherInterface $eventDispatcher,
        protected RepositoryLocationConfigurator $locationConfigurator,
    )
    {}

    public function getSnapshots(string $backupRepositoryId, bool $isJsonOutput=true): string
    {
        $backupRepository = $this->backupRepository->getBackupRepositoryById($backupRepositoryId);
        try {

            $manageClient = $this->createManageClient();
            if($this->pluginSettings->hasOwnResticBinaryPath()) {
                $manageClient->setBinaryPath($this->pluginSettings->getOwnResticBinaryPath());
            }
            $manageClient->setProcessTimeout($this->pluginSettings->getResticTimeout());
            $manageClient->setRepositoryPassword($backupRepository->getRepositoryPassword());
            $manageClient->setJsonOutput($isJsonOutput);

            return $this->locationConfigurator->run(
                $manageClient,
                $backupRepository,
                static fn (RepositoryLocationTypes $type): ResultEntity => $manageClient->getSnapshots($type)
            )->getOutput();

        } catch (\Exception $e) {
            $this->logger->error($e->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
        }

        return '';
    }

    public function saveSnapshots(string $backupRepositoryId): void
    {
        $this->savedSnapshots = null;
        $fileSnapshots = json_decode($this->getSnapshots($backupRepositoryId), true);

        $this->backupFileSnapshotsRepository->removeOldSnapshots($backupRepositoryId);
        $this->backupFileSnapshotsRepository->createNewSnapshots($backupRepositoryId, $fileSnapshots);
        $this->savedSnapshots = is_array($fileSnapshots) ? $fileSnapshots : null;
    }

    /**
     * Size of all snapshots created since $since, from the last saveSnapshots() call. Null = unknown.
     */
    public function getSavedSnapshotBytes(\DateTimeInterface $since): ?int
    {
        return self::sumSnapshotBytes($this->savedSnapshots, $since);
    }

    /**
     * One backup run creates several snapshots (database, one per path). Null when there is none or when restic did
     * not store the size of one of them (before restic 0.17): a partial sum would look like missing data.
     *
     * @param array<mixed>|null $snapshots
     */
    public static function sumSnapshotBytes(?array $snapshots, \DateTimeInterface $since): ?int
    {
        $sum = null;
        foreach ($snapshots ?? [] as $snapshot) {
            $time = is_array($snapshot) ? ($snapshot['time'] ?? null) : null;
            // restic writes nanoseconds, PHP parses microseconds at most
            $time = is_string($time) ? strtotime((string) preg_replace('/\.\d+/', '', $time)) : false;
            if ($time === false || $time < $since->getTimestamp()) {
                continue;
            }
            $bytes = $snapshot['summary']['total_bytes_processed'] ?? null;
            if (!is_numeric($bytes)) {
                return null;
            }
            $sum = ($sum ?? 0) + (int) $bytes;
        }

        return $sum;
    }

    /**
     * @param array<int, string> $snapshotIds
     */
    public function removeSnapshotByIds(string $backupRepositoryId, array $snapshotIds, bool $isJsonOutput=true): string
    {
        $result = [];
        foreach ($snapshotIds as $snapshotId) {
            $result[] = $this->removeSnapshotById($backupRepositoryId, $snapshotId, $isJsonOutput);
        }

        $output = implode("\n", $result);
        $backupRepository = $this->backupRepository->getBackupRepositoryById($backupRepositoryId);
        if($backupRepository !== null) {
            $this->eventDispatcher->dispatch(
                new AfterSnapshotsDeletedEvent($backupRepository, $snapshotIds, $output),
                AfterSnapshotsDeletedEvent::NAME
            );
        }

        return $output;
    }

    public function removeSnapshotById(string $backupRepositoryId, string $snapshotId, bool $isJsonOutput=true): string
    {
        $backupRepository = $this->backupRepository->getBackupRepositoryById($backupRepositoryId);
        try {

            $manageClient = $this->createManageClient();
            if($this->pluginSettings->hasOwnResticBinaryPath()) {
                $manageClient->setBinaryPath($this->pluginSettings->getOwnResticBinaryPath());
            }
            $manageClient->setProcessTimeout($this->pluginSettings->getResticTimeout());
            $manageClient->setRepositoryPassword($backupRepository->getRepositoryPassword());
            $manageClient->setJsonOutput($isJsonOutput);
            $manageClient->setSnapshotId($snapshotId);

            $output = $this->locationConfigurator->run(
                $manageClient,
                $backupRepository,
                static fn (RepositoryLocationTypes $type): ResultEntity => $manageClient->removeSnapshotById($type)
            )->getOutput() ?? '';
            $this->eventDispatcher->dispatch(
                new AfterSnapshotDeletedEvent($backupRepositoryId, $snapshotId, $output),
                AfterSnapshotDeletedEvent::NAME
            );

            return $output;

        } catch (\Exception $e) {
            $this->logger->error($e->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
        }

        return '';
    }

    protected function createManageClient(): Manage
    {
        return Manage::create();
    }

    protected function createBackupClient(): Backup
    {
        return Backup::create();
    }

    /**
     * `restic unlock` is only offered by the location specific backup classes of the library.
     */
    protected function createUnlockClient(RepositoryLocation $location): Configuration&LibraryBackupInterface
    {
        return match ($location) {
            RepositoryLocation::LOCAL => new LocalBackupClient(),
            RepositoryLocation::SFTP => new SftpBackupClient(),
            RepositoryLocation::S3 => new AmazonS3BackupClient(),
        };
    }

    /**
     * Runs `restic unlock`: removes stale locks only, locks of running restic processes stay.
     *
     * @throws \RuntimeException when the repository is unknown; local process failures are passed through,
     *         failures of remote repositories arrive as RemoteLocationException with a sanitized message
     */
    public function unlockRepository(string $backupRepositoryId): void
    {
        $backupRepository = $this->backupRepository->getBackupRepositoryById($backupRepositoryId);
        if ($backupRepository === null) {
            throw new \RuntimeException('Backup repository not found: ' . $backupRepositoryId);
        }

        $unlockClient = $this->createUnlockClient(RepositoryLocationConfigurator::locationOf($backupRepository));
        if($this->pluginSettings->hasOwnResticBinaryPath()) {
            $unlockClient->setBinaryPath($this->pluginSettings->getOwnResticBinaryPath());
        }
        $unlockClient->setProcessTimeout($this->pluginSettings->getResticTimeout());
        $unlockClient->setRepositoryPassword($backupRepository->getRepositoryPassword());
        $this->locationConfigurator->run(
            $unlockClient,
            $backupRepository,
            static function () use ($unlockClient): void {
                $unlockClient->runUnlockCommand();
            }
        );
    }

    /**
     * Reads the snapshot list of a not yet stored repository (takeover) at its location without taking a lock.
     * Without $remote the repository is a local folder.
     *
     * @return array<int, mixed>
     * @throws \RuntimeException when the output is not a JSON list; local process failures are passed through,
     *         failures of remote repositories arrive as RemoteLocationException with a sanitized message
     */
    public function readSnapshots(string $repositoryPath, string $repositoryPassword, ?RemoteTarget $remote = null): array
    {
        $settings = new BackupRepositorySettings();
        $settings->setRepositoryPath($repositoryPath);
        $settings->setRepositoryPassword($repositoryPassword);
        if ($remote !== null) {
            $settings->setLocation($remote->location);
            $settings->setSshConnectionId($remote->sshConnectionId);
            $settings->setS3ConnectionId($remote->s3ConnectionId);
            $settings->setS3Bucket($remote->s3Bucket);
        }

        return $this->readSnapshotList($settings);
    }

    /**
     * Reads the snapshot list of a stored repository at its location (local, SFTP, S3) without taking a lock.
     *
     * @return array<int, mixed>
     * @throws \RuntimeException when the output is not a JSON list; local process failures are passed through,
     *         failures of remote repositories arrive as RemoteLocationException with a sanitized message
     */
    public function readRepositorySnapshots(BackupRepositoryEntity $backupRepository): array
    {
        return $this->readSnapshotList($backupRepository);
    }

    /**
     * @return array<int, mixed>
     * @throws \RuntimeException
     */
    protected function readSnapshotList(BackupRepositorySettings|BackupRepositoryEntity $repository): array
    {
        $manageClient = $this->createManageClient();
        if($this->pluginSettings->hasOwnResticBinaryPath()) {
            $manageClient->setBinaryPath($this->pluginSettings->getOwnResticBinaryPath());
        }
        $manageClient->setProcessTimeout($this->pluginSettings->getResticTimeout());
        $manageClient->setNoLock(true);
        $manageClient->setJsonOutput(true);
        $manageClient->setRepositoryPassword($repository->getRepositoryPassword());

        $result = $this->locationConfigurator->run(
            $manageClient,
            $repository,
            static fn (RepositoryLocationTypes $type): ResultEntity => $manageClient->getSnapshots($type)
        );
        $snapshots = json_decode($result->getOutput() ?? '', true);
        if (!is_array($snapshots) || !array_is_list($snapshots)) {
            throw new \RuntimeException('restic snapshots returned no valid JSON list');
        }

        return $snapshots;
    }

    /**
     * Runs `restic check` (structure only, no --read-data) and stores the resulting status.
     *
     * @throws \RuntimeException when the repository is unknown or no status can be read
     */
    public function checkRepositoryStructure(string $backupRepositoryId): string
    {
        $backupRepository = $this->backupRepository->getBackupRepositoryById($backupRepositoryId);
        if ($backupRepository === null) {
            throw new \RuntimeException('Backup repository not found: ' . $backupRepositoryId);
        }

        $backupClient = $this->createBackupClient();
        if($this->pluginSettings->hasOwnResticBinaryPath()) {
            $backupClient->setBinaryPath($this->pluginSettings->getOwnResticBinaryPath());
        }
        $backupClient->setProcessTimeout($this->pluginSettings->getResticTimeout());
        $backupClient->setRepositoryPassword($backupRepository->getRepositoryPassword());
        $backupClient->setCheckReadData(false);

        $checkResult = $this->locationConfigurator->run(
            $backupClient,
            $backupRepository,
            static fn (RepositoryLocationTypes $type): ResultEntity => $backupClient->checkBackup($type)
        );
        $checkResults = $this->pluginHelper->getCheckResults($checkResult->getOutput() ?? '');
        $status = end($checkResults);
        if (!is_string($status)) {
            throw new \RuntimeException('restic check returned no readable status');
        }
        $this->backupRepositoryChecks->saveNewCheck($backupRepositoryId, $status);

        return $status;
    }

    /**
     * @throws \Exception
     */
    public function getRepositoryStatsById(string $backupRepositoryId, bool $isJsonOutput=true): string
    {
        $backupRepository = $this->backupRepository->getBackupRepositoryById($backupRepositoryId);
        if ($backupRepository && $backupRepository->hasLocalRepositoryFolder() && !is_dir($backupRepository->getRepositoryPath())) {

            $this->logger->error(
                'Repository path does not exist: '.$backupRepository->getRepositoryPath(),
                PluginDefaults::DEFAULT_LOGGER_CONFIG
            );
            throw new \Exception('Repository path does not exist: '.$backupRepository->getRepositoryPath());
        }
        try {

            $manageClient = $this->createManageClient();
            if($this->pluginSettings->hasOwnResticBinaryPath()) {
                $manageClient->setBinaryPath($this->pluginSettings->getOwnResticBinaryPath());
            }
            $manageClient->setProcessTimeout($this->pluginSettings->getResticTimeout());
            $manageClient->setRepositoryPassword($backupRepository->getRepositoryPassword());
            $manageClient->setJsonOutput($isJsonOutput);

            return $this->locationConfigurator->run(
                $manageClient,
                $backupRepository,
                static fn (RepositoryLocationTypes $type): ResultEntity => $manageClient->getRepositoryStats($type)
            )->getOutput();

        } catch (\Exception $e) {
            $this->logger->error($e->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
        }

        return '';
    }

    /**
     * Size of the repository data without a file system access (`restic stats --mode=raw-data --json`), for
     * repositories without a local folder.
     *
     * @return int|null null when restic reports no total_size
     * @throws \Throwable when the repository is not reachable (RemoteLocationException for SFTP/S3)
     */
    public function getRepositoryRawDataSizeById(string $backupRepositoryId): ?int
    {
        $backupRepository = $this->backupRepository->getBackupRepositoryById($backupRepositoryId);
        if ($backupRepository === null) {
            return null;
        }

        $manageClient = $this->createManageClient();
        if($this->pluginSettings->hasOwnResticBinaryPath()) {
            $manageClient->setBinaryPath($this->pluginSettings->getOwnResticBinaryPath());
        }
        $manageClient->setProcessTimeout($this->pluginSettings->getResticTimeout());
        $manageClient->setRepositoryPassword($backupRepository->getRepositoryPassword());
        $manageClient->setJsonOutput(true);
        $manageClient->setStatsMode(StatsModes::RAW_DATA);

        $output = $this->locationConfigurator->run(
            $manageClient,
            $backupRepository,
            static fn (RepositoryLocationTypes $type): ResultEntity => $manageClient->getRepositoryStats($type)
        )->getOutput();
        $stats = json_decode((string) $output, true);

        return is_array($stats) && isset($stats['total_size']) ? (int) $stats['total_size'] : null;
    }

    /**
     * @param array<string, mixed> $repositoryStats decoded output of `restic stats`
     * @return array<string, array{id: string, label: string, value: mixed}>
     */
    public function generateStatsOutputs(array $repositoryStats, string $backupRepositoryId): array
    {
        $directorySize = 0;
        $backupRepository = $this->backupRepository->getBackupRepositoryById($backupRepositoryId);
        $statsOutputs = array();

        try {
            $directorySize = $backupRepository->hasLocalRepositoryFolder()
                ? $this->pluginHelper->getDirectorySize($backupRepository->getRepositoryPath())
                : (int) $this->getRepositoryRawDataSizeById($backupRepositoryId);
        } catch (\Exception $e) {
            $this->logger->error($e->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
        } catch (FilesystemException $e) {
            $this->logger->error($e->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
        }

        $statsOutputs['totalFileSystemSize'] = array (
            'id' => Uuid::randomHex(),
            'label' => 'muwa-backup-repository.list.totalFileSystemSizeLabel',
            'value' => \ByteUnits\Binary::bytes($directorySize)->asMetric()->format()
        );

        if(array_key_exists('total_size', $repositoryStats)) {

            $statsOutputs['totalFileRepositorySize'] = array (
                'id' => Uuid::randomHex(),
                'label' => 'muwa-backup-repository.list.totalFileRepositorySizeLabel',
                'value' => \ByteUnits\Binary::bytes($repositoryStats['total_size'])->asMetric()->format()
            );
        }

        if(array_key_exists('snapshots_count', $repositoryStats)) {

            $statsOutputs['totalSnapshots'] = array (
                'id' => Uuid::randomHex(),
                'label' => 'muwa-backup-repository.list.totalSnapshotsLabel',
                'value' => $repositoryStats['snapshots_count']
            );
        }

        if(array_key_exists('total_file_count', $repositoryStats)) {

            $statsOutputs['totalFiles'] = array (
                'id' => Uuid::randomHex(),
                'label' => 'muwa-backup-repository.list.totalFilesLabel',
                'value' => $repositoryStats['total_file_count']
            );
        }

        $checks = $this->backupRepositoryChecks->getLatestChecksByRepositoryId($backupRepositoryId);
        if($checks) {

            $statsOutputs['checkStatus'] = array (
                'id' => Uuid::randomHex(),
                'label' => 'muwa-backup-repository.list.CheckStatusLabel',
                'value' => $checks->getCheckStatus()
            );
        }

        return $statsOutputs;
    }

    public function cleanupRepository(string $backupRepositoryId, bool $isJsonOutput=true): string
    {
        $backupRepository = $this->backupRepository->getBackupRepositoryById($backupRepositoryId);
        try {

            $manageClient = $this->createManageClient();
            if($this->pluginSettings->hasOwnResticBinaryPath()) {
                $manageClient->setBinaryPath($this->pluginSettings->getOwnResticBinaryPath());
            }
            $manageClient->setProcessTimeout($this->pluginSettings->getResticTimeout());
            $manageClient->setRepositoryPassword($backupRepository->getRepositoryPassword());
            $manageClient->setJsonOutput($isJsonOutput);

            $output = $this->locationConfigurator->run(
                $manageClient,
                $backupRepository,
                static fn (RepositoryLocationTypes $type): ResultEntity => $manageClient->executePrune($type)
            )->getOutput() ?? '';
            $this->eventDispatcher->dispatch(
                new AfterRepositoryCleanedUpEvent($backupRepository, $output),
                AfterRepositoryCleanedUpEvent::NAME
            );

            return $output;

        } catch (\Exception $e) {
            $this->logger->error($e->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
        }

        return '';
    }

    public function forgetSnapshots(string $backupRepositoryId, bool $isJsonOutput=true): string
    {
        $backupRepository = $this->backupRepository->getBackupRepositoryById($backupRepositoryId);
        try {

            $manageClient = $this->createManageClient();
            if($this->pluginSettings->hasOwnResticBinaryPath()) {
                $manageClient->setBinaryPath($this->pluginSettings->getOwnResticBinaryPath());
            }
            $manageClient->setProcessTimeout($this->pluginSettings->getResticTimeout());
            $manageClient->setRepositoryPassword($backupRepository->getRepositoryPassword());
            $manageClient->setJsonOutput($isJsonOutput);
            $manageClient->setKeepDaily($backupRepository->getForgetDaily());
            $manageClient->setKeepWeekly($backupRepository->getForgetWeekly());
            $manageClient->setKeepMonthly($backupRepository->getForgetMonthly());
            $manageClient->setKeepYearly($backupRepository->getForgetYearly());

            $output = $this->locationConfigurator->run(
                $manageClient,
                $backupRepository,
                static fn (RepositoryLocationTypes $type): ResultEntity => $manageClient->removeSnapshots($type)
            )->getOutput() ?? '';
            $this->eventDispatcher->dispatch(
                new AfterSnapshotsForgottenEvent($backupRepository, $output),
                AfterSnapshotsForgottenEvent::NAME
            );

            return $output;

        } catch (\Exception $e) {
            $this->logger->error($e->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
        }

        return '';
    }
}
