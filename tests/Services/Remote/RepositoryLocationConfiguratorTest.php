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
namespace MuckiFacilityPlugin\tests\Services\Remote;

use PHPUnit\Framework\TestCase;

use MuckiRestic\Core\Commands;
use MuckiRestic\Core\RepositoryLocationTypes;
use MuckiRestic\Library\Backup;
use MuckiRestic\Library\Manage;
use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryEntity;
use MuckiFacilityPlugin\Core\RepositoryLocation;
use MuckiFacilityPlugin\Entity\BackupRepositorySettings;
use MuckiFacilityPlugin\Exception\RemoteLocationException;
use MuckiFacilityPlugin\Services\Remote\RemoteCredentialFiles;
use MuckiFacilityPlugin\tests\Services\Remote\Support\CreatesLocationConfigurator;

class RepositoryLocationConfiguratorTest extends TestCase
{
    use CreatesLocationConfigurator;

    protected function tearDown(): void
    {
        $this->removeLocationProjectDir();
    }

    private function settings(RepositoryLocation $location, string $path = '/srv/restic-repo'): BackupRepositorySettings
    {
        $settings = new BackupRepositorySettings();
        $settings->setRepositoryPath($path);
        $settings->setRepositoryPassword('repo-password');
        $settings->setLocation($location);
        $settings->setSshConnectionId($location === RepositoryLocation::SFTP ? self::SSH_CONNECTION_ID : null);
        $settings->setS3ConnectionId($location === RepositoryLocation::S3 ? self::S3_CONNECTION_ID : null);
        $settings->setS3Bucket($location === RepositoryLocation::S3 ? 'muwa-bucket' : null);

        return $settings;
    }

    public function testLocalSetsOnlyTheRepositoryPath(): void
    {
        $configurator = $this->createLocationConfigurator();
        $client = Backup::create();
        $files = $configurator->createFiles();

        $type = $configurator->configure($client, $this->settings(RepositoryLocation::LOCAL), $files);

        self::assertSame(RepositoryLocationTypes::LOCAL, $type);
        self::assertSame('/srv/restic-repo', $client->getRepositoryPath());
        self::assertNull($client->getSftpHost());
        self::assertNull($client->getSftpPrivateKeyPath());
        self::assertNull($client->getAwsS3Endpoint());
        self::assertSame([], $this->credentialFiles());
    }

    public function testLegacyEntityWithoutLocationIsLocal(): void
    {
        $entity = new BackupRepositoryEntity();
        $entity->setRepositoryPath('/srv/restic-repo');
        $entity->setLocationType('');
        $configurator = $this->createLocationConfigurator();
        $client = Manage::create();

        self::assertSame(RepositoryLocationTypes::LOCAL, $configurator->configure($client, $entity, $configurator->createFiles()));
        self::assertSame('/srv/restic-repo', $client->getRepositoryPath());
    }

    public function testEntityWithUnknownLocationIsRejected(): void
    {
        $entity = new BackupRepositoryEntity();
        $entity->setRepositoryPath('/srv/restic-repo');
        $entity->setLocationType('ftp');
        $configurator = $this->createLocationConfigurator();

        $this->expectException(RemoteLocationException::class);
        $configurator->configure(Manage::create(), $entity, $configurator->createFiles());
    }

