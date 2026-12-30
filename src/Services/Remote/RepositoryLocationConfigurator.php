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
namespace MuckiFacilityPlugin\Services\Remote;

use MuckiRestic\Core\RepositoryLocationTypes;
use MuckiRestic\Library\Configuration;

use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryEntity;
use MuckiFacilityPlugin\Core\RepositoryLocation;
use MuckiFacilityPlugin\Entity\BackupRepositorySettings;
use MuckiFacilityPlugin\Exception\RemoteLocationException;
use MuckiFacilityPlugin\Services\Content\S3ConnectionRepository;
use MuckiFacilityPlugin\Services\Content\SshConnectionRepository;
use MuckiFacilityPlugin\Services\Mirror\ErrorSanitizer;
use MuckiFacilityPlugin\Services\SettingsInterface;

/**
 * Sets the location of a repository (local path, SFTP, S3) on a library client and returns the library type the
 * caller passes to the library method.
 *
 * Every restic call of the plugin goes through run(): the credential files (SSH key, known_hosts) are written right
 * before the call and removed right after it, errors of remote calls are sanitized.
 */
class RepositoryLocationConfigurator
{
    /**
     * restic needs a region for S3, MinIO & co. accept any (same default as the mirror S3 client)
     */
    public const DEFAULT_S3_REGION = 'us-east-1';

    public function __construct(
        protected SshConnectionRepository $sshConnectionRepository,
        protected S3ConnectionRepository $s3ConnectionRepository,
        protected string $projectDir,
        protected SettingsInterface $settings
    )
    {}

    /**
     * New instance for every restic call: the files are tracked per instance and must never be shared between
     * calls or runs. The caller calls release() in a finally block.
     */
    public function createFiles(): RemoteCredentialFiles
    {
        return new RemoteCredentialFiles($this->projectDir, $this->settings);
    }

    /**
     * @throws RemoteLocationException
     * @throws \Exception when the key, the secret or a library setter fails
     */
    public function configure(
        Configuration $client,
        BackupRepositorySettings|BackupRepositoryEntity $repository,
        RemoteCredentialFiles $files
    ): RepositoryLocationTypes
    {
        $location = self::locationOf($repository);
        match ($location) {
            RepositoryLocation::LOCAL => $client->setRepositoryPath(self::repositoryPathOf($repository)),
            RepositoryLocation::SFTP => $this->configureSftp($client, $repository, $files),
            RepositoryLocation::S3 => $this->configureS3($client, $repository, $files),
        };

        return $location->toLibraryType();
    }

    /**
     * Configures the client, runs one restic call and removes the credential files afterwards, also on failure.
     * Errors of remote calls are passed on as RemoteLocationException with a sanitized message (no key or
     * known_hosts path, no key, S3 secret or repository password); errors of local calls are passed on unchanged.
     *
     * @template T
     * @param callable(RepositoryLocationTypes): T $call
     * @return T
     * @throws \Throwable
     */
    public function run(
        Configuration $client,
        BackupRepositorySettings|BackupRepositoryEntity $repository,
        callable $call
    ): mixed
    {
        $location = self::locationOf($repository);
        $files = $this->createFiles();
        try {
            return $call($this->configure($client, $repository, $files));
        } catch (RemoteLocationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            if (!$location->isRemote()) {
                throw $e;
            }
            throw new RemoteLocationException(
                ErrorSanitizer::sanitize($e, ...$files->getSecrets(), ...self::passwordOf($repository))
            );
        } finally {
            $files->release();
        }
    }

    /**
     * @throws RemoteLocationException when a stored location is unknown
     */
    public static function locationOf(BackupRepositorySettings|BackupRepositoryEntity $repository): RepositoryLocation
    {
        if ($repository instanceof BackupRepositorySettings) {
            return $repository->getLocation();
        }

        return RepositoryLocation::fromStored($repository->getLocationType());
    }

    /**
     * @throws RemoteLocationException
     * @throws \Exception
     */
    protected function configureSftp(
        Configuration $client,
        BackupRepositorySettings|BackupRepositoryEntity $repository,
        RemoteCredentialFiles $files
    ): void
    {
        $connection = $this->sshConnectionRepository->getById((string) $repository->getSshConnectionId());
        if ($connection === null) {
            throw new RemoteLocationException('SSH connection not found');
        }
        $hostKey = trim((string) $connection->getHostKey());
        if ($hostKey === '') {
            throw new RemoteLocationException('SSH host key not confirmed');
        }

        $client->setSftpHost($connection->getHost());
        $client->setSftpPort($connection->getPort());
        $client->setSftpUsername($connection->getUsername());
        $client->setSftpRepositoryPath(self::repositoryPathOf($repository));

        $privateKey = $this->sshConnectionRepository->resolvePrivateKey($connection);
        $files->addSecret($privateKey);
        // OpenSSH rejects key files without a final line break
        $client->setSftpPrivateKeyPath($files->write(rtrim($privateKey, "\r\n") . "\n"));
        $client->setSftpKnownHostsPath($files->write($hostKey . "\n"));
    }

    /**
     * Only the fields the AmazonS3 classes of the library read: address (`--repo`), bucket, AWS_* credentials and
     * region. repositoryPath carries the address as well, the library requires it for backup and snapshots.
     *
     * @throws RemoteLocationException
     * @throws \Exception
     */
    protected function configureS3(
        Configuration $client,
        BackupRepositorySettings|BackupRepositoryEntity $repository,
        RemoteCredentialFiles $files
    ): void
    {
        $connection = $this->s3ConnectionRepository->getById((string) $repository->getS3ConnectionId());
        if ($connection === null) {
            throw new RemoteLocationException('S3 connection not found');
        }
        $bucket = trim((string) $repository->getS3Bucket());
        $url = S3RepositoryUrl::build($connection, $bucket, self::repositoryPathOf($repository));
        $secret = $this->s3ConnectionRepository->resolveSecret($connection);
        $files->addSecret($secret);
        $region = trim((string) $connection->getRegion());

        $client->setRepositoryPath($url);
        $client->setAwsS3Endpoint($url);
        $client->setAwsS3BucketName($bucket);
        $client->setAwsAccessKeyId($connection->getAccessKeyId());
        $client->setAwsSecretAccessKey($secret);
        $client->setAwsS3Region($region === '' ? self::DEFAULT_S3_REGION : $region);
    }

    protected static function repositoryPathOf(BackupRepositorySettings|BackupRepositoryEntity $repository): string
    {
        if ($repository instanceof BackupRepositorySettings && !$repository->hasRepositoryPath()) {
            return '';
        }

        return $repository->getRepositoryPath();
    }

    /**
     * @return list<string>
     */
    protected static function passwordOf(BackupRepositorySettings|BackupRepositoryEntity $repository): array
    {
        try {
            return [$repository->getRepositoryPassword()];
        } catch (\Error) {
            // password not initialized
            return [];
        }
    }
}
