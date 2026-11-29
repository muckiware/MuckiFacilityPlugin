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
namespace MuckiFacilityPlugin\Backup\Database;

/**
 * What the preflight has to look at, derived from the plugin setting and the mysqldump options.
 */
class InspectionOptions
{
    public function __construct(
        public readonly bool $skipInvalidObjects,
        public readonly bool $includeRoutines,
        public readonly bool $includeEvents
    ) {
    }
}