    public function testSftpSetsEndpointAndWritesKeyAndKnownHosts(): void
    {
        $configurator = $this->createLocationConfigurator(self::sshConnection());
        $client = Backup::create();
        $files = $configurator->createFiles();

        $type = $configurator->configure($client, $this->settings(RepositoryLocation::SFTP), $files);

        self::assertSame(RepositoryLocationTypes::SFTP, $type);
        self::assertSame('backup.example.org', $client->getSftpHost());
        self::assertSame(2222, $client->getSftpPort());
        self::assertSame('restic', $client->getSftpUsername());
        self::assertSame('/srv/restic-repo', $client->getSftpRepositoryPath());

        $keyPath = (string) $client->getSftpPrivateKeyPath();
        $knownHostsPath = (string) $client->getSftpKnownHostsPath();
        self::assertSame($this->getLocationProjectDir() . '/var/muwa-remote', dirname($keyPath));
        self::assertSame(self::SSH_PRIVATE_KEY . "\n", file_get_contents($keyPath));
        self::assertSame(self::SSH_HOST_KEY . "\n", file_get_contents($knownHostsPath));
        self::assertSame('0600', substr(sprintf('%o', fileperms($keyPath)), -4));

        $commandLine = implode(' ', $client->getCommandArgumentsByCommand(Commands::SNAPSHOTS_SFTP));
        self::assertStringContainsString('-i ""' . $keyPath . '""', $commandLine);
        self::assertStringContainsString('UserKnownHostsFile=""' . $knownHostsPath . '""', $commandLine);
        self::assertStringContainsString('StrictHostKeyChecking=yes', $commandLine);
        self::assertStringContainsString('sftp://restic@backup.example.org:2222//srv/restic-repo', $commandLine);

        $files->release();
        self::assertFileDoesNotExist($keyPath);
        self::assertFileDoesNotExist($knownHostsPath);
    }

    public function testSftpWithoutConfirmedHostKeyIsRejectedBeforeAnyFileIsWritten(): void
    {
        $configurator = $this->createLocationConfigurator(self::sshConnection(null));

        try {
            $configurator->configure(Backup::create(), $this->settings(RepositoryLocation::SFTP), $configurator->createFiles());
            self::fail('missing host key must be rejected');
        } catch (RemoteLocationException $e) {
            self::assertSame('SSH host key not confirmed', $e->getMessage());
        }
        self::assertSame([], $this->credentialFiles());
    }

    public function testSftpWithUnknownConnectionIsRejected(): void
    {
        $configurator = $this->createLocationConfigurator(null);

        $this->expectException(RemoteLocationException::class);
        $configurator->configure(Backup::create(), $this->settings(RepositoryLocation::SFTP), $configurator->createFiles());
    }

    public function testS3OnAwsSetsUrlCredentialsAndRegion(): void
    {
        $configurator = $this->createLocationConfigurator(null, self::s3Connection());
        $client = Backup::create();

        $type = $configurator->configure($client, $this->settings(RepositoryLocation::S3, '/shop/'), $configurator->createFiles());

        self::assertSame(RepositoryLocationTypes::AWSS3, $type);
        self::assertSame('s3:https://s3.eu-central-1.amazonaws.com/muwa-bucket/shop', $client->getAwsS3Endpoint());
        self::assertSame('muwa-bucket', $client->getAwsS3BucketName());
        self::assertSame('AKIAEXAMPLE', $client->getAwsAccessKeyId());
        self::assertSame(self::S3_SECRET, $client->getAwsSecretAccessKey());
        self::assertSame('eu-central-1', $client->getAwsS3Region());
        self::assertSame([], $this->credentialFiles());

        $client->setBackupPath('/var/www/media');
        $client->setRepositoryPassword('repo-password');
        self::assertTrue($client->checkInputParametersByCommand(Commands::BACKUP_AMAZON_S3));
        self::assertContains(
            '--repo=s3:https://s3.eu-central-1.amazonaws.com/muwa-bucket/shop',
            $client->getCommandArgumentsByCommand(Commands::BACKUP_AMAZON_S3)
        );
        self::assertSame(self::S3_SECRET, $client->getEnvParametersByCommand(Commands::BACKUP_AMAZON_S3)['AWS_SECRET_ACCESS_KEY']);
    }

