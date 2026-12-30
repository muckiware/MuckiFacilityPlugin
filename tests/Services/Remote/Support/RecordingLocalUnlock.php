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
namespace MuckiFacilityPlugin\tests\Services\Remote\Support;

use MuckiRestic\Core\RepositoryLocationTypes;
use MuckiRestic\Library\Backup\Local;

class RecordingLocalUnlock extends Local
{
    use RecordsResticCalls;

    public function runUnlockCommand(): void
    {
        $this->record('Unlock', RepositoryLocationTypes::LOCAL);
    }
}
