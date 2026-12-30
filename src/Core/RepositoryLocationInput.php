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
namespace MuckiFacilityPlugin\Core;

/**
 * Validated location of a repository to be created. $repositoryPath is null for local repositories (the request
 * value is used as before), for SFTP the remote path and for S3 '/' + normalized prefix.
 */
class RepositoryLocationInput
{
    public function __construct(
        public readonly RepositoryLocation $location,
        public readonly ?string $sshConnectionId = null,
        public readonly ?string $s3ConnectionId = null,
        public readonly ?string $s3Bucket = null,
        public readonly ?string $repositoryPath = null
    )
    {}
}
