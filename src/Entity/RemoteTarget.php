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
namespace MuckiFacilityPlugin\Entity;

use MuckiFacilityPlugin\Core\RepositoryLocation;

/**
 * Location of an existing repository that is not a local folder (SFTP or S3), as passed to the takeover.
 * The path inside the location is passed separately (repositoryPath).
 */
class RemoteTarget
{
    public function __construct(
        public readonly RepositoryLocation $location,
        public readonly ?string $sshConnectionId = null,
        public readonly ?string $s3ConnectionId = null,
        public readonly ?string $s3Bucket = null
    )
    {}

    public function isRemote(): bool
    {
        return $this->location->isRemote();
    }
}
