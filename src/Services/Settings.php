<?php declare(strict_types=1);
/**
 * MuckiFacilityPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiFacility
 * @copyright  Copyright (c) 2024 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiFacilityPlugin\Services;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;

use MuckiFacilityPlugin\Core\Defaults as PluginDefaults;
use MuckiFacilityPlugin\Services\Helper as PluginHelper;
use MuckiFacilityPlugin\Core\ConfigPath;
use MuckiFacilityPlugin\Core\DumpPathRejection;
use MuckiFacilityPlugin\Core\MysqlDumpOption;

class Settings implements SettingsInterface
{
    /**
     * Control characters and characters a shell still interprets inside double quotes.
     */
    private const INVALID_DUMP_PATH_CHARACTERS = '/[\x00-\x1F\x7F$`"\\\\]/';

    /**
     * Absolute system directories a database dump must never be written to and cleaned out of.
     *
     * @var array<int, string>
     */
    private const BLOCKED_ABSOLUTE_PATHS = [
        '/etc', '/proc', '/sys', '/boot', '/root', '/bin', '/sbin', '/usr', '/lib', '/lib64', '/dev', '/run',
        '/var/log', '/var/lib', '/var/run', '/var/spool', '/var/cache', '/var/backups',
    ];

    /**
     * Subdirectories of the project itself that must never be used, relative to the project dir.
     *
     * @var array<int, string>
     */
    private const BLOCKED_PROJECT_SUBDIRECTORIES = [
        'public', 'vendor', 'config', 'bin', 'custom', '.git', 'var/log', 'var/cache',
    ];

    public function __construct(
        protected SystemConfigService $config,
        protected KernelInterface $kernel,
        protected PluginHelper $pluginHelper,
        protected LoggerInterface $logger
    )
    {}
    
    public function isEnabled(): bool
    {
        return $this->config->getBool(ConfigPath::CONFIG_PATH_ACTIVE->value);
    }

    public function isCompressDbBackupEnabled(): bool
    {
        return $this->config->getBool(ConfigPath::CONFIG_PATH_COMPRESS_DB_BACKUP->value);
    }

    /**
     * A failed dump on the default connection aborts the whole backup run (own connections always do).
     */
    public function isFailOnDumpErrorEnabled(): bool
    {
        return $this->config->getBool(ConfigPath::CONFIG_PATH_FAIL_ON_DUMP_ERROR->value);
    }

    /**
     * Invalid views and triggers/routines/events with a missing DEFINER are left out of the database
     * dump. A never saved setting counts as on.
     */
    public function isSkipInvalidObjectsEnabled(): bool
    {
        $value = $this->config->get(ConfigPath::CONFIG_PATH_SKIP_INVALID_OBJECTS->value);
        if($value === null) {
            return true;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * A hanging mysqldump would hold the global backup lock forever. Setting in minutes, never saved =
     * Defaults::DB_DUMP_TIMEOUT_MINUTES, 0 = no limit.
     */
    public function getDbDumpTimeout(): int
    {
        return $this->getIntSetting(ConfigPath::CONFIG_PATH_DB_DUMP_TIMEOUT, PluginDefaults::DB_DUMP_TIMEOUT_MINUTES) * 60;
    }

    /**
     * Wall clock limit for every restic process (backup, check, forget/prune, restore, ...). Without it
     * muckiware/restic stops each process after 3600 s. Setting in minutes, never saved =
     * Defaults::RESTIC_TIMEOUT_MINUTES, 0 = no limit (null for muckiware/restic, which rejects 0).
     */
    public function getResticTimeout(): ?float
    {
        $minutes = $this->getIntSetting(ConfigPath::CONFIG_PATH_RESTIC_TIMEOUT, PluginDefaults::RESTIC_TIMEOUT_MINUTES);

        return $minutes === 0 ? null : (float) ($minutes * 60);
    }

    public function getRuntimeDiscrepancyThreshold(): int
    {
        return $this->getIntSetting(ConfigPath::CONFIG_PATH_RUNTIME_DISCREPANCY_THRESHOLD, PluginDefaults::DISCREPANCY_THRESHOLD_PERCENT);
    }

    public function getStorageDiscrepancyThreshold(): int
    {
        return $this->getIntSetting(ConfigPath::CONFIG_PATH_STORAGE_DISCREPANCY_THRESHOLD, PluginDefaults::DISCREPANCY_THRESHOLD_PERCENT);
    }

    /**
     * Value of an int setting, never saved = $default, negative values count as 0.
     */
    private function getIntSetting(ConfigPath $configPath, int $default): int
    {
        $value = $this->config->get($configPath->value);
        if($value === null || $value === '') {
            $value = $default;
        }

        return max(0, (int) $value);
    }

    /**
     * One bool setting per option. A never saved setting counts as its default, so
     * --no-tablespaces stays active until it is switched off explicitly.
     *
     * @return array<int, MysqlDumpOption>
     */
    public function getDefaultConnectionDumpOptions(): array
    {
        return array_values(array_filter(
            MysqlDumpOption::cases(),
            fn (MysqlDumpOption $option): bool => $this->isDumpOptionEnabled($option)
        ));
    }

    protected function isDumpOptionEnabled(MysqlDumpOption $option): bool
    {
        $value = $this->config->get(ConfigPath::CONFIG_PATH_MYSQLDUMP_OPTION_PREFIX->value.ucfirst($option->value));
        if($value === null) {
            return in_array($option, MysqlDumpOption::DEFAULTS, true);
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function getDateTimeStringFormat(): string
    {
        return PluginDefaults::CURRENT_DATETIME_STR_FORMAT;
    }

    public function getDateStringFormat(): string
    {
        return PluginDefaults::CURRENT_DATE_STR_FORMAT;
    }

    public function getDatabaseUrl(): string
    {
        return trim((string) EnvironmentHelper::getVariable('DATABASE_URL', getenv('DATABASE_URL')));
    }

    /**
     * Resolves the target directory for a database dump.
     *
     * Without an own dump path the default path below the project dir is used. An own dump path
     * starting with a slash is taken as it is, any other value is resolved against the project dir.
     *
     * @param bool $useSubFolder Append a sub folder named by the current date
     * @param string|null $ownDumpPath Dump path configured on the backup repository
     * @param string|null $repositoryPath The same repository's restic repository path
     * @param string|null $restorePath The same repository's restore path
     */
    public function getBackupPath(
        bool $useSubFolder=false,
        ?string $ownDumpPath=null,
        ?string $repositoryPath=null,
        ?string $restorePath=null
    ): string
    {
        $backupPath = $this->resolveOwnDumpPath($ownDumpPath, $repositoryPath, $restorePath);
        if($backupPath === null) {
            return $this->getDefaultBackupPath($useSubFolder);
        }

        if($useSubFolder) {
            $backupPath .= '/'.$this->getDatestamp();
        }

        if(!$this->pluginHelper->ensureDirectoryExists($backupPath)) {
            $this->logger->error(
                'Own database dump path could not be created, using default path instead: '.$backupPath,
                PluginDefaults::DEFAULT_LOGGER_CONFIG
            );
            return $this->getDefaultBackupPath($useSubFolder);
        }

        return $backupPath;
    }

    public function getDefaultBackupPath(bool $useSubFolder=false): string
    {
        if($useSubFolder) {
            $backupPath = $this->kernel->getProjectDir().PluginDefaults::DATABASE_BACKUP_PATH.'/'.$this->getDatestamp();
        } else {
            $backupPath = $this->kernel->getProjectDir().PluginDefaults::DATABASE_BACKUP_PATH;
        }

        if(!$this->pluginHelper->ensureDirectoryExists($backupPath)) {
            $this->logger->error(
                'Default database dump path could not be created: '.$backupPath,
                PluginDefaults::DEFAULT_LOGGER_CONFIG
            );
        }

        return $backupPath;
    }

    /**
     * Returns the absolute dump path for a configured value or null when the default path applies.
     *
     * The dump directory gets removed recursively before and after every database backup, so an
     * unsafe value has to fall back to the default path instead of being used.
     */
    protected function resolveOwnDumpPath(
        ?string $ownDumpPath,
        ?string $repositoryPath = null,
        ?string $restorePath = null
    ): ?string
    {
        if(trim((string) $ownDumpPath) === '') {
            return null;
        }

        $resolvedDumpPath = $this->resolveDumpPathValue((string) $ownDumpPath);
        $rejection = $this->getOwnDumpPathRejection($ownDumpPath, $repositoryPath, $restorePath);
        if($rejection === null) {
            return $resolvedDumpPath;
        }

        $this->logger->error($this->getRejectionLogMessage($rejection, $resolvedDumpPath, rtrim(trim((string) $ownDumpPath), '/')), PluginDefaults::DEFAULT_LOGGER_CONFIG);

        return null;
    }

    protected function getRejectionLogMessage(DumpPathRejection $rejection, string $resolvedDumpPath, string $configuredValue): string
    {
        return match ($rejection) {
            DumpPathRejection::ROOT_DIRECTORY =>
                'Own database dump path must not be the root directory, using default path instead',
            DumpPathRejection::RELATIVE_SEGMENT =>
                'Own database dump path must not contain relative path segments, using default path instead: '.$configuredValue,
            DumpPathRejection::PROJECT_DIR_OR_PARENT =>
                'Own database dump path must not be the project dir or a parent of it, using default path instead: '.$resolvedDumpPath,
            DumpPathRejection::OVERLAPS_REPOSITORY_OR_RESTORE_PATH =>
                'Own database dump path must not overlap with the repository or restore path, using default path instead: '.$resolvedDumpPath,
            DumpPathRejection::BLOCKED_PATH =>
                'Own database dump path must not be a system directory or a sensitive project directory, using default path instead: '.$resolvedDumpPath,
            DumpPathRejection::OVERLAPS_DUMP_PATH =>
                'Path must not overlap with the database dump path: '.$resolvedDumpPath,
            // the value itself is not logged, it may contain control characters
            DumpPathRejection::INVALID_CHARACTERS =>
                'Own database dump path contains control or shell characters ($ ` " \\), using default path instead',
        };
    }

    /**
     * Trims the value, strips trailing slashes and resolves relative values against the project dir.
     */
    public function resolveDumpPathValue(string $ownDumpPath): string
    {
        $ownDumpPath = rtrim(trim($ownDumpPath), '/');
        if(str_starts_with($ownDumpPath, '/')) {
            return $ownDumpPath;
        }

        return rtrim($this->kernel->getProjectDir(), '/').'/'.$ownDumpPath;
    }

    /**
     * Returns why a configured dump path would be rejected, or null when it is allowed or empty
     * (an empty value means the default path applies). Does not log.
     */
    public function getOwnDumpPathRejection(
        ?string $ownDumpPath,
        ?string $repositoryPath = null,
        ?string $restorePath = null
    ): ?DumpPathRejection
    {
        $ownDumpPath = trim((string) $ownDumpPath);
        if($ownDumpPath === '') {
            return null;
        }

        // Defence in depth: the dumper keeps the dump path out of the mysqldump shell command, these
        // characters would be interpreted there inside double quotes.
        if(preg_match(self::INVALID_DUMP_PATH_CHARACTERS, $ownDumpPath) === 1) {
            return DumpPathRejection::INVALID_CHARACTERS;
        }

        $protectedPaths = [];
        foreach (array_filter([$repositoryPath, $restorePath]) as $protectedPath) {
            $protectedPaths[rtrim($protectedPath, '/')] = DumpPathRejection::OVERLAPS_REPOSITORY_OR_RESTORE_PATH;
        }

        return $this->getPathRejection($ownDumpPath, $protectedPaths);
    }

    /**
     * Returns why a configured restore path would be rejected, or null when it is allowed or empty
     * (the caller reports a missing restore path itself). Does not log.
     */
    public function getRestorePathRejection(
        string $restorePath,
        ?string $repositoryPath,
        ?string $ownDumpPath
    ): ?DumpPathRejection
    {
        $restorePath = trim($restorePath);
        if($restorePath === '') {
            return null;
        }

        $protectedPaths = [];
        if(trim((string) $repositoryPath) !== '') {
            $protectedPaths[rtrim((string) $repositoryPath, '/')] = DumpPathRejection::OVERLAPS_REPOSITORY_OR_RESTORE_PATH;
        }
        if(trim((string) $ownDumpPath) !== '') {
            $protectedPaths[$this->resolveDumpPathValue((string) $ownDumpPath)] = DumpPathRejection::OVERLAPS_DUMP_PATH;
        }
        $protectedPaths[rtrim($this->kernel->getProjectDir(), '/').PluginDefaults::DATABASE_BACKUP_PATH] = DumpPathRejection::OVERLAPS_DUMP_PATH;

        return $this->getPathRejection($restorePath, $protectedPaths);
    }

    /**
     * Shared rule set for dump and restore paths.
     *
     * @param array<string, DumpPathRejection> $protectedPaths path => reason reported when the checked path overlaps it
     */
    protected function getPathRejection(string $path, array $protectedPaths): ?DumpPathRejection
    {
        $path = rtrim($path, '/');
        if($path === '') {
            return DumpPathRejection::ROOT_DIRECTORY;
        }

        if($this->hasRelativePathSegment($path)) {
            return DumpPathRejection::RELATIVE_SEGMENT;
        }

        $projectDir = rtrim($this->kernel->getProjectDir(), '/');
        $resolvedPath = $this->resolveDumpPathValue($path);

        if(str_starts_with($projectDir.'/', $resolvedPath.'/')) {
            return DumpPathRejection::PROJECT_DIR_OR_PARENT;
        }

        // The path and every protected path must not overlap in either direction: deleting the dump
        // path would otherwise delete the backup repository itself (or the restore target), and
        // these fields sit on the same admin form, so a copy-paste mistake is a realistic way to
        // end up here.
        foreach ($protectedPaths as $protectedPath => $rejection) {
            if($this->pathsOverlap($resolvedPath, (string) $protectedPath)) {
                return $rejection;
            }
        }

        if($this->isBlockedPath($resolvedPath, $projectDir)) {
            return DumpPathRejection::BLOCKED_PATH;
        }

        return null;
    }

    protected function hasRelativePathSegment(string $path): bool
    {
        foreach (explode('/', $path) as $pathSegment) {
            if($pathSegment === '.' || $pathSegment === '..') {
                return true;
            }
        }

        return false;
    }

    /**
     * True when either path is equal to or nested inside the other.
     */
    protected function pathsOverlap(string $pathA, string $pathB): bool
    {
        if($pathA === '' || $pathB === '') {
            return false;
        }

        return $pathA === $pathB
            || str_starts_with($pathA.'/', $pathB.'/')
            || str_starts_with($pathB.'/', $pathA.'/');
    }

    protected function isBlockedPath(string $resolvedDumpPath, string $projectDir): bool
    {
        foreach (self::BLOCKED_ABSOLUTE_PATHS as $blockedPath) {
            if($resolvedDumpPath === $blockedPath || str_starts_with($resolvedDumpPath.'/', $blockedPath.'/')) {
                return true;
            }
        }

        foreach (self::BLOCKED_PROJECT_SUBDIRECTORIES as $subdirectory) {
            $blockedPath = $projectDir.'/'.$subdirectory;
            if($resolvedDumpPath === $blockedPath || str_starts_with($resolvedDumpPath.'/', $blockedPath.'/')) {
                return true;
            }
        }

        return false;
    }

    public function getDateTimestamp(): string
    {
        return $this->pluginHelper->getCurrentDateTimeStr($this->getDateTimeStringFormat());
    }

    public function getDatestamp(): string
    {
        return $this->pluginHelper->getCurrentDateTimeStr($this->getDateStringFormat());
    }

    public function hasOwnResticBinaryPath(): bool
    {
        return $this->config->getBool(ConfigPath::CONFIG_USE_OWN_PATH_RESTIC_BINARY->value);
    }

    public function getOwnResticBinaryPath(): ?string
    {
        $ownResctivPath = $this->config->getString(ConfigPath::CONFIG_OWN_PATH_RESTIC_BINARY->value);
        if($ownResctivPath !== '') {
            return $ownResctivPath;
        }
        return null;
    }

    /**
     * Method for to get the number of valid days for cleanup old cart items
     * @return int
     */
    public function getNumberOfValidDaysInCart(): int
    {
        if ($this->config->getInt(ConfigPath::CONFIG_PATH_NUMBER_OF_VALID_DAYS_IN_CART->value)) {
            return $this->config->getInt(ConfigPath::CONFIG_PATH_NUMBER_OF_VALID_DAYS_IN_CART->value);
        }

        return 30;
    }

    public function getNumberOfValidDaysInLogEntry(): int
    {
        if ($this->config->getInt(ConfigPath::CONFIG_PATH_NUMBER_OF_VALID_DAYS_IN_LOG_ENTRY->value)) {
            return $this->config->getInt(ConfigPath::CONFIG_PATH_NUMBER_OF_VALID_DAYS_IN_LOG_ENTRY->value);
        }

        return 30;
    }

    public function getLastValidDateForCart(): string
    {
        $validDays = (string)$this->getNumberOfValidDaysInCart();

        return date(
            'Y-m-d',
            strtotime('-'.$validDays.' days', strtotime(date('Y-m-d')))
        );
    }

    public function getLastValidDateForLogEntry(): string
    {
        $validDays = (string)$this->getNumberOfValidDaysInCart();

        return date(
            'Y-m-d',
            strtotime('-'.$validDays.' days', strtotime(date('Y-m-d')))
        );
    }
}
