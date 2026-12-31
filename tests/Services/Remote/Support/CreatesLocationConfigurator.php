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
namespace MuckiFacilityPlugin\tests\Services\Remote\Support;

use MuckiFacilityPlugin\Core\Content\S3Connection\S3ConnectionEntity;
use MuckiFacilityPlugin\Core\Content\SshConnection\SshConnectionEntity;
use MuckiFacilityPlugin\Services\Content\S3ConnectionRepository;
use MuckiFacilityPlugin\Services\Content\SshConnectionRepository;
use MuckiFacilityPlugin\Services\Remote\RepositoryLocationConfigurator;
use MuckiFacilityPlugin\Services\SettingsInterface;

/**
 * Real RepositoryLocationConfigurator with mocked connection repositories and a temporary project directory.
 * Call removeLocationProjectDir() in tearDown().
 */
trait CreatesLocationConfigurator
{
    protected const SSH_CONNECTION_ID = '0190a1b2c3d4e5f60718293a4b5c6d7e';
    protected const S3_CONNECTION_ID = '0190a1b2c3d4e5f60718293a4b5c6d7f';
    protected const SSH_PRIVATE_KEY = "-----BEGIN OPENSSH PRIVATE KEY-----\nsecret-key-material\n-----END OPENSSH PRIVATE KEY-----";
    protected const SSH_HOST_KEY = 'backup.example.org ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIHostKey';
    protected const S3_SECRET = 's3-secret-value';

    protected ?string $locationProjectDir = null;

    protected function createLocationConfigurator(
        ?SshConnectionEntity $sshConnection = null,
        ?S3ConnectionEntity $s3Connection = null
    ): RepositoryLocationConfigurator {
        $sshRepository = $this->createMock(SshConnectionRepository::class);
        $sshRepository->method('getById')->willReturnCallback(
            static fn (string $id): ?SshConnectionEntity => $id === self::SSH_CONNECTION_ID ? $sshConnection : null
        );
        $sshRepository->method('resolvePrivateKey')->willReturn(self::SSH_PRIVATE_KEY);

        $s3Repository = $this->createMock(S3ConnectionRepository::class);
        $s3Repository->method('getById')->willReturnCallback(
            static fn (string $id): ?S3ConnectionEntity => $id === self::S3_CONNECTION_ID ? $s3Connection : null
        );
        $s3Repository->method('resolveSecret')->willReturn(self::S3_SECRET);

        $settings = $this->createMock(SettingsInterface::class);
        $settings->method('getResticTimeout')->willReturn(3600.0);

        return new RepositoryLocationConfigurator($sshRepository, $s3Repository, $this->getLocationProjectDir(), $settings);
    }

    protected function getLocationProjectDir(): string
    {
        if ($this->locationProjectDir === null) {
            $base = realpath(sys_get_temp_dir());
            $this->locationProjectDir = $base . '/muwa-location-' . bin2hex(random_bytes(6));
            mkdir($this->locationProjectDir);
        }

        return $this->locationProjectDir;
    }

    protected function removeLocationProjectDir(): void
    {
        if ($this->locationProjectDir === null) {
            return;
        }
        $directory = $this->locationProjectDir . '/var/muwa-remote';
        foreach (is_dir($directory) ? (scandir($directory) ?: []) : [] as $name) {
            if ($name !== '.' && $name !== '..') {
                unlink($directory . '/' . $name);
            }
        }
        foreach ([$directory, $this->locationProjectDir . '/var', $this->locationProjectDir] as $path) {
            if (is_dir($path)) {
                rmdir($path);
            }
        }
        $this->locationProjectDir = null;
    }

    /**
     * @return list<string> names of the credential files that currently exist
     */
    protected function credentialFiles(): array
    {
        $directory = $this->getLocationProjectDir() . '/var/muwa-remote';

        return is_dir($directory) ? array_values(array_diff(scandir($directory) ?: [], ['.', '..'])) : [];
    }

    protected static function sshConnection(?string $hostKey = self::SSH_HOST_KEY): SshConnectionEntity
    {
        $connection = new SshConnectionEntity();
        $connection->setId(self::SSH_CONNECTION_ID);
        $connection->setName('Backup host');
        $connection->setHost('backup.example.org');
        $connection->setPort(2222);
        $connection->setUsername('restic');
        $connection->setPrivateKey('stored');
        $connection->setPrivateKeySource('encrypted');
        $connection->setHostKey($hostKey);

        return $connection;
    }

    protected static function s3Connection(string $provider = 'aws', ?string $endpoint = null, ?string $region = 'eu-central-1'): S3ConnectionEntity
    {
        $connection = new S3ConnectionEntity();
        $connection->setId(self::S3_CONNECTION_ID);
        $connection->setName('Bucket');
        $connection->setProvider($provider);
        $connection->setEndpoint($endpoint);
        $connection->setRegion($region);
        $connection->setAccessKeyId('AKIAEXAMPLE');
        $connection->setSecretAccessKey('stored');
        $connection->setSecretSource('encrypted');

        return $connection;
    }
}
