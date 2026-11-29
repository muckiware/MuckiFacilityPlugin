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
namespace MuckiFacilityPlugin\Backup\Database;

use Psr\Log\LoggerInterface;

use MuckiFacilityPlugin\Core\Defaults as PluginDefaults;
use MuckiFacilityPlugin\Backup\BackupInterface;
use MuckiFacilityPlugin\Services\SettingsInterface;
use MuckiFacilityPlugin\Entity\BackupRepositorySettings;
use MuckiFacilityPlugin\Entity\DatabaseBackupTarget;
use MuckiFacilityPlugin\Entity\DatabaseInspection;
use MuckiFacilityPlugin\Entity\DumpReport;
use MuckiFacilityPlugin\Exception\DatabaseBackupFailedException;

class CompleteFileRunner implements BackupInterface, DumpFailureAwareInterface, DumpWarningAwareInterface
{
    /**
     * @var array<int, string>
     */
    protected array $dumpFailures = [];

    protected ?DumpReport $dumpReport = null;

    public function __construct(
        protected LoggerInterface $logger,
        protected SettingsInterface $pluginSettings,
        protected BackupRepositorySettings $createBackup,
        protected DatabaseBackupTarget $target,
        protected DumpArchiver $dumpArchiver,
        protected SkippedObjectsWriter $skippedObjectsWriter
    ) {}
    /**
     * @throws DatabaseBackupFailedException for a configured connection, the default connection only logs
     */
    public function createBackupData(bool $isJsonOutput=true): void
    {
        $connection = $this->target->getConnection();
        $dumper = $this->target->getDumper();
        $this->dumpFailures = [];
        $this->dumpReport = null;
        $inspection = null;
        $companionPath = null;

        try {
            $dumpFile = $this->createBackupFileName($connection->getDatabaseName());

            if ($dumper instanceof InspectingDatabaseDumperInterface) {
                $inspection = $dumper->inspect($connection);
                $dumper->dumpInspected($connection, $dumpFile, $inspection);
                $companionPath = $this->writeCompanionFile($dumpFile, $inspection);
            } else {
                $dumper->dump($connection, $dumpFile);
            }

            if($this->pluginSettings->isCompressDbBackupEnabled()) {
                $this->dumpArchiver->archive($dumpFile);
            }
        } catch (DatabaseBackupFailedException $e) {
            $this->handleFailure($e, $inspection, $companionPath);
            return;
        }

        if ($inspection !== null) {
            $this->dumpReport = DumpReport::fromInspection($inspection, $companionPath);
        }
    }

    /**
     * Default connection: log, remember for Services\Backup and go on. Own connection: abort the backup run.
     * The skipped objects of a successful inspection are kept even if the dump failed afterwards.
     *
     * @throws DatabaseBackupFailedException
     */
    protected function handleFailure(
        DatabaseBackupFailedException $e,
        ?DatabaseInspection $inspection = null,
        ?string $companionPath = null
    ): void {
        if(!$this->target->isDefault()) {
            throw new DatabaseBackupFailedException(sprintf(
                'Database backup for connection "%s" failed: %s',
                $this->target->getConnectionName(),
                $e->getMessage()
            ), 0, $e);
        }
        $this->dumpFailures[] = $e->getMessage();
        $this->logger->error($e->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
        if ($inspection !== null) {
            $this->dumpReport = DumpReport::fromInspection($inspection, $companionPath);
        }
    }

    /**
     * @throws DatabaseBackupFailedException
     */
    protected function writeCompanionFile(string $dumpFile, DatabaseInspection $inspection): ?string
    {
        $basePath = substr($dumpFile, 0, -strlen('.backup.sql'));

        try {
            return $this->skippedObjectsWriter->write(dirname($basePath), basename($basePath), $inspection);
        } catch (\RuntimeException $e) {
            throw new DatabaseBackupFailedException('Cannot write skipped objects file: ' . $e->getMessage(), 0, $e);
        }
    }

    public function getDumpReport(): ?DumpReport
    {
        return $this->dumpReport;
    }

    public function getDumpFailures(): array
    {
        return $this->dumpFailures;
    }

    public function getBackupData(): mixed
    {
        return array();
    }

    public function saveBackupData(mixed $data): void
    {
        // TODO: Implement saveBackupData() method.
    }

    public function removeBackupData(): void
    {
        // TODO: Implement removeBackupData() method.
    }

    public function checkBackupData(): void
    {
        // TODO: Implement checkBackupData() method.
    }

    public function getBackupResults(): array
    {
        // TODO: Implement getBackupResult() method.
        return array();
    }

    public function createBackupFileName(string $databaseName, bool $useSubFolder=false): string
    {
        $backupPath = $this->pluginSettings->getBackupPath(
            $useSubFolder,
            $this->createBackup->getDbDumpPath(),
            $this->createBackup->hasRepositoryPath() ? $this->createBackup->getRepositoryPath() : null,
            $this->createBackup->hasRestorePath() ? $this->createBackup->getRestorePath() : null
        );
        $backupDateTimeStamp = $this->pluginSettings->getDateTimestamp();
        $backupFileName = '';

        if($backupPath !== '') {
            $backupFileName = $backupPath.'/';
        }

        if($backupDateTimeStamp !== '') {
            $backupFileName .= $backupDateTimeStamp.'_';
        }

        if($databaseName !== '') {
            $backupFileName .= $databaseName;
        }

        return $backupFileName.'.backup.sql';
    }
}
