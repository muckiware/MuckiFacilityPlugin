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
namespace MuckiFacilityPlugin\tests\Backup\Files;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

use MuckiFacilityPlugin\Backup\Files\FilesRunner;
use MuckiFacilityPlugin\BackupRun\BackupRunTracker;
use MuckiFacilityPlugin\Entity\BackupPathEntity;
use MuckiRestic\Entity\Result\ResultEntity;
use MuckiRestic\Library\Backup as ResticBackup;
use MuckiFacilityPlugin\Entity\BackupRepositorySettings;
use MuckiFacilityPlugin\Services\SettingsInterface as PluginSettings;
use MuckiFacilityPlugin\Services\CliOutput as ServicesCliOutput;
use MuckiFacilityPlugin\Core\RepositoryLocation;
use MuckiFacilityPlugin\Exception\RemoteLocationException;
use MuckiFacilityPlugin\Services\Remote\RepositoryLocationConfigurator;
use MuckiFacilityPlugin\tests\Services\Remote\Support\CreatesLocationConfigurator;
use MuckiFacilityPlugin\tests\Services\Remote\Support\RecordingBackup;
use MuckiRestic\Core\RepositoryLocationTypes;

class FilesRunnerTest extends TestCase
{
    use CreatesLocationConfigurator;

    protected function tearDown(): void
    {
        $this->removeLocationProjectDir();
    }

    private function createFilesRunner(BackupRepositorySettings $createBackup, ?PluginSettings $settings = null): FilesRunner
    {
        return new FilesRunner(
            $this->createMock(LoggerInterface::class),
            $settings ?? $this->createMock(PluginSettings::class),
            $createBackup,
            $this->createMock(ServicesCliOutput::class),
            $this->createLocationConfigurator()
        );
    }

    private function runnerWithClient(
        BackupRepositorySettings $createBackup,
        RecordingBackup $client,
        RepositoryLocationConfigurator $configurator
    ): FilesRunner {
        return new class(
            $this->createMock(LoggerInterface::class),
            $this->createMock(PluginSettings::class),
            $createBackup,
            $this->createMock(ServicesCliOutput::class),
            $configurator,
            $client
        ) extends FilesRunner {
            public function __construct($l, $s, $c, $o, $r, private ResticBackup $client)
            {
                parent::__construct($l, $s, $c, $o, $r);
            }

            protected function createBackupClient(): ResticBackup
            {
                return $this->client;
            }
        };
    }

    private function settingsWithOnePath(): BackupRepositorySettings
    {
        $path = new BackupPathEntity();
        $path->setBackupPath('/var/www/media');
        $path->setPosition(0);
        $path->setCompress(true);

        $createBackup = new BackupRepositorySettings();
        $createBackup->setRepositoryPath('/srv/restic-repo');
        $createBackup->setRepositoryPassword('pw');
        $createBackup->setHostName('shop-host');
        $createBackup->setExcludePatterns(['/var/cache']);
        $createBackup->setBackupPaths([$path]);

        return $createBackup;
    }

    /**
     * Review Focus 5: command lines of existing local repositories stay byte-identical. The literals were captured
     * from the clients before the location configurator existed.
     */
    public function testLocalCommandLineUnchanged(): void
    {
        $client = new RecordingBackup();
        $runner = $this->runnerWithClient($this->settingsWithOnePath(), $client, $this->createLocationConfigurator());

        $runner->createBackupData();
        $runner->checkBackupData();

        static::assertCount(2, $client->calls);
        static::assertSame(RepositoryLocationTypes::LOCAL, $client->calls[0]['type']);
        static::assertSame(
            ['restic', '--repo=/srv/restic-repo', 'backup', '--json', '--compression=auto', '--host=shop-host', '--exclude=/var/cache', '--', '/var/www/media'],
            $client->calls[0]['args']
        );
        static::assertSame(['RESTIC_PASSWORD' => 'pw'], $client->calls[0]['env']);
        static::assertSame(RepositoryLocationTypes::LOCAL, $client->calls[1]['type']);
        static::assertSame(['restic', 'check', '--read-data'], $client->calls[1]['args']);
        static::assertSame(['RESTIC_PASSWORD' => 'pw', 'RESTIC_REPOSITORY' => '/srv/restic-repo'], $client->calls[1]['env']);
        static::assertSame([], $this->credentialFiles());
    }

