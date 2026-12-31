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
namespace MuckiFacilityPlugin\Core\Content\BackupRepository;

use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;

use MuckiFacilityPlugin\Core\Defaults as PluginDefaults;
use MuckiFacilityPlugin\Core\BackupTypes;
use MuckiFacilityPlugin\Core\PasswordSource;
use MuckiFacilityPlugin\Core\RepositoryLocation;
use MuckiFacilityPlugin\Entity\ForgetTypes;
use MuckiFacilityPlugin\Entity\BackupPathEntity;
use MuckiFacilityPlugin\Core\Content\BackupSchedule\BackupScheduleEntity;
use MuckiFacilityPlugin\Core\Content\DatabaseConnection\DatabaseConnectionEntity;
use MuckiFacilityPlugin\Core\Content\SshConnection\SshConnectionEntity;
use MuckiFacilityPlugin\Core\Content\S3Connection\S3ConnectionEntity;
use MuckiFacilityPlugin\Core\Content\BackupRepository\Uploads\BackupRepositoryUploadsCollection;

class BackupRepositoryEntity extends Entity
{
    use EntityIdTrait;

    /**
     * @var string
     */
    protected string $entity;

    /**
     * @var bool
     */
    protected bool $active = false;

    /**
     * technical name
     * @var string
     */
    protected string $name;

    /**
     * @var string
     */
    protected string $type;

    /**
     * @var string
     */
    protected string $repositoryPath;

    /**
     * @var string
     */
    protected string $repositoryPassword;

    /**
     * @var string one of MuckiFacilityPlugin\Core\PasswordSource
     */
    protected string $passwordSource = PasswordSource::PLAIN->value;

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
     * @var array<BackupPathEntity>
     */
    protected array $backupPaths;

    /**
     * Snapshot paths dismissed in the backup path suggestions, NULL or [] = nothing dismissed.
     *
     * @var array<int, string>|null
     */
    protected ?array $dismissedPathSuggestions = null;

    /**
     * restic --exclude patterns for the file paths of this repository
     *
     * @var array<int, string>|null
     */
    protected ?array $excludePatterns = null;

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

    /**
     * @var int|null percent, null = global setting
     */
    protected ?int $runtimeDiscrepancyThreshold = null;

    /**
     * @var int|null percent, null = global setting
     */
    protected ?int $storageDiscrepancyThreshold = null;

    /**
     * @var bool
     */
    protected bool $compress;

    /**
     * @var string
     */
    protected string $hostname = PluginDefaults::DEFAULT_REPOSITORY_HOST_NAME;

    /**
     * @return string
     */
    public function getEntity(): string
    {
        return $this->entity;
    }

