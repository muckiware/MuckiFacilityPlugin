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
namespace MuckiFacilityPlugin\Entity;

use MuckiFacilityPlugin\Core\Defaults as PluginDefaults;
use MuckiFacilityPlugin\Core\RepositoryLocation;
use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryEntity;
use MuckiFacilityPlugin\Exception\RemoteLocationException;

/**
 *
 */
class BackupRepositorySettings
{
    /**
     * @var string
     */
    protected string $resticPath = 'restic';
    /**
     * @var string
     */
    protected string $backupRepositoryId;
    /**
     * @var bool
     */
    protected bool $active = false;
    /**
     * @var string
     */
    protected string $name;
    /**
     * @var string
     */
    protected string $backupType;

    /**
     * @var string
     */
    protected string $repositoryPath;
    /**
     * @var string
     */
    protected string $repositoryPassword;
    /**
     * @var array<BackupPathEntity> $backupPaths
     */
    protected array $backupPaths;
    /**
     * @var string
     */
    protected string $restorePath;
    /**
     * @var string|null
     */
    protected ?string $dbDumpPath = null;

    protected string $preBackupCommandType = 'none';
    protected string $preBackupCommand = '';
    protected string $preBackupCommandArguments = '';
    protected bool $preBackupFailOnError = true;
    protected string $postBackupCommandType = 'none';
    protected string $postBackupCommand = '';
    protected string $postBackupCommandArguments = '';
    protected bool $postBackupFailOnError = true;

    /**
     * @var string
     */
    protected string $snapshotId;

    /**
     * @var int
     */
    protected int $forgetDaily;
    /**
     * @var int
     */
    protected int $forgetWeekly;
    /**
     * @var int
     */
    protected int $forgetMonthly;
    /**
     * @var int
     */
    protected int $forgetYearly;

    protected string $hostName = PluginDefaults::DEFAULT_REPOSITORY_HOST_NAME;

    /**
     * @return string
     */
    public function getBackupRepositoryId(): string
    {
        return $this->backupRepositoryId;
    }

    /**
     * @param string $backupRepositoryId
     * @return void
     */
    public function setBackupRepositoryId(string $backupRepositoryId): void
    {
        $this->backupRepositoryId = $backupRepositoryId;
    }

    /**
     * @return bool
     */
    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * @param bool $active
     * @return void
     */
    public function setActive(bool $active): void
    {
        $this->active = $active;
    }

    /**
     * @return string
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @param string $name
     * @return void
     */
    public function setName(string $name): void
    {
        $this->name = $name;
    }

    /**
     * @return string
     */
    public function getBackupType(): string
    {
        return $this->backupType;
    }

    /**
     * @param string $backupType
     * @return void
     */
    public function setBackupType(string $backupType): void
    {
        $this->backupType = $backupType;
    }

    /**
     * @return string
     */
    public function getRepositoryPath(): string
    {
        return $this->repositoryPath;
    }

    /**
     * @param string $repositoryPath
     * @return void
     */
    public function setRepositoryPath(string $repositoryPath): void
    {
        $this->repositoryPath = $repositoryPath;
    }

    /**
     * True once setRepositoryPath() has been called. repositoryPath is a typed property
     * without a default, so getRepositoryPath() throws \Error before that — callers that
     * cannot guarantee it was set (e.g. paths shared with tests building this DTO by hand)
     * should check this first.
     */
    public function hasBackupRepositoryId(): bool
    {
        return isset($this->backupRepositoryId) && $this->backupRepositoryId !== '';
    }

    /**
     * Not set for a dump started from the CLI (muckiware:db:dump).
     */
    public function hasName(): bool
    {
        return isset($this->name) && $this->name !== '';
    }

    public function hasRepositoryPath(): bool
    {
        return isset($this->repositoryPath) && $this->repositoryPath !== '';
    }

    /**
     * @return string
     */
    public function getRepositoryPassword(): string
    {
        return $this->repositoryPassword;
    }

    /**
     * @param string $repositoryPassword
     * @return void
     */
    public function setRepositoryPassword(string $repositoryPassword): void
    {
        $this->repositoryPassword = $repositoryPassword;
    }

