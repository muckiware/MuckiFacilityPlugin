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
namespace MuckiFacilityPlugin\tests\Services\Content;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;

use MuckiRestic\Core\RepositoryLocationTypes;
use MuckiRestic\Library\Backup;
use MuckiFacilityPlugin\Core\RepositoryLocation;
use MuckiFacilityPlugin\Entity\BackupRepositorySettings;
use MuckiFacilityPlugin\Services\Content\BackupRepository;
use MuckiFacilityPlugin\Services\Content\RepositoryPasswordResolver;
use MuckiFacilityPlugin\Services\Remote\RepositoryLocationConfigurator;
use MuckiFacilityPlugin\Services\SettingsInterface;
use MuckiFacilityPlugin\tests\Services\Remote\Support\CreatesLocationConfigurator;
use MuckiFacilityPlugin\tests\Services\Remote\Support\RecordingBackup;

class BackupRepositoryInitTest extends TestCase
{
    use CreatesLocationConfigurator;

    protected function tearDown(): void
    {
        $this->removeLocationProjectDir();
    }

    private function service(RecordingBackup $client, RepositoryLocationConfigurator $configurator): BackupRepository
    {
        return new class(
            $this->createMock(LoggerInterface::class),
            $this->createMock(SettingsInterface::class),
            $this->createMock(EntityRepository::class),
            $this->createMock(RepositoryPasswordResolver::class),
            $configurator,
            $client
        ) extends BackupRepository {
            public function __construct($a, $b, $c, $d, $e, private RecordingBackup $client)
            {
                parent::__construct($a, $b, $c, $d, $e);
            }

            protected function createBackupClient(): Backup
            {
                return $this->client;
            }
        };
    }

    private function settings(RepositoryLocation $location): BackupRepositorySettings
    {
        $settings = new BackupRepositorySettings();
        $settings->setRepositoryPath('/srv/restic-repo');
        $settings->setRepositoryPassword('pw');
        $settings->setLocation($location);
        $settings->setSshConnectionId(self::SSH_CONNECTION_ID);
        $settings->setS3ConnectionId(self::S3_CONNECTION_ID);
        $settings->setS3Bucket('muwa-bucket');

        return $settings;
    }

    /**
     * Review Focus 5: literals captured from the client before the location configurator existed.
     */
    public function testLocalCommandLineUnchanged(): void
    {
        $client = new RecordingBackup();

        $this->service($client, $this->createLocationConfigurator())->initRepository($this->settings(RepositoryLocation::LOCAL));

        static::assertSame([false], $client->overwrites);
        static::assertSame(RepositoryLocationTypes::LOCAL, $client->calls[0]['type']);
        static::assertSame(['restic', 'init', '--repo=/srv/restic-repo', '--json'], $client->calls[0]['args']);
        static::assertSame(['RESTIC_PASSWORD' => 'pw'], $client->calls[0]['env']);
    }

    /**
     * @return array<string, array{RepositoryLocation, RepositoryLocationTypes}>
     */
    public static function remoteProvider(): array
    {
        return [
            'sftp' => [RepositoryLocation::SFTP, RepositoryLocationTypes::SFTP],
            's3' => [RepositoryLocation::S3, RepositoryLocationTypes::AWSS3],
        ];
    }

    /**
     * Init with overwrite would delete an existing remote repository (S3: the bucket content).
     */
    #[DataProvider('remoteProvider')]
    public function testRemoteInitNeverOverwrites(RepositoryLocation $location, RepositoryLocationTypes $type): void
    {
        $client = new RecordingBackup();
        $configurator = $this->createLocationConfigurator(self::sshConnection(), self::s3Connection());

        $this->service($client, $configurator)->initRepository($this->settings($location));

        static::assertSame([false], $client->overwrites);
        static::assertSame($type, $client->calls[0]['type']);
        static::assertSame([], $this->credentialFiles());
    }
}
