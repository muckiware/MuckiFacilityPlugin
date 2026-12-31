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
use MuckiRestic\Library\Manage;

class RecordingManage extends Manage
{
    use RecordsResticCalls;

    public function getSnapshots(RepositoryLocationTypes $repositoryLocationTypes = RepositoryLocationTypes::LOCAL): ResultEntity
    {
        return $this->record('Snapshots', $repositoryLocationTypes);
    }

    public function removeSnapshots(RepositoryLocationTypes $repositoryLocationTypes = RepositoryLocationTypes::LOCAL): ResultEntity
    {
        return $this->record('Forget', $repositoryLocationTypes);
    }

    public function removeSnapshotById(RepositoryLocationTypes $repositoryLocationTypes = RepositoryLocationTypes::LOCAL): ResultEntity
    {
        return $this->record('SingleForget', $repositoryLocationTypes);
    }

    public function executePrune(RepositoryLocationTypes $repositoryLocationTypes = RepositoryLocationTypes::LOCAL): ResultEntity
    {
        return $this->record('Prune', $repositoryLocationTypes);
    }

    public function getRepositoryStats(RepositoryLocationTypes $repositoryLocationTypes = RepositoryLocationTypes::LOCAL): ResultEntity
    {
        return $this->record('Stats', $repositoryLocationTypes);
    }
}
