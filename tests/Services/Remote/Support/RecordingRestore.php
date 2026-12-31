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
use MuckiRestic\Entity\Result\ResultEntity;
use MuckiRestic\Library\Restore;

class RecordingRestore extends Restore
{
    use RecordsResticCalls;

    public function createRestore(RepositoryLocationTypes $repositoryLocationTypes = RepositoryLocationTypes::LOCAL, bool $overwrite = false): ResultEntity
    {
        return $this->record('Restore', $repositoryLocationTypes);
    }
}