    /**
     * @param string $entity
     */
    public function setEntity(string $entity): void
    {
        $this->entity = $entity;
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
     */
    public function setName(string $name): void
    {
        $this->name = $name;
    }

    /**
     * @return string
     */
    public function getType(): string
    {
        return $this->type;
    }

    /**
     * @param string $type
     * @return void
     */
    public function setType(string $type): void
    {
        $this->type = $type;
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
     * @return string
     */
    public function getPasswordSource(): string
    {
        return $this->passwordSource;
    }

    /**
     * @param string $passwordSource
     * @return void
     */
    public function setPasswordSource(string $passwordSource): void
    {
        $this->passwordSource = $passwordSource;
    }

    public function getPasswordSourceType(): PasswordSource
    {
        return PasswordSource::tryFrom($this->passwordSource) ?? PasswordSource::PLAIN;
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
     * @return array<int, string>
     */
    public function getDismissedPathSuggestions(): array
    {
        return $this->dismissedPathSuggestions ?? [];
    }

    /**
     * @param array<int, string>|null $dismissedPathSuggestions
     */
    public function setDismissedPathSuggestions(?array $dismissedPathSuggestions): void
    {
        $this->dismissedPathSuggestions = $dismissedPathSuggestions;
    }

    /**
     * @return array<int, string>
     */
    public function getExcludePatterns(): array
    {
        return $this->excludePatterns ?? [];
    }

    /**
     * @param array<int, string>|null $excludePatterns
     */
    public function setExcludePatterns(?array $excludePatterns): void
    {
        $this->excludePatterns = $excludePatterns;
    }

    /**
     * @return bool
     */
    public function isCompress(): bool
    {
        return $this->compress;
    }

    /**
     * @param bool $compress
     * @return void
     */
    public function setCompress(bool $compress): void
    {
        $this->compress = $compress;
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

    public function getRuntimeDiscrepancyThreshold(): ?int
    {
        return $this->runtimeDiscrepancyThreshold;
    }

    public function setRuntimeDiscrepancyThreshold(?int $runtimeDiscrepancyThreshold): void
    {
        $this->runtimeDiscrepancyThreshold = $runtimeDiscrepancyThreshold;
    }

    public function getStorageDiscrepancyThreshold(): ?int
    {
        return $this->storageDiscrepancyThreshold;
    }

    public function setStorageDiscrepancyThreshold(?int $storageDiscrepancyThreshold): void
    {
        $this->storageDiscrepancyThreshold = $storageDiscrepancyThreshold;
    }

    public function getHostname(): string
    {
        return $this->hostname;
    }

    public function setHostname(string $hostname): void
    {
        $this->hostname = $hostname;
    }
    protected ?string $databaseConnectionId = null;

    protected ?DatabaseConnectionEntity $databaseConnection = null;

    public function getDatabaseConnectionId(): ?string { return $this->databaseConnectionId; }
    public function setDatabaseConnectionId(?string $databaseConnectionId): void
    {
        $this->databaseConnectionId = $databaseConnectionId;
    }

    public function getDatabaseConnection(): ?DatabaseConnectionEntity { return $this->databaseConnection; }
    public function setDatabaseConnection(?DatabaseConnectionEntity $databaseConnection): void
    {
        $this->databaseConnection = $databaseConnection;
    }

    protected ?string $mirrorS3ConnectionId = null;

    protected ?string $mirrorS3Bucket = null;

    protected ?string $mirrorS3Prefix = null;

    protected ?S3ConnectionEntity $mirrorS3Connection = null;

    protected ?BackupRepositoryUploadsCollection $uploads = null;

    /**
     * @var string one of MuckiFacilityPlugin\Core\RepositoryLocation (local, sftp, s3)
     */
    protected string $locationType = 'local';

    protected ?string $sshConnectionId = null;

    protected ?SshConnectionEntity $sshConnection = null;

    protected ?string $s3ConnectionId = null;

    protected ?S3ConnectionEntity $s3Connection = null;

    protected ?string $s3Bucket = null;

    public function getLocationType(): string { return $this->locationType; }

    /**
     * Everything but a known local location counts as "no local folder" (unknown values must never be handed to the
     * local path rules or the file system).
     */
    public function hasLocalRepositoryFolder(): bool
    {
        return RepositoryLocation::tryFrom($this->locationType === '' ? 'local' : $this->locationType) === RepositoryLocation::LOCAL;
    }

    /**
     * The repository path for the local path rules (Settings): only set for local repositories, null for SFTP/S3
     * where the path lives on another host.
     */
    public function getLocalRepositoryPath(): ?string
    {
        return $this->hasLocalRepositoryFolder() ? $this->getRepositoryPath() : null;
    }
    public function setLocationType(string $locationType): void { $this->locationType = $locationType; }

    public function getSshConnectionId(): ?string { return $this->sshConnectionId; }
    public function setSshConnectionId(?string $sshConnectionId): void { $this->sshConnectionId = $sshConnectionId; }

    public function getSshConnection(): ?SshConnectionEntity { return $this->sshConnection; }
    public function setSshConnection(?SshConnectionEntity $sshConnection): void { $this->sshConnection = $sshConnection; }

    public function getS3ConnectionId(): ?string { return $this->s3ConnectionId; }
    public function setS3ConnectionId(?string $s3ConnectionId): void { $this->s3ConnectionId = $s3ConnectionId; }

    public function getS3Connection(): ?S3ConnectionEntity { return $this->s3Connection; }
    public function setS3Connection(?S3ConnectionEntity $s3Connection): void { $this->s3Connection = $s3Connection; }

    public function getS3Bucket(): ?string { return $this->s3Bucket; }
    public function setS3Bucket(?string $s3Bucket): void { $this->s3Bucket = $s3Bucket; }

    public function getMirrorS3ConnectionId(): ?string { return $this->mirrorS3ConnectionId; }
    public function setMirrorS3ConnectionId(?string $mirrorS3ConnectionId): void
    {
        $this->mirrorS3ConnectionId = $mirrorS3ConnectionId;
    }

    public function getMirrorS3Bucket(): ?string { return $this->mirrorS3Bucket; }
    public function setMirrorS3Bucket(?string $mirrorS3Bucket): void { $this->mirrorS3Bucket = $mirrorS3Bucket; }

    public function getMirrorS3Prefix(): ?string { return $this->mirrorS3Prefix; }
    public function setMirrorS3Prefix(?string $mirrorS3Prefix): void { $this->mirrorS3Prefix = $mirrorS3Prefix; }

    public function getMirrorS3Connection(): ?S3ConnectionEntity { return $this->mirrorS3Connection; }
    public function setMirrorS3Connection(?S3ConnectionEntity $mirrorS3Connection): void
    {
        $this->mirrorS3Connection = $mirrorS3Connection;
    }

    public function getUploads(): ?BackupRepositoryUploadsCollection { return $this->uploads; }
    public function setUploads(?BackupRepositoryUploadsCollection $uploads): void { $this->uploads = $uploads; }

    protected ?BackupScheduleEntity $schedule = null;

    public function getSchedule(): ?BackupScheduleEntity { return $this->schedule; }
    public function setSchedule(?BackupScheduleEntity $schedule): void { $this->schedule = $schedule; }
}
