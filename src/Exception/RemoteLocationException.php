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
 * Thrown when the location of a backup repository (local, SFTP, S3) cannot be resolved or a restic call against
 * a remote location failed.
 *
 * The message never contains secrets or credential file paths: errors of remote restic calls are sanitized
 * before they are wrapped, and the raw error is deliberately not kept as previous exception.
 */
class RemoteLocationException extends Exception
{
    public function __construct(string $message = "Invalid repository location", int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
