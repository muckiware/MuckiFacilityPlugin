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
namespace MuckiFacilityPlugin\Exception;

use Exception;

/**
 * The location of a new repository (SFTP/S3 connection, bucket, path) is unusable, or its S3 target overlaps with
 * another repository or mirror target ($overlappingRepositoryName set).
 */
class InvalidRepositoryLocationException extends Exception
{
    public function __construct(
        string $message = 'Invalid repository location',
        protected ?string $overlappingRepositoryName = null
    )
    {
        parent::__construct($message);
    }

    public function getOverlappingRepositoryName(): ?string
    {
        return $this->overlappingRepositoryName;
    }
}