    public function testS3OnMinioWithoutRegionUsesTheDefaultRegion(): void
    {
        $configurator = $this->createLocationConfigurator(null, self::s3Connection('minio', 'http://minio:9000/', null));
        $client = Manage::create();

        $configurator->configure($client, $this->settings(RepositoryLocation::S3, '/'), $configurator->createFiles());

        self::assertSame('s3:http://minio:9000/muwa-bucket', $client->getAwsS3Endpoint());
        self::assertSame('us-east-1', $client->getAwsS3Region());
        $client->setRepositoryPassword('repo-password');
        self::assertTrue($client->checkInputParametersByCommand(Commands::SNAPSHOTS_AMAZON_S3));
    }

    public function testS3WithUnknownConnectionIsRejected(): void
    {
        $configurator = $this->createLocationConfigurator(null, null);

        $this->expectException(RemoteLocationException::class);
        $configurator->configure(Backup::create(), $this->settings(RepositoryLocation::S3), $configurator->createFiles());
    }

    public function testCreateFilesReturnsANewInstanceEveryTime(): void
    {
        $configurator = $this->createLocationConfigurator();

        $first = $configurator->createFiles();
        self::assertInstanceOf(RemoteCredentialFiles::class, $first);
        self::assertNotSame($first, $configurator->createFiles());
    }

    public function testRunPassesTheTypeAndReleasesTheFilesAfterTheCall(): void
    {
        $configurator = $this->createLocationConfigurator(self::sshConnection());
        $client = Backup::create();
        $seen = [];

        $result = $configurator->run($client, $this->settings(RepositoryLocation::SFTP), function (RepositoryLocationTypes $type) use ($client, &$seen): string {
            $seen = [$type, is_file((string) $client->getSftpPrivateKeyPath()), is_file((string) $client->getSftpKnownHostsPath())];

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame([RepositoryLocationTypes::SFTP, true, true], $seen);
        self::assertSame([], $this->credentialFiles());
    }

    public function testRunSanitizesRemoteErrorsAndStillReleasesTheFiles(): void
    {
        $configurator = $this->createLocationConfigurator(self::sshConnection());
        $client = Backup::create();

        try {
            $configurator->run($client, $this->settings(RepositoryLocation::SFTP), function () use ($client): void {
                throw new \RuntimeException(sprintf(
                    'restic failed: -i "%s" known_hosts %s dir %s key %s password %s',
                    $client->getSftpPrivateKeyPath(),
                    $client->getSftpKnownHostsPath(),
                    $this->getLocationProjectDir() . '/var/muwa-remote',
                    self::SSH_PRIVATE_KEY,
                    'repo-password'
                ));
            });
            self::fail('the error must be passed on');
        } catch (RemoteLocationException $e) {
            self::assertStringContainsString('restic failed', $e->getMessage());
            self::assertStringNotContainsString('muwa-remote', $e->getMessage());
            self::assertStringNotContainsString('secret-key-material', $e->getMessage());
            self::assertStringNotContainsString('repo-password', $e->getMessage());
            self::assertNull($e->getPrevious(), 'the raw error must not travel along');
        }
        self::assertSame([], $this->credentialFiles());
    }

    public function testRunSanitizesTheS3Secret(): void
    {
        $configurator = $this->createLocationConfigurator(null, self::s3Connection());

        try {
            $configurator->run(Backup::create(), $this->settings(RepositoryLocation::S3), static function (): void {
                throw new \RuntimeException('denied for s3-secret-value');
            });
            self::fail('the error must be passed on');
        } catch (RemoteLocationException $e) {
            self::assertStringNotContainsString(self::S3_SECRET, $e->getMessage());
        }
    }

    public function testRunPassesLocalErrorsOnUnchanged(): void
    {
        $configurator = $this->createLocationConfigurator();
        $error = new \RuntimeException('locked');

        try {
            $configurator->run(Backup::create(), $this->settings(RepositoryLocation::LOCAL), static function () use ($error): void {
                throw $error;
            });
            self::fail('the error must be passed on');
        } catch (\RuntimeException $e) {
            self::assertSame($error, $e);
        }
    }
}