    /**
     * @return array<BackupPathEntity>
     */
    public function getBackupPaths(): array
    {
        return $this->backupPaths;
    }

    /**
     * @param array<BackupPathEntity> $backupPaths
     * @return void
     */
    public function setBackupPaths(array $backupPaths): void
    {
        $this->backupPaths = $backupPaths;
    }

    /**
     * @return string
     */
    public function getRestorePath(): string
    {
        return $this->restorePath;
    }

    /**
     * @param string $restorePath
     * @return void
     */
    public function setRestorePath(string $restorePath): void
    {
        $this->restorePath = $restorePath;
    }

    /**
     * True once setRestorePath() has been called — see hasRepositoryPath() for why this
     * exists. restorePath is only ever populated on the restore path today, never for a plain
     * backup run.
     */
    public function hasRestorePath(): bool
    {
        return isset($this->restorePath) && $this->restorePath !== '';
    }

    /**
     * @return string|null
     */
    public function getDbDumpPath(): ?string
    {
        return $this->dbDumpPath;
    }

    /**
     * @param string|null $dbDumpPath
     * @return void
     */
    public function setDbDumpPath(?string $dbDumpPath): void
    {
        $this->dbDumpPath = $dbDumpPath;
    }

    public function getPreBackupCommandType(): string
    {
        return $this->preBackupCommandType;
    }

    public function setPreBackupCommandType(string $preBackupCommandType): void
    {
        $this->preBackupCommandType = $preBackupCommandType;
    }

    public function getPreBackupCommand(): string
    {
        return $this->preBackupCommand;
    }

    public function setPreBackupCommand(string $preBackupCommand): void
    {
        $this->preBackupCommand = $preBackupCommand;
    }

    public function getPreBackupCommandArguments(): string
    {
        return $this->preBackupCommandArguments;
    }

    public function setPreBackupCommandArguments(string $preBackupCommandArguments): void
    {
        $this->preBackupCommandArguments = $preBackupCommandArguments;
    }

    public function isPreBackupFailOnError(): bool
    {
        return $this->preBackupFailOnError;
    }

    public function setPreBackupFailOnError(bool $preBackupFailOnError): void
    {
        $this->preBackupFailOnError = $preBackupFailOnError;
    }

    public function getPostBackupCommandType(): string
    {
        return $this->postBackupCommandType;
    }

    public function setPostBackupCommandType(string $postBackupCommandType): void
    {
        $this->postBackupCommandType = $postBackupCommandType;
    }

    public function getPostBackupCommand(): string
    {
        return $this->postBackupCommand;
    }

    public function setPostBackupCommand(string $postBackupCommand): void
    {
        $this->postBackupCommand = $postBackupCommand;
    }

    public function getPostBackupCommandArguments(): string
    {
        return $this->postBackupCommandArguments;
    }

    public function setPostBackupCommandArguments(string $postBackupCommandArguments): void
    {
        $this->postBackupCommandArguments = $postBackupCommandArguments;
    }

    public function isPostBackupFailOnError(): bool
    {
        return $this->postBackupFailOnError;
    }

    public function setPostBackupFailOnError(bool $postBackupFailOnError): void
    {
        $this->postBackupFailOnError = $postBackupFailOnError;
    }

    /**
     * @return string
     */
    public function getSnapshotId(): string
    {
        return $this->snapshotId;
    }

    /**
     * @param string $snapshotId
     * @return void
     */
    public function setSnapshotId(string $snapshotId): void
    {
        $this->snapshotId = $snapshotId;
    }

    /**
     * @return int
     */
    public function getForgetDaily(): int
    {
        return $this->forgetDaily;
    }

    /**
     * @param int $forgetDaily
     * @return void
     */
    public function setForgetDaily(int $forgetDaily): void
    {
        $this->forgetDaily = $forgetDaily;
    }

    /**
     * @return int
     */
    public function getForgetWeekly(): int
    {
        return $this->forgetWeekly;
    }

