<?php declare(strict_types=1);
/**
 * MuckiFacilityPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiFacility
 * @copyright  Copyright (c) 2024-2025 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiFacilityPlugin\Exception;

/**
 * A pre/post backup hook failed. The message carries exit code and error output only, never the command line:
 * hook arguments may contain tokens and the message reaches the run status, admin notification and result mail.
 */
class BackupCommandFailedException extends \RuntimeException
{
}
