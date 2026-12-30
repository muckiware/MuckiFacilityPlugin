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

use MuckiRestic\Core\RepositoryLocationTypes;

use MuckiFacilityPlugin\Exception\RemoteLocationException;

/**
 * Where a backup repository lives: local path, SSH/SFTP host or S3 bucket.
 */
enum RepositoryLocation: string
{
    case LOCAL = 'local';
    case SFTP = 'sftp';
    case S3 = 's3';

    /**
     * Location of a stored repository. Empty values (rows from before the location existed) are local, an unknown
     * value is rejected instead of silently running restic against a local path.
     *
     * @throws RemoteLocationException
     */
    public static function fromStored(?string $value): self
    {
        if ($value === null || $value === '') {
            return self::LOCAL;
        }

        return self::tryFrom($value) ?? throw new RemoteLocationException(
            'Unknown repository location: ' . mb_substr($value, 0, 32)
        );
    }

    public function toLibraryType(): RepositoryLocationTypes
    {
        return match ($this) {
            self::LOCAL => RepositoryLocationTypes::LOCAL,
            self::SFTP => RepositoryLocationTypes::SFTP,
            self::S3 => RepositoryLocationTypes::AWSS3,
        };
    }

    public function isRemote(): bool
    {
        return $this !== self::LOCAL;
    }
}