    private function sftpSettings(): BackupRepositorySettings
    {
        $createBackup = $this->settingsWithOnePath();
        $createBackup->setLocation(RepositoryLocation::SFTP);
        $createBackup->setSshConnectionId(self::SSH_CONNECTION_ID);

        return $createBackup;
    }

    public function testSftpCredentialFilesExistOnlyDuringEachResticCall(): void
    {
        $client = new RecordingBackup();
        $seen = [];
        $client->onCall = static function (RecordingBackup $client) use (&$seen): void {
            $seen[] = [
                (string) $client->getSftpPrivateKeyPath(),
                is_file((string) $client->getSftpPrivateKeyPath()),
                is_file((string) $client->getSftpKnownHostsPath()),
            ];
        };
        $runner = $this->runnerWithClient($this->sftpSettings(), $client, $this->createLocationConfigurator(self::sshConnection()));

        $runner->createBackupData();
        $runner->checkBackupData();

        static::assertSame([RepositoryLocationTypes::SFTP, RepositoryLocationTypes::SFTP], array_column($client->calls, 'type'));
        static::assertCount(2, $seen);
        static::assertTrue($seen[0][1] && $seen[0][2] && $seen[1][1] && $seen[1][2], 'key and known_hosts exist during the call');
        static::assertNotSame($seen[0][0], $seen[1][0], 'every restic call writes its own files');
        static::assertSame([], $this->credentialFiles(), 'all files are removed after the calls');
    }

    public function testSftpCredentialFilesAreRemovedWhenResticFails(): void
    {
        $client = new RecordingBackup();
        $keyPath = null;
        $client->onCall = static function (RecordingBackup $client) use (&$keyPath): void {
            $keyPath = (string) $client->getSftpPrivateKeyPath();
            throw new \RuntimeException('Host key verification failed for ' . $keyPath);
        };
        $runner = $this->runnerWithClient($this->sftpSettings(), $client, $this->createLocationConfigurator(self::sshConnection()));

        try {
            $runner->createBackupData();
            static::fail('the restic failure must be passed on');
        } catch (RemoteLocationException $e) {
            static::assertStringContainsString('Host key verification failed', $e->getMessage());
            static::assertStringNotContainsString((string) $keyPath, $e->getMessage());
        }

        static::assertIsString($keyPath);
        static::assertFileDoesNotExist($keyPath);
        static::assertSame([], $this->credentialFiles());
    }

    public function testGetBackupResultsIsEmptyArrayBeforeAnyRun(): void
    {
        $filesRunner = $this->createFilesRunner(new BackupRepositorySettings());

        static::assertSame(
            [],
            $filesRunner->getBackupResults(),
            'getBackupResults should return an empty array before any backup result was added'
        );
    }

    public function testGetBackupResultsIsEmptyArrayWithoutBackupPaths(): void
    {
        $createBackup = new BackupRepositorySettings();
        $createBackup->setBackupPaths([]);
        $createBackup->setRepositoryPath('/tmp/muwa-repository');
        $createBackup->setRepositoryPassword('test');

        $filesRunner = $this->createFilesRunner($createBackup);
        $filesRunner->createBackupData();

        static::assertSame(
            [],
            $filesRunner->getBackupResults(),
            'getBackupResults should return an empty array when there is nothing to back up'
        );
    }

    /**
     * Without this, MuckiRestic\Library\Backup\Local::createBackup() runs `restic unlock` and
     * `restic prune` before every single restic backup call. createBackupData() reuses one
     * client across every configured backup path, so prune - the most expensive restic
     * operation - would run once per path instead of once per backup job, and unlock removes
     * ALL locks unconditionally, including one held by a genuinely running concurrent
     * operation. Disk space is already reclaimed on its own schedule elsewhere - see the
     * comment on FilesRunner::prepareBackupClient() for where.
     */
    public function testPrepareBackupClientSkipsImplicitUnlockAndPrune(): void
    {
        $createBackup = new BackupRepositorySettings();
        $createBackup->setRepositoryPath('/tmp/muwa-repository');
        $createBackup->setRepositoryPassword('test');

        $filesRunner = $this->createFilesRunner($createBackup);
        $backupClient = $filesRunner->prepareBackupClient();

        static::assertTrue(
            $backupClient->isSkipPrepareBackup(),
            'FilesRunner must disable the implicit unlock+prune before every restic backup call'
        );
    }

