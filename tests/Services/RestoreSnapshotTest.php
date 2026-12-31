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
namespace MuckiFacilityPlugin\tests\Services;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

use MuckiRestic\Core\RepositoryLocationTypes;
use MuckiRestic\Library\Restore;
use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryEntity;
use MuckiFacilityPlugin\Core\RepositoryLocation;
use MuckiFacilityPlugin\Entity\BackupRepositorySettings;
use MuckiFacilityPlugin\Exception\RemoteLocationException;
use MuckiFacilityPlugin\Services\CliOutput;
use MuckiFacilityPlugin\Services\Content\BackupRepository;
use MuckiFacilityPlugin\Services\Helper;
use MuckiFacilityPlugin\Services\Remote\RepositoryLocationConfigurator;
use MuckiFacilityPlugin\Services\RestoreSnapshot;
use MuckiFacilityPlugin\Services\SettingsInterface;
use MuckiFacilityPlugin\tests\Services\Remote\Support\CreatesLocationConfigurator;
use MuckiFacilityPlugin\tests\Services\Remote\Support\RecordingRestore;

class RestoreSnapshotTest extends TestCase
{
    use CreatesLocationConfigurator;

    protected function tearDown(): void
    {
        $this->removeLocationProjectDir();
    }

    private function service(
        RecordingRestore $client,
        RepositoryLocationConfigurator $configurator,
        ?BackupRepository $backupRepository = null
    ): RestoreSnapshot {
        return new class(
            $this->createMock(LoggerInterface::class),
            $backupRepository ?? $this->createMock(BackupRepository::class),
            $this->createMock(SettingsInterface::class),
            $this->createMock(Helper::class),
            $this->createMock(CliOutput::class),
            $configurator,
            $client
        ) extends RestoreSnapshot {
            public function __construct($a, $b, $c, $d, $e, $f, private RecordingRestore $client)
            {
                parent::__construct($a, $b, $c, $d, $e, $f);
            }

            protected function createRestoreClient(): Restore
            {
                return $this->client;
            }
        };
    }

    private function settings(): BackupRepositorySettings
    {
        $settings = new BackupRepositorySettings();
        $settings->setRepositoryPath('/srv/restic-repo');
        $settings->setRepositoryPassword('pw');
        $settings->setRestorePath('/var/restore');
        $settings->setSnapshotId('abc123');

        return $settings;
    }

    /**
     * Review Focus 5: literals captured from the client before the location configurator existed.
     */
    public function testLocalCommandLineUnchanged(): void
    {
        $client = new RecordingRestore();

        $this->service($client, $this->createLocationConfigurator())->restoreSnapshot($this->settings());

        static::assertCount(1, $client->calls);
        static::assertSame(RepositoryLocationTypes::LOCAL, $client->calls[0]['type']);
        static::assertSame(
            ['restic', 'restore', '--repo=/srv/restic-repo', '--target=/var/restore', '--json', '--', 'abc123'],
            $client->calls[0]['args']
        );
        static::assertSame(['RESTIC_PASSWORD' => 'pw'], $client->calls[0]['env']);
    }

    public function testSftpRestoreUsesTheSftpLocationAndRemovesTheCredentialFiles(): void
    {
        $client = new RecordingRestore();
        $existed = false;
        $client->onCall = static function (RecordingRestore $client) use (&$existed): void {
            $existed = is_file((string) $client->getSftpPrivateKeyPath());
        };
        $settings = $this->settings();
        $settings->setLocation(RepositoryLocation::SFTP);
        $settings->setSshConnectionId(self::SSH_CONNECTION_ID);

        $this->service($client, $this->createLocationConfigurator(self::sshConnection()))->restoreSnapshot($settings);

        static::assertSame(RepositoryLocationTypes::SFTP, $client->calls[0]['type']);
        static::assertTrue($existed);
        static::assertSame([], $this->credentialFiles());
    }

    public function testPrepareRestoreBackupRejectsAnUnknownLocation(): void
    {
        $entity = new BackupRepositoryEntity();
        $entity->setType('files');
        $entity->setRestorePath('/var/restore');
        $entity->setRepositoryPath('/srv/restic-repo');
        $entity->setRepositoryPassword('pw');
        $entity->setLocationType('ftp');
        $backupRepository = $this->createMock(BackupRepository::class);
        $backupRepository->method('getBackupRepositoryById')->willReturn($entity);

        $this->expectException(RemoteLocationException::class);
        $this->service(new RecordingRestore(), $this->createLocationConfigurator(), $backupRepository)
            ->prepareRestoreBackup('id');
    }
}
