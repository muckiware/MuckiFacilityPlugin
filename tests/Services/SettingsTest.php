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
namespace MuckiFacilityPlugin\tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Shopware\Core\System\SystemConfig\SystemConfigService;

use MuckiFacilityPlugin\Services\Settings as PluginSettings;
use MuckiFacilityPlugin\Services\Helper as PluginHelper;
use MuckiFacilityPlugin\Core\DumpPathRejection;
use MuckiFacilityPlugin\Core\MysqlDumpOption;

class SettingsTest extends TestCase
{
    private const PROJECT_DIR = '/var/www/html';
    private const DATESTAMP = '2026-08-21';

    public function testCheckSettingsIsEnabled(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $config = $this->createMock(SystemConfigService::class);
        $helper = $this->createMock(PluginHelper::class);
        $logger = $this->createMock(LoggerInterface::class);

        $settingsClass = new PluginSettings($config, $kernel, $helper, $logger);
        $config->method('getBool')->willReturn(true);
        $isEnabled1 = $settingsClass->isEnabled();
        static::assertIsBool($isEnabled1, 'isEnabled method should return boolean');
        static::assertTrue($isEnabled1, 'isEnabled method should return true');
    }

    public function testCheckSettingsIsNotEnabled(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $config = $this->createMock(SystemConfigService::class);
        $helper = $this->createMock(PluginHelper::class);
        $logger = $this->createMock(LoggerInterface::class);

        $settingsClass = new PluginSettings($config, $kernel, $helper, $logger);

        $config->method('getBool')->willReturn(false);
        $isEnabled2 = $settingsClass->isEnabled();
        static::assertIsBool($isEnabled2, 'isEnabled method should return boolean');
        static::assertFalse($isEnabled2, 'isEnabled method should return false');
    }

    public function testGetBackupPathWithoutOwnDumpPathReturnsDefault(): void
    {
        static::assertSame(
            self::PROJECT_DIR.'/var/db/backup',
            $this->createSettings()->getBackupPath(),
            'Without own dump path the default backup path should be returned'
        );
    }

    public function testGetBackupPathWithoutOwnDumpPathAndSubFolderReturnsDefault(): void
    {
        static::assertSame(
            self::PROJECT_DIR.'/var/db/backup/'.self::DATESTAMP,
            $this->createSettings()->getBackupPath(true),
            'Without own dump path the default backup path with datestamp sub folder should be returned'
        );
    }

    #[DataProvider('emptyDumpPathProvider')]
    public function testGetBackupPathWithEmptyOwnDumpPathReturnsDefault(?string $dumpPath): void
    {
        static::assertSame(
            self::PROJECT_DIR.'/var/db/backup',
            $this->createSettings()->getBackupPath(false, $dumpPath),
            'An empty own dump path should fall back to the default backup path'
        );
    }