    public function testPrepareBackupClientPassesExcludePatterns(): void
    {
        $createBackup = new BackupRepositorySettings();
        $createBackup->setRepositoryPath('/tmp/muwa-repository');
        $createBackup->setRepositoryPassword('test');
        $createBackup->setExcludePatterns(['/host/var/lib/docker', '/host/var/cache']);

        $backupClient = $this->createFilesRunner($createBackup)->prepareBackupClient();

        static::assertSame(['/host/var/lib/docker', '/host/var/cache'], $backupClient->getExcludes());
    }

    public function testPrepareBackupClientHasNoExcludesByDefault(): void
    {
        $createBackup = new BackupRepositorySettings();
        $createBackup->setRepositoryPath('/tmp/muwa-repository');
        $createBackup->setRepositoryPassword('test');

        static::assertSame([], $this->createFilesRunner($createBackup)->prepareBackupClient()->getExcludes());
    }

    /**
     * muckiware/restic stops every restic process after 3600 s by default, which aborts
     * long-running backups of large paths.
     */
    public function testPrepareBackupClientUsesConfiguredResticTimeout(): void
    {
        $createBackup = new BackupRepositorySettings();
        $createBackup->setRepositoryPath('/tmp/muwa-repository');
        $createBackup->setRepositoryPassword('test');

        $settings = $this->createMock(PluginSettings::class);
        $settings->method('getResticTimeout')->willReturn(14400.0);

        $backupClient = $this->createFilesRunner($createBackup, $settings)->prepareBackupClient();

        static::assertSame(14400.0, $backupClient->getProcessTimeout());
    }

    public function testPrepareBackupClientRemovesResticTimeoutWhenUnlimited(): void
    {
        $createBackup = new BackupRepositorySettings();
        $createBackup->setRepositoryPath('/tmp/muwa-repository');
        $createBackup->setRepositoryPassword('test');

        $settings = $this->createMock(PluginSettings::class);
        $settings->method('getResticTimeout')->willReturn(null);

        $backupClient = $this->createFilesRunner($createBackup, $settings)->prepareBackupClient();

        static::assertNull($backupClient->getProcessTimeout());
    }

    public function testReportsPathProgressPerPath(): void
    {
        $paths = [];
        foreach (['/a', '/b', '/c'] as $position => $path) {
            $entity = new BackupPathEntity();
            $entity->setBackupPath($path);
            $entity->setPosition($position);
            $entity->setCompress(false);
            $paths[] = $entity;
        }
        $createBackup = new BackupRepositorySettings();
        $createBackup->setBackupPaths($paths);
        $createBackup->setRepositoryPath('/tmp/muwa-repository');

        $client = $this->createMock(ResticBackup::class);
        $client->method('createBackup')->willReturnCallback(static function (): ResultEntity {
            $result = new ResultEntity();
            $result->setOutput('ok');

            return $result;
        });

        $calls = [];
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->method('pathProgress')->willReturnCallback(static function (int $current, int $total) use (&$calls): void {
            $calls[] = [$current, $total];
        });

        $runner = new class(
            $this->createMock(LoggerInterface::class),
            $this->createMock(PluginSettings::class),
            $createBackup,
            $this->createMock(ServicesCliOutput::class),
            $this->createLocationConfigurator(),
            $tracker,
            $client
        ) extends FilesRunner {
            public function __construct($l, $s, $c, $o, $r, $t, private ResticBackup $client)
            {
                parent::__construct($l, $s, $c, $o, $r, $t);
            }

            public function prepareBackupClient(bool $isJsonOutput = true): ResticBackup
            {
                return $this->client;
            }
        };
        $runner->createBackupData();

        static::assertSame([[1, 3], [2, 3], [3, 3]], $calls);
    }
}
