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

use MuckiFacilityPlugin\Core\DumpPathRejection;
use Shopware\Core\System\SystemConfig\SystemConfigService;

interface SettingsInterface
{
    public function isEnabled(): bool;
    public function isCompressDbBackupEnabled(): bool;
    public function isFailOnDumpErrorEnabled(): bool;
    /**
     * Skip invalid views and objects with a missing DEFINER during the database dump, never saved = true.
     */
    public function isSkipInvalidObjectsEnabled(): bool;
    /**
     * Maximum runtime of one mysqldump process in seconds, 0 = no limit.
     */
    public function getDbDumpTimeout(): int;
    /**
     * Maximum runtime of one restic process in seconds, null = no limit.
     */
    public function getResticTimeout(): ?float;
    /**
     * Change in percent above which a backup counts as discrepancy, for repositories without an own value.
     */
    public function getRuntimeDiscrepancyThreshold(): int;
    public function getStorageDiscrepancyThreshold(): int;
    /**
     * mysqldump options for the default connection (DATABASE_URL).
     *
     * @return array<int, \MuckiFacilityPlugin\Core\MysqlDumpOption>
     */
    public function getDefaultConnectionDumpOptions(): array;
    public function getDatabaseUrl(): string;
    public function getBackupPath(bool $useSubFolder=false, ?string $ownDumpPath=null, ?string $repositoryPath=null, ?string $restorePath=null): string;
    public function getOwnDumpPathRejection(?string $ownDumpPath, ?string $repositoryPath=null, ?string $restorePath=null): ?DumpPathRejection;
    public function getRestorePathRejection(string $restorePath, ?string $repositoryPath, ?string $ownDumpPath): ?DumpPathRejection;
    public function resolveDumpPathValue(string $ownDumpPath): string;
    public function getDateTimestamp(): string;
    public function getDatestamp(): string;
    public function hasOwnResticBinaryPath(): bool;
    public function getOwnResticBinaryPath(): ?string;
    public function getLastValidDateForCart(): string;
    public function getLastValidDateForLogEntry(): string;
}