    /**
     * @param int $forgetWeekly
     * @return void
     */
    public function setForgetWeekly(int $forgetWeekly): void
    {
        $this->forgetWeekly = $forgetWeekly;
    }

    /**
     * @return int
     */
    public function getForgetMonthly(): int
    {
        return $this->forgetMonthly;
    }

    /**
     * @param int $forgetMonthly
     * @return void
     */
    public function setForgetMonthly(int $forgetMonthly): void
    {
        $this->forgetMonthly = $forgetMonthly;
    }

    /**
     * @return int
     */
    public function getForgetYearly(): int
    {
        return $this->forgetYearly;
    }

    /**
     * @param int $forgetYearly
     * @return void
     */
    public function setForgetYearly(int $forgetYearly): void
    {
        $this->forgetYearly = $forgetYearly;
    }

    /**
     * @return string
     */
    public function getResticPath(): string
    {
        return $this->resticPath;
    }

    /**
     * @param string $resticPath
     * @return void
     */
    public function setResticPath(string $resticPath): void
    {
        $this->resticPath = $resticPath;
    }

    public function getHostName(): string
    {
        return $this->hostName;
    }

    public function setHostName(string $hostName): void
    {
        $this->hostName = $hostName;
    }

    /**
     * @var string|null null = standard connection (DATABASE_URL)
     */
    protected ?string $databaseConnectionId = null;

    public function getDatabaseConnectionId(): ?string
    {
        return $this->databaseConnectionId;
    }

    public function setDatabaseConnectionId(?string $databaseConnectionId): void
    {
        $this->databaseConnectionId = $databaseConnectionId;
    }

    protected RepositoryLocation $location = RepositoryLocation::LOCAL;
    protected ?string $sshConnectionId = null;
    protected ?string $s3ConnectionId = null;
    protected ?string $s3Bucket = null;

    public function getLocation(): RepositoryLocation { return $this->location; }

    /**
     * The repository path for the local path rules (Settings): only for local repositories that have a path, null
     * for SFTP/S3 (the path lives on another host and protects nothing here).
     */
    public function getLocalRepositoryPath(): ?string
    {
        if ($this->location->isRemote() || !$this->hasRepositoryPath()) {
            return null;
        }

        return $this->getRepositoryPath();
    }
    public function setLocation(RepositoryLocation $location): void { $this->location = $location; }

    public function getSshConnectionId(): ?string { return $this->sshConnectionId; }
    public function setSshConnectionId(?string $sshConnectionId): void { $this->sshConnectionId = $sshConnectionId; }

    public function getS3ConnectionId(): ?string { return $this->s3ConnectionId; }
    public function setS3ConnectionId(?string $s3ConnectionId): void { $this->s3ConnectionId = $s3ConnectionId; }

    public function getS3Bucket(): ?string { return $this->s3Bucket; }
    public function setS3Bucket(?string $s3Bucket): void { $this->s3Bucket = $s3Bucket; }

    /**
     * Takes location, connections and bucket of a stored repository.
     *
     * @throws RemoteLocationException when the stored location is unknown
     */
    public function setLocationFrom(BackupRepositoryEntity $repository): void
    {
        $this->location = RepositoryLocation::fromStored($repository->getLocationType());
        $this->sshConnectionId = $repository->getSshConnectionId();
        $this->s3ConnectionId = $repository->getS3ConnectionId();
        $this->s3Bucket = $repository->getS3Bucket();
    }

    /**
     * @var list<string>
     */
    protected array $excludePatterns = [];

    /**
     * @return list<string>
     */
    public function getExcludePatterns(): array
    {
        return $this->excludePatterns;
    }

    /**
     * Trims every pattern and drops empty and duplicate entries, so a pasted list with blank
     * lines never reaches restic as an empty --exclude.
     *
     * @param array<int, string> $excludePatterns
     */
    public function setExcludePatterns(array $excludePatterns): void
    {
        $patterns = array_filter(array_map('trim', $excludePatterns), static fn (string $pattern): bool => $pattern !== '');
        $this->excludePatterns = array_values(array_unique($patterns));
    }
}
