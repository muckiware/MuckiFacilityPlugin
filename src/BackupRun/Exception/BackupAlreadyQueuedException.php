<?php declare(strict_types=1);
/**
 * MuckiFacilityPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiFacility
 * @copyright  Copyright (c) 2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiFacilityPlugin\BackupRun\Exception;

final class BackupAlreadyQueuedException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('A backup of this repository is already waiting or running.');
    }
}
