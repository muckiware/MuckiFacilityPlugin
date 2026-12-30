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

use Shopware\Core\Framework\Uuid\Uuid;

use MuckiFacilityPlugin\Core\RepositoryLocation;
use MuckiFacilityPlugin\Core\RepositoryLocationInput;
use MuckiFacilityPlugin\Exception\InvalidMirrorTargetException;
use MuckiFacilityPlugin\Exception\InvalidRepositoryLocationException;
use MuckiFacilityPlugin\Services\Content\S3ConnectionRepository;
use MuckiFacilityPlugin\Services\Content\SshConnectionRepository;
use MuckiFacilityPlugin\Services\Mirror\MirrorKeyRules;
use MuckiFacilityPlugin\Services\Mirror\MirrorTargetValidator;

/**
 * Checks the location part of the init request before `restic init` runs: SFTP needs an existing SSH connection with
 * a confirmed host key, S3 an existing S3 connection, a valid bucket and a target that overlaps with no other
 * repository or mirror target. Local repositories pass unchanged (their rules stay in the controller).
 */
class RepositoryLocationValidator
{
    public function __construct(
        protected SshConnectionRepository $sshConnectionRepository,
        protected S3ConnectionRepository $s3ConnectionRepository,
        protected MirrorTargetValidator $mirrorTargetValidator
    )
    {}

    /**
     * @param array<string, mixed> $input request data (locationType, sshConnectionId, s3ConnectionId, s3Bucket,
     *                                    repositoryPath)
     *
     * @throws InvalidRepositoryLocationException
     */
    public function validate(string $repositoryId, array $input): RepositoryLocationInput
    {
        $type = trim($this->string($input, 'locationType'));
        $location = RepositoryLocation::tryFrom($type === '' ? RepositoryLocation::LOCAL->value : $type);
        if ($location === null) {
            throw new InvalidRepositoryLocationException('Unknown repository location');
        }

        return match ($location) {
            RepositoryLocation::LOCAL => new RepositoryLocationInput($location),
            RepositoryLocation::SFTP => $this->validateSftp($input),
            RepositoryLocation::S3 => $this->validateS3($repositoryId, $input),
        };
    }

    /**
     * @param array<string, mixed> $input
     * @throws InvalidRepositoryLocationException
     */
    protected function validateSftp(array $input): RepositoryLocationInput
    {
        $connectionId = trim($this->string($input, 'sshConnectionId'));
        $connection = Uuid::isValid($connectionId) ? $this->sshConnectionRepository->getById($connectionId) : null;
        if ($connection === null) {
            throw new InvalidRepositoryLocationException('Unknown SSH connection');
        }
        if (trim((string) $connection->getHostKey()) === '') {
            throw new InvalidRepositoryLocationException('The host key of the SSH connection is not confirmed');
        }

        $path = trim($this->string($input, 'repositoryPath'));
        if ($path === '' || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            throw new InvalidRepositoryLocationException('Invalid repository path on the SSH host');
        }

        return new RepositoryLocationInput(RepositoryLocation::SFTP, $connectionId, null, null, $path);
    }

    /**
     * @param array<string, mixed> $input
     * @throws InvalidRepositoryLocationException
     */
    protected function validateS3(string $repositoryId, array $input): RepositoryLocationInput
    {
        $connectionId = trim($this->string($input, 's3ConnectionId'));
        if (!Uuid::isValid($connectionId) || $this->s3ConnectionRepository->getById($connectionId) === null) {
            throw new InvalidRepositoryLocationException('Unknown S3 connection');
        }

        $bucket = trim($this->string($input, 's3Bucket'));
        if (!MirrorTargetValidator::isValidBucketName($bucket)) {
            throw new InvalidRepositoryLocationException('Invalid S3 bucket name');
        }

        $rawPath = $this->string($input, 'repositoryPath');
        if (preg_match('/[\x00-\x1F\x7F]/', $rawPath) === 1) {
            throw new InvalidRepositoryLocationException('Invalid S3 prefix');
        }
        $prefix = S3RepositoryUrl::normalizePrefix($rawPath);
        try {
            // only used to reject '.' and '..' segments
            MirrorKeyRules::normalizePrefix($prefix);
        } catch (\InvalidArgumentException) {
            throw new InvalidRepositoryLocationException('Invalid path segment in prefix');
        }

        try {
            $overlap = $this->mirrorTargetValidator->findRemoteOverlap($repositoryId, $connectionId, $bucket, $prefix);
        } catch (InvalidMirrorTargetException $exception) {
            throw new InvalidRepositoryLocationException($exception->getMessage());
        }
        if ($overlap !== null) {
            throw new InvalidRepositoryLocationException(
                sprintf('The S3 target overlaps with "%s"', $overlap),
                $overlap
            );
        }

        return new RepositoryLocationInput(RepositoryLocation::S3, null, $connectionId, $bucket, '/' . $prefix);
    }

    /**
     * @param array<string, mixed> $input
     * @throws InvalidRepositoryLocationException
     */
    protected function string(array $input, string $key): string
    {
        $value = $input[$key] ?? null;
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new InvalidRepositoryLocationException(sprintf('"%s" must be a string', $key));
        }

        return $value;
    }
}
