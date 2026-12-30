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
namespace MuckiFacilityPlugin\Backup\Files;

use Psr\Log\LoggerInterface;
use Shopware\Core\Content\ImportExport\Struct\Progress;
use Symfony\Component\Console\Helper\ProgressBar;

use MuckiRestic\Library\Backup;
use MuckiRestic\Entity\Result\ResultEntity;
use MuckiRestic\Core\RepositoryLocationTypes;

use MuckiFacilityPlugin\BackupRun\BackupRunTracker;
use MuckiFacilityPlugin\Core\Defaults as PluginDefaults;
use MuckiFacilityPlugin\Services\SettingsInterface as PluginSettings;
use MuckiFacilityPlugin\Entity\BackupRepositorySettings;
use MuckiFacilityPlugin\Entity\BackupPathEntity;
use MuckiFacilityPlugin\Backup\BackupInterface;
use MuckiRestic\Exception\InvalidConfigurationException;
use MuckiFacilityPlugin\Services\CliOutput as ServicesCliOutput;
use MuckiFacilityPlugin\Services\Remote\RepositoryLocationConfigurator;

/**
 *
 */
class FilesRunner implements BackupInterface
{
    /**
     * @var array<ResultEntity>
     */
    protected array $backupResults = [];

    /**
     * @param LoggerInterface $logger
     * @param PluginSettings $pluginSettings
     * @param BackupRepositorySettings $createBackup
     * @param ServicesCliOutput $servicesCliOutput
     * @param RepositoryLocationConfigurator $locationConfigurator
     */
    public function __construct(
        protected LoggerInterface $logger,
        protected PluginSettings $pluginSettings,
        protected BackupRepositorySettings $createBackup,
        protected ServicesCliOutput $servicesCliOutput,
        protected RepositoryLocationConfigurator $locationConfigurator,
        protected ?BackupRunTracker $runTracker = null
    ) {}

    /**
     * @return ResultEntity[]
     */
    public function getBackupResults(): array
    {
        return $this->backupResults;
    }

    /**
     * @param ResultEntity $backupResult
     * @return void
     */
    public function addBackupResult(ResultEntity $backupResult): void
    {
        $this->backupResults[] = $backupResult;
    }

    /**
     * @throws InvalidConfigurationException
     * @throws \MuckiFacilityPlugin\Exception\RemoteLocationException
     */
    public function createBackupData(bool $isJsonOutput=true): void
    {
        $progress = null;
        $progressBar = null;

        $backupClient = $this->prepareBackupClient($isJsonOutput);

        if(!empty($this->createBackup->getBackupPaths())) {

            $totalCounter = count($this->createBackup->getBackupPaths());

            if($this->servicesCliOutput->isCli()) {

                $progress = $this->servicesCliOutput->prepareProgress($totalCounter);
                $progressBar = $this->servicesCliOutput->prepareProgressBar($progress, $totalCounter);
                $this->servicesCliOutput->setProgressMessage('Paths');
            }

            /** @var BackupPathEntity $backupPath */
            foreach ($this->createBackup->getBackupPaths() as $index => $backupPath) {

                $this->setProgressStatus($progress, $progressBar);

                $backupClient->setBackupPath($backupPath->getBackupPath());
                if($backupPath->isCompress()) {
                    $backupClient->setCompress(true);
                }

                $this->runTracker?->pathProgress($index + 1, $totalCounter);

                // credential files of remote locations exist only during this one restic call
                $createBackup = $this->locationConfigurator->run(
                    $backupClient,
                    $this->createBackup,
                    static fn (RepositoryLocationTypes $type): ResultEntity => $backupClient->createBackup($type)
                );
                $this->addBackupResult($createBackup);
                $this->logger->info($createBackup->getOutput(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
            }
        }
    }

    /**
     * @param Progress|null $progress
     * @param ProgressBar|null $progressBar
     * @return void
     */
    public function setProgressStatus(?Progress $progress, ?ProgressBar $progressBar): void
    {
        if ($this->servicesCliOutput->isCli() && $progress && $progressBar) {

            if ($progress->getOffset() >= $progress->getTotal()) {
                $progressBar->setProgress($progress->getTotal());
            } else {
                $progressBar->advance();
                $progressBar->display();
            }
        }
    }

    /**
     * @throws InvalidConfigurationException|\MuckiRestic\Exception\InvalidRepLocationException
     */
    public function checkBackupData(): void
    {
        $backupClient = $this->prepareBackupClient();
        $checkBackup = $this->locationConfigurator->run(
            $backupClient,
            $this->createBackup,
            static fn (RepositoryLocationTypes $type): ResultEntity => $backupClient->checkBackup($type)
        );
        $this->addBackupResult($checkBackup);

        $this->logger->info($checkBackup->getOutput(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
    }

    /**
     * @return mixed
     */
    public function getBackupData(): mixed
    {
        return array();
    }

    /**
     * @param mixed $data
     * @return void
     */
    public function saveBackupData(mixed $data): void
    {
        // TODO: Implement saveBackupData() method.
    }

    /**
     * @return void
     */
    public function removeBackupData(): void
    {
        // TODO: Implement removeBackupData() method.
    }

    /**
     * @param bool $isJsonOutput
     * @return Backup
     */
    public function prepareBackupClient(bool $isJsonOutput=true): Backup
    {
        $backupClient = $this->createBackupClient();
        if($this->pluginSettings->hasOwnResticBinaryPath()) {
            $backupClient->setBinaryPath($this->pluginSettings->getOwnResticBinaryPath());
        }
        $backupClient->setProcessTimeout($this->pluginSettings->getResticTimeout());
        $backupClient->setRepositoryPassword($this->createBackup->getRepositoryPassword());
        // the location (local path, SFTP, S3) is set per restic call by the location configurator
        $backupClient->setJsonOutput($isJsonOutput);
        $backupClient->setHostName($this->createBackup->getHostName());
        $backupClient->setExcludes($this->createBackup->getExcludePatterns());

        // Otherwise restic would unlock+prune before every path; forget --prune already does that.
        $backupClient->setSkipPrepareBackup(true);

        return $backupClient;
    }

    protected function createBackupClient(): Backup
    {
        return Backup::create();
    }
}
