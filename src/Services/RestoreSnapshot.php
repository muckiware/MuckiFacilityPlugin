<?php declare(strict_types=1);
/**
 * MuckiFacilityPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiFacility
 * @copyright  Copyright (c) 2024-2025 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiFacilityPlugin\Services;

use MuckiRestic\Entity\Result\ResultEntity;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Output\OutputInterface;

use MuckiRestic\Library\Restore;
use MuckiRestic\Core\RepositoryLocationTypes;

use MuckiFacilityPlugin\Core\Defaults as PluginDefaults;
use MuckiFacilityPlugin\Core\ConfigPath;
use MuckiFacilityPlugin\Core\BackupTypes;
use MuckiFacilityPlugin\Backup\BackupRunnerFactory;
use MuckiFacilityPlugin\Backup\BackupInterface;
use MuckiFacilityPlugin\Entity\BackupRepositorySettings;
use MuckiFacilityPlugin\Entity\BackupPathEntity;
use MuckiFacilityPlugin\Services\Content\BackupRepository;
use MuckiFacilityPlugin\Services\Content\BackupRepositoryChecks;
use MuckiFacilityPlugin\Services\SettingsInterface as PluginSettings;
use MuckiFacilityPlugin\Services\Helper as PluginHelper;
use MuckiFacilityPlugin\Services\ManageRepository as ManageService;
use MuckiFacilityPlugin\Services\CliOutput as ServicesCliOutput;
use MuckiFacilityPlugin\Services\Remote\RepositoryLocationConfigurator;

/**
 *
 */
class RestoreSnapshot
{
    /**
     * @var array<ResultEntity>
     */
    protected array $allResults = [];

    /**
     * @param LoggerInterface $logger
     * @param BackupRepository $backupRepository
     * @param SettingsInterface $pluginSettings
     * @param Helper $pluginHelper
     * @param CliOutput $servicesCliOutput
     */
    public function __construct(
        protected LoggerInterface $logger,
        protected BackupRepository $backupRepository,
        protected PluginSettings $pluginSettings,
        protected PluginHelper $pluginHelper,
        protected ServicesCliOutput $servicesCliOutput,
        protected RepositoryLocationConfigurator $locationConfigurator
    )
    {}

    /**
     * @return array<ResultEntity>
     */
    public function getAllResults(): array
    {
        return $this->allResults;
    }

    /**
     * @param array<ResultEntity> $allResults
     * @return void
     */
    public function addAllResult(array $allResults): void
    {
        $this->allResults = array_merge($this->allResults, $allResults);
    }

    /**
     * @param BackupRepositorySettings $createBackup
     * @param bool $isJsonOutput
     * @return void
     * @throws \MuckiRestic\Exception\InvalidConfigurationException
     * @throws \MuckiFacilityPlugin\Exception\RemoteLocationException
     */
    public function restoreSnapshot(BackupRepositorySettings $createBackup, bool $isJsonOutput=true): void
    {
        $restoreClient = $this->prepareRestoreClient(
            $createBackup->getSnapshotId(),
            $createBackup,
            $isJsonOutput
        );

        $restore = $this->locationConfigurator->run(
            $restoreClient,
            $createBackup,
            static fn (RepositoryLocationTypes $type): ResultEntity => $restoreClient->createRestore($type)
        );
        $this->addAllResult([$restore]);
    }

    /**
     * @param string $snapshotId
     * @param BackupRepositorySettings $createBackup
     * @param bool $isJsonOutput
     * @return Restore
     */
    public function prepareRestoreClient(
        string $snapshotId,
        BackupRepositorySettings $createBackup,
        bool $isJsonOutput=true
    ): Restore
    {
        $restoreClient = $this->createRestoreClient();
        if($this->pluginSettings->hasOwnResticBinaryPath()) {
            $restoreClient->setBinaryPath($this->pluginSettings->getOwnResticBinaryPath());
        }
        $restoreClient->setProcessTimeout($this->pluginSettings->getResticTimeout());

        $restoreClient->setRepositoryPassword($createBackup->getRepositoryPassword());
        // the location (local path, SFTP, S3) is set per restic call by the location configurator
        $restoreClient->setRestoreTarget($createBackup->getRestorePath());
        $restoreClient->setRestoreItem($snapshotId);
        $restoreClient->setJsonOutput($isJsonOutput);

        return $restoreClient;
    }

    protected function createRestoreClient(): Restore
    {
        return Restore::create();
    }

    /**
     * @param string $backupRepositoryId
     * @return BackupRepositorySettings
     */
    public function prepareRestoreBackup(string $backupRepositoryId): BackupRepositorySettings
    {
        if($this->servicesCliOutput->isCli()) {
            $this->servicesCliOutput->printCliOutputNewline('Prepare restore...');
        }

        $backupRepository = $this->backupRepository->getBackupRepositoryById($backupRepositoryId);
        $createBackup = new BackupRepositorySettings();

        if($backupRepository) {

            $createBackup->setBackupRepositoryId($backupRepositoryId);
            $createBackup->setBackupType($backupRepository->getType());
            $createBackup->setRestorePath($backupRepository->getRestorePath());
            $createBackup->setRepositoryPath($backupRepository->getRepositoryPath());
            $createBackup->setRepositoryPassword($backupRepository->getRepositoryPassword());
            $createBackup->setLocationFrom($backupRepository);
        }

        return $createBackup;
    }
}