    /**
     * @return array<string, array<int, string|null>>
     */
    public static function emptyDumpPathProvider(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'whitespace only' => ['   '],
        ];
    }

    public function testGetBackupPathWithAbsoluteOwnDumpPath(): void
    {
        static::assertSame(
            '/mnt/backup/dump',
            $this->createSettings()->getBackupPath(false, '/mnt/backup/dump'),
            'An own dump path starting with a slash should be used as it is'
        );
    }

    public function testGetBackupPathWithRelativeOwnDumpPath(): void
    {
        static::assertSame(
            self::PROJECT_DIR.'/mnt-dumps/dump',
            $this->createSettings()->getBackupPath(false, 'mnt-dumps/dump'),
            'A relative own dump path should be resolved against the project dir'
        );
    }

    public function testGetBackupPathWithOwnDumpPathTrimsWhitespaceAndTrailingSlash(): void
    {
        static::assertSame(
            '/mnt/backup/dump',
            $this->createSettings()->getBackupPath(false, '  /mnt/backup/dump/  '),
            'Whitespace and trailing slashes of the own dump path should be removed'
        );
    }

    public function testGetBackupPathWithOwnDumpPathAndSubFolder(): void
    {
        static::assertSame(
            '/mnt/backup/dump/'.self::DATESTAMP,
            $this->createSettings()->getBackupPath(true, '/mnt/backup/dump'),
            'The datestamp sub folder should be appended to the own dump path'
        );
    }

    #[DataProvider('dangerousDumpPathProvider')]
    public function testGetBackupPathRejectsDangerousOwnDumpPath(string $dumpPath): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('error');

        static::assertSame(
            self::PROJECT_DIR.'/var/db/backup',
            $this->createSettings($logger)->getBackupPath(false, $dumpPath),
            'A dangerous own dump path should fall back to the default backup path'
        );
    }

    #[DataProvider('blockedDumpPathProvider')]
    public function testGetBackupPathRejectsBlockedSystemOrProjectPath(string $dumpPath): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('error');

        static::assertSame(
            self::PROJECT_DIR.'/var/db/backup',
            $this->createSettings($logger)->getBackupPath(false, $dumpPath),
            'A blocked system or project directory should fall back to the default backup path'
        );
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function blockedDumpPathProvider(): array
    {
        return [
            // Absolute system directories: an admin can still type these regardless of where
            // the project lives, so they are checked independently of PROJECT_DIR.
            'etc' => ['/etc'],
            'var log' => ['/var/log'],
            'var backups' => ['/var/backups'],
            // Sensitive subdirectories of the project itself.
            'project public' => [self::PROJECT_DIR.'/public'],
            'project vendor' => [self::PROJECT_DIR.'/vendor'],
            // custom/ holds every installed plugin, including this one.
            'project custom' => [self::PROJECT_DIR.'/custom'],
            'project custom nested' => [self::PROJECT_DIR.'/custom/plugins/SomeOtherPlugin'],
            // The project's own application log/cache, as opposed to the system-wide /var/log.
            'project var log' => [self::PROJECT_DIR.'/var/log'],
        ];
    }

    public function testGetBackupPathAllowsOwnDumpPathUnderVarDb(): void
    {
        // var/db is where the plugin's own default dump path lives — a second repository must
        // still be able to use a sibling folder there.
        static::assertSame(
            self::PROJECT_DIR.'/var/db/second-repository',
            $this->createSettings()->getBackupPath(false, 'var/db/second-repository'),
            'A dump path under var/db must not be blocked'
        );
    }

    public function testGetBackupPathRejectsOwnDumpPathInsideRepositoryPath(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('error');

        static::assertSame(
            self::PROJECT_DIR.'/var/db/backup',
            $this->createSettings($logger)->getBackupPath(
                false,
                '/mnt/repository/dump',
                '/mnt/repository'
            ),
            'A dump path nested inside the repository path must fall back to the default'
        );
    }

    public function testGetBackupPathRejectsRepositoryPathInsideOwnDumpPath(): void
    {
        // The reverse nesting is just as destructive: deleting the dump path would take the
        // repository down with it.
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('error');

        static::assertSame(
            self::PROJECT_DIR.'/var/db/backup',
            $this->createSettings($logger)->getBackupPath(
                false,
                '/mnt/dump',
                '/mnt/dump/repository'
            ),
            'A repository path nested inside the dump path must fall back to the default'
        );
    }

    public function testGetBackupPathRejectsOwnDumpPathOverlappingRestorePath(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('error');

        static::assertSame(
            self::PROJECT_DIR.'/var/db/backup',
            $this->createSettings($logger)->getBackupPath(
                false,
                '/mnt/restore',
                '/mnt/repository',
                '/mnt/restore'
            ),
            'A dump path equal to the restore path must fall back to the default'
        );
    }

    public function testGetBackupPathAllowsOwnDumpPathWhenItDoesNotOverlapRepositoryOrRestorePath(): void
    {
        static::assertSame(
            '/mnt/dump',
            $this->createSettings()->getBackupPath(
                false,
                '/mnt/dump',
                '/mnt/repository',
                '/mnt/restore'
            ),
            'A dump path that does not overlap repository or restore path must be used as is'
        );
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function dangerousDumpPathProvider(): array
    {
        return [
            'root' => ['/'],
            'project dir' => [self::PROJECT_DIR],
            'project dir with trailing slash' => [self::PROJECT_DIR.'/'],
            'parent of project dir' => ['/var/www'],
            'relative pointing to project dir' => ['.'],
        ];
    }

    public function testGetBackupPathEnsuresTheDirectoryExists(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn(self::PROJECT_DIR);
        $config = $this->createMock(SystemConfigService::class);
        $logger = $this->createMock(LoggerInterface::class);

        $helper = $this->createMock(PluginHelper::class);
        $helper->expects(static::once())
            ->method('ensureDirectoryExists')
            ->with('/mnt/backup/dump')
            ->willReturn(true);

        $settingsClass = new PluginSettings($config, $kernel, $helper, $logger);
        $settingsClass->getBackupPath(false, '/mnt/backup/dump');
    }

    public function testGetBackupPathFallsBackToDefaultWhenOwnDumpPathCannotBeCreated(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn(self::PROJECT_DIR);
        $config = $this->createMock(SystemConfigService::class);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('error');

        $helper = $this->createMock(PluginHelper::class);
        $helper->method('ensureDirectoryExists')->willReturnCallback(
            static fn (string $path): bool => $path === self::PROJECT_DIR.'/var/db/backup'
        );

        $settingsClass = new PluginSettings($config, $kernel, $helper, $logger);

        static::assertSame(
            self::PROJECT_DIR.'/var/db/backup',
            $settingsClass->getBackupPath(false, '/mnt/backup/dump'),
            'An own dump path which cannot be created should fall back to the default backup path'
        );
    }

    public function testGetDefaultBackupPathLogsAnErrorWhenItCannotBeCreated(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn(self::PROJECT_DIR);
        $config = $this->createMock(SystemConfigService::class);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('error');

        $helper = $this->createMock(PluginHelper::class);
        $helper->method('ensureDirectoryExists')->willReturn(false);

        $settingsClass = new PluginSettings($config, $kernel, $helper, $logger);

        static::assertSame(
            self::PROJECT_DIR.'/var/db/backup',
            $settingsClass->getDefaultBackupPath(),
            'The default backup path should still be returned when it cannot be created'
        );
    }

    public function testGetOwnDumpPathRejectionReturnsNullForEmptyValue(): void
    {
        $settings = $this->createSettings();

        $this->assertNull($settings->getOwnDumpPathRejection(''));
        $this->assertNull($settings->getOwnDumpPathRejection('   '));
        $this->assertNull($settings->getOwnDumpPathRejection(null));
    }

    #[DataProvider('rejectionProvider')]
    public function testGetOwnDumpPathRejectionReturnsReason(
        string $path,
        ?string $repositoryPath,
        DumpPathRejection $expected
    ): void {
        $this->assertSame($expected, $this->createSettings()->getOwnDumpPathRejection($path, $repositoryPath));
    }

    public static function rejectionProvider(): array
    {
        return [
            'root' => ['/', null, DumpPathRejection::ROOT_DIRECTORY],
            'relative segment' => ['/var/db/../etc', null, DumpPathRejection::RELATIVE_SEGMENT],
            'project parent' => ['/var/www', null, DumpPathRejection::PROJECT_DIR_OR_PARENT],
            'system dir' => ['/etc/backup', null, DumpPathRejection::BLOCKED_PATH],
            'sensitive project dir' => ['vendor/x', null, DumpPathRejection::BLOCKED_PATH],
            'overlap' => ['/mnt/repo/dump', '/mnt/repo', DumpPathRejection::OVERLAPS_REPOSITORY_OR_RESTORE_PATH],
            'command substitution' => ['/mnt/backup/$(id)', null, DumpPathRejection::INVALID_CHARACTERS],
            'backtick' => ['/mnt/backup/`id`', null, DumpPathRejection::INVALID_CHARACTERS],
            'double quote' => ['/mnt/backup/a"b', null, DumpPathRejection::INVALID_CHARACTERS],
            'backslash' => ['/mnt/backup/a\\b', null, DumpPathRejection::INVALID_CHARACTERS],
            'newline' => ["/mnt/backup/a\nb", null, DumpPathRejection::INVALID_CHARACTERS],
        ];
    }

    public function testGetOwnDumpPathRejectionDetectsOverlapWithRestorePath(): void
    {
        $this->assertSame(
            DumpPathRejection::OVERLAPS_REPOSITORY_OR_RESTORE_PATH,
            $this->createSettings()->getOwnDumpPathRejection('/mnt/restore/dump', null, '/mnt/restore')
        );
    }

    public function testGetOwnDumpPathRejectionReturnsNullForAllowedPath(): void
    {
        $this->assertNull($this->createSettings()->getOwnDumpPathRejection('/mnt/backup/dump'));
    }

    public function testGetOwnDumpPathRejectionDoesNotLog(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $this->assertSame(DumpPathRejection::BLOCKED_PATH, $this->createSettings($logger)->getOwnDumpPathRejection('/etc'));
    }

    public function testResolveDumpPathValue(): void
    {
        $settings = $this->createSettings();

        $this->assertSame('/var/www/html/var/db/x', $settings->resolveDumpPathValue('var/db/x/'));
        $this->assertSame('/mnt/a', $settings->resolveDumpPathValue(' /mnt/a '));
    }

    #[DataProvider('rejectedRestorePathProvider')]
    public function testRestorePathIsRejected(string $restorePath, ?string $repositoryPath, ?string $ownDumpPath, DumpPathRejection $expected): void
    {
        static::assertSame($expected, $this->createSettings()->getRestorePathRejection($restorePath, $repositoryPath, $ownDumpPath));
    }

    public static function rejectedRestorePathProvider(): array
    {
        return [
            'root'                  => ['/', null, null, DumpPathRejection::ROOT_DIRECTORY],
            'dot segment'           => ['/mnt/../etc', null, null, DumpPathRejection::RELATIVE_SEGMENT],
            'project dir'           => ['/var/www/html', null, null, DumpPathRejection::PROJECT_DIR_OR_PARENT],
            'parent of project'     => ['/var/www', null, null, DumpPathRejection::PROJECT_DIR_OR_PARENT],
            'blocked system dir'    => ['/etc/restore', null, null, DumpPathRejection::BLOCKED_PATH],
            'blocked project sub'   => ['vendor/restore', null, null, DumpPathRejection::BLOCKED_PATH],
            'repository overlap'    => ['/mnt/repo/restore', '/mnt/repo', null, DumpPathRejection::OVERLAPS_REPOSITORY_OR_RESTORE_PATH],
            'own dump path overlap' => ['/mnt/dumps', null, '/mnt/dumps/db', DumpPathRejection::OVERLAPS_DUMP_PATH],
        ];
    }

    public function testRestorePathOverlappingDefaultDumpPathIsRejected(): void
    {
        static::assertSame(
            DumpPathRejection::OVERLAPS_DUMP_PATH,
            $this->createSettings()->getRestorePathRejection('var/db', null, null)
        );
    }

    public function testAllowedRestorePathsReturnNull(): void
    {
        $settings = $this->createSettings();
        static::assertNull($settings->getRestorePathRejection('/mnt/restore', '/mnt/repo', '/mnt/dumps'));
        static::assertNull($settings->getRestorePathRejection('var/restore', null, null));
    }

    public function testDefaultConnectionDumpOptionsFallBackToDefaultsWhenNeverSaved(): void
    {
        static::assertSame(MysqlDumpOption::DEFAULTS, $this->createSettings()->getDefaultConnectionDumpOptions());
    }

    public function testDefaultConnectionDumpOptionsFollowTheBoolSettings(): void
    {
        $config = $this->createMock(SystemConfigService::class);
        $config->method('get')->willReturnMap([
            ['MuckiFacilityPlugin.config.mysqldumpNoTablespaces', null, false],
            ['MuckiFacilityPlugin.config.mysqldumpRoutines', null, true],
            ['MuckiFacilityPlugin.config.mysqldumpSetGtidPurgedOff', null, 'true'],
        ]);

        $settings = new PluginSettings(
            $config,
            $this->createMock(KernelInterface::class),
            $this->createMock(PluginHelper::class),
            $this->createMock(LoggerInterface::class)
        );

        static::assertSame(
            [MysqlDumpOption::ROUTINES, MysqlDumpOption::SET_GTID_PURGED_OFF],
            $settings->getDefaultConnectionDumpOptions()
        );
    }

    public function testSkipInvalidObjectsDefaultsToTrueWhenNeverSaved(): void
    {
        $values = [null, false, true, 'false', '1'];
        $expected = [true, false, true, false, true];

        foreach ($values as $index => $value) {
            $config = $this->createMock(SystemConfigService::class);
            $config->method('get')->willReturnMap([
                ['MuckiFacilityPlugin.config.skipInvalidObjects', null, $value],
            ]);
            $settings = new PluginSettings(
                $config,
                $this->createMock(KernelInterface::class),
                $this->createMock(PluginHelper::class),
                $this->createMock(LoggerInterface::class)
            );

            static::assertSame($expected[$index], $settings->isSkipInvalidObjectsEnabled(), var_export($value, true));
        }
    }

    public function testDbDumpTimeoutIsConfiguredInMinutes(): void
    {
        $values = [null, '', '0', 30, '-5'];
        $expected = [240 * 60, 240 * 60, 0, 1800, 0];

        foreach ($values as $index => $value) {
            $config = $this->createMock(SystemConfigService::class);
            $config->method('get')->willReturn($value);
            $settings = new PluginSettings(
                $config,
                $this->createMock(KernelInterface::class),
                $this->createMock(PluginHelper::class),
                $this->createMock(LoggerInterface::class)
            );

            static::assertSame($expected[$index], $settings->getDbDumpTimeout(), var_export($value, true));
        }
    }

    public function testResticTimeoutIsConfiguredInMinutes(): void
    {
        $values = [null, '', '0', 0, 90, '-5'];
        $expected = [240.0 * 60, 240.0 * 60, null, null, 5400.0, null];

        foreach ($values as $index => $value) {
            $config = $this->createMock(SystemConfigService::class);
            $config->method('get')->willReturnMap([
                ['MuckiFacilityPlugin.config.resticTimeout', null, $value],
            ]);
            $settings = new PluginSettings(
                $config,
                $this->createMock(KernelInterface::class),
                $this->createMock(PluginHelper::class),
                $this->createMock(LoggerInterface::class)
            );

            static::assertSame($expected[$index], $settings->getResticTimeout(), var_export($value, true));
        }
    }

    public function testDiscrepancyThresholdsDefaultTo75Percent(): void
    {
        foreach ([[null, 75], ['', 75], [0, 0], ['60', 60], [-5, 0]] as [$value, $expected]) {
            $config = $this->createMock(SystemConfigService::class);
            $config->method('get')->willReturnMap([
                ['MuckiFacilityPlugin.config.runtimeDiscrepancyThreshold', null, $value],
                ['MuckiFacilityPlugin.config.storageDiscrepancyThreshold', null, $value],
            ]);
            $settings = new PluginSettings(
                $config,
                $this->createMock(KernelInterface::class),
                $this->createMock(PluginHelper::class),
                $this->createMock(LoggerInterface::class)
            );

            static::assertSame($expected, $settings->getRuntimeDiscrepancyThreshold(), var_export($value, true));
            static::assertSame($expected, $settings->getStorageDiscrepancyThreshold(), var_export($value, true));
        }
    }

    private function createSettings(?LoggerInterface $logger = null): PluginSettings
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn(self::PROJECT_DIR);

        $config = $this->createMock(SystemConfigService::class);

        $helper = $this->createMock(PluginHelper::class);
        $helper->method('getCurrentDateTimeStr')->willReturn(self::DATESTAMP);
        $helper->method('ensureDirectoryExists')->willReturn(true);

        return new PluginSettings(
            $config,
            $kernel,
            $helper,
            $logger ?? $this->createMock(LoggerInterface::class)
        );
    }

    public function testRemoteRepositoryPathNeverOverlapsADumpPath(): void
    {
        $sftp = new \MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryEntity();
        $sftp->setRepositoryPath('/srv/restic');
        $sftp->setLocationType('sftp');
        $local = clone $sftp;
        $local->setLocationType('local');

        $settings = $this->createSettings();

        $this->assertNull($sftp->getLocalRepositoryPath());
        $this->assertNull($settings->getOwnDumpPathRejection('/srv/restic', $sftp->getLocalRepositoryPath()));
        $this->assertSame(
            DumpPathRejection::OVERLAPS_REPOSITORY_OR_RESTORE_PATH,
            $settings->getOwnDumpPathRejection('/srv/restic', $local->getLocalRepositoryPath())
        );
    }

    public function testRepositorySettingsHandRemotePathsNotToThePathRules(): void
    {
        $settings = new \MuckiFacilityPlugin\Entity\BackupRepositorySettings();
        $this->assertNull($settings->getLocalRepositoryPath(), 'path not set');
        $settings->setRepositoryPath('/srv/restic');
        $this->assertSame('/srv/restic', $settings->getLocalRepositoryPath());
        $settings->setLocation(\MuckiFacilityPlugin\Core\RepositoryLocation::S3);
        $this->assertNull($settings->getLocalRepositoryPath());
    }
}
